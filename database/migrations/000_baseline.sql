-- Valencia City Public Market Stall Rental Management System
-- Database schema (MariaDB 10.4+ / MySQL 8). Run inside the valcity_market database.
-- Safe to run twice: every table uses IF NOT EXISTS.

SET NAMES utf8mb4;
SET time_zone = '+08:00';

-- ---------------------------------------------------------------
-- users: every account that can sign in (admin is seeded, never managed by the API)
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  full_name      VARCHAR(120) NOT NULL,
  username       VARCHAR(50)  NOT NULL,
  email          VARCHAR(120) NULL,
  mobile         VARCHAR(20)  NULL,
  password_hash  VARCHAR(255) NOT NULL,
  must_change_password TINYINT(1) NOT NULL DEFAULT 0,
  role           ENUM('admin','staff','renter') NOT NULL,
  status         ENUM('Pending','Active','Inactive') NOT NULL DEFAULT 'Pending',
  last_login_at  DATETIME NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_username (username),
  UNIQUE KEY uq_users_email (email),
  KEY ix_users_role_status (role, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- tenants: a person who rents (or will rent) a stall
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS tenants (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED NULL,
  full_name   VARCHAR(120) NOT NULL,
  mobile      VARCHAR(20)  NULL,
  email       VARCHAR(120) NULL,
  address     VARCHAR(255) NULL,
  status      ENUM('Active','Inactive') NOT NULL DEFAULT 'Active',
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tenants_user (user_id),
  KEY ix_tenants_name (full_name),
  CONSTRAINT fk_tenants_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- stalls
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS stalls (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  stall_no      VARCHAR(20)  NOT NULL,
  section       VARCHAR(40)  NOT NULL,
  monthly_rate  DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  status        ENUM('Vacant','Occupied','Maintenance') NOT NULL DEFAULT 'Vacant',
  tenant_id     INT UNSIGNED NULL,
  notes         VARCHAR(255) NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_stalls_no (stall_no),
  KEY ix_stalls_section (section),
  KEY ix_stalls_status (status),
  KEY ix_stalls_tenant (tenant_id),
  CONSTRAINT fk_stalls_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE RESTRICT,
  CONSTRAINT ck_stalls_rate CHECK (monthly_rate >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- contracts: ties a tenant to a stall with an agreed rent
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS contracts (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code          VARCHAR(20)  NOT NULL,
  tenant_id     INT UNSIGNED NOT NULL,
  stall_id      INT UNSIGNED NOT NULL,
  monthly_rent  DECIMAL(10,2) NOT NULL,
  start_date    DATE NOT NULL,
  end_date      DATE NOT NULL,
  status        ENUM('Pending','Active','Terminated') NOT NULL DEFAULT 'Active',
  created_by    INT UNSIGNED NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_contracts_code (code),
  KEY ix_contracts_tenant (tenant_id),
  KEY ix_contracts_stall (stall_id),
  KEY ix_contracts_status (status),
  CONSTRAINT fk_contracts_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE RESTRICT,
  CONSTRAINT fk_contracts_stall  FOREIGN KEY (stall_id)  REFERENCES stalls (id)  ON DELETE RESTRICT,
  CONSTRAINT fk_contracts_user   FOREIGN KEY (created_by) REFERENCES users (id)  ON DELETE SET NULL,
  CONSTRAINT ck_contracts_dates CHECK (end_date >= start_date),
  CONSTRAINT ck_contracts_rent  CHECK (monthly_rent >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- billing: one row = one tenant's rent for one month
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS billing (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id     INT UNSIGNED NOT NULL,
  contract_id   INT UNSIGNED NULL,
  stall_no      VARCHAR(100) NOT NULL DEFAULT '',
  period        CHAR(7) NOT NULL,
  due_date      DATE NOT NULL,
  amount        DECIMAL(10,2) NOT NULL,
  status        ENUM('Unpaid','Paid') NOT NULL DEFAULT 'Unpaid',
  paid_date     DATE NULL,
  or_number     VARCHAR(30) NULL,
  recorded_by   INT UNSIGNED NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_billing_tenant_period (tenant_id, period),
  KEY ix_billing_period (period),
  KEY ix_billing_status_due (status, due_date),
  KEY ix_billing_paid_date (paid_date),
  CONSTRAINT fk_billing_tenant   FOREIGN KEY (tenant_id)   REFERENCES tenants (id)   ON DELETE RESTRICT,
  CONSTRAINT fk_billing_contract FOREIGN KEY (contract_id) REFERENCES contracts (id) ON DELETE SET NULL,
  CONSTRAINT fk_billing_user     FOREIGN KEY (recorded_by) REFERENCES users (id)     ON DELETE SET NULL,
  CONSTRAINT ck_billing_amount CHECK (amount >= 0),
  CONSTRAINT ck_billing_period CHECK (period REGEXP '^[0-9]{4}-(0[1-9]|1[0-2])$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- settings: small name/value store (due day, overdue grace, market name)
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS settings (
  name   VARCHAR(50)  NOT NULL,
  value  VARCHAR(255) NOT NULL,
  PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- audit_log: who did what
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS audit_log (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED NULL,
  action      VARCHAR(40) NOT NULL,
  entity      VARCHAR(30) NULL,
  entity_id   INT NULL,
  details     LONGTEXT NULL,
  ip_address  VARCHAR(45) NOT NULL DEFAULT '',
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_audit_user (user_id),
  KEY ix_audit_action (action),
  KEY ix_audit_created (created_at),
  CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- login_attempts: slows down password guessing
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS login_attempts (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  username      VARCHAR(50) NOT NULL,
  ip_address    VARCHAR(45) NOT NULL DEFAULT '',
  attempted_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_attempts_user_time (username, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
