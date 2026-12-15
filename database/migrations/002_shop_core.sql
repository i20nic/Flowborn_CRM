-- ============================================================================
-- Flowborn migration 002: flower shop core (settings, catalogue, inventory,
-- customers, orders, payments, notifications, login throttling)
-- Target: MariaDB 10.4 (XAMPP), database `nicoledb`. Requires migration 001.
--
-- STATUS: PROPOSED. NOT YET EXECUTED. Awaiting owner approval.
-- Run only through database/run_migrations.php (backup, validation, trial copy).
--
-- Safety:
--   * Additive only: new tables, two new nullable columns on user_info.
--     No DROP, DELETE, TRUNCATE, RENAME or UPDATE of existing rows.
--   * Re-runnable: IF NOT EXISTS everywhere; seed rows use upserts that change nothing.
--   * Money is DECIMAL(12,2). Stock can never go negative (CHECK constraint).
--   * One stock deduction and one restoration per order line, enforced by a
--     UNIQUE key on inventory_movements (order_id, product_id, movement_type).
--
-- Partial failures: Part A (structure) commits statement by statement and is
-- idempotent; Part B (seed data) is one transaction.
-- ============================================================================

SET NAMES utf8mb4;
SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',STRICT_ALL_TABLES');


-- ============================================================================
-- PART A: STRUCTURE
-- ============================================================================

-- A1. Staff accounts: expiry for temporary passwords issued by a password reset.
--     (Accounts created by migration 001 expire 24 hours after created_at; the app
--     uses COALESCE(temp_password_expires_at, created_at + 24 hours).)
ALTER TABLE user_info
  ADD COLUMN IF NOT EXISTS temp_password_expires_at DATETIME NULL DEFAULT NULL AFTER must_change_password;

-- A2. Key/value shop settings (shop name, logo, payment methods, delivery, ...).
CREATE TABLE IF NOT EXISTS settings (
  setting_key   VARCHAR(64) NOT NULL,
  setting_value TEXT        NULL,
  updated_by    INT(11)     NULL DEFAULT NULL,
  updated_at    DATETIME    NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (setting_key),
  KEY idx_settings_updated_by (updated_by),
  CONSTRAINT fk_settings_updated_by FOREIGN KEY (updated_by) REFERENCES user_info (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- A3. Product categories (archived, never deleted).
CREATE TABLE IF NOT EXISTS categories (
  id          INT(11)      NOT NULL AUTO_INCREMENT,
  name        VARCHAR(100) NOT NULL,
  slug        VARCHAR(120) NOT NULL,
  description TEXT         NULL,
  image_path  VARCHAR(255) NULL DEFAULT NULL,
  status      ENUM('active','archived') NOT NULL DEFAULT 'active',
  sort_order  INT(11)      NOT NULL DEFAULT 0,
  created_by  INT(11)      NULL DEFAULT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_category_name (name),
  UNIQUE KEY uq_category_slug (slug),
  KEY idx_category_status (status),
  KEY idx_category_created_by (created_by),
  CONSTRAINT fk_category_created_by FOREIGN KEY (created_by) REFERENCES user_info (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- A4. Products. A category that has products cannot be deleted (ON DELETE RESTRICT).
CREATE TABLE IF NOT EXISTS products (
  id                  INT(11)       NOT NULL AUTO_INCREMENT,
  sku                 VARCHAR(40)   NOT NULL,
  name                VARCHAR(150)  NOT NULL,
  slug                VARCHAR(170)  NOT NULL,
  category_id         INT(11)       NOT NULL,
  description         TEXT          NULL,
  price               DECIMAL(12,2) NOT NULL,
  cost_price          DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  stock_qty           INT(11)       NOT NULL DEFAULT 0,
  low_stock_threshold INT(11)       NULL DEFAULT NULL,
  status              ENUM('active','archived') NOT NULL DEFAULT 'active',
  is_featured         TINYINT(1)    NOT NULL DEFAULT 0,
  created_by          INT(11)       NULL DEFAULT NULL,
  updated_by          INT(11)       NULL DEFAULT NULL,
  created_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME      NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_product_sku (sku),
  UNIQUE KEY uq_product_slug (slug),
  KEY idx_product_category (category_id),
  KEY idx_product_status (status),
  KEY idx_product_created_by (created_by),
  KEY idx_product_updated_by (updated_by),
  CONSTRAINT chk_product_stock     CHECK (stock_qty >= 0),
  CONSTRAINT chk_product_price     CHECK (price >= 0 AND cost_price >= 0),
  CONSTRAINT chk_product_threshold CHECK (low_stock_threshold IS NULL OR low_stock_threshold >= 0),
  CONSTRAINT fk_product_category   FOREIGN KEY (category_id) REFERENCES categories (id) ON DELETE RESTRICT,
  CONSTRAINT fk_product_created_by FOREIGN KEY (created_by)  REFERENCES user_info (id) ON DELETE SET NULL,
  CONSTRAINT fk_product_updated_by FOREIGN KEY (updated_by)  REFERENCES user_info (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- A5. Product image gallery (first by sort_order is the main image).
CREATE TABLE IF NOT EXISTS product_images (
  id         INT(11)      NOT NULL AUTO_INCREMENT,
  product_id INT(11)      NOT NULL,
  path       VARCHAR(255) NOT NULL,
  sort_order INT(11)      NOT NULL DEFAULT 0,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_image_product (product_id, sort_order),
  CONSTRAINT fk_image_product FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- A6. Customers. Storefront accounts set password_hash; walk-in/guest customers leave it NULL.
CREATE TABLE IF NOT EXISTS customers (
  id            INT(11)      NOT NULL AUTO_INCREMENT,
  full_name     VARCHAR(150) NOT NULL,
  email         VARCHAR(255) NULL DEFAULT NULL,
  phone         VARCHAR(30)  NULL DEFAULT NULL,
  address       TEXT         NULL,
  notes         TEXT         NULL,
  password_hash VARCHAR(255) NULL DEFAULT NULL,
  status        ENUM('active','archived') NOT NULL DEFAULT 'active',
  last_login_at DATETIME     NULL DEFAULT NULL,
  created_by    INT(11)      NULL DEFAULT NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_customer_email (email),
  KEY idx_customer_phone (phone),
  KEY idx_customer_status (status),
  KEY idx_customer_created_by (created_by),
  CONSTRAINT fk_customer_created_by FOREIGN KEY (created_by) REFERENCES user_info (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- A7. Orders. Customer details are copied onto the order so history stays accurate.
CREATE TABLE IF NOT EXISTS orders (
  id                INT(11)       NOT NULL AUTO_INCREMENT,
  order_number      VARCHAR(20)   NOT NULL,
  access_token      CHAR(64)      NOT NULL,
  customer_id       INT(11)       NULL DEFAULT NULL,
  customer_name     VARCHAR(150)  NOT NULL,
  customer_email    VARCHAR(255)  NULL DEFAULT NULL,
  customer_phone    VARCHAR(30)   NOT NULL,
  fulfillment       ENUM('delivery','pickup') NOT NULL,
  delivery_address  TEXT          NULL,
  preferred_date    DATE          NULL DEFAULT NULL,
  notes             TEXT          NULL,
  payment_method    ENUM('cash','gcash','bank_transfer') NOT NULL,
  subtotal          DECIMAL(12,2) NOT NULL,
  delivery_fee      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  discount          DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  total             DECIMAL(12,2) NOT NULL,
  status            ENUM('pending','confirmed','preparing','ready_for_pickup','out_for_delivery',
                         'delivered','cancelled','rejected') NOT NULL DEFAULT 'pending',
  payment_status    ENUM('unpaid','pending_verification','paid','refunded') NOT NULL DEFAULT 'unpaid',
  order_source      ENUM('storefront','admin') NOT NULL,
  stock_deducted_at DATETIME      NULL DEFAULT NULL,
  stock_restored_at DATETIME      NULL DEFAULT NULL,
  created_by        INT(11)       NULL DEFAULT NULL,
  created_at        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME      NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_order_number (order_number),
  UNIQUE KEY uq_order_token (access_token),
  KEY idx_order_customer (customer_id),
  KEY idx_order_status (status),
  KEY idx_order_created (created_at),
  KEY idx_order_created_by (created_by),
  CONSTRAINT chk_order_amounts CHECK (subtotal >= 0 AND delivery_fee >= 0 AND discount >= 0 AND total >= 0),
  CONSTRAINT fk_order_customer   FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE SET NULL,
  CONSTRAINT fk_order_created_by FOREIGN KEY (created_by)  REFERENCES user_info (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- A8. Order lines (product name/SKU/price copied at time of order). One line per product.
CREATE TABLE IF NOT EXISTS order_items (
  id           INT(11)       NOT NULL AUTO_INCREMENT,
  order_id     INT(11)       NOT NULL,
  product_id   INT(11)       NOT NULL,
  product_name VARCHAR(150)  NOT NULL,
  sku          VARCHAR(40)   NOT NULL,
  unit_price   DECIMAL(12,2) NOT NULL,
  quantity     INT(11)       NOT NULL,
  line_total   DECIMAL(12,2) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_order_product (order_id, product_id),
  KEY idx_item_product (product_id),
  CONSTRAINT chk_item_qty CHECK (quantity > 0 AND unit_price >= 0 AND line_total >= 0),
  CONSTRAINT fk_item_order   FOREIGN KEY (order_id)   REFERENCES orders (id)   ON DELETE CASCADE,
  CONSTRAINT fk_item_product FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- A9. Order status history (every transition, who made it and why).
CREATE TABLE IF NOT EXISTS order_status_history (
  id          INT(11)     NOT NULL AUTO_INCREMENT,
  order_id    INT(11)     NOT NULL,
  from_status VARCHAR(30) NULL DEFAULT NULL,
  to_status   VARCHAR(30) NOT NULL,
  note        VARCHAR(500) NULL DEFAULT NULL,
  changed_by  INT(11)     NULL DEFAULT NULL,
  created_at  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_history_order (order_id, created_at),
  KEY idx_history_changed_by (changed_by),
  CONSTRAINT fk_history_order      FOREIGN KEY (order_id)   REFERENCES orders (id)    ON DELETE CASCADE,
  CONSTRAINT fk_history_changed_by FOREIGN KEY (changed_by) REFERENCES user_info (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- A10. Inventory movements. quantity_change is signed; before/after are recorded.
--      The UNIQUE key allows only one order_deduction and one order_restoration per
--      order line (NULL order_id rows - manual movements - are not limited).
CREATE TABLE IF NOT EXISTS inventory_movements (
  id              INT(11)      NOT NULL AUTO_INCREMENT,
  product_id      INT(11)      NOT NULL,
  movement_type   ENUM('stock_in','stock_out','adjustment','order_deduction','order_restoration') NOT NULL,
  quantity_change INT(11)      NOT NULL,
  quantity_before INT(11)      NOT NULL,
  quantity_after  INT(11)      NOT NULL,
  reason          VARCHAR(255) NULL DEFAULT NULL,
  order_id        INT(11)      NULL DEFAULT NULL,
  performed_by    INT(11)      NULL DEFAULT NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_movement_order_line (order_id, product_id, movement_type),
  KEY idx_movement_product (product_id, created_at),
  KEY idx_movement_created (created_at),
  KEY idx_movement_performed_by (performed_by),
  CONSTRAINT chk_movement_after CHECK (quantity_after >= 0 AND quantity_before >= 0),
  CONSTRAINT fk_movement_product      FOREIGN KEY (product_id)   REFERENCES products (id)  ON DELETE RESTRICT,
  CONSTRAINT fk_movement_order        FOREIGN KEY (order_id)     REFERENCES orders (id)    ON DELETE RESTRICT,
  CONSTRAINT fk_movement_performed_by FOREIGN KEY (performed_by) REFERENCES user_info (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- A11. Payments. A reference number can be used only once per method.
CREATE TABLE IF NOT EXISTS payments (
  id               INT(11)       NOT NULL AUTO_INCREMENT,
  order_id         INT(11)       NOT NULL,
  method           ENUM('cash','gcash','bank_transfer') NOT NULL,
  amount           DECIMAL(12,2) NOT NULL,
  reference_number VARCHAR(100)  NULL DEFAULT NULL,
  proof_path       VARCHAR(255)  NULL DEFAULT NULL,
  status           ENUM('pending','verified','rejected','refunded') NOT NULL DEFAULT 'pending',
  submitted_at     DATETIME      NULL DEFAULT NULL,
  verified_by      INT(11)       NULL DEFAULT NULL,
  verified_at      DATETIME      NULL DEFAULT NULL,
  rejection_reason VARCHAR(255)  NULL DEFAULT NULL,
  refunded_by      INT(11)       NULL DEFAULT NULL,
  refunded_at      DATETIME      NULL DEFAULT NULL,
  notes            VARCHAR(500)  NULL DEFAULT NULL,
  recorded_by      INT(11)       NULL DEFAULT NULL,
  created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME      NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_payment_reference (method, reference_number),
  KEY idx_payment_order (order_id),
  KEY idx_payment_status (status),
  KEY idx_payment_verified_by (verified_by),
  KEY idx_payment_refunded_by (refunded_by),
  KEY idx_payment_recorded_by (recorded_by),
  CONSTRAINT chk_payment_amount CHECK (amount > 0),
  CONSTRAINT fk_payment_order       FOREIGN KEY (order_id)    REFERENCES orders (id)    ON DELETE RESTRICT,
  CONSTRAINT fk_payment_verified_by FOREIGN KEY (verified_by) REFERENCES user_info (id) ON DELETE SET NULL,
  CONSTRAINT fk_payment_refunded_by FOREIGN KEY (refunded_by) REFERENCES user_info (id) ON DELETE SET NULL,
  CONSTRAINT fk_payment_recorded_by FOREIGN KEY (recorded_by) REFERENCES user_info (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- A12. Notifications for staff. A notification is shown to users holding
--      required_permission (NULL = everyone). Read state is per user.
CREATE TABLE IF NOT EXISTS notifications (
  id                  INT(11)      NOT NULL AUTO_INCREMENT,
  type                VARCHAR(40)  NOT NULL,
  title               VARCHAR(150) NOT NULL,
  body                VARCHAR(500) NULL DEFAULT NULL,
  link                VARCHAR(255) NULL DEFAULT NULL,
  required_permission VARCHAR(64)  NULL DEFAULT NULL,
  created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_notification_created (created_at),
  KEY idx_notification_type (type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS notification_reads (
  notification_id INT(11)  NOT NULL,
  user_id         INT(11)  NOT NULL,
  read_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (notification_id, user_id),
  KEY idx_read_user (user_id),
  CONSTRAINT fk_read_notification FOREIGN KEY (notification_id) REFERENCES notifications (id) ON DELETE CASCADE,
  CONSTRAINT fk_read_user         FOREIGN KEY (user_id)         REFERENCES user_info (id)     ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- A13. Login throttling (staff and customer sign-in attempts).
CREATE TABLE IF NOT EXISTS login_attempts (
  id           INT(11)      NOT NULL AUTO_INCREMENT,
  scope        ENUM('staff','customer') NOT NULL,
  identifier   VARCHAR(255) NOT NULL,
  ip_address   VARCHAR(45)  NOT NULL,
  success      TINYINT(1)   NOT NULL DEFAULT 0,
  attempted_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_attempt_lookup (scope, identifier, attempted_at),
  KEY idx_attempt_ip (ip_address, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- ============================================================================
-- PART B: SEED DATA (one transaction; never overwrites existing values)
-- ============================================================================

START TRANSACTION;

-- B1. Default settings. Empty values are filled in by the Super Admin/Admin in Settings.
INSERT INTO settings (setting_key, setting_value) VALUES
  ('schema_version',           '002'),
  ('shop_name',                'Flowborn'),
  ('shop_tagline',             'Fresh flowers, thoughtfully arranged'),
  ('shop_description',         ''),
  ('shop_logo',                ''),
  ('contact_email',            ''),
  ('contact_phone',            ''),
  ('shop_address',             ''),
  ('business_hours',           ''),
  ('business_name',            ''),
  ('business_registration',    ''),
  ('currency',                 'PHP'),
  ('payment_cash_enabled',     '1'),
  ('payment_gcash_enabled',    '1'),
  ('gcash_account_name',       ''),
  ('gcash_number',             ''),
  ('payment_bank_enabled',     '1'),
  ('bank_name',                ''),
  ('bank_account_name',        ''),
  ('bank_account_number',      ''),
  ('delivery_enabled',         '1'),
  ('delivery_fee',             '0.00'),
  ('delivery_area_note',       ''),
  ('pickup_enabled',           '1'),
  ('pickup_note',              ''),
  ('low_stock_threshold',      '5'),
  ('storefront_hero_title',    'Flowers for every moment'),
  ('storefront_hero_text',     'Hand-tied bouquets and arrangements, prepared fresh for delivery or pickup.'),
  ('storefront_announcement',  '')
ON DUPLICATE KEY UPDATE setting_key = setting_key;

-- B2. Starter categories (from the brief). Archive any you do not use.
INSERT INTO categories (name, slug, description, sort_order) VALUES
  ('Flower Bouquets',     'flower-bouquets',     'Hand-tied bouquets for every occasion.', 10),
  ('Roses',               'roses',               'Classic and garden roses.', 20),
  ('Tulips',              'tulips',              'Seasonal tulips in many colours.', 30),
  ('Sunflowers',          'sunflowers',          'Bright sunflower arrangements.', 40),
  ('Flower Arrangements', 'flower-arrangements', 'Vase and box arrangements.', 50),
  ('Preserved Flowers',   'preserved-flowers',   'Long-lasting preserved blooms.', 60),
  ('Plants',              'plants',              'Potted and indoor plants.', 70),
  ('Gift Sets',           'gift-sets',           'Flowers paired with gifts.', 80),
  ('Add-ons',             'add-ons',             'Cards, chocolates and extras.', 90)
ON DUPLICATE KEY UPDATE name = name;

COMMIT;


-- ============================================================================
-- PART C: VERIFICATION (read-only)
-- ============================================================================

SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('schema_version', 'shop_name', 'currency');
SELECT COUNT(*) AS categories FROM categories;
SELECT TABLE_NAME FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('settings','categories','products','product_images','customers','orders','order_items',
                     'order_status_history','inventory_movements','payments','notifications',
                     'notification_reads','login_attempts')
ORDER BY TABLE_NAME;
