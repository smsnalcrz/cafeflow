-- ============================================================
--  CafeFlow  |  Point of Sale & Inventory for DK Cafe
--  Canonical Database Schema & Reference Seed Data
--  Import via phpMyAdmin or command line: mysql -u root < schema.sql
--  Safe to re-run: tables use CREATE TABLE IF NOT EXISTS and
--  starter records use INSERT IGNORE to preserve existing data.
-- ============================================================

CREATE DATABASE IF NOT EXISTS cafeflow
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE cafeflow;

-- ------------------------------------------------------------
--  1. Raw supplies & packaging inventory
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS inventory (
  item_id           INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  name              VARCHAR(100)  NOT NULL,
  current_stock     DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  unit_measure      VARCHAR(20)   NOT NULL,              -- g, ml, pcs ...
  restock_threshold DECIMAL(10,2) NOT NULL DEFAULT 0.00,    -- alert threshold
  is_active         TINYINT(1)    NOT NULL DEFAULT 1,
  PRIMARY KEY (item_id),
  UNIQUE KEY uq_inventory_name (name),
  KEY idx_inv_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
--  2. Menu products (POS catalog)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS menu_products (
  product_id          INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  name                VARCHAR(100)  NOT NULL,
  category            VARCHAR(50)   NOT NULL DEFAULT 'Coffee',
  price               DECIMAL(8,2)  NOT NULL,
  image_url           VARCHAR(512)  NULL DEFAULT NULL,
  stock_quantity      DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  track_stock         TINYINT(1)    NOT NULL DEFAULT 1,
  has_sizes           TINYINT(1)    NOT NULL DEFAULT 1,
  price_12oz          DECIMAL(8,2)  NULL DEFAULT NULL,
  price_16oz          DECIMAL(8,2)  NULL DEFAULT NULL,
  price_22oz          DECIMAL(8,2)  NULL DEFAULT NULL,
  linked_inventory_id INT UNSIGNED  NULL DEFAULT NULL,
  deduction_amount    DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (product_id),
  KEY idx_menu_inventory (linked_inventory_id),
  CONSTRAINT fk_menu_inventory FOREIGN KEY (linked_inventory_id) REFERENCES inventory (item_id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
--  3. Cup size specific pricing (12oz Hot / 16oz Cold / Tall / Grande)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS product_size_prices (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  product_id INT UNSIGNED NOT NULL,
  size_code  VARCHAR(30)  NOT NULL,
  size_label VARCHAR(50)  NOT NULL,
  size_oz    INT UNSIGNED NOT NULL DEFAULT 16,
  price      DECIMAL(8,2) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_prod_size (product_id, size_code, size_label),
  KEY idx_psp_prod (product_id),
  CONSTRAINT fk_psp_product FOREIGN KEY (product_id) REFERENCES menu_products (product_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
--  4. Product ingredients (multi-ingredient consumption mapping)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS product_ingredients (
  id               INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  product_id       INT UNSIGNED  NOT NULL,
  item_id          INT UNSIGNED  NOT NULL,
  deduction_amount DECIMAL(10,2) NOT NULL DEFAULT 1.00,
  PRIMARY KEY (id),
  UNIQUE KEY uq_prod_item (product_id, item_id),
  KEY idx_pi_product (product_id),
  KEY idx_pi_item (item_id),
  CONSTRAINT fk_pi_product FOREIGN KEY (product_id) REFERENCES menu_products (product_id) ON DELETE CASCADE,
  CONSTRAINT fk_pi_item FOREIGN KEY (item_id) REFERENCES inventory (item_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
--  5. Order transactions header (Cashier records & financial ledger)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS transactions (
  transaction_id        INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  cashier_user_id       INT UNSIGNED  NULL DEFAULT NULL,
  total_amount          DECIMAL(10,2) NOT NULL,
  amount_paid           DECIMAL(10,2) NULL DEFAULT NULL,
  change_due            DECIMAL(10,2) NULL DEFAULT 0.00,
  subtotal              DECIMAL(10,2) NULL DEFAULT NULL,
  tax                   DECIMAL(10,2) NULL DEFAULT 0.00,
  discount              DECIMAL(10,2) NULL DEFAULT 0.00,
  discount_type         VARCHAR(50)   NOT NULL DEFAULT 'none',
  discount_rate         DECIMAL(5,2)  NOT NULL DEFAULT 0.00,
  discount_id_no        VARCHAR(100)  NULL DEFAULT NULL,
  discount_reason       VARCHAR(255)  NULL DEFAULT NULL,
  status                ENUM('Pending','Completed','Cancelled','Voided') NOT NULL DEFAULT 'Pending',
  cancelled_by_user_id  INT UNSIGNED  NULL DEFAULT NULL,
  cancelled_at          DATETIME      NULL DEFAULT NULL,
  cancellation_reason   VARCHAR(255)  NULL DEFAULT NULL,
  payment_method        ENUM('Cash','GCash') NOT NULL DEFAULT 'Cash',
  reference_number      VARCHAR(100)  NULL DEFAULT NULL,
  idempotency_key       VARCHAR(64)   NULL DEFAULT NULL,
  active_ref_key        VARCHAR(100)  AS (CASE WHEN status IN ('Pending','Completed') THEN reference_number ELSE NULL END) PERSISTENT,
  stock_deducted        TINYINT(1)    NOT NULL DEFAULT 0,
  is_mock               TINYINT(1)    NOT NULL DEFAULT 0,
  `timestamp`           DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (transaction_id),
  UNIQUE KEY uq_tx_idempotency_key (idempotency_key),
  UNIQUE KEY uq_tx_active_ref (active_ref_key),
  KEY idx_status_time (status, `timestamp`),
  KEY idx_time (`timestamp`),
  KEY idx_tx_ref (reference_number),
  KEY idx_cashier (cashier_user_id),
  KEY idx_tx_is_mock (is_mock)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
--  5b. Immutable order ingredient consumption snapshots
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS order_ingredients (
  id             INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  transaction_id INT UNSIGNED  NOT NULL,
  item_id        INT UNSIGNED  NOT NULL,
  item_name      VARCHAR(100)  NOT NULL,
  unit           VARCHAR(30)   NOT NULL,
  amount_used    DECIMAL(10,2) NOT NULL,
  created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_oi_tx (transaction_id),
  KEY idx_oi_item (item_id),
  CONSTRAINT fk_oi_transaction FOREIGN KEY (transaction_id) REFERENCES transactions (transaction_id) ON DELETE CASCADE,
  CONSTRAINT fk_oi_item FOREIGN KEY (item_id) REFERENCES inventory (item_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
--  6. Order receipt line items with snapshot pricing & cup size
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS transaction_items (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  transaction_id INT UNSIGNED NOT NULL,
  product_id     INT UNSIGNED NULL DEFAULT NULL,
  product_name   VARCHAR(100) NULL DEFAULT NULL,
  quantity       INT UNSIGNED NOT NULL DEFAULT 1,
  unit_price     DECIMAL(8,2) NOT NULL DEFAULT 0.00,
  size_code      VARCHAR(30)  NULL DEFAULT NULL,
  size_label     VARCHAR(50)  NULL DEFAULT NULL,
  size_oz        INT UNSIGNED NULL DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_items_txn (transaction_id),
  KEY idx_items_product (product_id),
  CONSTRAINT fk_items_txn FOREIGN KEY (transaction_id) REFERENCES transactions (transaction_id) ON DELETE CASCADE,
  CONSTRAINT fk_items_product FOREIGN KEY (product_id) REFERENCES menu_products (product_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
--  7. User Accounts & RBAC Authentication
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
  user_id                     INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  full_name                   VARCHAR(100)  NOT NULL,
  username                    VARCHAR(50)   NOT NULL,
  email                       VARCHAR(100)  NULL DEFAULT NULL,
  password_hash               VARCHAR(255)  NOT NULL,
  role                        ENUM('barista', 'manager') NOT NULL DEFAULT 'barista',
  status                      ENUM('active', 'inactive', 'pending') NOT NULL DEFAULT 'active',
  created_at                  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at                  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  last_login                  DATETIME      NULL DEFAULT NULL,
  two_factor_secret           VARCHAR(255)  NULL DEFAULT NULL,
  two_factor_enabled          TINYINT(1)    NOT NULL DEFAULT 0,
  two_factor_confirmed_at     DATETIME      NULL DEFAULT NULL,
  two_factor_recovery_codes   TEXT          NULL DEFAULT NULL,
  two_factor_last_used_step   BIGINT        NULL DEFAULT NULL,
  two_factor_reenroll_required TINYINT(1)   NOT NULL DEFAULT 0,
  PRIMARY KEY (user_id),
  UNIQUE KEY uq_users_username (username),
  UNIQUE KEY uq_users_email (email),
  KEY idx_users_role (role),
  KEY idx_users_status (status),
  KEY idx_users_2fa (two_factor_enabled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
--  8. Brute-force rate limiting & security audit log
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS login_attempts (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ip_address   VARCHAR(45)  NOT NULL,
  username     VARCHAR(100) NOT NULL,
  attempt_time DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  success      TINYINT(1)   NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_attempt_ip (ip_address, attempt_time),
  KEY idx_attempt_user (username, attempt_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS two_factor_attempts (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id      INT UNSIGNED NOT NULL,
  ip_address   VARCHAR(45)  NOT NULL,
  attempt_type ENUM('totp', 'recovery') NOT NULL DEFAULT 'totp',
  success      TINYINT(1)   NOT NULL DEFAULT 0,
  attempt_time DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_2fa_attempts (user_id, ip_address, attempt_time, success)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS security_audit_log (
  audit_id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  actor_user_id  INT UNSIGNED NULL DEFAULT NULL,
  target_user_id INT UNSIGNED NULL DEFAULT NULL,
  action         VARCHAR(50)  NOT NULL,
  ip_address     VARCHAR(45)  NOT NULL,
  user_agent     VARCHAR(255) NULL DEFAULT NULL,
  metadata       TEXT         NULL DEFAULT NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (audit_id),
  KEY idx_audit_actor (actor_user_id),
  KEY idx_audit_target (target_user_id),
  KEY idx_audit_action (action, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
--  9. Raw ingredient & packaging waste audit log
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS waste_log (
  waste_id           INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  transaction_id     INT UNSIGNED  NULL DEFAULT NULL,
  product_id         INT UNSIGNED  NULL DEFAULT NULL,
  product_name       VARCHAR(100)  NULL DEFAULT NULL,
  size_code          VARCHAR(30)   NULL DEFAULT NULL,
  size_label         VARCHAR(50)   NULL DEFAULT NULL,
  quantity           INT UNSIGNED  NOT NULL DEFAULT 1,
  item_id            INT UNSIGNED  NULL DEFAULT NULL,
  item_name          VARCHAR(100)  NOT NULL,
  unit               VARCHAR(20)   NOT NULL,
  amount_wasted      DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  cost_cents         INT           NOT NULL DEFAULT 0,
  estimated_cost_php DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  wasted_by_user_id  INT UNSIGNED  NULL DEFAULT NULL,
  reason             VARCHAR(255)  NOT NULL DEFAULT '',
  wasted_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (waste_id),
  KEY idx_wl_tx (transaction_id),
  KEY idx_wl_product (product_id),
  KEY idx_wl_item (item_id),
  KEY idx_wl_user (wasted_by_user_id),
  KEY idx_wl_time (wasted_at),
  CONSTRAINT fk_wl_tx FOREIGN KEY (transaction_id) REFERENCES transactions (transaction_id) ON DELETE CASCADE,
  CONSTRAINT fk_wl_user FOREIGN KEY (wasted_by_user_id) REFERENCES users (user_id) ON DELETE SET NULL,
  CONSTRAINT fk_wl_item FOREIGN KEY (item_id) REFERENCES inventory (item_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
--  10. Pre-aggregated waste summary (for high-speed dashboard reads)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS waste_report_summary (
  summary_id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  summary_date            DATE          NOT NULL,
  summary_hour            TINYINT UNSIGNED NOT NULL DEFAULT 255, -- 0-23 for hourly distribution, 255 for daily
  period_type             ENUM('hourly', 'daily') NOT NULL DEFAULT 'daily',
  total_events            INT UNSIGNED  NOT NULL DEFAULT 0,
  total_items_wasted      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  total_cost_cents        BIGINT        NOT NULL DEFAULT 0,
  total_income_loss_cents BIGINT        NOT NULL DEFAULT 0,
  updated_at              DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (summary_id),
  UNIQUE KEY uq_period_summary (summary_date, summary_hour, period_type),
  KEY idx_summary_date (summary_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
--  STARTER SEED DATA: 1. Raw Supplies & Packaging Inventory (62 Items)
-- ============================================================
INSERT IGNORE INTO inventory (item_id, name, current_stock, unit_measure, restock_threshold, is_active) VALUES
  (1, 'Beans (Robusta, Arabica)', 4289.00, 'g', 1000.00, 1),
  (2, 'Arla full cream milk', 7040.00, 'ml', 3000.00, 1),
  (3, 'Emborg full cream milk', 8780.00, 'ml', 3000.00, 1),
  (4, 'Outside milk', 8142.50, 'ml', 2000.00, 1),
  (5, 'Whipping cream', 4840.00, 'ml', 1000.00, 1),
  (6, 'Caramel syrup', 2765.00, 'ml', 500.00, 1),
  (7, 'Hazelnut syrup', 3000.00, 'ml', 500.00, 1),
  (8, 'Vanilla syrup', 2985.00, 'ml', 500.00, 1),
  (9, 'Macadamia syrup', 3000.00, 'ml', 500.00, 1),
  (10, 'Chocolate sauce', 3860.00, 'ml', 800.00, 1),
  (11, 'Caramel sauce', 4000.00, 'ml', 800.00, 1),
  (12, 'Matcha powder', 1949.00, 'g', 400.00, 1),
  (13, 'Vanilla powder', 2000.00, 'g', 400.00, 1),
  (14, 'Choco powder', 2980.00, 'g', 500.00, 1),
  (15, 'White choco sauce', 3780.00, 'ml', 800.00, 1),
  (16, 'Bendable straw', 901.00, 'pcs', 100.00, 1),
  (17, 'Boba straw', 478.00, 'pcs', 50.00, 1),
  (18, '16oz cup', 394.00, 'pcs', 50.00, 1),
  (19, '22oz cup', 479.00, 'pcs', 50.00, 1),
  (20, 'Flat lid', 874.00, 'pcs', 100.00, 1),
  (21, 'Croissant', 59.00, 'pcs', 20.00, 1),
  (22, 'French fries', 4100.00, 'g', 1000.00, 1),
  (23, '12oz Hot cup & lid', 482.00, 'pcs', 50.00, 1),
  (24, 'Ice', 9000.00, 'g', 2000.00, 1),
  (25, 'Condensed milk', 4920.00, 'ml', 1000.00, 1),
  (26, 'Salted caramel syrup', 2825.00, 'ml', 500.00, 1),
  (27, 'Biscoff spread', 2790.00, 'g', 500.00, 1),
  (28, 'Crushed Biscoff', 1910.00, 'g', 400.00, 1),
  (29, 'Lotus Biscoff biscuit', 198.00, 'pcs', 40.00, 1),
  (30, 'Nutella spread', 3640.00, 'g', 800.00, 1),
  (31, 'Dark chocolate sauce', 2850.00, 'ml', 500.00, 1),
  (32, 'Sliced almonds', 1425.00, 'g', 300.00, 1),
  (33, 'Oreo cookies (crushed)', 2718.73, 'g', 500.00, 1),
  (34, 'Fresh banana', 48.50, 'pcs', 10.00, 1),
  (35, 'Fresh strawberries', 1800.00, 'g', 400.00, 1),
  (36, 'Strawberry syrup/puree', 3580.00, 'ml', 800.00, 1),
  (37, 'Mango syrup/puree', 3840.00, 'ml', 800.00, 1),
  (38, 'Blueberry syrup/puree', 2840.00, 'ml', 600.00, 1),
  (39, 'Black tea base', 6225.00, 'ml', 2000.00, 1),
  (40, 'Carbonated soda water', 8625.00, 'ml', 2000.00, 1),
  (41, 'Lemon juice base', 4610.00, 'ml', 1000.00, 1),
  (42, 'Kumquat juice/syrup', 2890.00, 'ml', 500.00, 1),
  (43, 'Chia seeds', 955.62, 'g', 200.00, 1),
  (44, 'Passion fruit syrup', 2931.25, 'ml', 500.00, 1),
  (45, 'Cream cheese foam', 2793.75, 'g', 500.00, 1),
  (46, 'Cake cream', 2827.49, 'g', 500.00, 1),
  (47, 'Brown sugar syrup', 3798.74, 'ml', 800.00, 1),
  (48, 'Tapioca pearls (Boba)', 4019.97, 'g', 1000.00, 1),
  (49, 'Nata de coco', 3778.12, 'g', 800.00, 1),
  (50, 'Sandwich loaf bread', 92.00, 'pcs', 20.00, 1),
  (51, 'Brioche sub roll', 47.00, 'pcs', 10.00, 1),
  (52, 'Spam slices', 2840.00, 'g', 500.00, 1),
  (53, 'Ham slices', 2820.00, 'g', 500.00, 1),
  (54, 'Shredded chicken', 2910.00, 'g', 500.00, 1),
  (55, 'Egg', 114.00, 'pcs', 24.00, 1),
  (56, 'Sliced cheese', 96.00, 'pcs', 20.00, 1),
  (57, 'Fresh lettuce', 1820.00, 'g', 400.00, 1),
  (58, 'Fresh tomato', 1835.00, 'g', 400.00, 1),
  (59, 'Fresh cucumber', 1875.00, 'g', 400.00, 1),
  (60, 'Mayonnaise / dressing', 2845.00, 'g', 500.00, 1),
  (61, 'Full Cream Milk', 8440.00, 'ml', 2000.00, 1),
  (13508, 'Espresso', 3635.00, 'ml', 100.00, 1);

-- ============================================================
--  STARTER SEED DATA: 2. DK Cafe Menu Products (42 Products)
-- ============================================================
INSERT IGNORE INTO menu_products (product_id, name, category, price, image_url, stock_quantity, track_stock, has_sizes, price_12oz, price_16oz, price_22oz, linked_inventory_id, deduction_amount) VALUES
  (2, 'Caffé Latte', 'Coffee', 100.00, 'uploads/products/prod_2_caffe_latte.jpg', 0.00, 1, 1, 100.00, 100.00, NULL, 1, 18.00),
  (4, 'White Mocha', 'Coffee', 145.00, 'uploads/products/prod_4_white_mocha.jpg', 0.00, 1, 1, 145.00, 145.00, NULL, 1, 18.00),
  (6, 'Salted Caramel', 'Coffee', 150.00, 'uploads/products/prod_6_salted_caramel.jpg', 0.00, 1, 1, 150.00, 150.00, NULL, 1, 18.00),
  (7, 'Biscoff Latte', 'Coffee', 160.00, 'uploads/products/prod_7_biscoff_latte.jpg', 0.00, 1, 1, 160.00, 160.00, NULL, 1, 18.00),
  (8, 'Croffle White Choco', 'Croffle Classic', 120.00, 'uploads/products/prod_8_croffle_white_choco.jpg', 0.00, 1, 0, NULL, NULL, NULL, 21, 1.00),
  (9, 'Croffle Dark Choco', 'Croffle Classic', 120.00, 'uploads/products/prod_9_croffle_dark_choco.jpg', 0.00, 1, 0, NULL, NULL, NULL, 21, 1.00),
  (10, 'Croffle Nutella', 'Croffle Classic', 120.00, 'uploads/products/prod_10_croffle_nutella.jpg', 0.00, 1, 0, NULL, NULL, NULL, 21, 1.00),
  (11, 'Croffle Caramel Fudge', 'Croffle Classic', 120.00, 'uploads/products/prod_11_croffle_caramel_fudge.jpg', 0.00, 1, 0, NULL, NULL, NULL, 21, 1.00),
  (12, 'Croffle Biscoff', 'Croffle Classic', 120.00, 'uploads/products/prod_12_croffle_biscoff.jpg', 0.00, 1, 0, NULL, NULL, NULL, 21, 1.00),
  (13, 'Croffle Biscoff Cream', 'Croffle Premium', 160.00, 'uploads/products/prod_13_croffle_biscoff_cream.jpg', 0.00, 1, 0, NULL, NULL, NULL, 21, 1.00),
  (14, 'Croffle Nutella Alcapone', 'Croffle Premium', 150.00, 'uploads/products/prod_14_croffle_nutella_alcapone.jpg', 0.00, 1, 0, NULL, NULL, NULL, 21, 1.00),
  (15, 'Croffle Cookies & Cream', 'Croffle Premium', 150.00, 'uploads/products/prod_15_croffle_cookies_cream.jpg', 0.00, 1, 0, NULL, NULL, NULL, 21, 1.00),
  (16, 'Croffle Banana Nutella', 'Croffle Premium', 160.00, 'uploads/products/prod_16_croffle_banana_nutella.jpg', 0.00, 1, 0, NULL, NULL, NULL, 21, 1.00),
  (17, 'Croffle Strawberry Choco', 'Croffle Premium', 170.00, 'uploads/products/prod_17_croffle_strawberry_choco.jpg', 0.00, 1, 0, NULL, NULL, NULL, 21, 1.00),
  (18, 'Italian Soda', 'Fruit Tea / Lemonade', 89.00, 'uploads/products/prod_18_italian_soda.jpg', 0.00, 1, 1, NULL, 89.00, 89.00, 40, 250.00),
  (19, 'Kumquat Lemonade', 'Fruit Tea / Lemonade', 125.00, 'uploads/products/prod_19_kumquat_lemonade.jpg', 0.00, 1, 1, NULL, 125.00, 125.00, 41, 60.00),
  (20, 'Lemonade w/ Chia Seeds', 'Fruit Tea / Lemonade', 125.00, 'uploads/products/prod_20_lemonade_chia_seeds.jpg', 0.00, 1, 1, NULL, 125.00, 125.00, 41, 60.00),
  (21, 'DK Signature (Passion Fruit)', 'Fruit Tea / Lemonade', 130.00, NULL, 0.00, 1, 1, NULL, 130.00, 150.00, 39, 150.00),
  (22, 'Cream Cheese & Cake Milk Tea', 'Milk Tea', 130.00, 'uploads/products/prod_22_cream_cheese_cake_milk_tea.jpg', 0.00, 1, 1, NULL, 130.00, 130.00, 39, 200.00),
  (23, 'Oreo Cream Cheese Milk Tea', 'Milk Tea', 130.00, 'uploads/products/prod_23_oreo_cream_cheese_milk_tea.jpg', 0.00, 1, 1, NULL, 130.00, 130.00, 39, 200.00),
  (24, 'Brown Sugar Pearl Milk Tea', 'Milk Tea', 105.00, 'uploads/products/prod_24_brown_sugar_pearl_milk_tea.jpg', 0.00, 1, 1, NULL, 105.00, 130.00, 39, 150.00),
  (25, 'Cake Milk Tea', 'Milk Tea', 105.00, 'uploads/products/prod_25_cake_milk_tea.jpg', 0.00, 1, 1, NULL, 105.00, 130.00, 39, 150.00),
  (26, 'Oreo Milk Tea', 'Milk Tea', 105.00, 'uploads/products/prod_26_oreo_milk_tea.jpg', 0.00, 1, 1, NULL, 105.00, 130.00, 39, 150.00),
  (27, 'Nata Milk Tea', 'Milk Tea', 105.00, 'uploads/products/prod_27_nata_milk_tea.jpg', 0.00, 1, 1, NULL, 105.00, 130.00, 39, 150.00),
  (28, 'Strawberry Milk', 'Milk Series', 109.00, 'uploads/products/prod_28_strawberry_milk.jpg', 0.00, 1, 1, NULL, 109.00, NULL, 3, 180.00),
  (29, 'Mango Milk', 'Milk Series', 109.00, 'uploads/products/prod_29_mango_milk.jpg', 0.00, 1, 1, NULL, 109.00, NULL, 3, 180.00),
  (30, 'Blueberry Milk', 'Milk Series', 109.00, 'uploads/products/prod_30_blueberry_milk.jpg', 0.00, 1, 1, NULL, 109.00, NULL, 3, 180.00),
  (31, 'Matcha Latte', 'Milk Series', 120.00, 'uploads/products/prod_31_matcha_latte.jpg', 0.00, 1, 1, NULL, 120.00, NULL, 3, 180.00),
  (32, 'Black Forest', 'Milk Series', 120.00, 'uploads/products/prod_32_black_forest.jpg', 0.00, 1, 1, NULL, 120.00, NULL, 3, 160.00),
  (33, 'Nata Strawberry', 'Milk Series', 125.00, 'uploads/products/prod_33_nata_strawberry.jpg', 0.00, 1, 1, NULL, 125.00, NULL, 3, 180.00),
  (34, 'Nata Mango', 'Milk Series', 125.00, 'uploads/products/prod_34_nata_mango.jpg', 0.00, 1, 1, NULL, 125.00, NULL, 3, 180.00),
  (35, 'Pearl Mango', 'Milk Series', 125.00, 'uploads/products/prod_35_pearl_mango.jpg', 0.00, 1, 1, NULL, 125.00, NULL, 3, 180.00),
  (36, 'Strawberry Matcha', 'Milk Series', 130.00, 'uploads/products/prod_36_strawberry_matcha.jpg', 0.00, 1, 1, NULL, 130.00, NULL, 3, 180.00),
  (37, 'White Choco Matcha', 'Milk Series', 130.00, 'uploads/products/prod_37_white_choco_matcha.jpg', 0.00, 1, 1, NULL, 130.00, NULL, 3, 180.00),
  (38, 'Sandwich Overload (Spam & Egg)', 'Sandwich', 160.00, 'uploads/products/prod_38_sandwich_overload_spam_egg.jpg', 0.00, 1, 0, NULL, NULL, NULL, 52, 80.00),
  (39, 'Sandwich Overload (Ham & Egg)', 'Sandwich', 140.00, 'uploads/products/prod_39_sandwich_overload_ham_egg.jpg', 0.00, 1, 0, NULL, NULL, NULL, 53, 60.00),
  (40, 'Sandwich Overload (Chicken)', 'Sandwich', 170.00, 'uploads/products/prod_40_sandwich_overload_chicken.jpg', 0.00, 1, 0, NULL, NULL, NULL, 54, 90.00),
  (41, 'Americano', 'Coffee', 100.00, 'uploads/products/prod_41_americano.jpg', 0.00, 1, 1, 100.00, 100.00, NULL, 13508, 60.00),
  (42, 'Spanish Latte', 'Coffee', 145.00, 'uploads/products/prod_42_spanish_latte.jpg', 0.00, 1, 1, 145.00, 145.00, NULL, NULL, 0.00),
  (43, 'Caramel Macchiato', 'Coffee', 150.00, 'uploads/products/prod_43_caramel_macchiato.jpg', 0.00, 1, 1, 150.00, 150.00, NULL, NULL, 0.00),
  (44, 'Butter Croissant', 'Pastry', 95.00, 'uploads/products/prod_44_butter_croissant.jpg', 0.00, 1, 0, NULL, NULL, NULL, 21, 1.00),
  (45, 'French Fries', 'Snacks', 85.00, 'uploads/products/prod_45_french_fries.jpg', 0.00, 1, 0, NULL, NULL, NULL, 22, 150.00);

-- ============================================================
--  STARTER SEED DATA: 3. Cup Size Specific Pricing (44 Active Variants)
-- ============================================================
INSERT IGNORE INTO product_size_prices (id, product_id, size_code, size_label, size_oz, price) VALUES
  (15, 18, '22oz', 'Grande', 22, 89.00),
  (16, 19, '22oz', 'Grande', 22, 125.00),
  (17, 20, '22oz', 'Grande', 22, 125.00),
  (19, 22, '22oz', 'Grande', 22, 130.00),
  (20, 23, '22oz', 'Grande', 22, 130.00),
  (21, 24, '16oz', 'Tall', 16, 105.00),
  (22, 24, '22oz', 'Grande', 22, 130.00),
  (23, 25, '16oz', 'Tall', 16, 105.00),
  (24, 25, '22oz', 'Grande', 22, 130.00),
  (25, 26, '16oz', 'Tall', 16, 105.00),
  (26, 26, '22oz', 'Grande', 22, 130.00),
  (27, 27, '16oz', 'Tall', 16, 105.00),
  (28, 27, '22oz', 'Grande', 22, 130.00),
  (39, 18, '16oz', 'Tall', 16, 89.00),
  (40, 19, '16oz', 'Tall', 16, 125.00),
  (41, 20, '16oz', 'Tall', 16, 125.00),
  (43, 22, '16oz', 'Tall', 16, 130.00),
  (44, 23, '16oz', 'Tall', 16, 130.00),
  (3059, 2, '12oz', '12oz Hot', 12, 100.00),
  (3060, 2, '16oz', '16oz Cold', 16, 100.00),
  (3061, 42, '12oz', '12oz Hot', 12, 145.00),
  (3062, 42, '16oz', '16oz Cold', 16, 145.00),
  (3063, 4, '12oz', '12oz Hot', 12, 145.00),
  (3064, 4, '16oz', '16oz Cold', 16, 145.00),
  (3065, 43, '12oz', '12oz Hot', 12, 150.00),
  (3066, 43, '16oz', '16oz Cold', 16, 150.00),
  (3067, 6, '12oz', '12oz Hot', 12, 150.00),
  (3068, 6, '16oz', '16oz Cold', 16, 150.00),
  (3069, 7, '12oz', '12oz Hot', 12, 160.00),
  (3070, 7, '16oz', '16oz Cold', 16, 160.00),
  (4465, 41, '12oz', '12oz Hot', 12, 100.00),
  (4466, 41, '16oz', '16oz Cold', 16, 100.00),
  (12075, 32, '16oz', 'Tall', 16, 120.00),
  (12076, 30, '16oz', 'Tall', 16, 109.00),
  (12077, 29, '16oz', 'Tall', 16, 109.00),
  (12078, 37, '16oz', 'Tall', 16, 130.00),
  (12079, 28, '16oz', 'Tall', 16, 109.00),
  (12080, 36, '16oz', 'Tall', 16, 130.00),
  (12081, 35, '16oz', 'Tall', 16, 125.00),
  (12082, 33, '16oz', 'Tall', 16, 125.00),
  (12083, 34, '16oz', 'Tall', 16, 125.00),
  (12084, 31, '16oz', 'Tall', 16, 120.00),
  (12085, 21, '16oz', 'Tall', 16, 130.00),
  (12086, 21, '22oz', 'Grande', 22, 150.00);

-- ============================================================
--  STARTER SEED DATA: 4. Product Recipe Linkages (231 Formulas)
-- ============================================================
INSERT IGNORE INTO product_ingredients (id, product_id, item_id, deduction_amount) VALUES
  (7, 2, 1, 18.00),
  (8, 2, 2, 180.00),
  (9, 2, 24, 100.00),
  (10, 2, 23, 1.00),
  (11, 2, 18, 1.00),
  (12, 2, 20, 1.00),
  (13, 2, 16, 1.00),
  (22, 4, 1, 18.00),
  (23, 4, 2, 160.00),
  (24, 4, 15, 35.00),
  (25, 4, 24, 100.00),
  (26, 4, 23, 1.00),
  (27, 4, 18, 1.00),
  (28, 4, 20, 1.00),
  (29, 4, 16, 1.00),
  (39, 6, 1, 18.00),
  (40, 6, 2, 160.00),
  (41, 6, 26, 35.00),
  (42, 6, 24, 100.00),
  (43, 6, 23, 1.00),
  (44, 6, 18, 1.00),
  (45, 6, 20, 1.00),
  (46, 6, 16, 1.00),
  (47, 7, 1, 18.00),
  (48, 7, 2, 160.00),
  (49, 7, 27, 30.00),
  (50, 7, 28, 10.00),
  (51, 7, 24, 100.00),
  (52, 7, 23, 1.00),
  (53, 7, 18, 1.00),
  (54, 7, 20, 1.00),
  (55, 7, 16, 1.00),
  (56, 8, 21, 1.00),
  (57, 8, 15, 30.00),
  (58, 9, 21, 1.00),
  (59, 9, 31, 30.00),
  (60, 10, 21, 1.00),
  (61, 10, 30, 30.00),
  (62, 11, 21, 1.00),
  (63, 11, 6, 30.00),
  (64, 12, 21, 1.00),
  (65, 12, 27, 30.00),
  (66, 13, 21, 1.00),
  (67, 13, 5, 40.00),
  (68, 13, 28, 15.00),
  (69, 13, 29, 1.00),
  (70, 14, 21, 1.00),
  (71, 14, 30, 30.00),
  (72, 14, 32, 15.00),
  (73, 15, 21, 1.00),
  (74, 15, 33, 25.00),
  (75, 15, 5, 40.00),
  (76, 16, 21, 1.00),
  (77, 16, 30, 30.00),
  (78, 16, 34, 0.50),
  (79, 17, 21, 1.00),
  (80, 17, 35, 40.00),
  (81, 17, 10, 25.00),
  (82, 18, 40, 250.00),
  (83, 18, 36, 40.00),
  (84, 18, 24, 150.00),
  (85, 18, 19, 1.00),
  (86, 18, 20, 1.00),
  (87, 18, 16, 1.00),
  (88, 19, 41, 60.00),
  (89, 19, 42, 40.00),
  (90, 19, 24, 150.00),
  (91, 19, 19, 1.00),
  (92, 19, 20, 1.00),
  (93, 19, 16, 1.00),
  (94, 20, 41, 60.00),
  (95, 20, 43, 10.00),
  (96, 20, 24, 150.00),
  (97, 20, 19, 1.00),
  (98, 20, 20, 1.00),
  (99, 20, 16, 1.00),
  (107, 22, 39, 200.00),
  (108, 22, 4, 100.00),
  (109, 22, 45, 30.00),
  (110, 22, 46, 30.00),
  (111, 22, 48, 50.00),
  (112, 22, 24, 150.00),
  (113, 22, 19, 1.00),
  (114, 22, 20, 1.00),
  (115, 22, 17, 1.00),
  (116, 23, 39, 200.00),
  (117, 23, 4, 100.00),
  (118, 23, 45, 30.00),
  (119, 23, 33, 25.00),
  (120, 23, 48, 50.00),
  (121, 23, 24, 150.00),
  (122, 23, 19, 1.00),
  (123, 23, 20, 1.00),
  (124, 23, 17, 1.00),
  (125, 24, 39, 150.00),
  (126, 24, 4, 80.00),
  (127, 24, 47, 35.00),
  (128, 24, 48, 45.00),
  (129, 24, 24, 120.00),
  (130, 24, 18, 1.00),
  (131, 24, 19, 1.00),
  (132, 24, 20, 1.00),
  (133, 24, 17, 1.00),
  (134, 25, 39, 150.00),
  (135, 25, 4, 80.00),
  (136, 25, 46, 35.00),
  (137, 25, 48, 45.00),
  (138, 25, 24, 120.00),
  (139, 25, 18, 1.00),
  (140, 25, 19, 1.00),
  (141, 25, 20, 1.00),
  (142, 25, 17, 1.00),
  (143, 26, 39, 150.00),
  (144, 26, 4, 80.00),
  (145, 26, 33, 25.00),
  (146, 26, 48, 45.00),
  (147, 26, 24, 120.00),
  (148, 26, 18, 1.00),
  (149, 26, 19, 1.00),
  (150, 26, 20, 1.00),
  (151, 26, 17, 1.00),
  (152, 27, 39, 150.00),
  (153, 27, 4, 80.00),
  (154, 27, 49, 45.00),
  (155, 27, 24, 120.00),
  (156, 27, 18, 1.00),
  (157, 27, 19, 1.00),
  (158, 27, 20, 1.00),
  (159, 27, 17, 1.00),
  (228, 38, 50, 3.00),
  (229, 38, 52, 80.00),
  (230, 38, 55, 1.00),
  (231, 38, 57, 30.00),
  (232, 38, 58, 30.00),
  (233, 38, 59, 25.00),
  (234, 38, 60, 25.00),
  (235, 39, 51, 1.00),
  (236, 39, 53, 60.00),
  (237, 39, 55, 1.00),
  (238, 39, 56, 1.00),
  (239, 39, 57, 30.00),
  (240, 39, 58, 25.00),
  (241, 39, 59, 25.00),
  (242, 39, 60, 25.00),
  (243, 40, 50, 2.00),
  (244, 40, 54, 90.00),
  (245, 40, 55, 1.00),
  (246, 40, 56, 1.00),
  (247, 40, 57, 30.00),
  (248, 40, 58, 30.00),
  (249, 40, 60, 30.00),
  (250, 41, 13508, 60.00),
  (251, 41, 23, 1.00),
  (252, 41, 18, 1.00),
  (253, 44, 21, 1.00),
  (254, 45, 22, 150.00),
  (3921, 32, 3, 160.00),
  (3922, 32, 14, 20.00),
  (3923, 32, 10, 15.00),
  (3924, 32, 36, 25.00),
  (3925, 32, 24, 120.00),
  (3926, 32, 18, 1.00),
  (3927, 32, 20, 1.00),
  (3928, 32, 16, 1.00),
  (3959, 30, 3, 180.00),
  (3960, 30, 38, 40.00),
  (3961, 30, 24, 120.00),
  (3962, 30, 18, 1.00),
  (3963, 30, 20, 1.00),
  (3964, 30, 16, 1.00),
  (3977, 29, 3, 180.00),
  (3978, 29, 37, 40.00),
  (3979, 29, 24, 120.00),
  (3980, 29, 18, 1.00),
  (3981, 29, 20, 1.00),
  (3982, 29, 16, 1.00),
  (3993, 37, 3, 180.00),
  (3994, 37, 12, 12.00),
  (3995, 37, 15, 30.00),
  (3996, 37, 24, 120.00),
  (3997, 37, 18, 1.00),
  (3998, 37, 20, 1.00),
  (3999, 37, 16, 1.00),
  (4010, 28, 3, 180.00),
  (4011, 28, 36, 40.00),
  (4012, 28, 24, 120.00),
  (4013, 28, 18, 1.00),
  (4014, 28, 20, 1.00),
  (4015, 28, 16, 1.00),
  (4026, 36, 3, 180.00),
  (4027, 36, 12, 12.00),
  (4028, 36, 36, 35.00),
  (4029, 36, 24, 120.00),
  (4030, 36, 18, 1.00),
  (4031, 36, 20, 1.00),
  (4032, 36, 16, 1.00),
  (4045, 35, 3, 180.00),
  (4046, 35, 37, 40.00),
  (4047, 35, 48, 40.00),
  (4048, 35, 24, 120.00),
  (4049, 35, 18, 1.00),
  (4050, 35, 20, 1.00),
  (4051, 35, 17, 1.00),
  (4062, 33, 3, 180.00),
  (4063, 33, 36, 40.00),
  (4064, 33, 49, 40.00),
  (4065, 33, 24, 120.00),
  (4066, 33, 18, 1.00),
  (4067, 33, 20, 1.00),
  (4068, 33, 17, 1.00),
  (4079, 34, 3, 180.00),
  (4080, 34, 37, 40.00),
  (4081, 34, 49, 40.00),
  (4082, 34, 24, 120.00),
  (4083, 34, 18, 1.00),
  (4084, 34, 20, 1.00),
  (4085, 34, 17, 1.00),
  (4094, 31, 3, 180.00),
  (4095, 31, 12, 15.00),
  (4096, 31, 8, 15.00),
  (4097, 31, 24, 120.00),
  (4098, 31, 18, 1.00),
  (4099, 31, 20, 1.00),
  (4100, 31, 16, 1.00),
  (6055, 21, 39, 150.00),
  (6056, 21, 44, 50.00),
  (6057, 21, 43, 5.00),
  (6058, 21, 24, 150.00),
  (6059, 21, 19, 1.00),
  (6060, 21, 20, 1.00),
  (6061, 21, 16, 1.00);

-- ============================================================
--  STARTER SEED DATA: 5. Authorized Starter Accounts
--  Default Logins:
--    - barista  / barista123   (Dual POS Cashier & Prep Queue)
--    - manager  / manager123   (Executive Analytics & Staff Admin)
--    - tan_smsn / alcaraz030303 (Active Barista)
-- ============================================================
INSERT IGNORE INTO users (user_id, full_name, username, email, password_hash, role, status) VALUES
  (1, 'DK Cafe Barista', 'barista', 'barista@cafeflow.com', '$2y$10$Y8i7vD3JYP6u3iEQtP3GKuVWZ3Dsl1Ebs4m3pfPrR9WrSbLZc7tnO', 'barista', 'active'),
  (2, 'Manager', 'manager', 'manager@cafeflow.com', '$2y$10$7mQiVqeTA7Gecv8jME7./OEF4V6/oIaV9vAGrFbkmgiQ6KSzCD2Oa', 'manager', 'active'),
  (6, 'Tristan Alcaraz', 'tan_smsn', NULL, '$2y$10$BwIF9MnB2xcRg6hhEvada.j6V5fznErNPgXqCE00yRjFazKMBmEFK', 'barista', 'active');

-- ============================================================
--  6. User Sessions & Audit Logs
-- ============================================================
CREATE TABLE IF NOT EXISTS `user_sessions` (
    `session_id` VARCHAR(64) NOT NULL PRIMARY KEY,
    `user_id` INT UNSIGNED NULL DEFAULT NULL,
    `ip_address` VARCHAR(45) NOT NULL,
    `user_agent` VARCHAR(255) NOT NULL,
    `auth_method` ENUM('password', 'password_2fa', 'direct_2fa', 'remember_me', 'password_remembered_device') NOT NULL DEFAULT 'password',
    `login_at` DATETIME(3) NOT NULL,
    `last_heartbeat_at` DATETIME(3) NOT NULL,
    `logout_at` DATETIME(3) NULL DEFAULT NULL,
    `duration_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
    `logout_reason` ENUM('user_logout', 'timeout', 'revoked', 'session_expired') NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_sessions_user_login` (`user_id`, `login_at`),
    INDEX `idx_sessions_last_heartbeat` (`last_heartbeat_at`),
    CONSTRAINT `fk_sessions_user` FOREIGN KEY (`user_id`) 
        REFERENCES `users` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `audit_logs` (
    `log_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `session_id` VARCHAR(64) NULL,
    `user_id` INT UNSIGNED NULL DEFAULT NULL,
    `username_snapshot` VARCHAR(50) NOT NULL,
    `user_role_snapshot` VARCHAR(20) NOT NULL,
    `category` ENUM('navigation', 'pos_order', 'inventory', 'catalog', 'account', 'security', 'system') NOT NULL,
    `action` VARCHAR(64) NOT NULL,
    `description` VARCHAR(255) NOT NULL,
    `target_type` VARCHAR(50) NULL DEFAULT NULL,
    `target_id` VARCHAR(64) NULL DEFAULT NULL,
    `metadata_json` JSON NULL DEFAULT NULL,
    `ip_address` VARCHAR(45) NOT NULL,
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    INDEX `idx_audit_created` (`created_at` DESC),
    INDEX `idx_audit_user_created` (`user_id`, `created_at` DESC),
    INDEX `idx_audit_category_created` (`category`, `created_at` DESC),
    INDEX `idx_audit_action` (`action`),
    INDEX `idx_audit_session` (`session_id`),
    CONSTRAINT `fk_audit_user` FOREIGN KEY (`user_id`) 
        REFERENCES `users` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_remember_tokens` (
    `token_id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `selector` CHAR(16) NOT NULL,
    `hashed_validator` CHAR(64) NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_remember_selector` (`selector`),
    INDEX `idx_remember_user` (`user_id`),
    INDEX `idx_remember_expires` (`expires_at`),
    CONSTRAINT `fk_remember_user` FOREIGN KEY (`user_id`)
        REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `php_sessions` (
    `session_id` VARCHAR(128) NOT NULL PRIMARY KEY,
    `payload` MEDIUMTEXT NOT NULL,
    `expires_at` BIGINT NOT NULL,
    INDEX `idx_php_sessions_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
