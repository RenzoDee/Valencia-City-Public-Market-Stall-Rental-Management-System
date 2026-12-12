# 01 Conversation summary

Project: Valencia City Public Market Stall Rental Management System
Topic of this chat: redesign and extend the **Backend Panel**, the small Windows control panel that runs the system on a PC (Apache + MySQL/MariaDB + PHP from XAMPP).

Main file: `tools/backend_panel.py` (Python, tkinter). Started with `Backend Panel.bat`.

---

## 1. Redesign of the panel layout

The user did not like the first layout (Services on top, then project checks, then Open buttons, then Activity). They asked for an organized, professional design with the **Open** actions first and clearly noticeable, and **Services** second.

Result, top to bottom:

1. **Header**: title, "x of 2 services running", Start all / Stop all.
2. **Open the system**: three large bright-green portal buttons side by side (Admin portal, Staff portal, Renter portal), each with a one-line description. Below them a small "Also open" row: API health, phpMyAdmin, Project folder, Backup vault.
3. **Backup row**: wide blue **Back up database now** button and an amber **Restore backup** button (see section 4).
4. **Services**: Apache and MySQL as two cards side by side (status dot, port/PID text, Start / Stop / Log).
5. **Bottom row, two columns**: **This project** card on the left (site address, database, PHP API, PHP) and **Activity** log on the right. The user asked for this because the project card was too wide.

Later tweaks: portal buttons made bigger and brighter (15 pt text, tall padding, green `#1f8a52`).

Implementation notes:
- New `StackedRow` class (for the half-width service cards) must be defined **after** `Row`. Defining it before caused `NameError: name 'Row' is not defined` and the panel crashed on start. Fixed.
- `make_button()` accepts `font`, `padx`, `pady`. New button kinds in `BUTTONS`: `portal`, `backup`, `restore`.
- `card(parent, None)` skips the small title label.

## 2. Crash fix

The panel crashed right after the first redesign. No crash log existed because it failed before the window was built. Running `python tools/backend_panel.py` directly showed the traceback (the `Row` ordering bug above). Future crashes after startup are written to `tools/backend_panel_error.log`.

## 3. Things that went wrong with tooling (worth knowing)

- The Bash tool collapses `\\` into `\` and turns `\n` inside heredocs into real newlines. This broke `Backup Database.bat` (paths lost their backslashes) and produced a `SyntaxError` in Python strings and a PHP file. **Write files containing backslashes with the Write/Edit tools, not shell heredocs.**
- In Python log strings, `"tools\backup.php"` contains `\b` (backspace). Use `"tools\\backup.php"`.

## 4. Backup, daily backup and restore (final design, implemented and tested)

User requirements:
- Backup database button in the panel, with a **restore** flow too.
- A backup **every day**, kept in a **hidden place only the panel sees**, not visible in the system (project) folder.
- The system will be installed on **many other PCs**, not only the user's, so nothing may be tied to this PC.

Plan was agreed first, then implemented.

### Where backups live
- Default vault: `%LOCALAPPDATA%\ValcityMarket\vault` (per PC, outside the project folder). Folder and its parent are marked **Hidden + System** with `attrib +h +s`, so Explorer does not show them unless hidden files are enabled.
- Optional setting `backup_dir` in `tools/backend_panel_settings.json` points a PC to another folder (not hidden in that case). Useful for a shared folder or an external drive.
- The **Backup vault** button opens the folder. The old project `backups/` folder is no longer used. On startup the panel offers to move any old `valcity_*.sql` files from it into the vault (it was empty on the user's PC).

### Daily automatic backup
- Done by the panel, not by Windows. When MySQL and the database are up (database has tables), the panel saves `valcity_auto_YYYY-MM-DD_HHMMSS.sql` if none exists for today.
- Re-checks every 10 minutes while open; if a backup fails it retries after 30 minutes.
- Retention (in `backup.php`): newest 30 automatic files, and separately the newest 30 of everything else (manual, safety, imported).
- Limit: only runs while the panel is open. A Windows Task Scheduler entry was offered as a later option.

### Restore
- **Restore backup** button opens a dialog listing vault backups newest first (date, type, size). Types: Automatic, Manual, Safety copy, Imported.
- Confirm warning, then `restore.php` first saves a `before-restore` **safety copy**, then replaces the database. If the safety copy fails nothing is restored.
- **Save a copy…** exports a backup (e.g. to a USB drive). **Import a file…** copies a `.sql` file (checked for `CREATE TABLE`) into the vault as `valcity_imported_*.sql`.

### Making it work on any PC
The panel passes each PC's real values to the PHP scripts through environment variables, instead of assuming `C:\xampp`:
`VALCITY_BACKUP_DIR`, `VALCITY_MYSQLDUMP`, `VALCITY_MYSQL`, `VALCITY_DB_HOST`, `VALCITY_DB_PORT`, `VALCITY_DB_NAME`, `VALCITY_DB_USER`, `VALCITY_DB_PASS`.

Files changed or added:
- `tools/vault.php` (new): vault location, hiding, DB settings with env overrides, binary lookup.
- `tools/backup.php`: uses `vault.php`, optional label (`auto`, `before-restore`, none), retention as above.
- `tools/restore.php`: uses `vault.php`, takes a full backup path and `--yes`.
- `Backup Database.bat`: now finds `php` (XAMPP path if present, else PATH) and runs `tools\backup.php`. It was broken before (lost backslashes).
- `tools/backend_panel.py`: vault methods (`vault_dir`, `ensure_vault`, `script_env`, `list_backups`, `backup_database`, `daily_backup`, `restore_backup`, `import_backup`, legacy move), the restore dialog, daily scheduler `maybe_daily_backup`, new buttons. New default setting `backup_dir: ""`.

### Testing done
Headless test on the user's PC against the real `valcity_market` database (8 tables): manual backup, daily backup (second call was a no-op), list, restore (safety copy created, database still 8 tables afterwards), and hidden attributes confirmed (`Hidden, System`; not listed without `-Force`). The window started without a crash. **Not tested:** clicking through the restore dialog by hand, and running on another PC.

## 5. Known limits and open ideas

- Backups exist only on each PC; a dead disk loses them unless someone uses Save a copy… or sets `backup_dir` to a cloud/external folder.
- Two Windows accounts on one PC each get their own vault; use a shared `backup_dir` if needed.
- Daily backup needs the panel to be open. Possible follow-up: a Task Scheduler entry.
- `Backend Panel.bat` uses `pyw` or `pythonw` (Python 3 must be installed on each PC).

## 6. Project facts useful for next time

- Site URL: `http://localhost/valcity/` (folder junction in XAMPP htdocs). Portals: `Admin Portal`, `Staff Portal`, `Renter Portal`; API health at `/api/health`.
- Database name `valcity_market`, user `root`, empty password (XAMPP defaults), config in `backend/config/config.example.php` (overridden by `config.local.php`).
- Panel settings file (only created when needed): `tools/backend_panel_settings.json`; keys `xampp_dir`, `site_folder`, `db_name`, `db_user`, `db_password`, `backup_dir`.
- The project folder is not a git repository.
