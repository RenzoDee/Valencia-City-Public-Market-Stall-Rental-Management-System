-- Expand login_attempts.username to match users.email (VARCHAR(120)) and add
-- ix_attempts_ip_time (ip_address, attempted_at) for fast per-IP lockout lookups.
-- Safe to run on both fresh installs (schema.sql already has these) and existing databases.
SET @valcity_sql = (SELECT IF(COUNT(*) = 1, 'ALTER TABLE login_attempts MODIFY COLUMN username VARCHAR(120) NOT NULL', 'DO 0') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'login_attempts' AND column_name = 'username' AND CHARACTER_MAXIMUM_LENGTH < 120);
PREPARE valcity_stmt FROM @valcity_sql;
EXECUTE valcity_stmt;
DEALLOCATE PREPARE valcity_stmt;

SET @valcity_sql = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE login_attempts ADD KEY ix_attempts_ip_time (ip_address, attempted_at)', 'DO 0') FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'login_attempts' AND index_name = 'ix_attempts_ip_time');
PREPARE valcity_stmt FROM @valcity_sql;
EXECUTE valcity_stmt;
DEALLOCATE PREPARE valcity_stmt;
