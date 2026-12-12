-- Rental applications (a renter asks for a vacant stall) and maintenance requests (a renter
-- reports a problem at their stall). Safe to run twice: both tables use IF NOT EXISTS.

CREATE TABLE IF NOT EXISTS applications (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code         VARCHAR(20)  NOT NULL,
  tenant_id    INT UNSIGNED NOT NULL,
  stall_id     INT UNSIGNED NOT NULL,
  message      VARCHAR(500) NULL,
  status       ENUM('Pending','Verified','Approved','Rejected','Cancelled') NOT NULL DEFAULT 'Pending',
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

CREATE TABLE IF NOT EXISTS maintenance_requests (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code         VARCHAR(20)  NOT NULL,
  tenant_id    INT UNSIGNED NOT NULL,
  stall_id     INT UNSIGNED NOT NULL,
  category     ENUM('Plumbing','Electrical','Structural','Cleaning','Other') NOT NULL DEFAULT 'Other',
  priority     ENUM('Low','Normal','High') NOT NULL DEFAULT 'Normal',
  description  VARCHAR(500) NOT NULL,
  status       ENUM('Open','In Progress','Resolved','Cancelled') NOT NULL DEFAULT 'Open',
  staff_note   VARCHAR(255) NULL,
  handled_by   INT UNSIGNED NULL,
  resolved_at  DATETIME NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_maintenance_code (code),
  KEY ix_maintenance_tenant (tenant_id),
  KEY ix_maintenance_stall (stall_id),
  KEY ix_maintenance_status (status),
  CONSTRAINT fk_maintenance_tenant  FOREIGN KEY (tenant_id)  REFERENCES tenants (id) ON DELETE RESTRICT,
  CONSTRAINT fk_maintenance_stall   FOREIGN KEY (stall_id)   REFERENCES stalls (id)  ON DELETE RESTRICT,
  CONSTRAINT fk_maintenance_handler FOREIGN KEY (handled_by) REFERENCES users (id)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
