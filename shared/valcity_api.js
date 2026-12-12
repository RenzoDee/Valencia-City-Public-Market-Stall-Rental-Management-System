/* =====================================================
   VALCITY API CLIENT
   Talks to the PHP backend in /api. Phase B1 covers sign-in,
   sign-out, registration and the signed-in check. Later phases add
   the data calls under the same ValcityAPI name.

   The address of the API is worked out from where this file is
   served, so nothing here is typed per computer or per host.
===================================================== */

(function (global) {
    "use strict";

    const script = document.currentScript;
    const API_BASE = new URL("../api/", script && script.src ? script.src : window.location.href).href;

    const SESSION_KEYS = ["isLoggedIn", "userRole", "username", "fullName", "userId", "tenantId"];
    const CSRF_KEY = "valcity_csrf";

    const PORTAL_HOME = {
        admin: "../Admin Portal/admin_dashboard.html",
        staff: "../Staff Portal/staff_dashboard.html",
        renter: "../Renter Portal/renter_dashboard.html"
    };

    const OFFLINE_MESSAGE =
        "The server did not answer. Start Apache and MySQL (open Backend Panel.bat) and try again.";

    /* ---------- CSRF token (a convenience copy; the server is the judge) ---------- */

    let csrfToken = "";

    try { csrfToken = sessionStorage.getItem(CSRF_KEY) || ""; } catch (error) { csrfToken = ""; }

    function setCsrf(token) {
        csrfToken = token || "";
        try {
            if (csrfToken) sessionStorage.setItem(CSRF_KEY, csrfToken);
            else sessionStorage.removeItem(CSRF_KEY);
        } catch (error) { /* storage blocked: the token stays in memory */ }
    }

    function clearLocalSession() {
        setCsrf("");
        try {
            SESSION_KEYS.forEach(function (key) { sessionStorage.removeItem(key); });
        } catch (error) { /* nothing to clear */ }
    }

    /* ---------- password change pending ---------- */

    let passwordRedirect = false;

    // A request that came back "choose a new password first" sends the person to that page.
    // The page's own error handlers (which would treat any 403 as "signed out" and go to
    // the login page) must not run, so callers get a promise that never settles.
    function sendToPasswordChange() {
        if (!passwordRedirect) {
            passwordRedirect = true;
            window.location.replace("../shared/change_password.html?next=" +
                encodeURIComponent(window.location.href));
        }
        return new Promise(function () {});
    }

    /* ---------- one request ---------- */

    // Resolves with the server's JSON plus { status }. Never rejects.
    function request(method, path, body) {
        const headers = { "Accept": "application/json" };
        const options = { method: method, headers: headers, credentials: "same-origin" };

        if (body !== undefined) {
            headers["Content-Type"] = "application/json";
            options.body = JSON.stringify(body);
        }
        if (method !== "GET" && csrfToken) headers["X-CSRF-Token"] = csrfToken;

        return fetch(API_BASE + path.replace(/^\//, ""), options)
            .then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (json) {
                    json.status = response.status;
                    if (json.ok === undefined) json.ok = response.ok;
                    if (response.status === 403 && json.code === "password_change" && path.indexOf("auth/") !== 0 && portal() !== "") {
                        return sendToPasswordChange();
                    }
                    return json;
                });
            })
            .catch(function () {
                return { ok: false, status: 0, code: "network", message: OFFLINE_MESSAGE };
            });
    }

    // A file upload: the browser sets the multipart Content-Type itself, so none is given here.
    function upload(path, formData) {
        const headers = { "Accept": "application/json" };
        if (csrfToken) headers["X-CSRF-Token"] = csrfToken;
        return fetch(API_BASE + path.replace(/^\//, ""), { method: "POST", headers: headers, credentials: "same-origin", body: formData })
            .then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (json) {
                    json.status = response.status;
                    if (json.ok === undefined) json.ok = response.ok;
                    return json;
                });
            })
            .catch(function () {
                return { ok: false, status: 0, code: "network", message: OFFLINE_MESSAGE };
            });
    }

    /* ---------- which portal is this page in? ---------- */

    function portal() {
        const path = decodeURIComponent(window.location.pathname).toLowerCase();
        if (path.indexOf("/admin portal/") !== -1) return "admin";
        if (path.indexOf("/staff portal/") !== -1) return "staff";
        if (path.indexOf("/renter portal/") !== -1) return "renter";
        return "";
    }

    /* ---------- sign-in ---------- */

    // The answer has the same shape the pages already handle:
    // { ok, code, message, account: { userId, tenantId, username, name, role, redirect } }
    function login(identifier, password) {
        return request("POST", "auth/login", {
            identifier: identifier,
            password: password,
            portal: portal()
        }).then(function (result) {
            if (!result.ok) return result;

            const user = result.data.user;
            setCsrf(result.data.csrfToken);

            let redirect = PORTAL_HOME[user.role] || PORTAL_HOME.renter;
            if (user.mustChangePassword) {
                redirect = "../shared/change_password.html?next=" +
                    encodeURIComponent(new URL(redirect, window.location.href).href);
            }

            return {
                ok: true,
                account: {
                    userId: String(user.id),
                    tenantId: user.tenantId === null ? "" : String(user.tenantId),
                    username: user.username,
                    name: user.fullName,
                    role: user.role,
                    mustChangePassword: user.mustChangePassword,
                    redirect: redirect
                }
            };
        });
    }

    function register(fields) {
        return request("POST", "auth/register", fields);
    }

    /* ---------- who am I ---------- */

    // Resolves with the signed-in user, or null when signed out or the server is unreachable.
    function me() {
        return request("GET", "auth/me").then(function (result) {
            if (!result.ok) return null;
            setCsrf(result.data.csrfToken);
            return result.data.user;
        });
    }

    function changePassword(currentPassword, newPassword) {
        return request("POST", "auth/password", {
            currentPassword: currentPassword,
            newPassword: newPassword
        }).then(function (result) {
            if (result.ok && result.data && result.data.csrfToken) setCsrf(result.data.csrfToken);
            return result;
        });
    }

    /* ---------- sign-out ---------- */

    // Ends the server session, clears what the page kept, then goes to the login page.
    function signOut(loginUrl) {
        const target = loginUrl || "index.html";
        let moved = false;

        function go() {
            if (moved) return;
            moved = true;
            clearLocalSession();
            window.location.replace(target);
        }

        // Never trap the person on the page if the server is slow.
        setTimeout(go, 2500);
        request("POST", "auth/logout", {}).then(go, go);
    }

    /* ---------- page guard ---------- */

    // Hides the page until the server confirms who is signed in. A wrong role,
    // an expired session or an unreachable server sends the person to the login page.
    function requireRole(role, loginUrl) {
        const root = document.documentElement;
        root.style.visibility = "hidden";

        function deny() {
            clearLocalSession();
            window.location.replace(loginUrl || "index.html");
            return null;
        }

        return me().then(function (user) {
            if (!user || user.role !== role) return deny();

            if (user.mustChangePassword) {
                return sendToPasswordChange();
            }

            try {
                sessionStorage.setItem("isLoggedIn", "true");
                sessionStorage.setItem("userRole", user.role);
                sessionStorage.setItem("username", user.username);
                sessionStorage.setItem("fullName", user.fullName);
                sessionStorage.setItem("userId", String(user.id));
                sessionStorage.setItem("tenantId", user.tenantId === null ? "" : String(user.tenantId));
            } catch (error) { /* display copy only */ }

            // A page opened in a new tab has no saved name yet; show the verified one.
            const nameBox = document.getElementById("userName");
            if (nameBox && (user.fullName || user.username)) nameBox.textContent = user.fullName || user.username;

            root.style.visibility = "";
            return user;
        });
    }

    /* ---------- staff and renter accounts (admin only) ---------- */

    // Each call resolves with { ok, data, code, message, status }.
    const users = {
        list: function () { return request("GET", "users"); },
        create: function (fields) { return request("POST", "users", fields); },
        update: function (id, fields) { return request("PATCH", "users/" + encodeURIComponent(id), fields); },
        resetPassword: function (id, password) { return request("POST", "users/" + encodeURIComponent(id) + "/reset-password", password ? { password: password } : {}); },
        remove: function (id) { return request("DELETE", "users/" + encodeURIComponent(id)); }
    };

    /* ---------- stalls and tenants ---------- */

    function withQuery(path, params) {
        const query = new URLSearchParams();
        Object.keys(params || {}).forEach(function (key) {
            if (params[key] !== undefined && params[key] !== null && params[key] !== "") query.set(key, params[key]);
        });
        const text = query.toString();
        return text ? path + "?" + text : path;
    }

    const stalls = {
        list: function (params) { return request("GET", withQuery("stalls", params)); },
        nextNumber: function (section) { return request("GET", withQuery("stalls/next-number", { section: section })); },
        create: function (fields) { return request("POST", "stalls", fields); },
        update: function (id, fields) { return request("PATCH", "stalls/" + encodeURIComponent(id), fields); },
        remove: function (id) { return request("DELETE", "stalls/" + encodeURIComponent(id)); },
        assign: function (id, tenantId) { return request("POST", "stalls/" + encodeURIComponent(id) + "/assign", { tenantId: tenantId }); },
        release: function (id) { return request("POST", "stalls/" + encodeURIComponent(id) + "/release", {}); }
    };

    const tenants = {
        list: function (params) { return request("GET", withQuery("tenants", params)); },
        get: function (id) { return request("GET", "tenants/" + encodeURIComponent(id)); },
        create: function (fields) { return request("POST", "tenants", fields); },
        update: function (id, fields) { return request("PATCH", "tenants/" + encodeURIComponent(id), fields); }
    };

    const contracts = {
        list: function (params) { return request("GET", withQuery("contracts", params)); },
        get: function (id) { return request("GET", "contracts/" + encodeURIComponent(id)); },
        create: function (fields) { return request("POST", "contracts", fields); },
        update: function (id, fields) { return request("PATCH", "contracts/" + encodeURIComponent(id), fields); },
        terminate: function (id) { return request("POST", "contracts/" + encodeURIComponent(id) + "/terminate", {}); },
        // fields (all optional): { startDate, endDate, monthlyRent }; defaults to the next year at the same rent
        renew: function (id, fields) { return request("POST", "contracts/" + encodeURIComponent(id) + "/renew", fields || {}); },
        remove: function (id) { return request("DELETE", "contracts/" + encodeURIComponent(id)); }
    };

    const billing = {
        list: function (params) { return request("GET", withQuery("billing", params)); },
        suggest: function (tenantId, period) { return request("GET", withQuery("billing/suggest", { tenantId: tenantId, period: period })); },
        payments: function (params) { return request("GET", withQuery("billing/payments", params)); },
        tenantHistory: function (tenantId, year) { return request("GET", withQuery("billing/tenant/" + encodeURIComponent(tenantId), { year: year })); },
        mine: function (year) { return request("GET", withQuery("billing/mine", { year: year })); },
        create: function (fields) { return request("POST", "billing", fields); },
        generate: function (period) { return request("POST", "billing/generate", { period: period }); },
        update: function (id, fields) { return request("PATCH", "billing/" + encodeURIComponent(id), fields); },
        pay: function (id, fields) { return request("POST", "billing/" + encodeURIComponent(id) + "/pay", fields || {}); },
        voidPayment: function (id, reason) { return request("POST", "billing/" + encodeURIComponent(id) + "/void", { reason: reason }); },
        remove: function (id) { return request("DELETE", "billing/" + encodeURIComponent(id)); }
    };

    /* ---------- rental applications, maintenance requests, reports ---------- */

    const applications = {
        availableStalls: function (section) { return request("GET", withQuery("stalls/available", { section: section })); },
        mine: function () { return request("GET", "applications/mine"); },
        apply: function (fields) { return request("POST", "applications", fields); },
        cancel: function (id) { return request("POST", "applications/" + encodeURIComponent(id) + "/cancel", {}); },
        list: function (params) { return request("GET", withQuery("applications", params)); },
        verify: function (id, note) { return request("POST", "applications/" + encodeURIComponent(id) + "/verify", { note: note }); },
        approve: function (id, note) { return request("POST", "applications/" + encodeURIComponent(id) + "/approve", { note: note }); },
        reject: function (id, note) { return request("POST", "applications/" + encodeURIComponent(id) + "/reject", { note: note }); },
        get: function (id) { return request("GET", "applications/" + encodeURIComponent(id)); },
        // file: a File from an <input type="file">; type: one of the document keys (cedula, government_id, ...)
        uploadDocument: function (id, type, file) {
            const form = new FormData();
            form.append("type", type);
            form.append("file", file);
            return upload("applications/" + encodeURIComponent(id) + "/documents", form);
        },
        documentUrl: function (id, docId, download) {
            return API_BASE + "applications/" + encodeURIComponent(id) + "/documents/" + encodeURIComponent(docId) + (download ? "?download=1" : "");
        },
        removeDocument: function (id, docId) { return request("DELETE", "applications/" + encodeURIComponent(id) + "/documents/" + encodeURIComponent(docId)); },
        verifyDocument: function (id, docId, verified) { return request("POST", "applications/" + encodeURIComponent(id) + "/documents/" + encodeURIComponent(docId) + "/verify", { verified: verified }); },
        addRemark: function (id, text) { return request("POST", "applications/" + encodeURIComponent(id) + "/remarks", { text: text }); },
        requestDocuments: function (id, documents, note) { return request("POST", "applications/" + encodeURIComponent(id) + "/request-documents", { documents: documents, note: note }); },
        resubmit: function (id) { return request("POST", "applications/" + encodeURIComponent(id) + "/resubmit", {}); }
    };

    const maintenance = {
        mine: function () { return request("GET", "maintenance/mine"); },
        create: function (fields) { return request("POST", "maintenance", fields); },
        cancel: function (id) { return request("POST", "maintenance/" + encodeURIComponent(id) + "/cancel", {}); },
        list: function (params) { return request("GET", withQuery("maintenance", params)); },
        update: function (id, status, note) { return request("PATCH", "maintenance/" + encodeURIComponent(id), { status: status, note: note }); },
        // fields: any of { status, note, assignedTo, cost }
        patch: function (id, fields) { return request("PATCH", "maintenance/" + encodeURIComponent(id), fields); },
        assignees: function () { return request("GET", "maintenance/assignees"); }
    };

    const reports = {
        collections: function (from, to) { return request("GET", withQuery("reports/collections", { from: from, to: to })); },
        overdue: function () { return request("GET", "reports/overdue"); },
        occupancy: function () { return request("GET", "reports/occupancy"); },
        monthly: function (month) { return request("GET", withQuery("reports/monthly", { month: month })); },
        annual: function (year) { return request("GET", withQuery("reports/annual", { year: year })); },
        tenants: function () { return request("GET", "reports/tenants"); },
        applications: function (from, to) { return request("GET", withQuery("reports/applications", { from: from, to: to })); },
        unpaid: function () { return request("GET", "reports/unpaid"); },
        maintenance: function (from, to) { return request("GET", withQuery("reports/maintenance", { from: from, to: to })); },
        requests: function (from, to) { return request("GET", withQuery("reports/requests", { from: from, to: to })); }
    };

    const dashboard = {
        admin: function () { return request("GET", "dashboard/admin"); },
        staff: function () { return request("GET", "dashboard/staff"); }
    };

    // Admin only: bring records saved in a browser by the old version into the database.
    function importOldData(payload) { return request("POST", "import", payload); }

    global.ValcityAPI = {
        base: API_BASE,
        dashboard: dashboard,
        applications: applications,
        maintenance: maintenance,
        reports: reports,
        importOldData: importOldData,
        billing: billing,
        contracts: contracts,
        users: users,
        stalls: stalls,
        tenants: tenants,
        request: request,
        portal: portal,
        login: login,
        register: register,
        me: me,
        changePassword: changePassword,
        signOut: signOut,
        requireRole: requireRole,
        clearLocalSession: clearLocalSession
    };
})(window);
