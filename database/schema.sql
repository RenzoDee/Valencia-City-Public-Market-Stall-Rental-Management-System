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
  birthdate     DATE         NULL,
  business_name VARCHAR(120) NULL,
  business_type VARCHAR(80)  NULL,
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
  location      VARCHAR(120) NULL,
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
  renewed_from  INT UNSIGNED NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_contracts_code (code),
  KEY ix_contracts_renewed_from (renewed_from),
  KEY ix_contracts_tenant (tenant_id),
  KEY ix_contracts_stall (stall_id),
  KEY ix_contracts_status (status),
  CONSTRAINT fk_contracts_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE RESTRICT,
  CONSTRAINT fk_contracts_stall  FOREIGN KEY (stall_id)  REFERENCES stalls (id)  ON DELETE RESTRICT,
  CONSTRAINT fk_contracts_user   FOREIGN KEY (created_by) REFERENCES users (id)  ON DELETE SET NULL,
  CONSTRAINT fk_contracts_renewed_from FOREIGN KEY (renewed_from) REFERENCES contracts (id) ON DELETE SET NULL,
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
  UNIQUE KEY uq_billing_or_number (or_number),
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
-- applications and maintenance_requests (see migration 004)
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS applications (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code         VARCHAR(20)  NOT NULL,
  tenant_id    INT UNSIGNED NOT NULL,
  stall_id     INT UNSIGNED NOT NULL,
  message      VARCHAR(500) NULL,
  birthdate         DATE         NULL,
  address           VARCHAR(255) NULL,
  business_name     VARCHAR(120) NULL,
  business_type     VARCHAR(80)  NULL,
  preferred_section VARCHAR(20)  NULL,
  products_to_sell  VARCHAR(255) NULL,
  status       ENUM('Pending','Verified','Incomplete Requirements','Approved','Rejected','Cancelled') NOT NULL DEFAULT 'Pending',
  verified_by  INT UNSIGNED NULL,
  verified_at  DATETIME NULL,
  reviewed_by  INT UNSIGNED NULL,
  reviewed_at  DATETIME NULL,
  review_note  VARCHAR(255) NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_applications_code (code),
  KEY ix_applications_tenant (tenant_id),
  KEY ix_applications_stall_status (stall_id, status),
  KEY ix_applications_status (status),
  CONSTRAINT fk_applications_tenant   FOREIGN KEY (tenant_id)   REFERENCES tenants (id) ON DELETE RESTRICT,
  CONSTRAINT fk_applications_stall    FOREIGN KEY (stall_id)    REFERENCES stalls (id)  ON DELETE RESTRICT,
  CONSTRAINT fk_applications_verifier FOREIGN KEY (verified_by) REFERENCES users (id)   ON DELETE SET NULL,
  CONSTRAINT fk_applications_reviewer FOREIGN KEY (reviewed_by) REFERENCES users (id)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- application documents and remarks (see migration 005)
CREATE TABLE IF NOT EXISTS application_documents (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  application_id INT UNSIGNED NOT NULL,
  doc_type       VARCHAR(30)  NOT NULL,
  stored_name    VARCHAR(80)  NOT NULL,
  original_name  VARCHAR(150) NOT NULL,
  mime_type      VARCHAR(60)  NOT NULL,
  size_bytes     INT UNSIGNED NOT NULL,
  verified       TINYINT(1)   NOT NULL DEFAULT 0,
  verified_by    INT UNSIGNED NULL,
  verified_at    DATETIME NULL,
  uploaded_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_appdocs_application (application_id, doc_type),
  CONSTRAINT fk_appdocs_application FOREIGN KEY (application_id) REFERENCES applications (id) ON DELETE CASCADE,
  CONSTRAINT fk_appdocs_verifier    FOREIGN KEY (verified_by)    REFERENCES users (id)        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS application_remarks (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  application_id INT UNSIGNED NOT NULL,
  user_id        INT UNSIGNED NULL,
  kind           ENUM('Remark','Request') NOT NULL DEFAULT 'Remark',
  body           VARCHAR(500) NOT NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_appremarks_application (application_id),
  CONSTRAINT fk_appremarks_application FOREIGN KEY (application_id) REFERENCES applications (id) ON DELETE CASCADE,
  CONSTRAINT fk_appremarks_user        FOREIGN KEY (user_id)        REFERENCES users (id)        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS maintenance_requests (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code         VARCHAR(20)  NOT NULL,
  tenant_id    INT UNSIGNED NULL,
  stall_id     INT UNSIGNED NOT NULL,
  category     ENUM('Plumbing','Electrical','Structural','Cleaning','Other') NOT NULL DEFAULT 'Other',
  priority     ENUM('Low','Normal','High') NOT NULL DEFAULT 'Normal',
  description  VARCHAR(500) NOT NULL,
  reported_on  DATE NULL,
  status       ENUM('Open','In Progress','Resolved','Cancelled') NOT NULL DEFAULT 'Open',
  staff_note   VARCHAR(255) NULL,
  handled_by   INT UNSIGNED NULL,
  assigned_to  INT UNSIGNED NULL,
  cost         DECIMAL(10,2) NULL,
  resolved_at  DATETIME NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_maintenance_code (code),
  KEY ix_maintenance_tenant (tenant_id),
  KEY ix_maintenance_stall (stall_id),
  KEY ix_maintenance_status (status),
  KEY ix_maintenance_assigned (assigned_to),
  CONSTRAINT fk_maintenance_tenant  FOREIGN KEY (tenant_id)  REFERENCES tenants (id) ON DELETE RESTRICT,
  CONSTRAINT fk_maintenance_stall   FOREIGN KEY (stall_id)   REFERENCES stalls (id)  ON DELETE RESTRICT,
  CONSTRAINT fk_maintenance_handler FOREIGN KEY (handled_by) REFERENCES users (id)   ON DELETE SET NULL,
  CONSTRAINT fk_maintenance_assigned FOREIGN KEY (assigned_to) REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT ck_maintenance_cost CHECK (cost IS NULL OR cost >= 0)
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
  username      VARCHAR(120) NOT NULL,
  ip_address    VARCHAR(45) NOT NULL DEFAULT '',
  attempted_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_attempts_user_time (username, attempted_at),
  KEY ix_attempts_ip_time (ip_address, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
