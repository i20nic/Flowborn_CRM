-- ============================================================================
-- Development baseline: the two pre-migration tables exactly as they exist in
-- the live database (structure only, taken from SHOW CREATE TABLE output).
-- Contains NO rows, NO real accounts and NO password hashes.
-- Loaded only by database/setup_dev_db.php into a new *_dev database.
-- ============================================================================

CREATE TABLE user_info (
  id int(11) NOT NULL AUTO_INCREMENT,
  firstname varchar(100) NOT NULL,
  lastname varchar(100) NOT NULL,
  email varchar(255) NOT NULL,
  phone varchar(30) NOT NULL,
  password varchar(255) NOT NULL,
  role varchar(50) DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (id),
  UNIQUE KEY email (email),
  UNIQUE KEY phone (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE roles (
  id int(11) NOT NULL AUTO_INCREMENT,
  name varchar(100) NOT NULL,
  description text NOT NULL,
  created_at datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (id),
  UNIQUE KEY name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
