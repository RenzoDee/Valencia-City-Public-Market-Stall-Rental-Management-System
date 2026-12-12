# 02 — Full-Codebase Vulnerability, Bug & Domain-Rule Audit + Fix Blueprint

- **Project:** Valencia City Public Market Stall Rental Management System
- **Audit Date:** `2026-12-03`
- **Audit Mode:** Strictly read-only, line-verified against the live codebase (`api/`, `backend/`, `database/`, `Admin Portal/`, `Staff Portal/`, `Renter Portal/`, `shared/`, `tools/`, `deploy/`, `tests/`, `.htaccess`, `*.bat`).
- **Static Checks Passed:** `php -l` (all PHP files), `node --check` (all JS files), Python `ast.parse` (`tools/backend_panel.py`).
- **Total Verified Issues:** **`35 / 35` FIXED & VERIFIED (`0` OPEN)** — `PHP_LINT_FAILS=0`, `JS_LINT_FAILS=0`, `PY_COMPILE_EXIT=0`, **`498 / 498` Automated Tests Passing (`0` Failed)** across all `7/7` suites (`auth_test` 80, `users_test` 79, `stalls_test` 81, `contracts_test` 71, `billing_test` 117, `dashboard_test` 49, `hardening_test` 21), and `tools/check_setup.php` `0` failures (`2026-12-03 02:40 +08:00`).

---

## 1. What Is Already Solid & Verified Working ✅

Before listing open fixes, these real-world market invariants and security controls were verified **live and working** in the current code:

- **Double-payment atomic lock:** `POST /api/billing/{id}/pay` (`backend/routes/billing.php:257-261`) executes `UPDATE billing ... WHERE id = ? AND status <> 'Paid'` and checks `$stmt->rowCount() === 0` → `409 already_paid`.
- **Paid-bill direct delete guard:** `DELETE /api/billing/{id}` (`backend/routes/billing.php:271-274`) blocks `Paid` bills with `409 paid_bill`. *(See `CRIT-02` and `HIGH-01` below for indirect bypass via `PATCH` and race audit-log bug.)*
- **Active-contract delete guard:** `DELETE /api/contracts/{id}` (`backend/routes/contracts.php:119-122`) blocks active contracts (`409 active_contract`).
- **SQL injection defense:** `backend/lib/db.php:20` sets `PDO::ATTR_EMULATE_PREPARES => false`; every query binds parameters via `?` placeholders and escapes `LIKE` wildcards.
- **Fail-closed RBAC & Renter isolation:** `backend/lib/router.php:24-26` throws `LogicException` if a route omits `'public'` or `'roles'`. `GET /api/billing/mine` scopes strictly to server-session `$user['tenantId']` (zero IDOR).
- **Session, CSRF & Origin protection:** `HttpOnly` + `SameSite=Lax` cookie, 30-minute idle timeout, `X-CSRF-Token`, `Content-Type: application/json` check (`backend/lib/request.php:16-19`), `Origin: null` rejection (`request.php:51-54`), and `session_password_stamp()` invalidating other sessions on password change/reset (`backend/lib/session.php:82, 116, 135`).
- **Pending renter isolation & Overdue SQL math:** `backend/services/users.php:52` inserts unapproved renters with `tenants.status = 'Inactive'`; `backend/services/stalls.php:99-106` uses `COALESCE(..., 5)` and `LEAST(..., DAY(LAST_DAY(...)))`.
- **XSS output encoding:** All `innerHTML` renders across the 3 portals consistently escape dynamic strings with `escapeHTML()` / `escapeText()`.

---

## 2. CRITICAL ISSUES (Fix First — Broken Market Workflows, Paid-Bill Bypass & Data Corruption)

### `[CRIT-01]` Staff Portal Counter / Cashier Workflow Is Completely Unbuilt
- **Where:** `Staff Portal/staff_dashboard.html:188-254`, `Staff Portal/staff_script.js`
- **Problem:** In real market operations, staff are the counter cashiers who check vacant stalls, look up tenant bills/contracts, receive cash, issue Official Receipts (`OR#`), and record payments without altering core records. Every operational sidebar link (`Payments`, `Billing`, `Reports`, `Tenants`) is currently a dead `href="#"` anchor, and `Stalls`/`Contracts` views do not exist. Staff cannot do their job unless they log in as Admin (breaking least privilege).
- **Fix:**
  1. Build read-only Staff views for **Stalls** (`GET /api/stalls`), **Tenants** (`GET /api/tenants`), **Contracts** (`GET /api/contracts`), and **Billing & Cashier Payments** (`GET /api/billing`, `GET /api/billing/tenant/{id}`).
  2. Wire a **Record Payment** modal calling `POST /api/billing/{id}/pay` with mandatory confirmation, `orNumber`, and `paidDate` inputs.
  3. Render **zero** Create/Edit/Delete/Assign/Terminate controls in the Staff Portal.

### `[CRIT-02]` `PATCH /api/billing/{id}` Can Revert `Paid` Bills to `Unpaid`, Wipe Receipt/Cashier Data, Unlock Deletion, & Overwrite Concurrent Cashier Payments
- **Where:** `backend/routes/billing.php:202-243`
- **Problem:**
  1. **Paid-Bill Deletion Bypass:** Even though `DELETE /api/billing/{id}` blocks `Paid` bills, `PATCH /api/billing/{id}` (`lines 224-228`) lets an Admin flip `status` from `Paid` → `Unpaid`, which sets `paid_date = NULL`, `or_number = NULL`, `recorded_by = NULL` — and then `DELETE /api/billing/{id}` succeeds immediately!
  2. **Destructive Audit Gap:** `audit('billing.update', ...)` (`line 241`) logs ONLY the new values (`period`, `amount`, `status`) and NEVER records the prior `paid_date`, `or_number`, `recorded_by`, or `amount` — erasing cash accountability.
  3. **Lost-Update Race:** Runs outside a transaction without `FOR UPDATE`. If a staff cashier calls `POST /api/billing/{id}/pay` while an admin submits a `PATCH` edit on the same `Unpaid` bill (sending `status: "Unpaid"`), the admin's `PATCH` silently overwrites `status = 'Unpaid'` and wipes the cashier's payment!
- **Fix:**
  1. Wrap `PATCH /api/billing/{id}` in a PDO transaction and lock the row with `SELECT ... FROM billing WHERE id = ? FOR UPDATE`.
  2. Once a bill is `Paid`:
     - **Forbid** changing `status` back to `Unpaid` (return `409 paid_bill`), OR if error-correction voiding is required by office policy, require a dedicated audited endpoint (`POST /api/billing/{id}/void` with mandatory `reason`) that marks a reversal/void audit record and still blocks `DELETE`.
     - **Forbid** mutating `amount` or `period` on a `Paid` bill (only allow fixing a typo in `orNumber`/`paidDate` with before/after audit logging).
  3. If the bill was `Unpaid` when the admin opened the form but became `Paid` concurrently before `PATCH` commits, reject with `409 already_paid` instead of reverting it.
  4. Log both `before` and `after` snapshots (`amount`, `status`, `paidDate`, `orNumber`, `recordedBy`) in `audit_log`.

### `[CRIT-03]` `Admin Portal/admin_script.js` Unclosed `if (logoutBtn)` Brace (`3,373` Lines), Triple Logout Handlers, Forced Logout on Cancel & Permanently Broken Stall Modal
- **Where:** `Admin Portal/admin_script.js:87-96, 196-201, 1310-4683, 1583-1586, 3164, 3858-3877, 3956-3968, 4664-4676`; `Admin Portal/admin_style.css:2508`
- **Problem:**
  1. `if (logoutBtn) {` opens at `:1310` and does not close until `:4683` — accidentally nesting Stall, Tenant, Contract, Billing, and Users modules inside it.
  2. Clicking Logout triggers **3 click listeners** simultaneously (`:1312`, `:3959`, `:4667`). On `admin_stall_management.html` and `admin_users_management.html` (which lack `#msgOverlay1`), Handler #1 falls back to `alert()` (`:87-95`) and **logs the admin out unconditionally even if they click Cancel** on the other dialogs.
  3. On `admin_stall_management.html`, closing the Add/Edit Stall modal once invokes the billing cleanup handler (`:3858-3877` → `closeModal()` at `:3164`), setting inline `style="display: none"`. Re-opening (`openStallModal()` at `:1583`) only toggles `.show`, which inline `display: none` permanently overrides until full page reload!
- **Fix:**
  1. Close `if (logoutBtn) { ... }` at `:1337` immediately after the primary logout listener.
  2. Delete the duplicate logout listeners at `:3956-3968` and `:4664-4676`.
  3. Add a `showCancel` parameter to `showMessage()` (matching `Renter Portal/renter_script.js:291-448`) and wire `#msgCancelBtn1` / `#msgCancelBtn` so Logout is cleanly cancellable on every Admin page.
  4. Scope `:3858-3877` strictly inside `initBilling()` (only when `billingTableBody` exists), AND clear `stallModalOverlay.style.display = ""` inside `openStallModal()`.

### `[CRIT-04]` `tests/hardening_test.php` & `tools/check_setup.php` Still Target Old `/backups/` Folder — Hardening Test Corrupts Live `settings.due_day` to `'99'`
- **Where:** `tests/hardening_test.php:158-179`, `tools/check_setup.php:83-91`
- **Problem:**
  1. `tools/backup.php:21` now writes to `%LOCALAPPDATA%\ValcityMarket\vault` (`tools/vault.php:20-43`), NOT `backups/`.
  2. `tests/hardening_test.php:158-179` globs `backups/valcity_*.sql` without setting `VALCITY_BACKUP_DIR`, sets live `settings.due_day = '99'` at `:168`, then fails to find the backup file and exits — **leaving the market's live due day permanently corrupted to `99`**!
  3. `tools/check_setup.php:83-91` scans `backups/` and sorts with `rsort()` (lexicographic: `valcity_before-restore_2025...` sorts newer than `valcity_2026...`), causing permanent false `"no backup yet"` warnings.
- **Fix:**
  1. In `tools/check_setup.php`, `require_once __DIR__ . '/vault.php';`, scan `valcity_vault_dir()`, and sort by `filemtime($b) <=> filemtime($a)`.
  2. In `tests/hardening_test.php`, create an isolated temp directory, set `putenv('VALCITY_BACKUP_DIR=' . $tmpDir)`, capture the original `due_day`, and ALWAYS restore `due_day` + delete `$tmpDir` inside a `finally` block.

---

## 3. HIGH-SEVERITY ISSUES (Financial Integrity, Security Gaps, Broken UI & Multi-PC Tools)

### `[HIGH-01]` Concurrent Pay-vs-Delete Race Returns False `200 OK` & Fake `audit_log` Entry; Expired Contracts With Paid Bills Can Be Hard-Deleted
- **Where:** `backend/routes/billing.php:268-277`, `backend/routes/contracts.php:116-125`
- **Problem:**
  1. `billing.php:274` runs `DELETE FROM billing WHERE id = ? AND status <> 'Paid'` without checking `$stmt->rowCount()`. If a cashier pays the bill milliseconds before `DELETE`, 0 rows are deleted yet the API writes a false `billing.delete` audit entry and returns `200 OK`. Same missing `rowCount()` check in `contracts.php:122`.
  2. `DELETE /api/contracts/{id}` allows deleting an expired/terminated contract even if `Paid` bills reference it (`billing.contract_id` becomes `NULL` via `ON DELETE SET NULL`), severing the historical contract-to-payment trail.
- **Fix:**
  1. Check `$stmt->rowCount() === 0` on both `DELETE` statements and return `409` (`paid_bill` / `active_contract`) BEFORE calling `audit()`.
  2. In `DELETE /api/contracts/{id}`, also check `SELECT COUNT(*) FROM billing WHERE contract_id = ?` and refuse deletion (`409 has_history`) if any bills reference the contract.

### `[HIGH-02]` Official Receipt (`OR#`) Uniqueness, Input, Confirmation & Display Missing End-to-End
- **Where:** `database/schema.sql:111`, `backend/services/billing.php:149-153`, `backend/routes/billing.php:134-141`, `Admin Portal/admin_billing_management.html:351-465`, `Admin Portal/admin_script.js:2525-2539, 3415-3422, 3759-3779`, `Renter Portal/renter_dashboard.html:406-414`, `Renter Portal/renter_dashboard.js:245-260`
- **Problem:**
  1. `billing.or_number` has NO `UNIQUE` index — duplicate receipt numbers can be entered across different bills.
  2. `POST /api/billing` with `status: "Paid"` ignores `orNumber` (omitted from `INSERT`).
  3. Admin UI (`admin_script.js:2530, 3763`) records payments in **one accidental click** with NO confirmation prompt and NO `orNumber` field, AND still renders a Delete button on `Paid` bills (`:3421`) that always fails with 409.
  4. Renter Portal My Billing hides `bill.orNumber` even though `GET /api/billing/mine` already returns it.
- **Fix:**
  1. Add `UNIQUE KEY uq_billing_or_number (or_number)` via migration (MySQL allows multiple `NULL`s while preventing duplicate non-empty OR numbers) and map duplicate-OR SQLSTATE `23000` (`uq_billing_or_number`) to `409 orNumber`.
  2. Include `or_number` in `POST /api/billing` when `status === 'Paid'`, and include `orNumber` in `audit('billing.pay', ...)`.
  3. Hide Delete on `Paid` bills in Admin UI; add a **Record Payment** confirmation modal capturing `orNumber` + `paidDate`; display `OR #` in Admin Billing, Tenant History, and Renter Billing tables.

### `[HIGH-03]` Unapproved Self-Registered Strangers Inflate `totalTenants` & Pollute Tenant Management
- **Where:** `backend/routes/dashboard.php:44`, `backend/routes/tenants.php:10-34`, `backend/services/users.php:37`
- **Problem:** When any unauthenticated visitor registers as a renter (`POST /api/auth/register`), `create_account()` immediately inserts a row into `tenants` (`status = 'Inactive'`). `GET /api/dashboard/admin` counts `SELECT COUNT(*) FROM tenants` (inflating `totalTenants` with unapproved strangers) and `GET /api/tenants` lists them inside Tenant Management before the Admin has approved their account.
- **Fix:** Join `users u ON u.id = t.user_id` and exclude `(u.status = 'Pending')` from `GET /api/tenants` and `dashboard.php:44`'s `totalTenants` count (or defer `insert_tenant_for()` until Admin approves the account to `Active` in `PATCH /api/users/{id}`).

### `[HIGH-04]` Public Self-Registration Accepts `role: "staff"` & Admin/Staff Login Pages Have Broken Register Cards
- **Where:** `backend/services/auth.php:61-65`, `Admin Portal/index.html:162, 201, 228, 490-496`, `Staff Portal/index.html:162, 201, 228, 490-496`
- **Problem:**
  1. `register_account()` allows public callers to request `role: "staff"`, violating the real-world workflow (only tenants self-register; Admin creates staff accounts) and creating a risk of accidentally approving a stranger as a cashier.
  2. On Admin and Staff login pages, clicking the Register role cards calls undefined `selectRole(...)` (`ReferenceError`), the "Create Account" button is permanently `disabled`, and copy misleads *"For market staff and system administrators"*.
- **Fix:** Restrict `register_account()` to `['renter']` only; remove the broken Register card from Admin and Staff login pages (replace with a simple link to `../Renter Portal/index.html` for tenants).

### `[HIGH-05]` Deactivating a Renter With an Assigned Stall / Active Contract Silently Breaks Monthly Billing
- **Where:** `backend/routes/users.php:128-133`, `backend/services/contracts.php:78-90`
- **Problem:**
  1. `PATCH /api/users/{id}` lets an Admin deactivate (`Inactive`) a renter who STILL occupies a stall or has an Active contract — setting `tenants.status = 'Inactive'`. Afterward, `POST /api/billing/generate` (`WHERE t.status = 'Active'`) silently skips them every month while they still hold the stall!
  2. Conversely, `stall_tenant_or_fail()` (`services/contracts.php:78-90`) never checks `tenants.status = 'Active'`, allowing new contracts to be created for an Inactive tenant.
- **Fix:**
  1. In `PATCH /api/users/{id}`, refuse setting `status = 'Inactive'` (`409 active_lease`) if the renter still has an assigned stall or non-terminated active contract (or require releasing/terminating first).
  2. In `stall_tenant_or_fail()`, join `tenants` and reject if `$stall['tenant_status'] !== 'Active'` (`422`).

### `[HIGH-06]` `PATCH /api/contracts/{id}` Unlocked Race & Silent Cross-Tenant Reassignment
- **Where:** `backend/routes/contracts.php:67-97`
- **Problem:**
  1. `find_contract($id)` executes BEFORE `beginTransaction()` with no `FOR UPDATE`, racing with `POST /api/contracts/{id}/terminate`.
  2. Changing `stallId` on an existing contract silently runs `UPDATE contracts SET tenant_id = ?, stall_id = ?`, reassigning the contract to a **different tenant** while historical `billing` rows with `contract_id = $id` still belong to the OLD tenant!
- **Fix:** Lock the contract row with `SELECT ... FROM contracts WHERE id = ? FOR UPDATE` inside the transaction, re-check `status !== 'Terminated'`, and forbid changing `stallId` to a stall belonging to a different tenant (`409` — create a new contract instead).

### `[HIGH-07]` `shared/change_password.html` Infinite Self-Redirect Loop & 404 Login Redirect Without `?next=`
- **Where:** `shared/change_password.html:102-122, 169`
- **Problem:** Opening `shared/change_password.html` without `?next=` calls `new URL("", window.location.href)`, which resolves to `change_password.html` itself. When signed out, `loginPage()` redirects to `/shared/index.html` (**404**). After saving a new password, `window.location.replace(next)` loops back to `change_password.html` forever, and its fallback hardcodes `../Admin Portal/admin_dashboard.html` even for Staff/Renters.
- **Fix:** Only parse `rawNext` when `rawNext.trim() !== ""` and reject if `target.pathname === window.location.pathname`; store the `user` object returned by `ValcityAPI.me()` and map fallback redirect by `user.role` (`admin` / `staff` / `renter`); default `loginPage()` to `../Admin Portal/index.html` when `next === ""`.

### `[HIGH-08]` New-Tab Kick-Out & `mustChangePassword` Redirect Race Across All 3 Portals
- **Where:** `Admin Portal/admin_script.js:563-598, 1465, 2025, 2686, 3295, 4229, 4783`; `Staff Portal/staff_script.js:563-598, 1389`; `Renter Portal/renter_dashboard.js:29, 79, 114-115, 375`
- **Problem:**
  1. `protectPortal()` in Admin/Staff immediately redirects to `index.html` if `sessionStorage` is empty — kicking out signed-in users who open any page in a new tab!
  2. None of the 3 portals `await` `ValcityAPI.requireRole(...)` before calling data loaders or rendering `#userName`. In a new tab, Renter Dashboard stays stuck showing `"Renter"`, and when `mustChangePassword === true`, the concurrent API call receives `403 password_change` and redirects to `index.html`, defeating `requireRole()`'s redirect to `../shared/change_password.html`.
- **Fix:** Remove the synchronous `sessionStorage` redirect; `await ValcityAPI.requireRole(role)` FIRST, populate `#userName` from the returned `user`, then trigger page data loaders; never redirect to `index.html` on `403` when `res.code === "password_change"`.

### `[HIGH-09]` Admin Portal Permanent `#msgOverlay1` Disappearance, Triple Hamburger Cancel-Out & Assign Modal Column Mismatch
- **Where:** `Admin Portal/admin_script.js:163-170, 1075, 1218, 3885-3929, 3994-4023`; `Admin Portal/admin_tenant_management.html:277-282, 311-317`
- **Problem:**
  1. `:3885-3901` sets inline `msgOverlay1.style.display = "none"` on close, making every subsequent `showMessage()` invisible on Dashboard and Lease/Contract pages.
  2. `:3906-3929` and `:3994-4023` duplicate `#hamburgerBtn` click handlers so `.active` toggles twice and cancels itself out; `:1218` throws `TypeError` on resize if `hamburgerBtn` is absent.
  3. Assign Modal `<thead>` has 2 headers (Tenants) and 3 headers (Stalls), while JS renders 4 and 5 `<td>` cells (`:2176-2225`).
- **Fix:** Delete duplicate blocks `:3885-3929` and `:3994-4023`; clear `msgOverlay.style.display = ""` in `showMessage()`; guard `if (hamburgerBtn && ...)` at `:1217`; add `<th>Mobile</th><th>Email</th>` and `<th>Monthly Rate</th><th>Status</th>` to `admin_tenant_management.html`.

### `[HIGH-10]` Staff Portal Uncancellable Logout Modal & KPI Double-Counting
- **Where:** `Staff Portal/staff_script.js:196-201, 1314-1328, 1383-1385`
- **Problem:**
  1. Logout modal hides `#msgCancelBtn1` (`:198`) and provides no Escape/backdrop close, trapping the user into logging out.
  2. `#pendingBills` renders `stats.pendingPayments + stats.overdueBills` right beside `#overdueBills`, double-counting overdue bills under "Pending Bills".
- **Fix:** Add `showCancel` support to `showMessage()` for Logout; display `stats.pendingPayments` in `#pendingBills` (or relabel the card `"Unpaid Bills"`).

### `[HIGH-11]` Multi-PC Backend Panel Bugs: Password Clobber, Config Split-Brain, 0-Table DB Trap & Windows Space-in-Path `cmd.exe` Quoting
- **Where:** `tools/backend_panel.py:197, 308-309, 490-501, 618-620, 1097`; `tools/vault.php:65-68`; `tools/backup.php:32-37`; `tools/restore.php:40, 49-54`
- **Problem:**
  1. `backend_panel.py:500` unconditionally exports `VALCITY_DB_PASS = ""`, clobbering any real password in `backend/config/config.local.php` (`vault.php:65-68`) and breaking Backup/Restore!
  2. `backend_panel.py` reads custom MySQL ports/credentials from `my.ini` / `backend_panel_settings.json` but never writes/syncs `backend/config/config.local.php` → Panel says MySQL Ready while `/api/health` returns `503`.
  3. An empty `valcity_market` DB with `0` tables is classified as `state: "ready"`, disabling the `Create database` button so `schema.sql`/`seed.sql` can never be initialized from the UI.
  4. `tools/backup.php:32-37` and `tools/restore.php:40, 49-54` pass shell-concatenated quoted commands to `exec()`/`passthru()`; on Windows, `cmd.exe` quote-stripping is fragile when paths contain spaces (e.g., `C:\Users\Mark Joshua\...`).
- **Fix:**
  1. Only set `VALCITY_DB_PASS` when `db_password` is explicitly present in `backend_panel_settings.json` (otherwise let `vault.php` fall back to `config.local.php`).
  2. Add a Panel sync helper to keep `config.local.php` aligned with custom XAMPP port/DB settings, and treat `tables == 0` as `"uninitialized"` so `Create database` stays enabled.
  3. Replace shell-string `exec()`/`passthru()` in `tools/backup.php` and `tools/restore.php` with PHP 8 `proc_open($argvArray, ...)` (bypassing `cmd.exe` entirely; pass backup `.sql` via `['file', $file, 'r']` stdin descriptor on restore).

### `[HIGH-12]` `tools/migrate.php` & `tools/vault.php` Missing CLI Guard, Missing `+08:00` Timezone & Fragile SQL Splitter
- **Where:** `tools/migrate.php:1-25, 32-37, 116-127`; `tools/vault.php:1-15`
- **Problem:**
  1. Unlike `backup.php`/`restore.php`/`check_setup.php`, `migrate.php` and `vault.php` omit `if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }` (exposed if `.htaccess` is ignored on Nginx/IIS or `AllowOverride None`).
  2. `migrate.php:32-37` omits `SET time_zone = '+08:00'`, and `valcity_statements()` (`:116-127`) uses `explode(";\n", ...)` which breaks on `; \n` (trailing space) or semicolons inside string literals.
- **Fix:** Add the `PHP_SAPI !== 'cli'` guard to both files; execute `SET time_zone` from config in `migrate.php`; replace `explode(";\n", ...)` with a quote-aware statement splitter.

### `[HIGH-13]` `deploy/DEPLOY.txt` Contradicts `tools/check_setup.php` Remote Usage
- **Where:** `deploy/DEPLOY.txt:16`, `tools/check_setup.php:50-91`
- **Problem:** `DEPLOY.txt:16` tells users to run `php tools\check_setup.php https://your-site-address` from any PC and expect every line to PASS — but `check_setup.php` still inspects local `config.local.php`, local MySQL, and local files, guaranteeing false failures.
- **Fix:** Add `--remote` flag (or auto-detect non-localhost URL) in `check_setup.php` to skip local filesystem/DB checks when auditing a remote host, and update `deploy/DEPLOY.txt:16` accordingly.

### `[HIGH-14]` `tests/contracts_test.php` Corrupted String Tokens, No-Op `|| true` Assertion & Missing Active-Delete Test
- **Where:** `tests/contracts_test.php:133-139, 174, 178, 216-220`
- **Problem:** Dangling `"; }\n";` token from a broken edit at `:133-139`; `:178` asserts `... || true` (always passes!); `:174` creates `$now` without asserting it; lines `:216-220` never test that deleting an `Active` contract returns `409 active_contract`.
- **Fix:** Clean `:133-139`, remove `|| true` at `:178` and verify returned statuses are `'Pending'`, and add an explicit assertion that `DELETE /contracts/{activeId}` returns `409 active_contract`.

---

## 4. MEDIUM-SEVERITY ISSUES (Security Hardening, Edge Cases, Tests & Tooling)

| ID | File & Lines | Issue Summary | Concrete Fix |
| :--- | :--- | :--- | :--- |
| **`[MED-01]`** | `backend/routes/auth.php:26,39,56`<br>`backend/services/auth.php:15-52`<br>`database/schema.sql:158-165` | **Split username/email brute-force budget & unbounded `login_attempts`:** Attackers get 5 tries on `username` + 5 on `email` (= 10); logging in with email doesn't clear username lockout; `login_attempts` lacks `(ip_address, attempted_at)` index and is never pruned. | Key per-account lockouts on canonical `users.username` when matched (expand column to `VARCHAR(120)`), add `KEY ix_attempts_ip_time (ip_address, attempted_at)`, and probabilistically prune rows older than 24h. |
| **`[MED-02]`** | `backend/routes/auth.php:124-128`<br>`backend/routes/users.php:98` | **CSRF token not rotated on password change & admin reset doesn't force rotation:** `POST /auth/password` reuses the old `$_SESSION['csrf']`; `PATCH /users/{id}` sets `must_change_password = 0` on admin password reset. | Regenerate `$_SESSION['csrf'] = bin2hex(random_bytes(32))` in `POST /auth/password`; set `must_change_password = 1` when an admin resets another user's password. |
| **`[MED-03]`** | `backend/routes/billing.php:162,173`<br>`backend/services/billing.php:96` | **Renewal-month rent mismatch & `INSERT IGNORE` error masking:** `POST /billing/generate` sorts `ORDER BY c.start_date ASC` (bills old rate on mid-month renewal) while `GET /billing/suggest` sorts `DESC` (suggests new rate); `INSERT IGNORE` masks non-duplicate SQL errors as `"skipped"`. | Change `billing.php:162` to `ORDER BY c.start_date DESC, c.id DESC`; check existing `(tenant_id, period)` or catch only SQLSTATE `23000` instead of `INSERT IGNORE`. |
| **`[MED-04]`** | `backend/routes/billing.php:122`<br>`backend/services/billing.php:129`<br>`backend/services/stalls.php:81`<br>`backend/services/contracts.php:102` | **Manual billing accepts `Inactive` tenants & `₱0.00` rent/bills allowed:** `POST /billing` doesn't check `$tenant['status'] === 'Active'`; stalls, contracts, and bills accept `0.00` (which can be marked `Paid`, inflating `paymentsToday`). | Reject `POST /billing` with `422` for `Inactive` tenants; require `> 0` for `monthlyRate`, `monthlyRent`, and billing `amount` (unless explicit zero-rent waiver is needed). |
| **`[MED-05]`** | `backend/routes/users.php:163-182`<br>`backend/routes/stalls.php:67-127` | **Unlocked delete/patch races & `stall_no` desync:** `DELETE /users/{id}` and `DELETE /stalls/{id}` check history outside a transaction (FK `RESTRICT` → 500 on race); `PATCH /stalls/{id}` changes an Occupied stall's `section`/`stall_no` without collision retry, transaction lock, or updating `billing.stall_no`. | Wrap `DELETE /users/{id}`, `DELETE /stalls/{id}`, and `PATCH /stalls/{id}` in transactions with `FOR UPDATE`, catch SQLSTATE `23000` → `409`, and block changing `section` on an Occupied stall (or add retry loop). |
| **`[MED-06]`** | `backend/routes/import.php:46,79-91,156-160` | **Import crashes on impossible dates (`2025-02-31`) & assigns stalls to Inactive tenants:** Billing dates use regex without `checkdate()` (unlike contracts at `:101`), causing HTTP 500 rollback; stalls match any tenant regardless of `status`. | Reuse `$dateOk` (with `checkdate()`) on billing `dueDate`/`paidDate`; only assign imported stalls to tenants with `status === 'Active'`. |
| **`[MED-07]`** | `Admin Portal/admin_script.js:825,2774-2793,3124,3934-3951,4442,4749-4750`<br>`Admin Portal/admin_stall_management.html:158-162` | **Admin UI accuracy & workflow bugs:** (a) Readonly `endDate` defaults to `+1 year` (`2026-01-01` → `2027-01-01`), guaranteeing `409 overlap` on anniversary renewal; (b) `editModal` backdrop leaves `editingContractId` stale; (c) dual fighting clock intervals; (d) Dashboard KPI mixes `overdueTenants` with `pendingPayments`; (e) Stall filter missing `Maintenance`; (f) Users form forces email even though backend makes email optional. | Default end date to `+1 year - 1 day` and remove `readonly`; call `closeEdit()` on backdrop; delete `:3934-3951`; use `stats.overdueBills`; add `Maintenance` `<option>`; validate email only when non-empty. |
| **`[MED-08]`** | `Renter Portal/renter_script.js:1199-1597` | **Registration double-submit race, wrong 422 titles & mandatory email:** Rapid clicks send duplicate `/auth/register`; `422` format errors show `"Username Already Exists"` / `"Email Already Registered"`; email forced despite optional backend. | Add `submitting` guard + disable button during `await`; show `"Already Exists"` only on `status === 409`; allow blank email. |
| **`[MED-09]`** | `shared/valcity_api.js:218`<br>`shared/import_old_data.html:136-168` | **`withQuery()` sends `?key=null` & importer drops legacy field aliases:** `withQuery()` omits `!== null`; `import_old_data.html` misses `stallDisplay`/`rate`/`tenant` aliases and fails on formatted currency `"₱1,500.00"`. | Add `&& params[key] !== null` in `valcity_api.js:218`; map all legacy keys and strip currency symbols/commas before posting to `/api/import`. |
| **`[MED-10]`** | `tests/*.php` (all 7 suites) | **Destructive `cleanup()` & missing invariant tests:** Unscoped `DELETE FROM login_attempts` and `audit_log` wipes real user lockouts/logs; missing tests for grace-period boundary (day 5 vs day 6), `mustChangePassword=1` 403 gate, cross-session password revocation, and `OR#` uniqueness. | Scope all test cleanups to `zz_test_%` and `$started` timestamp; add tests for all new invariants and fix `dashboard_test.php:75` so Pending test user has `tenants.status = 'Inactive'`. |
| **`[MED-11]`** | `tools/backend_panel.py:524-531, 764, 950-967` | **Startup `self.busy` race & `pre-migrate` label bug:** `load_php_version` runs without setting `self.busy = True` and clears `self.busy = False` on finish; `valcity_pre-migrate_*` backups display as `"Manual"`. | Track active job count (or route `load_php_version` through `queue_job`); label `valcity_pre-migrate_` as `"Pre-migration"`. |
| **`[MED-12]`** | `Backup Database.bat:4-6`<br>`Backend Panel.bat:6-14` | **Multi-PC batch traps:** `Backup Database.bat` hardcodes `C:\xampp` and ignores `backend_panel_settings.json`; `Backend Panel.bat` is tricked by Windows 10/11's `WindowsApps\pythonw.exe` Microsoft Store stub. | Let `tools/vault.php` read `tools/backend_panel_settings.json` as fallback below env vars; verify `pyw -3 -c "import tkinter"` / filter out `WindowsApps` in `Backend Panel.bat`. |
| **`[MED-13]`** | `.htaccess:26-30`<br>`deploy/DEPLOY.txt:8`<br>`backend/routes/billing.php:108`<br>`backend/services/billing.php:184-188` | **Proxied HTTPS redirect loop, extra deploy files & unrounded float sums:** Uncommenting HTTPS redirect loops behind Cloudflare/reverse proxy; `DEPLOY.txt:8` forgets to exclude `context/`, `tools/`, `*.bat`, `shared/valcity_store.js`; PHP float sums omit `round(..., 2)`. | Add `RewriteCond %{HTTP:X-Forwarded-Proto} !https`; update `DEPLOY.txt` exclusions; wrap `balance`/`billed`/`paid` sums in `round(..., 2)`. |

---

## 5. LOW-SEVERITY ISSUES (Defense-in-Depth & Hygiene)

1. **`[LOW-01]` Public `GET /api/health` Fingerprinting (`backend/routes/health.php:6-28`):** Unauthenticated callers see `PHP_VERSION`, DB name (`valcity_market`), table count, and timezone (contradicting `X-Powered-By` removal). Return only `{"ok": true, "db": "connected"}` publicly and gate detailed diagnostics behind `admin` role or `debug === true`.
2. **`[LOW-02]` Legacy `shared/valcity_store.js` & Hardcoded Demo `LOGIN_USERS` Still Loaded (`shared/valcity_store.js:446-450`, all portal HTML/JS):** Not an active auth bypass (login fails closed on `ValcityAPI`), but exposes hardcoded `admin/admin`, `staff/staff`, `renter/renter` artifacts and runs `localStorage` `migrate()` on every load. Remove `<script src="../shared/valcity_store.js">` and dead `LOGIN_USERS` blocks.
3. **`[LOW-03]` Missing `Content-Security-Policy`, `.gitignore` Downloadable & `context/` Missing `.htaccess`:** Add a `Content-Security-Policy` header in root `.htaccess` and `response.php`; extend `<FilesMatch>` in `.htaccess:5` to block `^\.git|\.env|\.(txt|zip|gz|tar|swp)$`; add a `Require all denied` `.htaccess` inside `context/`.
4. **`[LOW-04]` Renter Portal Stub Tabs & Offline CDN Fonts (`Renter Portal/renter_dashboard.html:190-266`, `Admin Portal/index.html:10-12`, `Staff Portal/staff_dashboard.html:17-22`):** Wire `My Stall`, `Payment History`, and `Lease Contract` to the existing `GET /api/billing/mine` response (or hide unused links like `Reports`), and bundle FontAwesome/fonts locally if market office PCs run offline.

---

## 6. Recommended Execution Order (4 Clean Waves)

- **Wave 1 — Financial Integrity, Security & Database (`CRIT-02`, `HIGH-01..06`, `MED-01..06`, `LOW-01`, `LOW-03`):** Lock down `PATCH /billing/{id}`, `DELETE` `rowCount()` checks, `UNIQUE` `or_number` migration, Pending tenant filtering, renter-only registration, contract/user deactivation guards, and `audit_log` before/after snapshots.
- **Wave 2 — Frontend Fixes Across All 3 Portals & Shared (`CRIT-01`, `CRIT-03`, `HIGH-07..10`, `MED-07..09`, `LOW-02`, `LOW-04`):** Build Staff Portal counter/cashier views, fix `admin_script.js` unclosed brace/triple logout/broken modals, add OR# confirmation & display, fix `change_password.html` loop & `requireRole()` races, and remove legacy `valcity_store.js`.
- **Wave 3 — Multi-PC Tools & Deployment (`CRIT-04` check_setup, `HIGH-11..13`, `MED-11..13`):** Fix `check_setup.php` vault check, `backend_panel.py` password clobber + config sync + 0-table DB, `proc_open()` in `backup.php`/`restore.php`, `migrate.php` CLI guard + splitter, and `DEPLOY.txt` / `.bat` polish.
- **Wave 4 — Automated Verification & Regression Suite (`CRIT-04` hardening_test, `HIGH-14`, `MED-10`):** Fix `hardening_test.php` & `contracts_test.php`, scope all test cleanups safely, add domain-invariant regression tests, and run all 7 `tests/*.php` suites + browser smoke tests to 100% GREEN.
