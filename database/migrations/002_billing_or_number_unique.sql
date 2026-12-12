-- One Official Receipt number can be on only one bill. NULL (no receipt yet) may repeat.
-- Safe to run on a database that already has the key (fresh installs get it from schema.sql).
-- If this fails, two bills share a receipt number: fix the duplicates, then run migrate again.
SET @valcity_sql = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE billing ADD UNIQUE KEY uq_billing_or_number (or_number)', 'DO 0') FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'billing' AND index_name = 'uq_billing_or_number');
PREPARE valcity_stmt FROM @valcity_sql;
EXECUTE valcity_stmt;
DEALLOCATE PREPARE valcity_stmt;
