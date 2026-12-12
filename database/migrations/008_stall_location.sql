-- Stalls get a location (for example "Ground floor, north row"). Safe to run again: the ALTER runs
-- only when the column is missing (schema.sql already carries it for fresh installs).

SET @needs_location = (SELECT COUNT(*) = 0 FROM information_schema.columns
                       WHERE table_schema = DATABASE() AND table_name = 'stalls' AND column_name = 'location');
SET @location_sql = IF(@needs_location,
  'ALTER TABLE stalls ADD COLUMN location VARCHAR(120) NULL AFTER section',
  'DO 0');
PREPARE location_stmt FROM @location_sql;
EXECUTE location_stmt;
DEALLOCATE PREPARE location_stmt;
