# CafeFlow POS — Vercel + Supabase Deployment Readiness & Migration Plan

## 1. Executive Verdict: **NOT READY AS-IS**

CafeFlow is currently built for a **local stateful LAMP/XAMPP stack** (Apache + PHP `8.2` file-based sessions + MariaDB/MySQL + local filesystem + Python CLI subprocess). Deploying directly to **Vercel + Supabase** without adaptation will fail on runtime, database dialect, sessions, file uploads, and Excel exports.

> **Important:** There is **no** `vercel.json`, `composer.json`, or `package.json` in the repository today. Meanwhile, Supabase provides **PostgreSQL** (not MySQL/MariaDB), and Vercel provides **ephemeral, read-only serverless functions** with no first-party native PHP runtime.

### Subsystem Readiness Matrix

| Subsystem | Current Implementation | Vercel + Supabase Compatibility | Status |
|---|---|---|---|
| **App Runtime & Routing** | Multi-page PHP (`index.php`, `login.php`, `logout.php`, `api/*.php`) | Needs `vercel-php` community runtime + `vercel.json` rewrites (or backend port to Node/Next.js) | **Blocked** |
| **Database Engine** | `pdo_mysql` ([core/db.php](../../core/db.php)), 16 MySQL tables ([database/schema.sql](../../database/schema.sql)), 74+ MySQL-specific queries | Supabase runs **PostgreSQL**; requires schema translation, SQL dialect rewrite, & `pdo_pgsql` | **Blocked** |
| **Auth & Sessions** | File-backed `$_SESSION` ([core/auth.php](../../core/auth.php)), HTTP check lacks `X-Forwarded-Proto` | Serverless functions do not share local `/tmp` sessions across invocations | **Blocked** |
| **2FA Encryption** | `CAFEFLOW_2FA_KEY` env var with auto-generated `core/.2fa_key` fallback ([core/totp.php](../../core/totp.php)) | `core/` is read-only on Vercel; works **only if** `CAFEFLOW_2FA_KEY` is set in env | **Needs Env Config** |
| **Product Image Uploads** | Local `uploads/products/` via `move_uploaded_file()` ([api/products_api.php](../../api/products_api.php)) | Vercel runtime disk is ephemeral/read-only; must move to **Supabase Storage** | **Blocked** |
| **Excel / CSV Exports** | `@exec('python ...')` calling `openpyxl` + `pymysql` ([api/export_excel.php](../../api/export_excel.php), [core/excel_generator.py](../../core/excel_generator.py)) | Python + `openpyxl` unavailable on Vercel PHP; `sales`/`inventory` fail unless CSV fallback is default | **Partial (Needs Fallback)** |
| **Predictive Analytics** | PHP ML math ([core/predictive_engine.php](../../core/predictive_engine.php)) + [core/predictive_csv_fallback.php](../../core/predictive_csv_fallback.php) | Math is pure PHP, but SQL uses `DAYOFWEEK()`, `HOUR()`, `DATE()` + backticks | **Needs SQL Port** |
| **Frontend UI & Charts** | Vanilla JS, CSS, local vendored Chart.js ([views/layouts/head.php](../../views/layouts/head.php)) | Static assets serve cleanly on Vercel CDN | **Ready** |

---

## 2. Specific Technical Blockers Found in Codebase

### A. Database Dialect & Connection (`MySQL` -> `Supabase Postgres`)
1. **PDO Driver & Session Settings** ([core/db.php](../../core/db.php)):
   - Hardcodes `'mysql:host=...'`, tries ports `3307` / `3306`, writes `cafeflow_db_port.cache` to temp disk, and runs MySQL-only `SET time_zone = '+08:00'`.
   - Must switch to `pgsql:host=...;port=6543;dbname=postgres;sslmode=require` (via `DATABASE_URL` / `DB_URL`) and run `SET TIME ZONE 'Asia/Manila'`.
2. **Schema & Runtime Migrations** ([database/schema.sql](../../database/schema.sql), [core/schema_migrations.php](../../core/schema_migrations.php)):
   - Uses `INT UNSIGNED AUTO_INCREMENT`, `TINYINT(1)`, `ENUM('Pending','Completed','Cancelled','Voided')`, `ENGINE=InnoDB`, `SHOW TABLES`, `SHOW COLUMNS`, `MODIFY COLUMN`, and `DROP TEMPORARY TABLE`.
3. **MySQL-Only SQL Across APIs (74+ occurrences)**:
   - `ON DUPLICATE KEY UPDATE` ([api/heartbeat.php](../../api/heartbeat.php), [api/manual_waste.php](../../api/manual_waste.php), [core/auth.php](../../core/auth.php)) -> rewrite to PostgreSQL `ON CONFLICT (...) DO UPDATE SET ...`.
   - `INSERT IGNORE` -> rewrite to `INSERT ... ON CONFLICT DO NOTHING`.
   - `DATE_FORMAT(...)`, `DAYOFWEEK(...)`, `HOUR(...)`, `CURDATE()`, `NOW(3)` ([api/report.php](../../api/report.php), [api/waste_api.php](../../api/waste_api.php), [core/predictive_engine.php](../../core/predictive_engine.php), [core/audit.php](../../core/audit.php)) -> rewrite to `TO_CHAR(...)`, `EXTRACT(DOW FROM ...)`, `EXTRACT(HOUR FROM ...)`, `CURRENT_DATE`, `NOW()`.
   - Backtick identifiers (e.g., `` `timestamp` ``, `` `status` ``) -> double-quotes or unquoted standard column names.

### B. Stateless Runtime & Auth (`Vercel Serverless`)
1. **Sessions** ([core/auth.php](../../core/auth.php)):
   - Default PHP file sessions break across Vercel serverless containers.
   - Replace with either:
     - **PostgreSQL-backed PHP `SessionHandlerInterface`** storing sessions in a `php_sessions` table in Supabase, **or**
     - **Stateless HMAC/JWT-signed `HttpOnly` session cookie** paired with the existing `user_sessions` revocation check (keeping `pending_2fa` and `pending_password_reset` in signed tokens or DB).
2. **Reverse-Proxy HTTPS Detection** ([core/auth.php](../../core/auth.php#L34-L35)):
   - Currently checks only `$_SERVER['HTTPS']` and `SERVER_PORT == 443`. Behind Vercel's edge proxy, PHP sees HTTP unless `($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'` is checked; otherwise `secure` session cookies won't be marked `Secure`.
3. **2FA Secret Encryption** ([core/totp.php](../../core/totp.php#L121-L140)):
   - Cannot write `core/.2fa_key` at runtime. `CAFEFLOW_2FA_KEY` **must** be configured in Vercel Environment Variables (if unset on Vercel, fail loudly instead of generating a transient random key).

### C. File Storage & Exports
1. **Product Uploads** ([api/products_api.php](../../api/products_api.php#L17-L223)):
   - Existing files in [uploads/products/](../../uploads/products/) can be bundled or uploaded to a public **Supabase Storage** bucket (`product-images`).
   - New product uploads must upload via Supabase Storage REST API (`SUPABASE_URL` + `SUPABASE_SERVICE_ROLE_KEY`) instead of `move_uploaded_file()`.
2. **Audit Fallback Outbox** ([core/audit.php](../../core/audit.php#L91-L108)):
   - Writing JSONL outbox files to local disk only survives within a single `/tmp` warm instance; log to `stderr` (`error_log`) so Vercel captures it in Runtime Logs.
3. **Excel Export** ([api/export_excel.php](../../api/export_excel.php)):
   - `predictive` already falls back to [core/predictive_csv_fallback.php](../../core/predictive_csv_fallback.php) when Python is missing.
   - `sales` and `inventory` exports currently return HTTP `500` when Python fails unless `?legacy=1` is passed; update [api/export_excel.php](../../api/export_excel.php) to default to [core/legacy_excel_fallback.php](../../core/legacy_excel_fallback.php) (or add SheetJS client-side `.xlsx` generation) so all exports work out-of-the-box without Python.

---

## 3. Target Cloud Architecture

```mermaid
flowchart LR
    Client["Browser / POS Tablet (HTTPS)"] --> Edge["Vercel Edge Network & Static CDN (/assets)"]
    Edge --> PHP["Vercel Serverless Functions (vercel-php 8.2: index.php, login.php, api/*.php)"]
    PHP -->|PDO pgsql + SSL| Pooler["Supabase Connection Pooler (Supavisor)"]
    Pooler --> PG["Supabase PostgreSQL (16 tables + php_sessions)"]
    PHP -->|REST API Upload| Storage["Supabase Storage (product-images bucket)"]
    Client -->|Public Image URLs| Storage
```

> **Hosting Alternative Worth Considering:** Because Vercel's PHP support relies on a community runtime (`vercel-php`) with cold starts and no native `pdo_pgsql` guarantee across all PHP versions without verifying the layer, keeping **Supabase PostgreSQL + Storage** and deploying the PHP app to a container/PHP PaaS (e.g., Railway, Render, or Fly.io with a `Dockerfile` + `pdo_pgsql` + `python3-openpyxl`) avoids `vercel-php` limits while keeping zero runtime compromises. If **Vercel + Supabase** is strictly required, follow the phased plan below.

---

## 4. Phased Implementation Plan (Vercel + Supabase)

### Phase 1: Database Migration to Supabase PostgreSQL
1. Author PostgreSQL schema `database/schema_postgres.sql`:
   - Map `INT UNSIGNED AUTO_INCREMENT` -> `BIGSERIAL` / `INTEGER GENERATED BY DEFAULT AS IDENTITY`.
   - Map `TINYINT(1)` -> `BOOLEAN` (or `SMALLINT` if keeping `0`/`1` binds intact for minimal PHP diff).
   - Map `ENUM(...)` -> `TEXT CHECK (status IN (...))`.
   - Add `php_sessions (id TEXT PRIMARY KEY, data TEXT NOT NULL, expires_at BIGINT NOT NULL)` for stateless PHP sessions.
2. Migrate historical data from local MariaDB (`cafeflow`) to Supabase PostgreSQL (export CSV/SQL or run a PHP migration script reading local PDO `mysql:` and batch-inserting into Supabase PDO `pgsql:`, resetting `SEQUENCE` values with `setval()`).
3. Update [core/db.php](../../core/db.php):
   - Parse `DATABASE_URL` / `SUPABASE_DB_URL` (`pgsql` driver, `sslmode=require`, `Asia/Manila` timezone).
   - Keep local MySQL compatibility via `DB_DRIVER=mysql|pgsql` so local XAMPP dev continues working if needed.

### Phase 2: SQL Dialect Portability Pass
Convert the 74+ MySQL-specific SQL constructs in PHP to ANSI/PostgreSQL-compatible queries:
- [core/predictive_engine.php](../../core/predictive_engine.php): `DAYOFWEEK()`, `HOUR()`, `DATE()`, backticks.
- [api/report.php](../../api/report.php): `DATE_FORMAT()`, `HOUR()`, `COALESCE` / boolean comparisons.
- [api/waste_api.php](../../api/waste_api.php) & [api/manual_waste.php](../../api/manual_waste.php): `CURDATE()`, `HOUR(NOW())`, `ON DUPLICATE KEY UPDATE`.
- [api/heartbeat.php](../../api/heartbeat.php), [core/auth.php](../../core/auth.php), [core/audit.php](../../core/audit.php): `ON DUPLICATE KEY UPDATE`, `NOW(3)`.
- Disable runtime DDL checks unless `DB_DRIVER === 'mysql'` and `RUN_MIGRATIONS_ON_BOOT` is explicitly set.

### Phase 3: Stateless Auth, Uploads & Exports
1. **Sessions ([core/auth.php](../../core/auth.php))**:
   - Register a `DbSessionHandler` (`session_set_save_handler`) backed by `php_sessions` in Supabase whenever `DB_DRIVER === 'pgsql'` or `SESSION_DRIVER=db`.
   - Honor `HTTP_X_FORWARDED_PROTO === 'https'` for the `Secure` cookie flag.
2. **Storage ([api/products_api.php](../../api/products_api.php))**:
   - Upload existing files in [uploads/products/](../../uploads/products/) to a public Supabase Storage bucket `product-images`.
   - Update `handle_product_image_upload()` to `POST` multipart bytes to `${SUPABASE_URL}/storage/v1/object/product-images/...` using `SUPABASE_SERVICE_ROLE_KEY`, storing the public URL in `menu_products.image_url`.
3. **Exports ([api/export_excel.php](../../api/export_excel.php))**:
   - When Python is unavailable (`$returnCode !== 0`), fall back automatically to [core/legacy_excel_fallback.php](../../core/legacy_excel_fallback.php) for `sales`/`inventory` too (matching `predictive`), or generate `.xlsx` client-side.

### Phase 4: Vercel Configuration & Security Hardening
1. Create `vercel.json`:
   - Configure `vercel-php` runtime for `index.php`, `login.php`, `logout.php`, and `api/*.php` (setting `APP_ENV=production`).
   - Route `/assets/**` directly via Vercel CDN and keep `core/`, `database/`, `tools/`, `views/` unroutable publicly.
   - Verify `pdo_pgsql` and `openssl` extensions are enabled in the chosen `vercel-php` version.
2. Configure **Vercel Project Environment Variables**:
   - `DB_DRIVER=pgsql`
   - `DATABASE_URL` (Supabase Transaction Pooler connection string with `?sslmode=require`)
   - `CAFEFLOW_2FA_KEY` (strong 32+ char secret)
   - `SUPABASE_URL`, `SUPABASE_SERVICE_ROLE_KEY` (server-side Storage uploads)
   - `SESSION_DRIVER=db`
3. Security pre-flight before going live:
   - Rotate default seeded passwords / 2FA secrets in `users` before public deployment.
   - Decide whether seeded 2025–2026 demo transactions should be included in Supabase or purged (`is_mock` / clean POS ledger).

### Phase 5: Deployment Verification Checklist
- Run `tools/run_all_suites.php` against the Supabase PostgreSQL database (`12/12` suites passing).
- Verify login, session persistence across page reloads, CSRF tokens, 2FA setup/verification, and role isolation (`barista` vs `manager`).
- Complete a test checkout + inventory deduction + void flow (`api/checkout.php`, `api/complete_order.php`, `api/cancel_order.php`).
- Upload a new product image and verify it loads from Supabase Storage.
- Open Reports, Waste, and Predictive Analytics across all 4 horizons and test export downloads.
