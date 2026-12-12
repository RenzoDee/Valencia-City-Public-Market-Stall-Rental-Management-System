-- Maintenance records can now be added by admin/staff for any stall (even one with no tenant),
-- with the date reported, an assigned staff member and a cost.
-- Safe to run on a database that already has the columns (schema.sql carries them for fresh
-- installs): the ALTER only runs when the cost column is missing.

SET @needs_alter = (SELECT COUNT(*) = 0 FROM information_schema.columns
                    WHERE table_schema = DATABASE() AND table_name = 'maintenance_requests' AND column_name = 'cost');

SET @alter_sql = IF(@needs_alter,
  'ALTER TABLE maintenance_requests
     MODIFY tenant_id INT UNSIGNED NULL,
     ADD COLUMN reported_on  DATE NULL AFTER description,
     ADD COLUMN assigned_to  INT UNSIGNED NULL AFTER handled_by,
     ADD COLUMN cost         DECIMAL(10,2) NULL AFTER assigned_to,
     ADD KEY ix_maintenance_assigned (assigned_to),
     ADD CONSTRAINT fk_maintenance_assigned FOREIGN KEY (assigned_to) REFERENCES users (id) ON DELETE SET NULL,
     ADD CONSTRAINT ck_maintenance_cost CHECK (cost IS NULL OR cost >= 0)',
  'DO 0');

PREPARE alter_stmt FROM @alter_sql;
EXECUTE alter_stmt;
DEALLOCATE PREPARE alter_stmt;
