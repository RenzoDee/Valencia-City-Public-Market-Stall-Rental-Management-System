-- Tenants keep a fuller profile (birthdate, business name and type) and a contract can say which
-- earlier contract it renews. Safe to run again: each ALTER runs only when its column is missing
-- (schema.sql already carries these columns for fresh installs).

SET @needs_tenants = (SELECT COUNT(*) = 0 FROM information_schema.columns
                      WHERE table_schema = DATABASE() AND table_name = 'tenants' AND column_name = 'birthdate');
SET @tenants_sql = IF(@needs_tenants,
  'ALTER TABLE tenants
     ADD COLUMN birthdate     DATE         NULL AFTER address,
     ADD COLUMN business_name VARCHAR(120) NULL AFTER birthdate,
     ADD COLUMN business_type VARCHAR(80)  NULL AFTER business_name',
  'DO 0');
PREPARE tenants_stmt FROM @tenants_sql;
EXECUTE tenants_stmt;
DEALLOCATE PREPARE tenants_stmt;

SET @needs_contracts = (SELECT COUNT(*) = 0 FROM information_schema.columns
                        WHERE table_schema = DATABASE() AND table_name = 'contracts' AND column_name = 'renewed_from');
SET @contracts_sql = IF(@needs_contracts,
  'ALTER TABLE contracts
     ADD COLUMN renewed_from INT UNSIGNED NULL,
     ADD KEY ix_contracts_renewed_from (renewed_from),
     ADD CONSTRAINT fk_contracts_renewed_from FOREIGN KEY (renewed_from) REFERENCES contracts (id) ON DELETE SET NULL',
  'DO 0');
PREPARE contracts_stmt FROM @contracts_sql;
EXECUTE contracts_stmt;
DEALLOCATE PREPARE contracts_stmt;
