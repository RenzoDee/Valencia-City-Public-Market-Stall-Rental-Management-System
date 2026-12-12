/* =========================================================
   VALENCIA CITY PUBLIC MARKET - SHARED DATA LAYER
   File: shared/valcity_store.js

   One place that reads and writes the system's records, so the
   Admin, Staff and Renter portals all see the same data.

   Everything is linked by ID:

     User (staff | renter) --tenantId--> Tenant
     Tenant --> Contract (stall, monthly rent, start / end)
     Tenant --> Billing  (one bill per tenant per month)

   Load it before the portal's own script:
     <script src="../shared/valcity_store.js"></script>

   Then use window.ValcityStore. Every write returns
   { ok: true, ... } or { ok: false, code, message }.
   The message is plain language, safe to show in a modal.

   NOTE: all three portals must be served from the same origin
   (for example one local static server at the project root).
   Opening the files with file:// can give each portal its own
   separate storage in some browsers.
========================================================= */

(function () {
    "use strict";

    const root = typeof window !== "undefined" ? window : globalThis;

    /* =====================================================
       KEYS
       Existing keys are kept so current pages keep working.
    ===================================================== */

    const KEYS = {
        users: "valcity_users_v1",
        tenants: "valcity_tenant_records_v1",
        stalls: "valcity_stall_records_v1",
        contracts: "valcity_lease_contracts_v1",
        billing: "valcity_billing_records_v1",
        settings: "valcity_settings_v1",
        legacyUsers: "registeredUsers"
    };

    const CHANGE_EVENT = "valcity:store-change";

    // Admin is a built-in account. It is never stored or managed here.
    const ROLES = ["staff", "renter"];
    const USER_STATUSES = ["Active", "Inactive", "Pending"];

    const DEFAULT_SETTINGS = {
        dueDay: 1,            // rent is due on this day of each month
        overdueAfterDay: 5    // unpaid after this day counts as overdue
    };

    const MONTH_NAMES = [
        "January", "February", "March", "April", "May", "June",
        "July", "August", "September", "October", "November", "December"
    ];

    /* =====================================================
       RESULTS
    ===================================================== */

    function ok(extra) {
        return Object.assign({ ok: true }, extra || {});
    }

    function fail(code, message) {
        return { ok: false, code: code, message: message };
    }

    /* =====================================================
       SAFE STORAGE
    ===================================================== */

    function read(key, fallback) {
        try {
            const raw = root.localStorage.getItem(key);
            if (raw === null || raw === undefined) return fallback;
            const parsed = JSON.parse(raw);
            return parsed === null ? fallback : parsed;
        } catch (error) {
            console.error("ValcityStore: unable to read " + key, error);
            return fallback;
        }
    }

    function readList(key) {
        const value = read(key, []);
        return Array.isArray(value) ? value : [];
    }

    function emit(key) {
        try {
            root.dispatchEvent(
                new CustomEvent(CHANGE_EVENT, { detail: { key: key } })
            );
        } catch (error) {
            /* No window events available (tests). Safe to ignore. */
        }
    }

    function write(key, value) {
        try {
            root.localStorage.setItem(key, JSON.stringify(value));
        } catch (error) {
            console.error("ValcityStore: unable to save " + key, error);
            return false;
        }
        emit(key);
        return true;
    }

    const SAVE_FAILED = fail(
        "storage",
        "The record could not be saved. Browser storage may be full or turned off."
    );

    /* =====================================================
       IDS, TEXT AND DATES
    ===================================================== */

    function uid(prefix) {
        return prefix + "-" +
            Date.now().toString(36).toUpperCase() +
            Math.random().toString(36).slice(2, 6).toUpperCase();
    }

    function same(a, b) {
        return String(a ?? "") === String(b ?? "");
    }

    function text(value) {
        return String(value ?? "").trim();
    }

    function lower(value) {
        return text(value).toLowerCase();
    }

    // Tests can replace the clock. Pages never need to.
    let clock = function () { return new Date(); };

    function setClock(fn) {
        clock = typeof fn === "function" ? fn : function () { return new Date(); };
    }

    function pad(number) {
        return String(number).padStart(2, "0");
    }

    // Local date, not UTC. toISOString() shifts the day for
    // Philippine time (UTC+8) before 8:00 AM.
    function toISODate(date) {
        return date.getFullYear() + "-" +
            pad(date.getMonth() + 1) + "-" +
            pad(date.getDate());
    }

    function today() {
        return toISODate(clock());
    }

    function currentPeriod() {
        return today().slice(0, 7);
    }

    function isPeriod(value) {
        return /^\d{4}-(0[1-9]|1[0-2])$/.test(String(value));
    }

    function daysInMonth(year, month) {
        return new Date(year, month, 0).getDate();
    }

    // Date inside a period, clamped to the month's length.
    function periodDate(period, day) {
        const year = Number(period.slice(0, 4));
        const month = Number(period.slice(5, 7));
        const safeDay = Math.min(Math.max(1, Number(day) || 1), daysInMonth(year, month));
        return period + "-" + pad(safeDay);
    }

    function periodStart(period) {
        return periodDate(period, 1);
    }

    function periodEnd(period) {
        return periodDate(period, 31);
    }

    function monthLabel(period) {
        if (!isPeriod(period)) return "";
        return MONTH_NAMES[Number(period.slice(5, 7)) - 1] + " " + period.slice(0, 4);
    }

    function shortMonthName(period) {
        return isPeriod(period) ? MONTH_NAMES[Number(period.slice(5, 7)) - 1] : "";
    }

    function addMonths(period, count) {
        const year = Number(period.slice(0, 4));
        const month = Number(period.slice(5, 7)) - 1 + count;
        const date = new Date(year, month, 1);
        return date.getFullYear() + "-" + pad(date.getMonth() + 1);
    }

    function periodsBetween(fromPeriod, toPeriod) {
        const list = [];
        let cursor = fromPeriod;
        let guard = 0;
        while (cursor <= toPeriod && guard < 600) {
            list.push(cursor);
            cursor = addMonths(cursor, 1);
            guard += 1;
        }
        return list;
    }

    function moneyNumber(value) {
        if (typeof value === "number") return value;
        const cleaned = String(value ?? "").replace(/[^0-9.\-]/g, "");
        return cleaned === "" ? NaN : Number(cleaned);
    }

    /* =====================================================
       SETTINGS
    ===================================================== */

    function getSettings() {
        const saved = read(KEYS.settings, {});
        return Object.assign({}, DEFAULT_SETTINGS, saved && typeof saved === "object" ? saved : {});
    }

    function saveSettings(patch) {
        const next = Object.assign(getSettings(), patch || {});
        next.dueDay = Math.min(28, Math.max(1, Math.floor(Number(next.dueDay)) || 1));
        next.overdueAfterDay = Math.min(
            28,
            Math.max(next.dueDay, Math.floor(Number(next.overdueAfterDay)) || next.dueDay)
        );
        return write(KEYS.settings, next) ? ok({ settings: next }) : SAVE_FAILED;
    }

    /* =====================================================
       USERS  (staff and renter only)
    ===================================================== */

    function normalizeRole(value) {
        return lower(value);
    }

    function normalizeStatus(value) {
        const found = USER_STATUSES.find(function (status) {
            return status.toLowerCase() === lower(value);
        });
        return found || "Active";
    }

    function listUsers(filter) {
        const role = filter && filter.role ? normalizeRole(filter.role) : "";
        return readList(KEYS.users).filter(function (user) {
            return !role || normalizeRole(user.role) === role;
        });
    }

    function getUser(id) {
        return readList(KEYS.users).find(function (user) {
            return same(user.id, id);
        }) || null;
    }

    function findUserByLogin(identifier) {
        const key = lower(identifier);
        if (!key) return null;
        return readList(KEYS.users).find(function (user) {
            return lower(user.username) === key || lower(user.email) === key;
        }) || null;
    }

    function usernameTaken(username, exceptId) {
        const key = lower(username);
        return readList(KEYS.users).some(function (user) {
            return !same(user.id, exceptId) && lower(user.username) === key;
        });
    }

    function emailTaken(email, exceptId) {
        const key = lower(email);
        if (!key) return false;
        return readList(KEYS.users).some(function (user) {
            return !same(user.id, exceptId) && lower(user.email) === key;
        });
    }

    function checkRole(role) {
        if (lower(role) === "admin") {
            return fail("role", "Admin accounts are not managed here. Choose Staff or Renter.");
        }
        if (ROLES.indexOf(normalizeRole(role)) === -1) {
            return fail("role", "Choose Staff or Renter as the role.");
        }
        return null;
    }

    function addUser(data) {
        data = data || {};

        const roleProblem = checkRole(data.role);
        if (roleProblem) return roleProblem;

        const fullName = text(data.fullName);
        const username = text(data.username);
        const password = String(data.password ?? "");

        if (!fullName) return fail("fullName", "Enter the user's full name.");
        if (!username) return fail("username", "Enter a username.");
        if (!password) return fail("password", "Enter a password.");
        if (usernameTaken(username) || builtInUsernameTaken(username)) {
            return fail("username", "That username is already taken.");
        }
        if (emailTaken(data.email)) return fail("email", "That email is already used by another account.");

        const user = {
            id: data.id !== undefined && data.id !== "" ? data.id : uid("U"),
            fullName: fullName,
            username: username,
            email: text(data.email),
            mobile: text(data.mobile),
            password: password,
            role: normalizeRole(data.role),
            status: normalizeStatus(data.status),
            tenantId: "",
            createdAt: data.createdAt || clock().toISOString()
        };

        if (user.role === "renter") {
            const tenantResult = ensureTenantForUser(user);
            if (!tenantResult.ok) return tenantResult;
            user.tenantId = tenantResult.tenant.id;
        }

        const users = readList(KEYS.users);
        users.push(user);

        return write(KEYS.users, users) ? ok({ user: user }) : SAVE_FAILED;
    }

    function updateUser(id, patch) {
        patch = patch || {};

        const users = readList(KEYS.users);
        const user = users.find(function (item) { return same(item.id, id); });

        if (!user) return fail("notFound", "That user no longer exists.");

        if (patch.role !== undefined) {
            const roleProblem = checkRole(patch.role);
            if (roleProblem) return roleProblem;
        }

        const nextUsername = patch.username !== undefined ? text(patch.username) : user.username;
        const nextEmail = patch.email !== undefined ? text(patch.email) : user.email;

        if (!nextUsername) return fail("username", "Enter a username.");
        if (usernameTaken(nextUsername, id)) return fail("username", "That username is already taken.");
        if (emailTaken(nextEmail, id)) return fail("email", "That email is already used by another account.");

        if (patch.fullName !== undefined) {
            if (!text(patch.fullName)) return fail("fullName", "Enter the user's full name.");
            user.fullName = text(patch.fullName);
        }

        user.username = nextUsername;
        user.email = nextEmail;

        if (patch.mobile !== undefined) user.mobile = text(patch.mobile);
        if (patch.status !== undefined) user.status = normalizeStatus(patch.status);
        if (patch.role !== undefined) user.role = normalizeRole(patch.role);

        // A blank password on edit means "keep the current one".
        if (patch.password !== undefined && String(patch.password) !== "") {
            user.password = String(patch.password);
        }

        if (user.role === "renter") {
            const tenantResult = ensureTenantForUser(user);
            if (!tenantResult.ok) return tenantResult;
            user.tenantId = tenantResult.tenant.id;
        } else {
            user.tenantId = "";
        }

        return write(KEYS.users, users) ? ok({ user: user }) : SAVE_FAILED;
    }

    // Removes the login only. The tenant record and its billing history
    // stay, because the money records must outlive the account.
    function removeUser(id) {
        const users = readList(KEYS.users);
        const next = users.filter(function (user) { return !same(user.id, id); });

        if (next.length === users.length) return fail("notFound", "That user no longer exists.");

        return write(KEYS.users, next) ? ok() : SAVE_FAILED;
    }

    // Checks a login against stored staff and renter accounts.
    // The built-in admin login is handled by the Admin portal itself.
    function authenticate(identifier, password, role) {
        const user = findUserByLogin(identifier);

        if (!user || String(user.password) !== String(password ?? "")) {
            return fail("credentials", "The username or password is incorrect.");
        }
        if (role && normalizeRole(role) !== normalizeRole(user.role)) {
            return fail("role", "This account belongs to a different portal.");
        }
        if (user.status === "Pending") {
            return fail("pending", "Your account is waiting for approval.");
        }
        if (user.status === "Inactive") {
            return fail("inactive", "This account is inactive. Contact the market office.");
        }

        return ok({ user: user });
    }

    /* =====================================================
       LOGIN
       One sign-in for every portal. It checks the built-in demo
       accounts first, then the stored staff and renter accounts,
       and returns where that role's dashboard lives. The paths
       work from any portal folder because the portals are siblings.
    ===================================================== */

    const PORTAL_HOME = {
        admin: "../Admin Portal/admin_dashboard.html",
        staff: "../Staff Portal/staff_dashboard.html",
        renter: "../Renter Portal/renter_dashboard.html"
    };

    const BUILT_IN_ACCOUNTS = [
        { username: "admin", password: "admin", role: "admin", name: "Admin" },
        { username: "staff", password: "staff", role: "staff", name: "Staff" },
        { username: "renter", password: "renter", role: "renter", name: "Renter" }
    ];

    function builtInUsernameTaken(username) {
        const key = lower(username);
        return BUILT_IN_ACCOUNTS.some(function (account) {
            return account.username === key;
        });
    }

    function login(identifier, password) {
        const key = lower(identifier);
        const pass = String(password ?? "");

        const builtIn = BUILT_IN_ACCOUNTS.find(function (account) {
            return account.username === key && account.password === pass;
        });

        if (builtIn) {
            return ok({
                account: {
                    userId: "",
                    tenantId: "",
                    username: builtIn.username,
                    name: builtIn.name,
                    role: builtIn.role,
                    redirect: PORTAL_HOME[builtIn.role]
                }
            });
        }

        const result = authenticate(identifier, pass);
        if (!result.ok) return result;

        const user = result.user;

        return ok({
            account: {
                userId: user.id,
                tenantId: user.tenantId || "",
                username: user.username,
                name: user.fullName,
                role: user.role,
                redirect: PORTAL_HOME[user.role]
            }
        });
    }

    /* =====================================================
       TENANTS
       Same shape the Tenant Management page already reads:
       { id, name, mobile, email, stall, section, rate, status }
    ===================================================== */

    function listTenants() {
        return readList(KEYS.tenants);
    }

    function getTenant(id) {
        return listTenants().find(function (tenant) {
            return same(tenant.id, id);
        }) || null;
    }

    function tenantName(tenant) {
        return text(tenant && (tenant.name || tenant.fullName));
    }

    function findTenantByName(name) {
        const key = lower(name);
        if (!key) return null;
        return listTenants().find(function (tenant) {
            return lower(tenantName(tenant)) === key;
        }) || null;
    }

    function getTenantByUserId(userId) {
        return listTenants().find(function (tenant) {
            return same(tenant.userId, userId);
        }) || null;
    }

    function ensureTenantForUser(user) {
        const tenants = listTenants();
        let tenant = tenants.find(function (item) {
            return same(item.userId, user.id) || (user.tenantId && same(item.id, user.tenantId));
        });

        if (!tenant) {
            tenant = {
                id: uid("T"),
                userId: user.id,
                name: user.fullName,
                mobile: user.mobile || "",
                email: user.email || "",
                stall: "",
                section: "",
                rate: "",
                status: "Pending",
                createdAt: clock().toISOString()
            };
            tenants.push(tenant);
            if (!write(KEYS.tenants, tenants)) return SAVE_FAILED;
        } else if (!same(tenant.userId, user.id)) {
            tenant.userId = user.id;
            if (!write(KEYS.tenants, tenants)) return SAVE_FAILED;
        }

        return ok({ tenant: tenant });
    }

    function updateTenant(id, patch) {
        const tenants = listTenants();
        const tenant = tenants.find(function (item) { return same(item.id, id); });

        if (!tenant) return fail("notFound", "That tenant no longer exists.");

        Object.assign(tenant, patch || {});
        tenant.id = id;

        return write(KEYS.tenants, tenants) ? ok({ tenant: tenant }) : SAVE_FAILED;
    }

    /* =====================================================
       STALLS
       Stall Management and Tenant Management use different
       field names for the same facts. These readers hide that.
    ===================================================== */

    function listStalls() {
        return readList(KEYS.stalls);
    }

    function stallNumber(stall) {
        return text(stall && (
            stall.stall_number || stall.stallNumber || stall.stallDisplay ||
            stall.stallNo || stall.number
        ));
    }

    function stallRate(stall) {
        const raw = stall && (stall.rental_rate ?? stall.rentalRate ?? stall.rate);
        const value = moneyNumber(raw);
        return Number.isFinite(value) ? value : 0;
    }

    function stallTenantId(stall) {
        return text(stall && (stall.tenantId || stall.tenant_id));
    }

    function stallTenantName(stall) {
        return text(stall && (stall.tenant_name || stall.tenantName || stall.tenant));
    }

    /* =====================================================
       CONTRACTS
    ===================================================== */

    function listContracts() {
        return readList(KEYS.contracts);
    }

    function contractStatus(contract) {
        if (!contract) return "Pending";
        if (contract.status === "Pending") return "Pending";
        if (!contract.startDate || !contract.endDate) return "Pending";

        const now = today();
        if (now < contract.startDate) return "Pending";
        if (now > contract.endDate) return "Expired";
        return "Active";
    }

    function contractsForTenant(tenantId) {
        return listContracts().filter(function (contract) {
            return same(contract.tenantId, tenantId);
        });
    }

    // Old contracts only saved the tenant's name. Link them to a tenant ID
    // so billing can find them. Returns how many were linked.
    function backfillContracts() {
        const contracts = listContracts();
        let changed = 0;

        contracts.forEach(function (contract) {
            if (contract.tenantId) return;
            const tenant = findTenantByName(contract.tenant);
            if (tenant) {
                contract.tenantId = tenant.id;
                changed += 1;
            }
        });

        if (changed) write(KEYS.contracts, contracts);
        return changed;
    }

    // A contract bills a month if it overlaps that month and has dates.
    function contractCoversPeriod(contract, period) {
        if (!contract || contract.status === "Pending") return false;
        if (!contract.startDate || !contract.endDate) return false;
        return contract.startDate <= periodEnd(period) &&
            contract.endDate >= periodStart(period);
    }

    // The monthly rent to suggest for a tenant: the contract that covers
    // the month, then the tenant's saved rate, then the stall's rate.
    function suggestedRent(tenantId, period) {
        const contract = contractsForTenant(tenantId).find(function (item) {
            return !period || contractCoversPeriod(item, period);
        });

        if (contract) {
            const rent = moneyNumber(contract.monthlyRent);
            if (Number.isFinite(rent)) return rent;
        }

        const tenant = getTenant(tenantId);
        if (!tenant) return 0;

        const rate = moneyNumber(tenant.rate);
        if (Number.isFinite(rate) && rate > 0) return rate;

        const stall = listStalls().find(function (item) {
            return stallNumber(item) === text(tenant.stall) ||
                same(stallTenantId(item), tenant.id);
        });

        return stall ? stallRate(stall) : 0;
    }

    /* =====================================================
       BILLING
       { id, tenantId, tenantName, stallNo, period, dueDate,
         amount, status: "Paid" | "Unpaid", paidDate, createdAt }

       Stored status is only Paid or Unpaid. Pending and Overdue
       are worked out from the dates, so they never go stale.
    ===================================================== */

    function listBilling(filter) {
        filter = filter || {};
        return readList(KEYS.billing).filter(function (bill) {
            if (filter.tenantId !== undefined && !same(bill.tenantId, filter.tenantId)) return false;
            if (filter.period && bill.period !== filter.period) return false;
            if (filter.year && String(bill.period).slice(0, 4) !== String(filter.year)) return false;
            if (filter.status && displayStatus(bill) !== filter.status) return false;
            return true;
        }).sort(function (a, b) {
            return String(a.period).localeCompare(String(b.period)) ||
                String(a.id).localeCompare(String(b.id));
        });
    }

    function getBilling(id) {
        return readList(KEYS.billing).find(function (bill) {
            return same(bill.id, id);
        }) || null;
    }

    // Paid, Pending (not yet late) or Overdue.
    function displayStatus(bill) {
        if (!bill) return "Not billed";
        if (bill.status === "Paid") return "Paid";

        const settings = getSettings();
        const lastFreeDay = periodDate(bill.period, settings.overdueAfterDay);
        const cutoff = bill.dueDate && bill.dueDate > lastFreeDay ? bill.dueDate : lastFreeDay;

        return today() > cutoff ? "Overdue" : "Pending";
    }

    function nextBillingId(bills) {
        let highest = 0;
        bills.forEach(function (bill) {
            const match = /^BILL-(\d+)$/.exec(String(bill.id));
            if (match) highest = Math.max(highest, Number(match[1]));
        });
        return "BILL-" + (highest + 1);
    }

    function findBill(tenantId, period) {
        return readList(KEYS.billing).find(function (bill) {
            return same(bill.tenantId, tenantId) && bill.period === period;
        }) || null;
    }

    function addBilling(data) {
        data = data || {};

        const tenant = getTenant(data.tenantId);
        if (!tenant) return fail("tenant", "Choose a tenant for this bill.");

        const period = text(data.period);
        if (!isPeriod(period)) return fail("period", "Choose the billing month.");

        const amount = moneyNumber(data.amount);
        if (!Number.isFinite(amount) || amount < 0) {
            return fail("amount", "Enter a valid billing amount.");
        }

        if (findBill(tenant.id, period)) {
            return fail("duplicate", monthLabel(period) + " is already billed for " + tenantName(tenant) + ".");
        }

        const bills = readList(KEYS.billing);
        const paid = data.status === "Paid";

        const bill = {
            id: data.id || nextBillingId(bills),
            tenantId: tenant.id,
            tenantName: tenantName(tenant),
            stallNo: text(data.stallNo) || text(tenant.stall),
            period: period,
            dueDate: data.dueDate || periodDate(period, getSettings().dueDay),
            amount: amount,
            status: paid ? "Paid" : "Unpaid",
            paidDate: paid ? (data.paidDate || today()) : "",
            createdAt: clock().toISOString()
        };

        bills.push(bill);

        return write(KEYS.billing, bills) ? ok({ bill: bill }) : SAVE_FAILED;
    }

    function updateBilling(id, patch) {
        patch = patch || {};

        const bills = readList(KEYS.billing);
        const bill = bills.find(function (item) { return same(item.id, id); });

        if (!bill) return fail("notFound", "That bill no longer exists.");

        if (patch.period !== undefined && patch.period !== bill.period) {
            if (!isPeriod(patch.period)) return fail("period", "Choose the billing month.");
            if (findBill(bill.tenantId, patch.period)) {
                return fail("duplicate", monthLabel(patch.period) + " is already billed for " + bill.tenantName + ".");
            }
            bill.period = patch.period;
        }

        if (patch.amount !== undefined) {
            const amount = moneyNumber(patch.amount);
            if (!Number.isFinite(amount) || amount < 0) {
                return fail("amount", "Enter a valid billing amount.");
            }
            bill.amount = amount;
        }

        if (patch.dueDate !== undefined) bill.dueDate = patch.dueDate;
        if (patch.stallNo !== undefined) bill.stallNo = text(patch.stallNo);

        if (patch.status !== undefined) {
            bill.status = patch.status === "Paid" ? "Paid" : "Unpaid";
            bill.paidDate = bill.status === "Paid"
                ? (patch.paidDate || bill.paidDate || today())
                : "";
        }

        return write(KEYS.billing, bills) ? ok({ bill: bill }) : SAVE_FAILED;
    }

    function markPaid(id, paidDate) {
        return updateBilling(id, { status: "Paid", paidDate: paidDate || today() });
    }

    function markUnpaid(id) {
        return updateBilling(id, { status: "Unpaid" });
    }

    function removeBilling(id) {
        const bills = readList(KEYS.billing);
        const next = bills.filter(function (bill) { return !same(bill.id, id); });

        if (next.length === bills.length) return fail("notFound", "That bill no longer exists.");

        return write(KEYS.billing, next) ? ok() : SAVE_FAILED;
    }

    // Creates the month's bill for every tenant whose contract covers it.
    // Safe to run again: months that already have a bill are skipped.
    function generateBilling(period) {
        period = period || currentPeriod();

        if (!isPeriod(period)) {
            return fail("period", "Choose the billing month.");
        }

        backfillContracts();

        const bills = readList(KEYS.billing);
        const dueDate = periodDate(period, getSettings().dueDay);
        const result = { created: [], skipped: [], unlinked: [] };

        listContracts().forEach(function (contract) {
            if (!contractCoversPeriod(contract, period)) return;

            const tenant = getTenant(contract.tenantId);

            if (!tenant) {
                result.unlinked.push(contract.code || contract.id);
                return;
            }

            const exists = bills.some(function (bill) {
                return same(bill.tenantId, tenant.id) && bill.period === period;
            });

            if (exists) {
                result.skipped.push(tenantName(tenant));
                return;
            }

            const amount = moneyNumber(contract.monthlyRent);

            bills.push({
                id: nextBillingId(bills),
                tenantId: tenant.id,
                tenantName: tenantName(tenant),
                stallNo: text(contract.stall) || text(tenant.stall),
                period: period,
                dueDate: dueDate,
                amount: Number.isFinite(amount) ? amount : 0,
                status: "Unpaid",
                paidDate: "",
                createdAt: clock().toISOString()
            });

            result.created.push(tenantName(tenant));
        });

        if (result.created.length && !write(KEYS.billing, bills)) return SAVE_FAILED;

        return ok(result);
    }

    // Moves the bills that were typed into the old billing page
    // (name, stall, date, amount, status) into storage. Safe to repeat.
    // rows: [{ id, tenant, stall, date, amount, status }]
    function importLegacyBilling(rows) {
        const bills = readList(KEYS.billing);
        const result = { imported: 0, skipped: 0, unmatched: [] };

        (rows || []).forEach(function (row) {
            const id = text(row.id);
            const period = text(row.date).slice(0, 7);

            if (!isPeriod(period)) {
                result.skipped += 1;
                return;
            }

            const tenant = findTenantByName(row.tenant);
            const amount = moneyNumber(row.amount);

            if (!tenant) {
                result.unmatched.push(text(row.tenant));
                return;
            }

            if (bills.some(function (bill) { return same(bill.tenantId, tenant.id) && bill.period === period; })) {
                result.skipped += 1;
                return;
            }

            const paid = lower(row.status) === "paid";
            const idTaken = bills.some(function (bill) { return same(bill.id, id); });

            // Repeats are caught by tenant + month above. If the old ID is
            // already used by a different bill, give this one a fresh ID.
            bills.push({
                id: id && !idTaken ? id : nextBillingId(bills),
                tenantId: tenant.id,
                tenantName: tenantName(tenant),
                stallNo: text(row.stall) || text(tenant.stall),
                period: period,
                dueDate: periodDate(period, getSettings().dueDay),
                amount: Number.isFinite(amount) ? amount : 0,
                status: paid ? "Paid" : "Unpaid",
                paidDate: paid ? text(row.date) : "",
                createdAt: clock().toISOString()
            });

            result.imported += 1;
        });

        if (result.imported && !write(KEYS.billing, bills)) return SAVE_FAILED;

        return ok(result);
    }

    /* =====================================================
       BILLING VIEWS
    ===================================================== */

    // Twelve months for one tenant, ready to render as a table.
    // Months without a bill come back as status "Not billed".
    function tenantYear(tenantId, year) {
        year = String(year || today().slice(0, 4));

        const bills = listBilling({ tenantId: tenantId, year: year });
        const totals = { billed: 0, paid: 0, balance: 0, overdueCount: 0, unpaidCount: 0 };

        const months = [];

        for (let month = 1; month <= 12; month += 1) {
            const period = year + "-" + pad(month);
            const bill = bills.find(function (item) { return item.period === period; }) || null;
            const status = displayStatus(bill);

            if (bill) {
                totals.billed += bill.amount;
                if (status === "Paid") {
                    totals.paid += bill.amount;
                } else {
                    totals.balance += bill.amount;
                    totals.unpaidCount += 1;
                    if (status === "Overdue") totals.overdueCount += 1;
                }
            }

            months.push({
                period: period,
                label: MONTH_NAMES[month - 1],
                bill: bill,
                status: status
            });
        }

        return { year: year, months: months, totals: totals };
    }

    // Everything a tenant still owes, across all years.
    function tenantBalance(tenantId) {
        return listBilling({ tenantId: tenantId }).reduce(function (sum, bill) {
            return displayStatus(bill) === "Paid" ? sum : sum + bill.amount;
        }, 0);
    }

    // Years that have at least one bill for this tenant, plus this year.
    function tenantYears(tenantId) {
        const years = {};
        years[today().slice(0, 4)] = true;
        listBilling({ tenantId: tenantId }).forEach(function (bill) {
            years[String(bill.period).slice(0, 4)] = true;
        });
        return Object.keys(years).sort().reverse();
    }

    // Numbers for the Admin dashboard cards.
    function dashboardStats(period) {
        period = period || currentPeriod();

        const stalls = listStalls();
        const tenants = listTenants();
        const bills = readList(KEYS.billing);
        const overdueTenants = {};

        const todayISO = today();
        const paidBills = [];

        let pending = 0;
        let revenue = 0;
        let outstanding = 0;
        let paymentsToday = 0;
        let collectionsToday = 0;

        bills.forEach(function (bill) {
            const status = displayStatus(bill);

            if (status === "Pending") pending += 1;
            if (status === "Overdue") overdueTenants[String(bill.tenantId)] = true;
            if (status !== "Paid") outstanding += bill.amount;

            if (status === "Paid") {
                paidBills.push(bill);

                if (String(bill.paidDate).slice(0, 7) === period) revenue += bill.amount;

                if (bill.paidDate === todayISO) {
                    paymentsToday += 1;
                    collectionsToday += bill.amount;
                }
            }
        });

        // Newest payments first; bills paid the same day go latest month first.
        const recentPayments = paidBills
            .slice()
            .sort(function (a, b) {
                const byDate = String(b.paidDate).localeCompare(String(a.paidDate));
                return byDate || String(b.period).localeCompare(String(a.period));
            })
            .slice(0, 5);

        const users = listUsers();

        const occupied = stalls.filter(function (stall) {
            return lower(stall.status) === "occupied";
        }).length;

        return {
            period: period,
            totalStalls: stalls.length,
            occupiedStalls: occupied,
            vacantStalls: stalls.length - occupied,
            totalTenants: tenants.length,
            overdueTenants: Object.keys(overdueTenants).length,
            pendingPayments: pending,
            outstandingAmount: outstanding,
            revenueThisMonth: revenue,
            paymentsToday: paymentsToday,
            collectionsToday: collectionsToday,
            recentPayments: recentPayments,
            systemUsers: users.length,
            pendingApprovals: users.filter(function (user) {
                return lower(user.status) === "pending";
            }).length
        };
    }

    /* =====================================================
       FORMATTING
    ===================================================== */

    function formatPeso(value) {
        const number = Number(value) || 0;
        return "₱" + number.toLocaleString("en-PH", {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    /* =====================================================
       MIGRATION  (safe to run on every page load)
    ===================================================== */

    // The Renter portal's register form saves to "registeredUsers".
    // Copy those accounts into the shared user list, and make sure
    // every renter account has a tenant record.
    function syncLegacyUsers() {
        const legacy = readList(KEYS.legacyUsers);
        const users = readList(KEYS.users);
        let added = 0;

        legacy.forEach(function (old) {
            const role = normalizeRole(old.role);
            if (ROLES.indexOf(role) === -1) return;

            const known = users.some(function (user) {
                return same(user.id, old.id) ||
                    (lower(user.username) && lower(user.username) === lower(old.username));
            });
            if (known) return;

            users.push({
                id: old.id !== undefined && old.id !== "" ? old.id : uid("U"),
                fullName: text(old.fullName || old.name),
                username: text(old.username),
                email: text(old.email),
                mobile: text(old.mobile),
                password: String(old.password ?? ""),
                role: role,
                status: normalizeStatus(old.status),
                tenantId: "",
                createdAt: old.createdAt || clock().toISOString()
            });
            added += 1;
        });

        let linked = 0;

        users.forEach(function (user) {
            if (user.role !== "renter") return;
            const found = ensureTenantForUser(user);
            if (found.ok && !same(user.tenantId, found.tenant.id)) {
                user.tenantId = found.tenant.id;
                linked += 1;
            }
        });

        if (added || linked) write(KEYS.users, users);

        return { added: added, linked: linked };
    }

    // Stall Management lets staff type a tenant's name straight onto a stall.
    // Give each of those people a tenant record (so they can be billed) and
    // link the stall to it by ID. Safe to repeat.
    function syncStallTenants() {
        const stalls = listStalls();
        const tenants = listTenants();
        let created = 0;
        let linked = 0;
        let tenantsChanged = false;
        let stallsChanged = false;

        stalls.forEach(function (stall) {
            if (lower(stall.status) !== "occupied") return;

            const name = stallTenantName(stall);
            const knownId = stallTenantId(stall);

            if (!name && !knownId) return;

            let tenant = knownId
                ? tenants.find(function (item) { return same(item.id, knownId); })
                : null;

            if (!tenant && name) {
                tenant = tenants.find(function (item) {
                    return lower(tenantName(item)) === lower(name);
                });
            }

            if (!tenant) {
                if (!name) return;

                const rate = stallRate(stall);

                tenant = {
                    id: uid("T"),
                    userId: "",
                    name: name,
                    mobile: text(stall.mobile || stall.tenantMobile),
                    email: text(stall.email || stall.tenantEmail),
                    stall: stallNumber(stall),
                    section: text(stall.section || stall.stallSection),
                    rate: rate || "",
                    status: "Occupied",
                    createdAt: clock().toISOString()
                };

                tenants.push(tenant);
                created += 1;
                tenantsChanged = true;
            }

            if (!same(knownId, tenant.id)) {
                stall.tenantId = tenant.id;
                stallsChanged = true;
                linked += 1;
            }

            if (!text(tenant.stall)) {
                tenant.stall = stallNumber(stall);
                tenant.section = tenant.section || text(stall.section || stall.stallSection);
                tenantsChanged = true;
            }
        });

        if (tenantsChanged) write(KEYS.tenants, tenants);
        if (stallsChanged) write(KEYS.stalls, stalls);

        return { created: created, linked: linked };
    }

    function migrate() {
        const users = syncLegacyUsers();
        const stallTenants = syncStallTenants();
        const contracts = backfillContracts();
        return {
            usersAdded: users.added,
            renterLinks: users.linked,
            stallTenantsCreated: stallTenants.created,
            stallsLinked: stallTenants.linked,
            contractsLinked: contracts
        };
    }

    /* =====================================================
       CHANGE LISTENER
       Fires for edits in this tab and in other tabs / portals.
    ===================================================== */

    function onChange(callback) {
        if (typeof callback !== "function" || typeof root.addEventListener !== "function") {
            return function () {};
        }

        function local(event) {
            callback(event.detail && event.detail.key);
        }

        function remote(event) {
            const watched = Object.keys(KEYS).some(function (name) {
                return KEYS[name] === event.key;
            });
            if (watched) callback(event.key);
        }

        root.addEventListener(CHANGE_EVENT, local);
        root.addEventListener("storage", remote);

        return function stop() {
            root.removeEventListener(CHANGE_EVENT, local);
            root.removeEventListener("storage", remote);
        };
    }

    /* =====================================================
       PUBLIC API
    ===================================================== */

    const api = {
        version: "1.0.0",
        KEYS: KEYS,
        ROLES: ROLES,
        USER_STATUSES: USER_STATUSES,

        // settings
        getSettings: getSettings,
        saveSettings: saveSettings,

        // users
        listUsers: listUsers,
        getUser: getUser,
        findUserByLogin: findUserByLogin,
        addUser: addUser,
        updateUser: updateUser,
        removeUser: removeUser,
        authenticate: authenticate,
        login: login,
        PORTAL_HOME: PORTAL_HOME,

        // tenants
        listTenants: listTenants,
        getTenant: getTenant,
        getTenantByUserId: getTenantByUserId,
        findTenantByName: findTenantByName,
        updateTenant: updateTenant,
        tenantName: tenantName,

        // stalls
        listStalls: listStalls,
        stallNumber: stallNumber,
        stallRate: stallRate,
        stallTenantId: stallTenantId,
        stallTenantName: stallTenantName,

        // contracts
        listContracts: listContracts,
        contractStatus: contractStatus,
        contractsForTenant: contractsForTenant,
        backfillContracts: backfillContracts,
        suggestedRent: suggestedRent,

        // billing
        listBilling: listBilling,
        getBilling: getBilling,
        addBilling: addBilling,
        updateBilling: updateBilling,
        markPaid: markPaid,
        markUnpaid: markUnpaid,
        removeBilling: removeBilling,
        generateBilling: generateBilling,
        importLegacyBilling: importLegacyBilling,
        displayStatus: displayStatus,
        tenantYear: tenantYear,
        tenantYears: tenantYears,
        tenantBalance: tenantBalance,
        dashboardStats: dashboardStats,

        // dates and text
        today: today,
        currentPeriod: currentPeriod,
        monthLabel: monthLabel,
        shortMonthName: shortMonthName,
        addMonths: addMonths,
        periodsBetween: periodsBetween,
        toISODate: toISODate,
        formatPeso: formatPeso,

        // housekeeping
        migrate: migrate,
        onChange: onChange,
        setClock: setClock
    };

    root.ValcityStore = api;

    if (typeof module !== "undefined" && module.exports) {
        module.exports = api;
    }

    try {
        migrate();
    } catch (error) {
        console.error("ValcityStore: migration failed", error);
    }
})();
