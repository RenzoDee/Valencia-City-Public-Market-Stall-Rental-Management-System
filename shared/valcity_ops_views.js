/*
 * Rental applications, maintenance requests and reports for the Staff and Admin workspace.
 * Loaded before valcity_workspace.js, which calls ValcityOpsViews(helpers) and adds the
 * three views it returns. Everything is built with textContent (no HTML from data).
 *
 *   Staff:  verify or reject applications, start and resolve maintenance requests, read reports.
 *   Admin:  the same, and also approve an application (which gives the applicant the stall).
 */
(function () {
    "use strict";

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function say(title, message, type) {
        if (typeof window.showMessage === "function") window.showMessage(title, message, type || "warning");
    }

    function confirmBox(title, message, onYes) {
        if (typeof window.showMessage === "function") window.showMessage(title, message, "warning", onYes, true);
        else onYes();
    }

    /* ---------- a small dialog that asks for a written note ---------- */

    const STYLE = `
.ops-dialog-overlay {
    position: fixed; inset: 0; z-index: 200000; display: none; align-items: center; justify-content: center;
    padding: 16px; background: rgba(0, 0, 0, 0.3); backdrop-filter: blur(6px); -webkit-backdrop-filter: blur(6px); overflow: auto;
}
.ops-dialog-overlay.show { display: flex; }
.ops-dialog { width: min(440px, 100%); padding: 22px; border-radius: 16px; background: #ffffff; box-shadow: 0 18px 50px rgba(0, 0, 0, 0.25); }
.ops-dialog h3 { margin: 0 0 6px; color: #3c2f1e; font-size: 18px; }
.ops-dialog p { margin: 0 0 12px; color: #6e5b45; font-size: 13px; line-height: 1.5; }
.ops-dialog label { display: block; margin-bottom: 6px; color: #5a3a13; font-size: 13px; font-weight: 800; }
.ops-dialog textarea { width: 100%; box-sizing: border-box; padding: 10px 12px; border: 1px solid rgba(0, 0, 0, 0.18); border-radius: 10px; font: inherit; font-size: 14px; resize: vertical; }
.ops-dialog textarea:focus-visible { outline: 2px solid #e68a21; outline-offset: 1px; }
.ops-dialog .ops-error { min-height: 18px; margin: 6px 0 0; color: #b92323; font-size: 12px; font-weight: 700; }
.ops-dialog .ops-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 12px; }
.ops-dialog button { padding: 10px 18px; border: 0; border-radius: 10px; font: inherit; font-size: 14px; font-weight: 800; cursor: pointer; }
.ops-dialog .ops-ok { background: #e68a21; color: #ffffff; }
.ops-dialog .ops-ok:disabled { opacity: 0.6; cursor: wait; }
.ops-dialog .ops-cancel { background: #f1e7d8; color: #5a3a13; }
.ops-dialog .ops-field { display: block; width: 100%; box-sizing: border-box; margin-bottom: 10px; padding: 9px 11px; border: 1px solid rgba(0, 0, 0, 0.18); border-radius: 10px; background: #ffffff; font: inherit; font-size: 14px; }
.ops-dialog .ops-field:focus-visible { outline: 2px solid #e68a21; outline-offset: 1px; }
.ops-detail { width: min(860px, 100%); max-height: calc(100vh - 32px); overflow: auto; padding: 22px; border-radius: 16px; background: #ffffff; box-shadow: 0 18px 50px rgba(0, 0, 0, 0.25); }
.ops-detail h3 { margin: 0 0 4px; color: #3c2f1e; font-size: 20px; }
.ops-detail h4 { margin: 18px 0 8px; color: #5a3a13; font-size: 14px; }
.ops-detail .ops-sub { margin: 0 0 6px; color: #6e5b45; font-size: 13px; }
.ops-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 8px 18px; }
.ops-grid div { font-size: 13px; color: #3c2f1e; }
.ops-grid span { display: block; color: #8a7458; font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.03em; }
.ops-table { width: 100%; border-collapse: collapse; font-size: 13px; }
.ops-table th, .ops-table td { padding: 8px 6px; border-bottom: 1px solid rgba(0, 0, 0, 0.08); text-align: left; vertical-align: middle; }
.ops-table th { color: #8a7458; font-size: 11px; text-transform: uppercase; }
.ops-scroll { overflow-x: auto; }
.ops-mini { padding: 5px 10px; border: 0; border-radius: 8px; background: #e68a21; color: #ffffff; font: inherit; font-size: 12px; font-weight: 800; cursor: pointer; }
.ops-mini.plain { background: #f1e7d8; color: #5a3a13; }
.ops-mini + .ops-mini { margin-left: 4px; }
.ops-remark { padding: 8px 10px; margin-bottom: 6px; border-radius: 10px; background: #fbf6ec; font-size: 13px; color: #3c2f1e; }
.ops-remark small { display: block; margin-top: 2px; color: #8a7458; }
.ops-remark.request { background: #fff3df; }
.ops-row { display: flex; gap: 8px; flex-wrap: wrap; align-items: flex-start; }
.ops-row textarea, .ops-row input[type="text"] { flex: 1 1 260px; box-sizing: border-box; padding: 8px 10px; border: 1px solid rgba(0, 0, 0, 0.18); border-radius: 10px; font: inherit; font-size: 13px; }
.ops-checks { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 4px 14px; margin: 6px 0; font-size: 13px; }
.ops-checks label { display: flex; gap: 6px; align-items: center; font-weight: 500; margin: 0; color: #3c2f1e; }
.ops-detail .ops-error { min-height: 18px; margin: 8px 0 0; color: #b92323; font-size: 12px; font-weight: 700; }
.view-badge-incompleterequirements { color: #9a5a00; background: #fff3df; border-color: #f2d6a3; }
`;

    let dialog = null;

    function buildDialog() {
        if (dialog) return dialog;
        const style = document.createElement("style");
        style.textContent = STYLE;
        document.head.appendChild(style);

        const overlay = el("div", "ops-dialog-overlay");
        overlay.setAttribute("aria-hidden", "true");
        const box = el("div", "ops-dialog");
        box.setAttribute("role", "dialog");
        box.setAttribute("aria-modal", "true");
        const heading = el("h3");
        const intro = el("p");
        const label = el("label");
        label.htmlFor = "opsDialogText";
        const area = el("textarea");
        area.id = "opsDialogText";
        area.rows = 3;
        area.maxLength = 255;
        const error = el("p", "ops-error");
        error.setAttribute("role", "alert");
        const actions = el("div", "ops-actions");
        const cancel = el("button", "ops-cancel", "Cancel");
        cancel.type = "button";
        const ok = el("button", "ops-ok", "Confirm");
        ok.type = "button";
        actions.append(cancel, ok);
        box.append(heading, intro, label, area, error, actions);
        overlay.appendChild(box);
        document.body.appendChild(overlay);

        dialog = { overlay: overlay, heading: heading, intro: intro, label: label, area: area, error: error, ok: ok, cancel: cancel, done: null };

        function close(value) {
            overlay.classList.remove("show");
            overlay.setAttribute("aria-hidden", "true");
            const done = dialog.done;
            dialog.done = null;
            if (done) done(value);
        }

        cancel.addEventListener("click", function () { close(null); });
        overlay.addEventListener("mousedown", function (event) { if (event.target === overlay) close(null); });
        document.addEventListener("keydown", function (event) {
            if (event.key === "Escape" && overlay.classList.contains("show")) close(null);
        });
        ok.addEventListener("click", function () {
            const value = area.value.trim();
            if (dialog.required && value.length < 3) {
                error.textContent = "Please write at least 3 characters.";
                area.focus();
                return;
            }
            close(value);
        });
        return dialog;
    }

    /** Resolves with the written text, or null if the person cancelled. */
    function askNote(options) {
        const d = buildDialog();
        d.heading.textContent = options.title;
        d.intro.textContent = options.text || "";
        d.label.textContent = options.label || "Note";
        d.area.value = "";
        d.error.textContent = "";
        d.ok.textContent = options.confirmLabel || "Confirm";
        d.required = !!options.required;
        d.overlay.classList.add("show");
        d.overlay.setAttribute("aria-hidden", "false");
        d.area.focus();
        return new Promise(function (resolve) { d.done = resolve; });
    }

    /* ---------- buttons inside a table cell ---------- */

    function actionCell(buttons) {
        const td = document.createElement("td");
        td.className = "view-actions";
        buttons.forEach(function (b) {
            const button = el("button", "view-pay-btn" + (b.plain ? " view-btn-plain" : ""), b.label);
            button.type = "button";
            button.addEventListener("click", b.onClick);
            td.appendChild(button);
        });
        return td;
    }

    function stamp(value) {
        return value ? String(value).slice(0, 10) : "";
    }

    /* ---------- a small form dialog (several fields) ---------- */

    let formDialog = null;

    /**
     * fields: [{ key, label, type: "text"|"number"|"date"|"textarea"|"select", options: [[value, label]], required, value, max, placeholder }]
     * Resolves with { key: value } or null when cancelled. onSubmit may return an error message to keep it open.
     */
    function askForm(options) {
        if (!formDialog) {
            buildDialog();
            const overlay = el("div", "ops-dialog-overlay");
            overlay.setAttribute("aria-hidden", "true");
            const box = el("form", "ops-dialog");
            box.noValidate = true;
            box.setAttribute("role", "dialog");
            box.setAttribute("aria-modal", "true");
            overlay.appendChild(box);
            document.body.appendChild(overlay);
            formDialog = { overlay: overlay, box: box, done: null };
            overlay.addEventListener("mousedown", function (event) { if (event.target === overlay) finish(null); });
            document.addEventListener("keydown", function (event) {
                if (event.key === "Escape" && overlay.classList.contains("show")) finish(null);
            });
        }
        const d = formDialog;

        function finish(value) {
            d.overlay.classList.remove("show");
            d.overlay.setAttribute("aria-hidden", "true");
            const done = d.done;
            d.done = null;
            if (done) done(value);
        }

        const box = d.box;
        box.textContent = "";
        box.appendChild(el("h3", "", options.title));
        if (options.text) box.appendChild(el("p", "", options.text));

        const inputs = {};
        options.fields.forEach(function (f, index) {
            const id = "opsForm" + index;
            const label = el("label", "", f.label + (f.required ? " *" : ""));
            label.htmlFor = id;
            let input;
            if (f.type === "select") {
                input = el("select");
                (f.options || []).forEach(function (o) {
                    const opt = el("option", "", o[1]);
                    opt.value = o[0];
                    input.appendChild(opt);
                });
            } else if (f.type === "textarea") {
                input = el("textarea");
                input.rows = 3;
                input.maxLength = f.max || 500;
            } else {
                input = el("input");
                input.type = f.type || "text";
                if (f.type === "number") { input.min = "0"; input.step = "0.01"; }
                if (f.type === "date" && f.max) input.max = f.max;
                if (f.type !== "number" && f.type !== "date") input.maxLength = f.max || 255;
            }
            input.id = id;
            if (f.placeholder) input.placeholder = f.placeholder;
            if (f.value !== undefined && f.value !== null) input.value = f.value;
            input.className = "ops-field";
            inputs[f.key] = input;
            box.append(label, input);
        });

        const error = el("p", "ops-error");
        error.setAttribute("role", "alert");
        const actions = el("div", "ops-actions");
        const cancel = el("button", "ops-cancel", "Cancel");
        cancel.type = "button";
        const ok = el("button", "ops-ok", options.confirmLabel || "Save");
        ok.type = "submit";
        actions.append(cancel, ok);
        box.append(error, actions);
        cancel.addEventListener("click", function () { finish(null); });
        box.onsubmit = function (event) {
            event.preventDefault();
            const values = {};
            for (const f of options.fields) {
                const value = inputs[f.key].value.trim();
                if (f.required && value === "") {
                    error.textContent = f.label + " is required.";
                    inputs[f.key].focus();
                    return;
                }
                values[f.key] = value;
            }
            finish(values);
        };

        d.overlay.classList.add("show");
        d.overlay.setAttribute("aria-hidden", "false");
        const first = box.querySelector("input, select, textarea");
        if (first) first.focus();
        return new Promise(function (resolve) { d.done = resolve; });
    }

    window.ValcityOpsViews = function (ctx) {
        const api = ctx.api;
        const admin = ctx.role === "admin";

        async function act(promise, doneTitle, doneText) {
            const result = await promise;
            if (result.ok) {
                say(doneTitle, doneText, "success");
            } else {
                say("Not done", result.message || "The action could not be completed.", "error");
            }
            ctx.reload();
        }

        /* ---------- application detail window ---------- */

        const STATUS_LABEL = { Verified: "Under Review" };

        function statusBadge(status) {
            const span = el("span", "view-badge view-badge-" + String(status).toLowerCase().replace(/[^a-z]/g, ""), STATUS_LABEL[status] || status);
            return span;
        }

        function fmtSize(bytes) {
            return bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + " MB" : Math.max(1, Math.round(bytes / 1024)) + " KB";
        }

        let detail = null;

        function buildDetail() {
            if (detail) return detail;
            const overlay = el("div", "ops-dialog-overlay");
            overlay.setAttribute("aria-hidden", "true");
            const box = el("div", "ops-detail");
            box.setAttribute("role", "dialog");
            box.setAttribute("aria-modal", "true");
            overlay.appendChild(box);
            document.body.appendChild(overlay);
            function close() { overlay.classList.remove("show"); overlay.setAttribute("aria-hidden", "true"); }
            overlay.addEventListener("mousedown", function (event) { if (event.target === overlay) close(); });
            document.addEventListener("keydown", function (event) {
                if (event.key === "Escape" && overlay.classList.contains("show")) close();
            });
            detail = { overlay: overlay, box: box, close: close };
            return detail;
        }

        function field(label, value) {
            const d = el("div");
            d.append(el("span", "", label), document.createTextNode(value === null || value === undefined || value === "" ? "—" : String(value)));
            return d;
        }

        async function showApplication(id) {
            const d = buildDetail();
            const result = await api.applications.get(id);
            if (!result.ok) { say("Not loaded", result.message || "The application could not be loaded.", "error"); return; }
            const app = result.data;
            const open = ["Pending", "Verified", "Incomplete Requirements"].indexOf(app.status) !== -1;
            const box = d.box;
            box.textContent = "";

            const head = el("div", "ops-row");
            head.append(el("h3", "", app.code + " · " + app.tenantName), statusBadge(app.status));
            box.appendChild(head);
            box.appendChild(el("p", "ops-sub", "Applied " + stamp(app.createdAt) + " for stall " + app.stallNo + " (" + app.section + ") at " + ctx.peso(app.monthlyRate) + " a month."));

            box.appendChild(el("h4", "", "Applicant information"));
            const info = el("div", "ops-grid");
            [["Full name", app.tenantName], ["Birthdate", app.birthdate], ["Address", app.address], ["Contact number", app.tenantMobile],
                ["Email", app.tenantEmail], ["Business name", app.businessName], ["Business type", app.businessType]]
                .forEach(function (p) { info.appendChild(field(p[0], p[1])); });
            box.appendChild(info);

            box.appendChild(el("h4", "", "Stall application"));
            const stallInfo = el("div", "ops-grid");
            [["Preferred stall", app.stallNo], ["Preferred section", app.preferredSection || app.section], ["Products to sell", app.productsToSell],
                ["Application date", stamp(app.createdAt)], ["Applicant message", app.message]]
                .forEach(function (p) { stallInfo.appendChild(field(p[0], p[1])); });
            box.appendChild(stallInfo);

            /* documents checklist */
            box.appendChild(el("h4", "", "Required documents"));
            const wrap = el("div", "ops-scroll");
            const table = el("table", "ops-table");
            const thead = el("thead"), hr = el("tr");
            ["Document", "File", "Status", ""].forEach(function (h) { hr.appendChild(el("th", "", h)); });
            thead.appendChild(hr); table.appendChild(thead);
            const tbody = el("tbody");
            app.documentTypes.forEach(function (t) {
                const files = app.documents.filter(function (x) { return x.type === t.type; });
                if (files.length === 0) {
                    const tr = el("tr");
                    tr.append(el("td", "", t.label + (t.required ? " *" : "")), el("td", "", "—"),
                        el("td", "", t.required ? "Missing" : "Not submitted"), el("td"));
                    tbody.appendChild(tr);
                }
                files.forEach(function (file) {
                    const tr = el("tr");
                    const actions = el("td");
                    const view = el("a", "ops-mini", "View");
                    view.href = api.applications.documentUrl(app.id, file.id); view.target = "_blank"; view.rel = "noopener";
                    const dl = el("a", "ops-mini plain", "Download");
                    dl.href = api.applications.documentUrl(app.id, file.id, true);
                    view.style.textDecoration = dl.style.textDecoration = "none";
                    actions.append(view, dl);
                    if (open) {
                        const v = el("button", "ops-mini plain", file.verified ? "Unverify" : "Verify");
                        v.type = "button";
                        v.addEventListener("click", async function () {
                            const r = await api.applications.verifyDocument(app.id, file.id, !file.verified);
                            if (!r.ok) say("Not done", r.message || "Could not update the document.", "error");
                            showApplication(app.id);
                        });
                        actions.appendChild(v);
                    }
                    tr.append(el("td", "", t.label + (t.required ? " *" : "")), el("td", "", file.fileName + " (" + fmtSize(file.size) + ")"),
                        el("td", "", file.verified ? "Verified by " + (file.verifiedBy || "staff") : "Uploaded, not verified"), actions);
                    tbody.appendChild(tr);
                });
            });
            table.appendChild(tbody); wrap.appendChild(table); box.appendChild(wrap);
            box.appendChild(el("p", "ops-sub", "* required. " + (app.missingRequired.length
                ? "Missing required: " + app.missingRequired.map(function (m) { return m.label; }).join(", ") + "."
                : "All required documents are uploaded.")));

            /* remarks history */
            box.appendChild(el("h4", "", "Remarks"));
            if (app.remarks.length === 0) box.appendChild(el("p", "ops-sub", "No remarks yet."));
            app.remarks.forEach(function (r) {
                const item = el("div", "ops-remark" + (r.kind === "Request" ? " request" : ""), (r.kind === "Request" ? "Document request: " : "") + r.text);
                item.appendChild(el("small", "", (r.by || "System") + " · " + String(r.at).slice(0, 16)));
                box.appendChild(item);
            });
            const error = el("p", "ops-error"); error.setAttribute("role", "alert");
            const remarkRow = el("div", "ops-row");
            const remarkText = el("input"); remarkText.type = "text"; remarkText.maxLength = 500; remarkText.placeholder = "Add a remark...";
            const remarkBtn = el("button", "ops-mini", "Add remark"); remarkBtn.type = "button";
            remarkBtn.addEventListener("click", async function () {
                const r = await api.applications.addRemark(app.id, remarkText.value.trim());
                if (!r.ok) { error.textContent = r.message || "The remark could not be added."; return; }
                showApplication(app.id);
            });
            remarkRow.append(remarkText, remarkBtn);
            box.appendChild(remarkRow);

            /* request missing documents */
            if (open) {
                box.appendChild(el("h4", "", "Request missing documents"));
                const checks = el("div", "ops-checks");
                const boxes = [];
                app.documentTypes.forEach(function (t) {
                    const have = app.documents.some(function (x) { return x.type === t.type; });
                    const label = el("label");
                    const cb = el("input"); cb.type = "checkbox"; cb.value = t.type;
                    cb.checked = !have && t.required;
                    boxes.push(cb);
                    label.append(cb, document.createTextNode(t.label));
                    checks.appendChild(label);
                });
                box.appendChild(checks);
                const reqRow = el("div", "ops-row");
                const reqNote = el("input"); reqNote.type = "text"; reqNote.maxLength = 200; reqNote.placeholder = "Note to the applicant (optional)";
                const reqBtn = el("button", "ops-mini", "Send request"); reqBtn.type = "button";
                reqBtn.addEventListener("click", async function () {
                    const chosen = boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; });
                    const r = await api.applications.requestDocuments(app.id, chosen, reqNote.value.trim());
                    if (!r.ok) { error.textContent = r.message || "The request could not be sent."; return; }
                    say("Request sent", "The applicant will see what to submit. The status is now Incomplete Requirements.", "success");
                    showApplication(app.id);
                    ctx.reload();
                });
                reqRow.append(reqNote, reqBtn);
                box.append(reqRow);
            }
            box.appendChild(error);

            const foot = el("div", "ops-actions");
            const closeBtn = el("button", "ops-cancel", "Close"); closeBtn.type = "button";
            closeBtn.addEventListener("click", d.close);
            foot.appendChild(closeBtn);
            box.appendChild(foot);

            d.overlay.classList.add("show");
            d.overlay.setAttribute("aria-hidden", "false");
        }

        /* ---------- applications ---------- */

        const applications = {
            title: "Rental Applications",
            note: admin
                ? "Renters ask for a vacant stall here. Open an application with View to read the details, check the documents, add remarks or ask for missing documents. Staff verify the renter; you approve (which gives them the stall) or reject with a reason. After approving, create the lease contract on the Lease & Contract page."
                : "Renters ask for a vacant stall here. Check the renter's details, then press Verify, or Reject with a reason. The admin gives the final approval.",
            placeholder: "Search application, applicant or stall...",
            filters: [["open", "Open (not yet decided)"], ["Pending", "Pending"], ["Verified", "Under Review"], ["Incomplete Requirements", "Incomplete Requirements"], ["Approved", "Approved"], ["Rejected", "Rejected"], ["Cancelled", "Cancelled"], ["all", "All applications"]],
            defaultFilter: "open",
            load: function (q) { return api.applications.list({ q: q }); },
            keep: function (row, f) {
                if (f === "all") return true;
                if (f === "open") return row.status === "Pending" || row.status === "Verified" || row.status === "Incomplete Requirements";
                return row.status === f;
            },
            columns: ["Application", "Applicant", "Business", "Stall", "Applied", "Status", "Documents", ""],
            cells: function (row) {
                const buttons = [];
                const open = row.status === "Pending" || row.status === "Verified" || row.status === "Incomplete Requirements";
                buttons.push({ label: "View", onClick: function () { showApplication(row.id); } });
                if (row.status === "Pending" || row.status === "Incomplete Requirements") {
                    buttons.push({
                        label: "Verify",
                        onClick: function () {
                            confirmBox("Verify application", "Confirm that you checked " + row.tenantName + "'s details for " + row.code + "?",
                                function () { act(api.applications.verify(row.id), "Verified", row.code + " is now verified."); });
                        }
                    });
                }
                if (admin && open) {
                    buttons.push({
                        label: "Approve",
                        onClick: function () {
                            confirmBox("Approve application",
                                "Give stall " + row.stallNo + " to " + row.tenantName + "? The stall becomes Occupied and other applications for it are rejected.",
                                function () { act(api.applications.approve(row.id), "Approved", row.stallNo + " now belongs to " + row.tenantName + ". Create their lease contract next."); });
                        }
                    });
                }
                if (open) {
                    buttons.push({
                        label: "Reject",
                        plain: true,
                        onClick: async function () {
                            const reason = await askNote({
                                title: "Reject " + row.code,
                                text: row.tenantName + " will see this reason.",
                                label: "Reason", required: true, confirmLabel: "Reject application"
                            });
                            if (reason === null) return;
                            act(api.applications.reject(row.id, reason), "Rejected", row.code + " was rejected.");
                        }
                    });
                }
                const note = row.reviewNote || row.message || "";
                return [row.code, row.tenantName + " · " + ctx.text(row.tenantMobile), ctx.text(row.businessName), row.stallNo + " (" + row.section + ") " + ctx.peso(row.monthlyRate),
                    ctx.day(stamp(row.createdAt)), statusBadge(row.status), row.documentCount + " file" + (row.documentCount === 1 ? "" : "s") + (note ? " · " + note : ""), actionCell(buttons)];
            }
        };

        /* ---------- maintenance ---------- */

        // Shown to people as Pending / Ongoing / Completed.
        const MAINT_LABEL = { Open: "Pending", "In Progress": "Ongoing", Resolved: "Completed" };

        function maintBadge(status) {
            return el("span", "view-badge view-badge-" + String(status).toLowerCase().replace(/[^a-z]/g, ""), MAINT_LABEL[status] || status);
        }

        function money(value) {
            return value === null || value === undefined ? "—" : ctx.peso(value);
        }

        async function staffOptions() {
            const result = await api.maintenance.assignees();
            const list = result.ok ? result.data : [];
            return [["", "Not assigned"]].concat(list.map(function (u) { return [String(u.id), u.fullName + (u.role === "admin" ? " (Admin)" : "")]; }));
        }

        async function addMaintenanceRecord() {
            const [stalls, staff] = await Promise.all([api.stalls.list(), staffOptions()]);
            if (!stalls.ok) { say("Not loaded", stalls.message || "The stalls could not be loaded.", "error"); return; }
            const today = new Date();
            const todayText = today.getFullYear() + "-" + String(today.getMonth() + 1).padStart(2, "0") + "-" + String(today.getDate()).padStart(2, "0");
            const stallOptions = stalls.data.map(function (st) {
                return [String(st.id), st.stallNo + " · " + st.section + (st.tenantName ? " · " + st.tenantName : " · no tenant")];
            });
            const values = await askForm({
                title: "Add maintenance record",
                text: "Record a problem found at a stall. The tenant is filled in from the stall.",
                confirmLabel: "Add record",
                fields: [
                    { key: "stallId", label: "Stall number", type: "select", options: stallOptions, required: true },
                    { key: "category", label: "Category", type: "select", options: ["Plumbing", "Electrical", "Structural", "Cleaning", "Other"].map(function (c) { return [c, c]; }), required: true },
                    { key: "priority", label: "Priority", type: "select", options: [["Normal", "Normal"], ["High", "High"], ["Low", "Low"]], required: true },
                    { key: "description", label: "Problem description", type: "textarea", required: true, max: 500, placeholder: "What is wrong? (at least 10 characters)" },
                    { key: "reportedOn", label: "Date reported", type: "date", value: todayText, max: todayText, required: true },
                    { key: "assignedTo", label: "Assigned staff", type: "select", options: staff },
                    { key: "cost", label: "Maintenance cost (optional)", type: "number", placeholder: "0.00" }
                ]
            });
            if (values === null) return;
            const body = {
                stallId: Number(values.stallId), category: values.category, priority: values.priority, description: values.description,
                reportedOn: values.reportedOn, assignedTo: values.assignedTo === "" ? null : Number(values.assignedTo),
                cost: values.cost === "" ? null : Number(values.cost)
            };
            const result = await api.maintenance.create(body);
            if (result.ok) say("Record added", result.data.code + " was added for stall " + result.data.stallNo + ".", "success");
            else say("Not added", result.message || "The record could not be added.", "error");
            ctx.reload();
        }

        // Maintenance History: every record for one stall, oldest problems included, with the cost total.
        async function stallHistory() {
            const stalls = await api.stalls.list();
            if (!stalls.ok) { say("Not loaded", stalls.message || "The stalls could not be loaded.", "error"); return; }
            const values = await askForm({
                title: "Maintenance history",
                text: "Choose a stall to see every maintenance record it has had.",
                confirmLabel: "Show history",
                fields: [{
                    key: "stallId", label: "Stall number", type: "select", required: true,
                    options: stalls.data.map(function (st) { return [String(st.id), st.stallNo + " · " + st.section]; })
                }]
            });
            if (values === null) return;
            const stall = stalls.data.find(function (st) { return String(st.id) === values.stallId; });
            const result = await api.maintenance.list({ stallId: values.stallId });
            if (!result.ok) { say("Not loaded", result.message || "The history could not be loaded.", "error"); return; }

            const d = buildDetail();
            const box = d.box;
            box.textContent = "";
            let total = 0;
            result.data.forEach(function (r) { if (r.status !== "Cancelled") total += Number(r.cost || 0); });
            box.appendChild(el("h3", "", "Maintenance history · stall " + (stall ? stall.stallNo : "")));
            box.appendChild(el("p", "ops-sub", result.data.length + (result.data.length === 1 ? " record" : " records") + ", total cost " + ctx.peso(total) + "."));
            const wrap = el("div", "ops-scroll");
            const table = el("table", "ops-table");
            const thead = el("thead"), hr = el("tr");
            ["Record", "Date reported", "Problem", "Assigned staff", "Status", "Cost"].forEach(function (h) { hr.appendChild(el("th", "", h)); });
            thead.appendChild(hr);
            table.appendChild(thead);
            const tbody = el("tbody");
            if (result.data.length === 0) {
                const tr = el("tr");
                const td = el("td", "", "This stall has no maintenance records.");
                td.colSpan = 6;
                tr.appendChild(td);
                tbody.appendChild(tr);
            }
            result.data.forEach(function (r) {
                const tr = el("tr");
                tr.append(el("td", "", r.code), el("td", "", ctx.day(stamp(r.reportedOn))), el("td", "", r.category + ": " + r.description),
                    el("td", "", r.assignedTo || "—"), el("td", "", MAINT_LABEL[r.status] || r.status), el("td", "", money(r.cost)));
                tbody.appendChild(tr);
            });
            table.appendChild(tbody);
            wrap.appendChild(table);
            box.appendChild(wrap);
            const close = el("button", "ops-mini plain", "Close");
            close.type = "button";
            close.style.marginTop = "14px";
            close.addEventListener("click", d.close);
            box.appendChild(close);
            d.overlay.classList.add("show");
            d.overlay.setAttribute("aria-hidden", "false");
        }

        const maintenance = {
            title: "Maintenance",
            note: "Maintenance records for the market stalls. Add a record for any stall, assign a staff member, and press Start work (Ongoing) and then Complete when it is fixed. Every record stays here as the maintenance history; search by stall number to see one stall's history.",
            placeholder: "Search record, tenant, stall, category or staff...",
            filters: [["unfinished", "Unfinished (Pending and Ongoing)"], ["Open", "Pending"], ["In Progress", "Ongoing"], ["Resolved", "Completed"], ["Cancelled", "Cancelled"], ["all", "All records (history)"]],
            defaultFilter: "unfinished",
            actions: [{ label: "Add Record", onClick: addMaintenanceRecord }, { label: "Maintenance History", onClick: stallHistory }],
            load: function (q) { return api.maintenance.list({ q: q }); },
            keep: function (row, f) {
                if (f === "all") return true;
                if (f === "unfinished") return row.status === "Open" || row.status === "In Progress";
                return row.status === f;
            },
            columns: ["Record", "Stall", "Tenant", "Problem", "Priority", "Date reported", "Assigned staff", "Cost", "Status", "Note", ""],
            cells: function (row) {
                const buttons = [];
                const unfinished = row.status === "Open" || row.status === "In Progress";
                if (row.status === "Open") {
                    buttons.push({
                        label: "Start work",
                        onClick: async function () {
                            const note = await askNote({
                                title: "Start work on " + row.code,
                                text: "Optional: tell the renter who is handling it or when.",
                                label: "Note (optional)", required: false, confirmLabel: "Start work"
                            });
                            if (note === null) return;
                            act(api.maintenance.update(row.id, "In Progress", note), "Ongoing", row.code + " is now ongoing.");
                        }
                    });
                }
                if (unfinished) {
                    buttons.push({
                        label: "Complete",
                        onClick: async function () {
                            const values = await askForm({
                                title: "Complete " + row.code,
                                text: "Describe what was done. The renter will see the note.",
                                confirmLabel: "Mark completed",
                                fields: [
                                    { key: "note", label: "What was done", type: "textarea", required: true, max: 255 },
                                    { key: "cost", label: "Maintenance cost (optional)", type: "number", value: row.cost === null ? "" : row.cost, placeholder: "0.00" }
                                ]
                            });
                            if (values === null) return;
                            if (values.note.length < 3) { say("Note too short", "Please write at least 3 characters.", "warning"); return; }
                            const fields = { status: "Resolved", note: values.note };
                            if (values.cost !== "") fields.cost = Number(values.cost);
                            act(api.maintenance.patch(row.id, fields), "Completed", row.code + " is completed.");
                        }
                    });
                }
                if (row.status !== "Cancelled") {
                    buttons.push({
                        label: "Assign / cost",
                        plain: true,
                        onClick: async function () {
                            const staff = await staffOptions();
                            const values = await askForm({
                                title: "Assigned staff and cost for " + row.code,
                                confirmLabel: "Save",
                                fields: [
                                    { key: "assignedTo", label: "Assigned staff", type: "select", options: staff, value: row.assignedToId === null ? "" : String(row.assignedToId) },
                                    { key: "cost", label: "Maintenance cost", type: "number", value: row.cost === null ? "" : row.cost, placeholder: "0.00" }
                                ]
                            });
                            if (values === null) return;
                            act(api.maintenance.patch(row.id, {
                                assignedTo: values.assignedTo === "" ? null : Number(values.assignedTo),
                                cost: values.cost === "" ? null : Number(values.cost)
                            }), "Saved", row.code + " was updated.");
                        }
                    });
                }
                return [row.code, row.stallNo + " (" + row.section + ")", ctx.text(row.tenantName), row.category + ": " + row.description, row.priority,
                    ctx.day(stamp(row.reportedOn)), ctx.text(row.assignedTo), money(row.cost), maintBadge(row.status), ctx.text(row.staffNote), actionCell(buttons)];
            }
        };

        /* ---------- reports ---------- */

        const REPORTS = [
            { key: "monthly", label: "Monthly collection", input: "month" },
            { key: "annual", label: "Annual collection", input: "year" },
            { key: "occupancy", label: "Stall occupancy", input: "none" },
            { key: "tenants", label: "Tenants", input: "none" },
            { key: "applications", label: "Applications", input: "dates" },
            { key: "unpaid", label: "Unpaid billing", input: "none" },
            { key: "overdue", label: "Overdue payments", input: "none" },
            { key: "collections", label: "Payment history (payments received)", input: "dates" },
            { key: "maintenance", label: "Maintenance", input: "dates" },
            { key: "requests", label: "Applications and maintenance summary", input: "dates" }
        ];

        function formatValue(value, type) {
            if (value === null || value === undefined || value === "") return "—";
            if (type === "money") return ctx.peso(value);
            if (type === "date") return ctx.day(value);
            if (type === "percent") return Number(value).toLocaleString("en-PH", { maximumFractionDigits: 1 }) + "%";
            if (type === "int" || type === "number") return Number(value).toLocaleString("en-PH");
            return String(value);
        }

        function csvCell(value) {
            let text = value === null || value === undefined ? "" : String(value);
            // A cell that starts with = + - @ could run as a formula in Excel: keep it plain text.
            if (/^[=+\-@\t\r]/.test(text)) text = "'" + text;
            return '"' + text.replace(/"/g, '""') + '"';
        }

        function downloadCsv(report) {
            const lines = [report.columns.map(function (c) { return csvCell(c.label); }).join(",")];
            report.rows.forEach(function (row) {
                lines.push(report.columns.map(function (c) { return csvCell(row[c.key]); }).join(","));
            });
            lines.push("");
            report.summary.forEach(function (s) { lines.push(csvCell(s.label) + "," + csvCell(s.value)); });
            const blob = new Blob(["\uFEFF" + lines.join("\r\n")], { type: "text/csv;charset=utf-8" });
            const link = document.createElement("a");
            link.href = URL.createObjectURL(blob);
            link.download = "valcity-" + report.slug + "-" + new Date().toISOString().slice(0, 10) + ".csv";
            document.body.appendChild(link);
            link.click();
            link.remove();
            setTimeout(function () { URL.revokeObjectURL(link.href); }, 2000);
        }

        function localDate(offsetDays) {
            const d = new Date();
            d.setDate(d.getDate() + (offsetDays || 0));
            return d.getFullYear() + "-" + String(d.getMonth() + 1).padStart(2, "0") + "-" + String(d.getDate()).padStart(2, "0");
        }

        function reportsPage(container) {
            const bar = el("div", "view-toolbar report-controls");
            const select = el("select", "view-filter");
            select.setAttribute("aria-label", "Report");
            REPORTS.forEach(function (r) {
                const option = el("option", "", r.label);
                option.value = r.key;
                select.appendChild(option);
            });
            const first = new Date();
            const from = el("input", "view-filter report-date");
            from.type = "date";
            from.value = first.getFullYear() + "-" + String(first.getMonth() + 1).padStart(2, "0") + "-01";
            from.setAttribute("aria-label", "From date");
            const to = el("input", "view-filter report-date");
            to.type = "date";
            to.value = localDate(0);
            to.setAttribute("aria-label", "To date");
            const monthInput = el("input", "view-filter report-date");
            monthInput.type = "month";
            monthInput.value = from.value.slice(0, 7);
            monthInput.setAttribute("aria-label", "Month");
            const yearInput = el("input", "view-filter report-date");
            yearInput.type = "number";
            yearInput.min = "2000";
            yearInput.max = "2100";
            yearInput.value = String(first.getFullYear());
            yearInput.setAttribute("aria-label", "Year");
            const run = el("button", "view-refresh", "Show report");
            run.type = "button";
            const csv = el("button", "view-refresh view-btn-plain", "Export CSV");
            csv.type = "button";
            csv.disabled = true;
            const print = el("button", "view-refresh view-btn-plain", "Print");
            print.type = "button";
            print.disabled = true;
            bar.append(select, from, to, monthInput, yearInput, run, csv, print);

            const out = el("div", "report-output");
            container.append(bar, out);

            let current = null;
            let token = 0;

            function syncDates() {
                const kind = REPORTS.find(function (r) { return r.key === select.value; }).input;
                from.hidden = kind !== "dates";
                to.hidden = kind !== "dates";
                monthInput.hidden = kind !== "month";
                yearInput.hidden = kind !== "year";
            }

            function message(text) {
                out.replaceChildren(el("p", "view-note", text));
            }

            function draw(report) {
                out.replaceChildren();
                const head = el("div", "report-head");
                head.append(el("h3", "report-title", report.title), el("p", "view-note", report.subtitle + ". Printed from the Valencia City Public Market system."));
                out.appendChild(head);

                const tiles = el("div", "report-tiles");
                report.summary.forEach(function (s) {
                    const tile = el("div", "report-tile");
                    tile.append(el("span", "report-tile-label", s.label), el("strong", "report-tile-value", formatValue(s.value, s.type)));
                    tiles.appendChild(tile);
                });
                out.appendChild(tiles);

                const wrap = el("div", "view-table-wrap");
                const table = el("table", "view-table");
                const thead = el("thead");
                const hr = el("tr");
                report.columns.forEach(function (c) { hr.appendChild(el("th", "", c.label)); });
                thead.appendChild(hr);
                const tbody = el("tbody");
                if (report.rows.length === 0) {
                    const tr = el("tr");
                    const td = el("td", "view-empty", "Nothing to show for this report.");
                    td.colSpan = report.columns.length;
                    tr.appendChild(td);
                    tbody.appendChild(tr);
                }
                report.rows.forEach(function (row) {
                    const tr = el("tr");
                    report.columns.forEach(function (c) {
                        const td = el("td", c.type === "money" || c.type === "int" || c.type === "percent" ? "report-num" : "", formatValue(row[c.key], c.type));
                        td.setAttribute("data-label", c.label);
                        tr.appendChild(td);
                    });
                    tbody.appendChild(tr);
                });
                table.append(thead, tbody);
                wrap.appendChild(table);
                out.appendChild(wrap);
            }

            async function runReport() {
                const mine = ++token;
                const key = select.value;
                message("Loading...");
                csv.disabled = true;
                print.disabled = true;

                let result;
                const kind = REPORTS.find(function (r) { return r.key === key; }).input;
                if (kind === "dates") result = await api.reports[key](from.value, to.value);
                else if (kind === "month") result = await api.reports[key](monthInput.value);
                else if (kind === "year") result = await api.reports[key](yearInput.value);
                else result = await api.reports[key]();
                if (mine !== token) return;

                if (!result.ok) {
                    current = null;
                    message(result.message || "The report could not be loaded.");
                    return;
                }
                current = result.data;
                current.slug = key;
                draw(current);
                csv.disabled = false;
                print.disabled = false;
            }

            select.addEventListener("change", function () { syncDates(); runReport(); });
            run.addEventListener("click", runReport);
            csv.addEventListener("click", function () { if (current) downloadCsv(current); });
            print.addEventListener("click", function () {
                if (!current) return;
                if (window.ValcityPrint) window.ValcityPrint.report(current);
                else window.print();
            });
            syncDates();
            runReport();
        }

        const reports = {
            title: "Reports",
            note: "Choose a report, then print it (choose Save as PDF in the print window for a PDF) or export it to a spreadsheet (CSV). Reports only read the records; they never change them.",
            custom: reportsPage
        };

        return { applications: applications, maintenance: maintenance, reports: reports };
    };
})();
