/*
 * Record Payment dialog, shared by the Admin Billing and Tenant pages and the Staff cashier page.
 * Recording a payment is a cash record, so it is never one click: the cashier sees whose bill
 * it is and the amount, enters the Official Receipt number and the payment date, and confirms.
 *
 *   ValcityPayDialog.open(bill, onPaid)
 *     bill    { id, code, tenantName, period, amount }  (a bill from the API)
 *     onPaid  called with the updated bill after the server accepts the payment
 */
(function () {
    "use strict";

    const MONTHS = ["January", "February", "March", "April", "May", "June",
        "July", "August", "September", "October", "November", "December"];

    let overlay = null;
    let current = null;
    let busy = false;
    let opener = null;

    function localToday() {
        const now = new Date();
        return now.getFullYear() + "-" +
            String(now.getMonth() + 1).padStart(2, "0") + "-" +
            String(now.getDate()).padStart(2, "0");
    }

    function peso(value) {
        return "₱" + Number(value).toLocaleString("en-PH", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function monthLabel(period) {
        const parts = String(period).split("-");
        return (MONTHS[Number(parts[1]) - 1] || period) + " " + parts[0];
    }

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    const STYLE = `
.pay-dialog-overlay {
    position: fixed;
    inset: 0;
    /* Above every other window, including the tenant billing history (z-index 99999). */
    z-index: 200000;
    display: none;
    align-items: center;
    justify-content: center;
    padding: 16px;
    background: rgba(0, 0, 0, 0.3);
    backdrop-filter: blur(6px);
    -webkit-backdrop-filter: blur(6px);
    overflow: auto;
}

.pay-dialog-overlay.show {
    display: flex;
}

.pay-dialog-card {
    width: min(460px, 100%);
    padding: 22px;
    border-radius: 18px;
    background: #ffffff;
    box-shadow: 0 20px 50px rgba(0, 0, 0, 0.25);
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.pay-dialog-title {
    margin: 0 0 4px;
    font-size: 20px;
    color: #4a3721;
}

.pay-dialog-summary {
    margin: 0;
    font-size: 13px;
    font-weight: 700;
    color: #6e5b45;
}

.pay-dialog-amount {
    margin: 0 0 8px;
    font-size: 22px;
    font-weight: 900;
    color: #1f7a3a;
}

.pay-dialog-card label {
    margin-top: 8px;
    font-size: 12px;
    font-weight: 900;
    color: #6e5b45;
}

.pay-dialog-card input {
    width: 100%;
    height: 44px;
    padding: 0 14px;
    border: 1px solid rgba(0, 0, 0, 0.14);
    border-radius: 12px;
    font: inherit;
    box-sizing: border-box;
}

.pay-dialog-card input:focus {
    outline: none;
    border-color: rgba(230, 138, 33, 0.9);
    box-shadow: 0 0 0 3px rgba(230, 138, 33, 0.2);
}

.pay-dialog-error {
    min-height: 18px;
    margin: 6px 0 0;
    font-size: 12px;
    font-weight: 700;
    color: #b92323;
}

.pay-dialog-note {
    margin: 0 0 6px;
    font-size: 12px;
    line-height: 1.5;
    color: #80684f;
}

.pay-dialog-actions {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}

.pay-dialog-actions button {
    flex: 1 1 140px;
    min-height: 44px;
    border: 0;
    border-radius: 12px;
    font: inherit;
    font-weight: 800;
    cursor: pointer;
}

.pay-dialog-confirm {
    background: #e68a21;
    color: #ffffff;
}

.pay-dialog-confirm:disabled {
    opacity: 0.6;
    cursor: wait;
}

.pay-dialog-cancel {
    background: #f3eee8;
    color: #4a3721;
}
    `;

    function addStyle() {
        if (document.getElementById("payDialogStyle")) return;
        const style = document.createElement("style");
        style.id = "payDialogStyle";
        style.textContent = STYLE;
        document.head.appendChild(style);
    }

    function build() {
        addStyle();
        overlay = el("div", "pay-dialog-overlay");
        overlay.setAttribute("aria-hidden", "true");

        const card = el("div", "pay-dialog-card");
        card.setAttribute("role", "dialog");
        card.setAttribute("aria-modal", "true");
        card.setAttribute("aria-labelledby", "payDialogTitle");

        const title = el("h3", "pay-dialog-title", "Record Payment");
        title.id = "payDialogTitle";

        const summary = el("p", "pay-dialog-summary");
        summary.id = "payDialogSummary";

        const amount = el("p", "pay-dialog-amount");
        amount.id = "payDialogAmount";

        const orLabel = el("label", "", "Official Receipt (OR) number");
        orLabel.htmlFor = "payDialogOr";
        const orInput = el("input");
        orInput.type = "text";
        orInput.id = "payDialogOr";
        orInput.maxLength = 30;
        orInput.autocomplete = "off";
        orInput.placeholder = "e.g. 0012345 (each number can be used once)";

        const dateLabel = el("label", "", "Date paid");
        dateLabel.htmlFor = "payDialogDate";
        const dateInput = el("input");
        dateInput.type = "date";
        dateInput.id = "payDialogDate";

        const error = el("p", "pay-dialog-error");
        error.id = "payDialogError";
        error.setAttribute("role", "alert");

        const note = el("p", "pay-dialog-note",
            "This is a cash record. Once recorded it cannot be deleted; a payment made by mistake can only be voided by an admin, with a reason.");

        const actions = el("div", "pay-dialog-actions");
        const confirm = el("button", "pay-dialog-confirm", "Confirm Payment");
        confirm.type = "button";
        confirm.id = "payDialogConfirm";
        const cancel = el("button", "pay-dialog-cancel", "Cancel");
        cancel.type = "button";
        cancel.id = "payDialogCancel";
        actions.append(confirm, cancel);

        card.append(title, summary, amount, orLabel, orInput, dateLabel, dateInput, error, note, actions);
        overlay.appendChild(card);
        document.body.appendChild(overlay);

        cancel.addEventListener("click", close);
        confirm.addEventListener("click", submit);
        overlay.addEventListener("click", function (event) {
            if (event.target === overlay) close();
        });
        document.addEventListener("keydown", function (event) {
            if (event.key === "Escape" && overlay.classList.contains("show")) close();
        });
        [orInput, dateInput].forEach(function (input) {
            input.addEventListener("keydown", function (event) {
                if (event.key === "Enter") {
                    event.preventDefault();
                    submit();
                }
            });
        });
    }

    function close() {
        if (!overlay || busy) return;
        overlay.classList.remove("show");
        overlay.setAttribute("aria-hidden", "true");
        document.body.classList.remove("modal-open");
        current = null;
        if (opener && document.contains(opener)) opener.focus();
        opener = null;
    }

    function showError(message) {
        document.getElementById("payDialogError").textContent = message || "";
    }

    async function submit() {
        if (!current || busy) return;

        const api = window.ValcityAPI;
        const orInput = document.getElementById("payDialogOr");
        const dateInput = document.getElementById("payDialogDate");
        const confirm = document.getElementById("payDialogConfirm");
        const paidDate = dateInput.value;

        if (!paidDate) {
            showError("Choose the date the payment was received.");
            return;
        }
        if (paidDate > localToday()) {
            showError("The payment date cannot be in the future.");
            return;
        }

        busy = true;
        confirm.disabled = true;
        showError("");

        const fields = { paidDate: paidDate };
        const orNumber = orInput.value.trim();
        if (orNumber) fields.orNumber = orNumber;

        const bill = current.bill;
        const result = await api.billing.pay(bill.id, fields);

        busy = false;
        confirm.disabled = false;

        if (!result.ok) {
            showError(result.message || "The payment could not be recorded.");
            if (result.code === "already_paid" || result.status === 404) {
                // The bill changed under us: let the page reload it.
                const done = current.onPaid;
                close();
                if (done) done(null, result);
            }
            return;
        }

        const done = current.onPaid;
        close();
        if (done) done(result.data, result);
    }

    function open(bill, onPaid) {
        if (!overlay) build();

        opener = document.activeElement;
        current = { bill: bill, onPaid: onPaid };

        document.getElementById("payDialogSummary").textContent =
            bill.code + " · " + bill.tenantName + " · " + monthLabel(bill.period);
        document.getElementById("payDialogAmount").textContent = "Amount received: " + peso(bill.amount);
        document.getElementById("payDialogOr").value = "";
        document.getElementById("payDialogDate").value = localToday();
        document.getElementById("payDialogDate").max = localToday();
        showError("");

        overlay.classList.add("show");
        overlay.setAttribute("aria-hidden", "false");
        document.body.classList.add("modal-open");
        document.getElementById("payDialogOr").focus();
    }

    window.ValcityPayDialog = { open: open };
})();
