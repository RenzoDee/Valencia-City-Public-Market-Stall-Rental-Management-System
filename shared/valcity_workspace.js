/*
 * The workspace page shared by the Staff and Admin portals: a search box, a filter and a table
 * for each view. The page sets what it offers before loading this file:
 *
 *   window.VALCITY_WORKSPACE = { role: "staff", views: ["billing", ...], start: "billing" };
 *
 * Staff cashier views (billing, tenants, stalls, contracts) are read-only except "Record Payment",
 * which the server allows for staff. Applications, maintenance and reports come from
 * valcity_ops_views.js. The server decides who may do what; hidden buttons are only courtesy.
 */
(function () {
    "use strict";

    const config = window.VALCITY_WORKSPACE || {};
    const ROLE = config.role || "staff";

    const api = window.ValcityAPI;
    const body = document.getElementById("viewBody");
    if (!api || !body) return;

    const toolbar = document.getElementById("viewToolbar");
    const tableWrap = document.getElementById("viewTableWrap");
    const custom = document.getElementById("viewCustom");
    const head = document.getElementById("viewHead");
    const title = document.getElementById("viewTitle");
    const note = document.getElementById("viewNote");
    const count = document.getElementById("viewCount");
    const search = document.getElementById("viewSearch");
    const filter = document.getElementById("viewFilter");
    const refresh = document.getElementById("viewRefresh");

    const MONTHS = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];

    function peso(value) {
        return "₱" + (Number(value) || 0).toLocaleString("en-PH", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function day(iso) {
        const parts = String(iso || "").split("-");
        if (parts.length !== 3) return "—";
        return MONTHS[Number(parts[1]) - 1] + " " + Number(parts[2]) + ", " + parts[0];
    }

    function month(period) {
        const parts = String(period || "").split("-");
        if (parts.length !== 2) return "—";
        return MONTHS[Number(parts[1]) - 1] + " " + parts[0];
    }

    function text(value) {
        return value === null || value === undefined || value === "" ? "—" : String(value);
    }

    function badge(label) {
        const span = document.createElement("span");
        span.className = "view-badge view-badge-" + String(label).toLowerCase().replace(/[^a-z]/g, "");
        span.textContent = label;
        return span;
    }

    /* ---------- the four views ---------- */

    const VIEWS = {
        billing: {
            title: "Billing & Payments",
            note: "Find a tenant's bill, then press Record Payment when the cash is received. A recorded payment cannot be edited or deleted here; ask the admin to void a mistake.",
            placeholder: "Search tenant, stall or month (e.g. 2026-05)...",
            filters: [["unpaid", "All not paid (incl. overdue)"], ["Overdue", "Overdue"], ["Pending", "Unpaid (not yet due)"], ["Paid", "Paid"], ["all", "All bills"]],
            defaultFilter: "unpaid",
            load: function (q) { return api.billing.list({ q: q }); },
            keep: function (row, f) {
                if (f === "all") return true;
                if (f === "unpaid") return row.status !== "Paid";
                return row.status === f;
            },
            columns: ["Bill", "Tenant", "Stall", "Month", "Due", "Amount", "Status", "OR No.", ""],
            cells: function (row) {
                const action = document.createElement("td");
                if (row.status !== "Paid") {
                    const button = document.createElement("button");
                    button.type = "button";
                    button.className = "view-pay-btn";
                    button.textContent = "Record Payment";
                    button.addEventListener("click", function () { recordPayment(row); });
                    action.appendChild(button);
                } else {
                    action.textContent = day(row.paidDate) + " ";
                    action.title = "Date paid";
                    if (window.ValcityPrint) {
                        const print = document.createElement("button");
                        print.type = "button";
                        print.className = "view-pay-btn";
                        print.textContent = "Print Receipt";
                        print.addEventListener("click", function () { window.ValcityPrint.receipt(row); });
                        action.appendChild(print);
                    }
                }
                return [row.code, row.tenantName, row.stallNo, month(row.period), day(row.dueDate), peso(row.amount), badge(row.status === "Pending" ? "Unpaid" : row.status), text(row.orNumber), action];
            }
        },
        tenants: {
            title: "Tenants",
            note: "Who rents which stall, and what they owe. To change a tenant, ask the admin.",
            placeholder: "Search name, mobile, email or stall...",
            filters: [["all", "All tenants"], ["Active", "Active"], ["Inactive", "Inactive"], ["owing", "Owing money"]],
            defaultFilter: "all",
            load: function (q) { return api.tenants.list({ q: q }); },
            keep: function (row, f) {
                if (f === "all") return true;
                if (f === "owing") return row.owed > 0;
                return row.status === f;
            },
            columns: ["Tenant", "Stall", "Section", "Mobile", "Email", "Owes", "Overdue bills", "Status"],
            cells: function (row) {
                return [row.fullName, text(row.stallNo), text(row.section), text(row.mobile), text(row.email), peso(row.owed), String(row.overdueCount), badge(row.status)];
            }
        },
        stalls: {
            title: "Stalls",
            note: "Which stalls are free and which are taken. Assigning a tenant is done by the admin.",
            placeholder: "Search stall, section or tenant...",
            filters: [["all", "All stalls"], ["Vacant", "Available"], ["Occupied", "Occupied"], ["Maintenance", "Under Maintenance"]],
            defaultFilter: "all",
            load: function (q) { return api.stalls.list({ q: q }); },
            keep: function (row, f) { return f === "all" || row.status === f; },
            columns: ["Stall", "Section", "Location", "Monthly rate", "Status", "Tenant"],
            cells: function (row) {
                const label = row.status === "Vacant" ? "Available" : row.status === "Maintenance" ? "Under Maintenance" : row.status;
                return [row.stallNo, row.section, text(row.location), peso(row.monthlyRate), badge(label), text(row.tenantName)];
            }
        },
        contracts: {
            title: "Contracts",
            note: "Agreed rent and dates for each stall. Contracts are made and ended by the admin.",
            placeholder: "Search contract, tenant or stall...",
            filters: [["all", "All contracts"], ["Active", "Active"], ["Pending", "Pending (not started)"], ["Expired", "Expired"], ["Terminated", "Terminated"]],
            defaultFilter: "Active",
            load: function (q) { return api.contracts.list({ q: q }); },
            keep: function (row, f) { return f === "all" || row.status === f; },
            columns: ["Contract", "Tenant", "Stall", "Monthly rent", "Start", "End", "Status"],
            cells: function (row) {
                return [row.code, row.tenantName, row.stallNo, peso(row.monthlyRent), day(row.startDate), day(row.endDate), badge(row.status)];
            }
        }
    };

    /* ---------- applications, maintenance and reports ---------- */

    if (typeof window.ValcityOpsViews === "function") {
        Object.assign(VIEWS, window.ValcityOpsViews({
            role: ROLE,
            api: api,
            peso: peso,
            day: day,
            month: month,
            text: text,
            badge: badge,
            reload: function () { return load(); }
        }));
    }

    const OFFERED = (config.views || Object.keys(VIEWS)).filter(function (name) { return VIEWS[name]; });
    const START = OFFERED.indexOf(config.start) !== -1 ? config.start : OFFERED[0];

    let viewName = START;
    let rows = [];
    let loadToken = 0;
    let searchTimer = null;

    function currentView() { return VIEWS[viewName]; }

    function say(message) {
        body.replaceChildren();
        const row = document.createElement("tr");
        const cell = document.createElement("td");
        cell.className = "view-empty";
        cell.colSpan = currentView().columns.length;
        cell.textContent = message;
        row.appendChild(cell);
        body.appendChild(row);
    }

    function draw() {
        const view = currentView();
        const shown = rows.filter(function (row) { return view.keep(row, filter.value); });

        body.replaceChildren();
        if (shown.length === 0) {
            say("Nothing to show.");
        }
        shown.forEach(function (row) {
            const tr = document.createElement("tr");
            view.cells(row).forEach(function (value, index) {
                if (value instanceof HTMLTableCellElement) {
                    tr.appendChild(value);
                    return;
                }
                const td = document.createElement("td");
                td.setAttribute("data-label", view.columns[index]);
                if (value instanceof Node) td.appendChild(value);
                else td.textContent = String(value);
                tr.appendChild(td);
            });
            body.appendChild(tr);
        });
        count.textContent = "Showing " + shown.length + " of " + rows.length + " loaded.";
    }

    async function load() {
        const token = ++loadToken;
        const view = currentView();
        say("Loading...");
        count.textContent = "";

        const result = await view.load(search.value.trim());
        if (token !== loadToken) return; // a newer request replaced this one

        if (!result.ok) {
            rows = [];
            say(result.message || "The list could not be loaded.");
            return;
        }
        rows = result.data || [];
        draw();
    }

    function show(name) {
        viewName = OFFERED.indexOf(name) !== -1 ? name : START;
        const view = currentView();
        loadToken++; // an answer still on its way for the previous view must not draw here

        title.textContent = view.title;
        document.title = view.title + " | Valencia City Public Market";
        note.textContent = view.note || "";

        document.querySelectorAll(".side-nav .nav-item").forEach(function (link) {
            link.classList.toggle("active", link.getAttribute("data-view") === viewName);
        });

        // A custom view (reports) draws its own page instead of the search box and table.
        const isCustom = typeof view.custom === "function";
        if (toolbar) toolbar.hidden = isCustom;
        if (tableWrap) tableWrap.hidden = isCustom;
        count.hidden = isCustom;
        if (custom) {
            custom.hidden = !isCustom;
            custom.replaceChildren();
        }
        if (isCustom) {
            view.custom(custom);
            return;
        }

        // Buttons a view adds next to Refresh (for example "Add record").
        if (toolbar) {
            toolbar.querySelectorAll("[data-extra-action]").forEach(function (node) { node.remove(); });
            (view.actions || []).forEach(function (action) {
                const button = document.createElement("button");
                button.type = "button";
                button.className = "view-refresh";
                button.setAttribute("data-extra-action", "1");
                button.textContent = action.label;
                button.addEventListener("click", action.onClick);
                toolbar.appendChild(button);
            });
        }

        search.value = "";
        search.placeholder = view.placeholder;

        filter.replaceChildren();
        view.filters.forEach(function (pair) {
            const option = document.createElement("option");
            option.value = pair[0];
            option.textContent = pair[1];
            filter.appendChild(option);
        });
        filter.value = view.defaultFilter;

        head.replaceChildren();
        const tr = document.createElement("tr");
        view.columns.forEach(function (label) {
            const th = document.createElement("th");
            th.textContent = label;
            tr.appendChild(th);
        });
        head.appendChild(tr);

        document.querySelectorAll(".side-nav .nav-item").forEach(function (link) {
            link.classList.toggle("active", link.getAttribute("data-view") === viewName);
        });

        load();
    }

    /* ---------- recording a payment ---------- */

    function recordPayment(bill) {
        if (!window.ValcityPayDialog) return;
        window.ValcityPayDialog.open(bill, function (updated, result) {
            if (updated) {
                showMessage("Payment recorded",
                    bill.code + " for " + bill.tenantName + " is now Paid" +
                    (updated.orNumber ? " (OR " + updated.orNumber + ")" : "") + ". Press OK to print the receipt.", "success",
                    function () { if (window.ValcityPrint) window.ValcityPrint.receipt(updated); }, true);
            } else if (result && result.code === "already_paid") {
                showMessage("Already paid", "That bill was already paid. The list has been refreshed.", "warning");
            }
            load();
        });
    }

    /* ---------- wiring ---------- */

    search.addEventListener("input", function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(load, 300);
    });
    filter.addEventListener("change", draw);
    refresh.addEventListener("click", load);
    window.addEventListener("hashchange", function () {
        show(window.location.hash.replace("#", ""));
    });

    show(window.location.hash.replace("#", ""));
})();
