-- Applications now carry the full applicant / business details, a required-documents checklist,
-- a remarks history and the new "Incomplete Requirements" status.
-- Safe to run on a database that already has the new columns (schema.sql carries them for fresh
-- installs): the ALTER only runs when the birthdate column is missing.

SET @needs_alter = (SELECT COUNT(*) = 0 FROM information_schema.columns
                    WHERE table_schema = DATABASE() AND table_name = 'applications' AND column_name = 'birthdate');

SET @alter_sql = IF(@needs_alter,
  'ALTER TABLE applications
     MODIFY status ENUM(''Pending'',''Verified'',''Incomplete Requirements'',''Approved'',''Rejected'',''Cancelled'') NOT NULL DEFAULT ''Pending'',
     ADD COLUMN birthdate         DATE         NULL AFTER message,
     ADD COLUMN address           VARCHAR(255) NULL AFTER birthdate,
     ADD COLUMN business_name     VARCHAR(120) NULL AFTER address,
     ADD COLUMN business_type     VARCHAR(80)  NULL AFTER business_name,
     ADD COLUMN preferred_section VARCHAR(20)  NULL AFTER business_type,
     ADD COLUMN products_to_sell  VARCHAR(255) NULL AFTER preferred_section',
  'DO 0');

PREPARE alter_stmt FROM @alter_sql;
EXECUTE alter_stmt;
DEALLOCATE PREPARE alter_stmt;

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
