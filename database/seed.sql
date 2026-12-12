-- Starting data. Safe to run twice (nothing is overwritten).
SET NAMES utf8mb4;
SET time_zone = '+08:00';

INSERT IGNORE INTO settings (name, value) VALUES
  ('market_name', 'Valencia City Public Market'),
  ('due_day', '1'),
  ('overdue_after_day', '5');

-- Built-in admin. Username: admin   Temporary password: ChangeMe123!
-- Change it after the first sign-in. The API never lists, creates or edits admin rows.
INSERT IGNORE INTO users (full_name, username, email, mobile, password_hash, must_change_password, role, status)
VALUES ('System Administrator', 'admin', NULL, NULL,
        '$2y$10$AjExnmqWQs2uozG850CxKef5D6wV1D1AbRHVGPmTg22q0cFadBE2i', 1,
        'admin', 'Active');
