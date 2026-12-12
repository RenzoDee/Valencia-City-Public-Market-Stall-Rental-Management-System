/*
 * Printing for the admin and staff pages: builds a clean sheet in a hidden frame and opens the
 * browser's print window (where "Save as PDF" is also offered). Text is escaped before it goes
 * into the sheet, so nothing from the server can become HTML.
 *
 *   ValcityPrint.contract(contract)   contract = a row from GET /contracts
 */
(function (global) {
    "use strict";

    const MARKET = "Valencia City Public Market";

    function esc(value) {
        return String(value === null || value === undefined ? "" : value).replace(/[&<>"']/g, function (c) {
            return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
        });
    }

    function longDate(iso) {
        if (!iso) return "";
        const d = new Date(String(iso).slice(0, 10) + "T00:00:00");
        return Number.isNaN(d.getTime()) ? String(iso) : d.toLocaleDateString("en-PH", { year: "numeric", month: "long", day: "numeric" });
    }

    function peso(value) {
        return new Intl.NumberFormat("en-PH", { style: "currency", currency: "PHP", minimumFractionDigits: 2 }).format(Number(value) || 0);
    }

    const SHEET_CSS = `
        @page { size: A4; margin: 18mm; }
        * { box-sizing: border-box; }
        body { margin: 0; color: #111; font: 13px/1.55 "Segoe UI", Arial, sans-serif; }
        h1 { margin: 0; font-size: 20px; text-align: center; letter-spacing: 0.04em; text-transform: uppercase; }
        h2 { margin: 2px 0 18px; font-size: 14px; text-align: center; font-weight: 600; color: #444; }
        h3 { margin: 18px 0 6px; font-size: 13px; text-transform: uppercase; letter-spacing: 0.04em; border-bottom: 1px solid #999; padding-bottom: 3px; }
        table.info { width: 100%; border-collapse: collapse; }
        table.info td { padding: 4px 6px; vertical-align: top; }
        table.info td.k { width: 34%; color: #555; }
        ol { margin: 6px 0 0 18px; padding: 0; }
        li { margin-bottom: 5px; }
        .sign { display: flex; gap: 40px; margin-top: 60px; }
        .sign div { flex: 1; text-align: center; border-top: 1px solid #111; padding-top: 4px; font-size: 12px; }
        .foot { margin-top: 28px; color: #666; font-size: 11px; text-align: center; }
    `;

    /** Prints a complete HTML document in a hidden frame. */
    function printHtml(title, body) {
        const frame = document.createElement("iframe");
        frame.setAttribute("aria-hidden", "true");
        frame.style.cssText = "position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden;";
        document.body.appendChild(frame);

        const doc = frame.contentWindow.document;
        doc.open();
        doc.write("<!doctype html><html><head><meta charset=\"utf-8\"><title>" + esc(title) + "</title><style>" + SHEET_CSS + "</style></head><body>" + body + "</body></html>");
        doc.close();

        let done = false;
        function go() {
            if (done) return;
            done = true;
            frame.contentWindow.focus();
            frame.contentWindow.print();
            setTimeout(function () { frame.remove(); }, 60000);
        }
        if (frame.contentWindow.document.readyState === "complete") setTimeout(go, 50);
        frame.onload = go;
        setTimeout(go, 400);
    }

    function row(label, value) {
        return "<tr><td class=\"k\">" + esc(label) + "</td><td>" + esc(value || "—") + "</td></tr>";
    }

    function contract(c) {
        const rent = peso(c.monthlyRent);
        const body = `
            <h1>${esc(MARKET)}</h1>
            <h2>Stall Lease Contract${c.renewedFrom ? " (Renewal of " + esc(c.renewedFrom) + ")" : ""}</h2>
            <table class="info">
                ${row("Contract number", c.code)}
                ${row("Status", c.status)}
                ${row("Start date", longDate(c.startDate))}
                ${row("End date", longDate(c.endDate))}
                ${row("Monthly rental fee", rent)}
            </table>
            <h3>Tenant</h3>
            <table class="info">
                ${row("Name", c.tenantName)}
                ${row("Contact number", c.tenantMobile)}
                ${row("Address", c.tenantAddress)}
                ${row("Business", c.businessName)}
            </table>
            <h3>Stall</h3>
            <table class="info">
                ${row("Stall number", c.stallNo)}
                ${row("Market section", c.section)}
            </table>
            <h3>Terms and conditions</h3>
            <ol>
                <li>The Lessor leases the stall named above to the Tenant for the period stated, for the Tenant's own business only.</li>
                <li>The Tenant shall pay the monthly rental fee of ${esc(rent)} on or before the due date each month and shall receive an official receipt for every payment.</li>
                <li>The Tenant shall keep the stall clean and in good condition and shall follow the market's sanitation, safety and operating rules.</li>
                <li>The Tenant shall not sublease, transfer or lend the stall to another person without the written consent of the market office.</li>
                <li>The Tenant shall report any damage or needed repair to the market office promptly.</li>
                <li>Unpaid rent or a breach of these terms may lead to termination of this contract by the market office.</li>
                <li>This contract may be renewed by agreement before or on its end date, with the rental fee and period stated in the renewal.</li>
            </ol>
            <div class="sign">
                <div>${esc(c.tenantName)}<br>Tenant</div>
                <div>Market Administrator<br>Lessor</div>
            </div>
            <p class="foot">Printed ${esc(longDate(new Date().toISOString()))} · ${esc(c.code)}</p>`;
        printHtml("Contract " + c.code, body);
    }

    /** Official receipt for one paid bill (a row from /billing). */
    function receipt(b) {
        const periodParts = String(b.period || "").split("-");
        const months = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];
        const monthName = periodParts.length === 2 ? months[Number(periodParts[1]) - 1] + " " + periodParts[0] : b.period;
        const body = `
            <h1>${esc(MARKET)}</h1>
            <h2>Official Receipt</h2>
            <table class="info">
                ${row("OR number", b.orNumber)}
                ${row("Payment date", longDate(b.paidDate))}
                ${row("Bill number", b.code)}
            </table>
            <h3>Received from</h3>
            <table class="info">
                ${row("Tenant", b.tenantName)}
                ${row("Stall number", b.stallNo)}
            </table>
            <h3>Payment</h3>
            <table class="info">
                ${row("Payment for", "Stall rental, " + monthName)}
                ${row("Amount paid", peso(b.amount))}
            </table>
            <div class="sign">
                <div>Received by<br>Market Office</div>
            </div>
            <p class="foot">Printed ${esc(longDate(new Date().toISOString()))} · ${esc(b.code)}</p>`;
        printHtml("Receipt " + (b.orNumber || b.code), body);
    }

    /** Prints any report in the shape the reports API returns. Money and dates are formatted here. */
    function report(r) {
        function fmt(v, type) {
            if (v === null || v === undefined || v === "") return "—";
            if (type === "money") return peso(v);
            if (type === "date") return longDate(v);
            if (type === "percent") return Number(v).toLocaleString("en-PH", { maximumFractionDigits: 1 }) + "%";
            if (type === "int" || type === "number") return Number(v).toLocaleString("en-PH");
            return String(v);
        }
        const head = r.columns.map(function (c) { return "<th>" + esc(c.label) + "</th>"; }).join("");
        const rows = r.rows.length === 0
            ? "<tr><td colspan=\"" + r.columns.length + "\" style=\"text-align:center\">Nothing to show for this report.</td></tr>"
            : r.rows.map(function (row) {
                return "<tr>" + r.columns.map(function (c) {
                    const right = c.type === "money" || c.type === "int" || c.type === "percent";
                    return "<td" + (right ? " class=\"r\"" : "") + ">" + esc(fmt(row[c.key], c.type)) + "</td>";
                }).join("") + "</tr>";
            }).join("");
        const summary = r.summary.map(function (s) {
            return "<div class=\"tile\"><span>" + esc(s.label) + "</span><strong>" + esc(fmt(s.value, s.type)) + "</strong></div>";
        }).join("");
        const body = "<style>@page{size:A4 landscape;margin:14mm}table.rep{width:100%;border-collapse:collapse;font-size:11px}" +
            "table.rep th,table.rep td{border:1px solid #bbb;padding:4px 6px;text-align:left;vertical-align:top}" +
            "table.rep th{background:#eee}table.rep td.r{text-align:right}.tiles{display:flex;gap:12px;flex-wrap:wrap;margin:10px 0 14px}" +
            ".tile{border:1px solid #bbb;padding:6px 12px}.tile span{display:block;font-size:11px;color:#555}.tile strong{font-size:15px}</style>" +
            "<h1>" + esc(MARKET) + "</h1><h2>" + esc(r.title) + "</h2><p style=\"text-align:center;margin:-10px 0 10px\">" + esc(r.subtitle) + "</p>" +
            "<div class=\"tiles\">" + summary + "</div><table class=\"rep\"><thead><tr>" + head + "</tr></thead><tbody>" + rows + "</tbody></table>" +
            "<p class=\"foot\">Printed " + esc(longDate(new Date().toISOString())) + "</p>";
        printHtml(r.title, body);
    }

    global.ValcityPrint = { contract: contract, receipt: receipt, report: report, html: printHtml, esc: esc, longDate: longDate, peso: peso, market: MARKET, css: SHEET_CSS };
})(window);
