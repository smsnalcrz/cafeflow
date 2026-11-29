# CafeFlow POS — Pre-Deployment Checklist (Vercel + Supabase) & Maintenance Guide

> Reference architecture & codebase alignment summary: [vercel_supabase_deployment_plan.md](vercel_supabase_deployment_plan.md)

---

## Part 1: Codebase Alignment (Completed on `feat/vercel-supabase-align`)
- [x] **PostgreSQL schema authored**: [database/schema_postgres.sql](../../database/schema_postgres.sql) defines all 16 core tables + `php_sessions`, `IDENTITY` sequences, `TEXT CHECK` constraints, `SMALLINT` flags, `set_updated_at()` triggers, RLS enablement, starter seeds, and `setval()` sequence resets.
- [x] **Dual-driver DB & SQL dialect layer**: [core/db.php](../../core/db.php) supports `DB_DRIVER=pgsql|mysql` and `DATABASE_URL`/`SUPABASE_DB_URL` (`sslmode=require`, `Asia/Manila`, Supavisor `6543`), skips temp port cache/MySQL DDL on serverless/Postgres, and provides portable date/hour/diff/upsert/unique-violation/insert-id helpers across all `core/` and `api/` modules.
- [x] **Serverless PHP sessions & HTTPS proxy awareness**: [core/auth.php](../../core/auth.php) implements `CafeFlowDbSessionHandler` (`php_sessions`), `is_https_request()` (`X-Forwarded-Proto`), and Vercel proxy client IP extraction cleanly without weakening local XAMPP IP checks.
- [x] **Cloud Storage & Audit Fallbacks**: [api/products_api.php](../../api/products_api.php) uploads and deletes product images via Supabase Storage REST API when `SUPABASE_URL` + `SUPABASE_SERVICE_ROLE_KEY` are configured; [core/audit.php](../../core/audit.php) logs structured JSON fallbacks to `error_log()` (`stderr`) on read-only serverless filesystems.
- [x] **2FA Strict Production Key Guard**: [core/totp.php](../../core/totp.php) refuses to auto-generate ephemeral disk keys in serverless/read-only environments when `CAFEFLOW_2FA_KEY` is missing.
- [x] **Pure-PHP Excel Exports**: [api/export_excel.php](../../api/export_excel.php) uses native pure-PHP OpenXML `.xlsx` generation ([core/xlsx_generator.php](../../core/xlsx_generator.php) via `ZipArchive`) across Sales, Inventory, and Predictive exports with automatic CSV fallback (`core/legacy_excel_fallback.php`, `core/predictive_csv_fallback.php`) and zero Python dependency.
- [x] **Deployment config & exporter**: Added [vercel.json](../../vercel.json), [.env.example](../../.env.example), and [tools/export_postgres_seed.php](../../tools/export_postgres_seed.php).

---

## Part 2: Cloud Provisioning & Pre-Deployment Checklist (Manual Dashboard Steps)

### 1. Supabase Provisioning & Database Import
- [ ] **Create Supabase project** in the region closest to your cafe (e.g., `ap-southeast-1` Singapore).
- [ ] **Copy Supabase connection strings** (Dashboard -> Project Settings -> Database):
  - **Supavisor Transaction Pooler** URI (port `6543`, `?sslmode=require`) for Vercel serverless runtime (`DATABASE_URL`).
  - **Direct / Session Pooler** URI (port `5432`) for CLI schema/seed import.
- [ ] **Import PostgreSQL schema**: Execute [database/schema_postgres.sql](../../database/schema_postgres.sql) against your Supabase database (`port 5432`).
- [ ] **Migrate historical data (optional)**:
  - Run `php tools/export_postgres_seed.php --output=tmp/supabase_seed.sql --supabase-url=https://<project-ref>.supabase.co` (add `--clean-ledger` if starting with a clean transaction ledger without seeded 2025–2026 mock records).
  - Import `tmp/supabase_seed.sql` into Supabase (`port 5432`) — includes automatic `setval()` sequence resets.
- [ ] **Create Supabase Storage bucket** (`product-images`, Public):
  - Upload existing assets from [uploads/products/](../../uploads/products/) to `product-images` (already handled automatically in SQL image paths if `--supabase-url` was passed to `tools/export_postgres_seed.php`).

### 2. Security & Secrets Pre-Flight
- [ ] **Rotate starter credentials** seeded by starter accounts (`barista`, `manager`, `tan_smsn`) before public launch.
- [ ] **Generate & set `CAFEFLOW_2FA_KEY`** (32+ random chars/hex) in Vercel Environment Variables.
  - Note: If staff already enrolled 2FA using local `core/.2fa_key`, issue `reset_2fa` or re-encrypt `two_factor_secret` values using the production `CAFEFLOW_2FA_KEY` before cutover.
- [ ] **Verify secret hygiene**: Confirm `.env`, `.env.*` (except `.env.example`), `.2fa_key`, `core/.2fa_key`, `*.xlsx`, and `cloudflare_deploy/` remain gitignored in [.gitignore](../../.gitignore).
- [ ] Confirm Row Level Security (`RLS`) stays enabled without public `anon`/`authenticated` policies on all 17 tables (included at the bottom of [database/schema_postgres.sql](../../database/schema_postgres.sql)).

### 3. Vercel Project & Environment Setup
- [ ] Verify [vercel.json](../../vercel.json) is committed (routes `index.php`, `login.php`, `logout.php`, `api/*.php` via `vercel-php@0.7.3`, serves `/assets/**` and `/uploads/**` statically, and blocks HTTP access to `core/`, `database/`, `tools/`, `docs/`, `views/`).
- [ ] **Set Environment Variables in Vercel** (Production & Preview):
  - `APP_ENV=production`
  - `DB_DRIVER=pgsql`
  - `DATABASE_URL=<supavisor-transaction-pooler-uri>:6543/postgres?sslmode=require`
  - `SESSION_DRIVER=db`
  - `CAFEFLOW_2FA_KEY=<strong-random-secret>`
  - `SUPABASE_URL=https://<project-ref>.supabase.co`
  - `SUPABASE_SERVICE_ROLE_KEY=<service-role-secret>`
  - `SUPABASE_STORAGE_BUCKET=product-images`
- [ ] Deploy to **Vercel Preview URL** first (`vercel deploy`) before assigning a production domain.

### 4. Pre-Launch Verification (On Vercel Preview + Supabase)
- [ ] **Automated tests**: From an environment with `pdo_pgsql` enabled pointing at a staging Supabase DB, verify all 12 suites in [tools/run_all_suites.php](../../tools/run_all_suites.php) pass.
- [ ] **Auth & RBAC**:
  - Sign in as Barista and verify POS workspace loads, Manager-only panels (`dashboard.php`, `modal-predictive.php`, `modal-accounts.php`, `modal-audit.php`) stay hidden/restricted, and `api/predictive_api.php` returns `403`.
  - Sign in as Manager across page reloads and multiple tabs to confirm `php_sessions` persistence.
  - Enroll, verify, and log in with 2FA TOTP + test a recovery code.
- [ ] **Core POS & Inventory Transaction Flow**:
  - Complete Cash and GCash checkouts (`api/checkout.php` -> `api/complete_order.php`) -> confirm `inventory` deductions and `order_ingredients` snapshots.
  - Void/cancel an order (`api/cancel_order.php`) -> confirm inventory restoration and `waste_log` / `waste_report_summary` updates.
  - Upload and edit/delete a product image (`api/products_api.php`) -> confirm object creation/removal in Supabase Storage bucket `product-images`.
- [ ] **Analytics & Exports**:
  - Verify Sales Reports, Waste Reports, Audit Trail, and Predictive Analytics across all 4 horizons (`Daily`, `7-Day`, `Month`, `Year`) in Light & Dark modes.
  - Download `.xlsx` exports (`Sales`, `Inventory`, `Predictive`) cleanly with zero HTTP 500 errors.

---

## Part 3: Ongoing Maintenance Tips (Vercel + Supabase Production)

### 1. Database & Backup Hygiene (Supabase)
- **Automated Backups**: Enable daily automated backups in Supabase and capture a monthly `pg_dump` snapshot prior to schema edits.
- **Session & Attempt Pruning**: Periodically prune expired `php_sessions` (`expires_at < extract(epoch from now())`) and old `login_attempts` / `two_factor_attempts` via Supabase `pg_cron` (PHP's session GC also prunes expired `php_sessions` automatically).
- **Immutable Ledger**: Keep `audit_logs`, `transactions`, `order_ingredients`, and `waste_log` append-only.
- **Keep Sequences Synced**: After any manual bulk SQL import/restore, run `SELECT setval(pg_get_serial_sequence(...), ...)` from [database/schema_postgres.sql](../../database/schema_postgres.sql).

### 2. Schema Changes & Zero-Downtime Deploys
- Always test `ALTER TABLE` changes on a **Supabase Branch / Staging DB** paired with a **Vercel Preview Deployment** before production.
- Add nullable/default columns first, deploy compatible application code, backfill rows, and add `NOT NULL` constraints afterward.

### 3. Security & Access Management
- Immediately set `status = 'inactive'` or revoke staff accounts in Account Management (`api/accounts_api.php`) when staff depart; active `user_sessions` and `user_remember_tokens` are revoked server-side.
- Rotate `SUPABASE_SERVICE_ROLE_KEY` and Supabase DB passwords quarterly and redeploy Vercel immediately after updating env vars.
- **Do not rotate `CAFEFLOW_2FA_KEY` casually**: doing so invalidates existing encrypted `two_factor_secret` rows unless re-encrypted or reset via `reset_2fa`.

### 4. Performance & Observability
- Monitor **Vercel Runtime Logs** (`status >= 500` and `[CafeFlow Audit Log Fallback JSON]`) and **Supabase Database Connections** weekly.
- Keep recipes ([product_ingredients](../../database/schema_postgres.sql)) and `inventory.restock_threshold` updated so predictive stockout estimates stay accurate.
- Keep local cash-drawer / receipt contingencies ready in case cafe internet connectivity drops temporarily.
