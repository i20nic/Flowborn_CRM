-- ============================================================================
-- Flowborn migration 001: account roles, permissions and the three system accounts
-- Target: MariaDB 10.4 (XAMPP), database `nicoledb`
--
-- STATUS: PROPOSED (revision 2). NOT YET EXECUTED. Awaiting owner approval.
--
-- Run it only through database/run_migrations.php, which:
--   * backs up the database first (mysqldump),
--   * sets @hash_super / @hash_admin / @hash_staff from PHP password_hash()
--     of freshly generated temporary passwords (plaintext is never stored),
--   * stops at the first error.
--
-- Safety:
--   * Additive only. No DROP, DELETE, TRUNCATE or RENAME anywhere.
--   * No existing row is modified. The existing accounts keep every value
--     (email, password hash, names, phone, role, created_at).
--   * Re-runnable. Every statement is guarded (IF NOT EXISTS, an
--     information_schema check, or an upsert that changes nothing).
--
-- Partial failures:
--   Part A (structure) cannot be rolled back as a unit: MariaDB commits each
--   DDL statement on its own. Every Part A statement is idempotent, so after
--   fixing the cause you re-run the whole file and finished steps are skipped.
--   Part B (data) is one transaction. If any statement in it fails, the client
--   stops, the connection closes and MariaDB rolls back all of Part B: no
--   half-created roles, permissions or accounts.
-- ============================================================================

SET NAMES utf8mb4;

-- The server runs without strict mode. Enable it for this session only, so any
-- invalid value (e.g. a missing password hash) is an error instead of being
-- silently converted. The server's global setting is not changed.
SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',STRICT_ALL_TABLES');


-- ============================================================================
-- PART A: STRUCTURE (DDL). Each statement commits on its own and is idempotent.
-- ============================================================================

-- A1. New system accounts have no phone number yet. Allow NULL; the existing
--     UNIQUE index permits several NULLs. Existing phone values are unchanged.
--     (Re-running this produces the same definition.)
ALTER TABLE user_info
  MODIFY COLUMN phone VARCHAR(30) NULL DEFAULT NULL;

-- A2. Account-management columns. Existing rows get the defaults shown:
--     status 'active', must_change_password 0, everything else NULL.
ALTER TABLE user_info
  ADD COLUMN IF NOT EXISTS status ENUM('active','disabled') NOT NULL DEFAULT 'active' AFTER role,
  ADD COLUMN IF NOT EXISTS must_change_password TINYINT(1) NOT NULL DEFAULT 0 AFTER status,
  ADD COLUMN IF NOT EXISTS password_changed_at DATETIME NULL DEFAULT NULL AFTER must_change_password,
  ADD COLUMN IF NOT EXISTS avatar VARCHAR(255) NULL DEFAULT NULL AFTER password_changed_at,
  ADD COLUMN IF NOT EXISTS last_login_at DATETIME NULL DEFAULT NULL AFTER avatar,
  ADD COLUMN IF NOT EXISTS created_by INT(11) NULL DEFAULT NULL AFTER last_login_at,
  ADD COLUMN IF NOT EXISTS updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP AFTER created_at;

-- A3. Index for role lookups (ADD INDEX IF NOT EXISTS is supported since MariaDB 10.0).
ALTER TABLE user_info
  ADD INDEX IF NOT EXISTS idx_user_role (role);

-- A4. Foreign key user_info.created_by -> user_info.id.
--     The constraint is added only when information_schema shows it is absent,
--     instead of relying on FOREIGN KEY IF NOT EXISTS. Otherwise a no-op (DO 0) runs.
SET @fk_exists = (
  SELECT COUNT(*)
  FROM information_schema.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE()
    AND TABLE_NAME        = 'user_info'
    AND CONSTRAINT_NAME   = 'fk_user_created_by'
    AND CONSTRAINT_TYPE   = 'FOREIGN KEY'
);
SET @ddl = IF(@fk_exists = 0,
  'ALTER TABLE user_info ADD CONSTRAINT fk_user_created_by FOREIGN KEY (created_by) REFERENCES user_info (id) ON DELETE SET NULL',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- A5. roles: label and built-in flag (existing columns and rows unchanged).
ALTER TABLE roles
  ADD COLUMN IF NOT EXISTS label VARCHAR(100) NULL DEFAULT NULL AFTER name,
  ADD COLUMN IF NOT EXISTS is_system TINYINT(1) NOT NULL DEFAULT 0 AFTER description;

-- A6. Permissions catalogue.
--     super_admin is granted everything in code and needs no rows here.
--     super_admin_only permissions can never be granted to another role.
CREATE TABLE IF NOT EXISTS permissions (
  id               INT(11)      NOT NULL AUTO_INCREMENT,
  perm_key         VARCHAR(64)  NOT NULL,
  label            VARCHAR(120) NOT NULL,
  module           VARCHAR(40)  NOT NULL,
  super_admin_only TINYINT(1)   NOT NULL DEFAULT 0,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_perm_key (perm_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- A7. Role -> permission assignments. New table, so its foreign keys are
--     created with it (CREATE TABLE IF NOT EXISTS skips everything if it exists).
CREATE TABLE IF NOT EXISTS role_permissions (
  role_id       INT(11)  NOT NULL,
  permission_id INT(11)  NOT NULL,
  granted_by    INT(11)  NULL DEFAULT NULL,
  granted_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (role_id, permission_id),
  KEY idx_rp_permission (permission_id),
  KEY idx_rp_granted_by (granted_by),
  CONSTRAINT fk_rp_role       FOREIGN KEY (role_id)       REFERENCES roles (id)       ON DELETE CASCADE,
  CONSTRAINT fk_rp_permission FOREIGN KEY (permission_id) REFERENCES permissions (id) ON DELETE CASCADE,
  CONSTRAINT fk_rp_granted_by FOREIGN KEY (granted_by)    REFERENCES user_info (id)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- A8. Activity log: account creation, role and permission changes; later phases
--     add product, inventory and order events.
CREATE TABLE IF NOT EXISTS activity_log (
  id          INT(11)      NOT NULL AUTO_INCREMENT,
  user_id     INT(11)      NULL DEFAULT NULL,
  action      VARCHAR(64)  NOT NULL,
  entity_type VARCHAR(40)  NULL DEFAULT NULL,
  entity_id   INT(11)      NULL DEFAULT NULL,
  details     TEXT         NULL DEFAULT NULL,
  ip_address  VARCHAR(45)  NULL DEFAULT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_activity_user (user_id),
  KEY idx_activity_entity (entity_type, entity_id),
  KEY idx_activity_created (created_at),
  CONSTRAINT fk_activity_user FOREIGN KEY (user_id) REFERENCES user_info (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- ============================================================================
-- PART B: DATA. One transaction: all of it is committed, or none of it.
-- ============================================================================

START TRANSACTION;

-- B1. Built-in roles. ON DUPLICATE KEY UPDATE name = name changes nothing
--     if a role with that name already exists.
INSERT INTO roles (name, label, description, is_system) VALUES
  ('super_admin', 'Super Admin', 'System owner. Full access; creates accounts, assigns roles and manages permissions.', 1),
  ('admin',       'Admin',       'Manages flower shop operations: products, inventory, orders, payments, customers, reports and shop settings.', 1),
  ('staff',       'Staff',       'Day-to-day shop work with view-only access by default, as granted by the Super Admin.', 1)
ON DUPLICATE KEY UPDATE name = name;

-- B2. Permission catalogue.
INSERT INTO permissions (perm_key, label, module, super_admin_only) VALUES
  ('dashboard.view',    'View dashboard',                           'Dashboard', 0),
  ('products.view',     'View products and categories',             'Products',  0),
  ('products.manage',   'Add, edit and delete products/categories', 'Products',  0),
  ('inventory.view',    'View stock levels and history',            'Inventory', 0),
  ('inventory.adjust',  'Adjust stock quantities',                  'Inventory', 0),
  ('orders.view',       'View orders',                              'Orders',    0),
  ('orders.manage',     'Create orders and update order status',    'Orders',    0),
  ('payments.view',     'View payments and sales',                  'Payments',  0),
  ('payments.verify',   'Record and verify payments',               'Payments',  0),
  ('customers.view',    'View customers',                           'Customers', 0),
  ('customers.manage',  'Add and edit customers',                   'Customers', 0),
  ('reports.view',      'View reports',                             'Reports',   0),
  ('reports.export',    'Export and print reports',                 'Reports',   0),
  ('settings.manage',   'Manage shop settings',                     'Settings',  0),
  ('activity.view',     'View activity log',                        'Activity',  0),
  ('users.manage',      'Create accounts and assign roles',         'Accounts',  1),
  ('roles.manage',      'Manage roles and permissions',             'Accounts',  1)
ON DUPLICATE KEY UPDATE perm_key = perm_key;

-- B3. Admin: every shop permission (nothing super_admin_only).
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.super_admin_only = 0
WHERE r.name = 'admin'
ON DUPLICATE KEY UPDATE granted_at = granted_at;

-- B4. Staff: view-only default. No order management, stock adjustment,
--     payment verification, customer management, reports or settings.
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.perm_key IN (
  'dashboard.view',
  'products.view',
  'inventory.view',
  'orders.view',
  'customers.view'
)
WHERE r.name = 'staff'
ON DUPLICATE KEY UPDATE granted_at = granted_at;

-- B5. The three system accounts: temporary password + forced change on first login.
--     One row per statement, so a NULL hash is always an error (never a silent '').
--     ON DUPLICATE KEY UPDATE id = id: if an email already exists, nothing changes.
INSERT INTO user_info (firstname, lastname, email, phone, password, role, status, must_change_password)
VALUES ('Super Admin', 'Flowborn', 'fbsuperadmin@gmail.com', NULL, @hash_super, 'super_admin', 'active', 1)
ON DUPLICATE KEY UPDATE id = id;

SET @super_id = (SELECT id FROM user_info WHERE email = 'fbsuperadmin@gmail.com');

INSERT INTO user_info (firstname, lastname, email, phone, password, role, status, must_change_password, created_by)
VALUES ('Admin', 'Flowborn', 'fbadmin@gmail.com', NULL, @hash_admin, 'admin', 'active', 1, @super_id)
ON DUPLICATE KEY UPDATE id = id;

INSERT INTO user_info (firstname, lastname, email, phone, password, role, status, must_change_password, created_by)
VALUES ('Staff', 'Flowborn', 'fbstaff@gmail.com', NULL, @hash_staff, 'staff', 'active', 1, @super_id)
ON DUPLICATE KEY UPDATE id = id;

-- B6. Record the account creation (once per account).
INSERT INTO activity_log (user_id, action, entity_type, entity_id, details)
SELECT @super_id, 'account.created', 'user', u.id,
       CONCAT('System account created by migration 001 with role ', u.role)
FROM user_info u
WHERE u.email IN ('fbsuperadmin@gmail.com', 'fbadmin@gmail.com', 'fbstaff@gmail.com')
  AND NOT EXISTS (
    SELECT 1 FROM activity_log a
    WHERE a.action = 'account.created' AND a.entity_type = 'user' AND a.entity_id = u.id
  );

COMMIT;


-- ============================================================================
-- PART C: VERIFICATION (read-only)
-- ============================================================================

SELECT id, email, role, status, must_change_password, created_by
FROM user_info
ORDER BY id;

SELECT r.name AS role, GROUP_CONCAT(p.perm_key ORDER BY p.id SEPARATOR ', ') AS permissions
FROM roles r
LEFT JOIN role_permissions rp ON rp.role_id = r.id
LEFT JOIN permissions p ON p.id = rp.permission_id
GROUP BY r.id
ORDER BY r.id;

SELECT TABLE_NAME, CONSTRAINT_NAME
FROM information_schema.TABLE_CONSTRAINTS
WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = 'FOREIGN KEY'
ORDER BY TABLE_NAME, CONSTRAINT_NAME;
