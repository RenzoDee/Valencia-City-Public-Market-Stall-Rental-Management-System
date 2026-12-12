/*
 * A small window for the admin pages: ask for several fields, or show some content.
 *
 *   ValcityForm.ask({ title, text, confirmLabel, fields: [{ key, label, type, options, required, value, max, placeholder }] })
 *       type: "text" | "number" | "date" | "email" | "textarea" | "select"; options for select: [[value, label], ...]
 *       Resolves with { key: value } (all strings, trimmed) or null when cancelled.
 *   ValcityForm.show({ title, build(container), closeLabel })
 *       Opens a window; build(container) fills it with DOM nodes. Resolves when it is closed.
 *
 * Everything is built with textContent, so text from the server can never become HTML.
 */
(function (global) {
    "use strict";

    const STYLE = `
.vf-overlay { position: fixed; inset: 0; z-index: 90000; display: none; align-items: center; justify-content: center; padding: 16px; background: rgba(0,0,0,0.3); backdrop-filter: blur(6px); -webkit-backdrop-filter: blur(6px); overflow: auto; }
.vf-overlay.show { display: flex; }
.vf-box { width: min(520px, 100%); max-height: calc(100vh - 32px); overflow: auto; padding: 22px; border-radius: 16px; background: #ffffff; box-shadow: 0 18px 50px rgba(0,0,0,0.25); box-sizing: border-box; }
.vf-box.wide { width: min(880px, 100%); }
.vf-box h3 { margin: 0 0 6px; color: #3c2f1e; font-size: 18px; }
.vf-box p.vf-text { margin: 0 0 12px; color: #6e5b45; font-size: 13px; line-height: 1.5; }
.vf-box label { display: block; margin: 0 0 6px; color: #5a3a13; font-size: 13px; font-weight: 800; }
.vf-field { display: block; width: 100%; box-sizing: border-box; margin-bottom: 10px; padding: 9px 11px; border: 1px solid rgba(0,0,0,0.18); border-radius: 10px; background: #ffffff; font: inherit; font-size: 14px; }
.vf-field:focus-visible { outline: 2px solid #e68a21; outline-offset: 1px; }
.vf-error { min-height: 18px; margin: 4px 0 0; color: #b92323; font-size: 12px; font-weight: 700; }
.vf-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 12px; flex-wrap: wrap; }
.vf-btn { padding: 10px 18px; border: 0; border-radius: 10px; font: inherit; font-size: 14px; font-weight: 800; cursor: pointer; background: #e68a21; color: #ffffff; }
.vf-btn.plain { background: #f1e7d8; color: #5a3a13; }
.vf-btn.small { padding: 6px 12px; font-size: 12px; }
.vf-btn:disabled { opacity: 0.6; cursor: wait; }
.vf-table-wrap { overflow-x: auto; }
.vf-table { width: 100%; border-collapse: collapse; font-size: 13px; }
.vf-table th, .vf-table td { padding: 8px 6px; border-bottom: 1px solid rgba(0,0,0,0.08); text-align: left; vertical-align: middle; }
.vf-table th { color: #8a7458; font-size: 11px; text-transform: uppercase; }
.vf-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 10px 18px; margin-bottom: 8px; }
.vf-grid div { font-size: 14px; color: #3c2f1e; word-break: break-word; }
.vf-grid span { display: block; color: #8a7458; font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.03em; }
`;

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    let styled = false;

    function addStyle() {
        if (styled) return;
        styled = true;
        const style = document.createElement("style");
        style.textContent = STYLE;
        document.head.appendChild(style);
    }

    function openWindow(wide) {
        addStyle();
        const overlay = el("div", "vf-overlay");
        const box = el("div", "vf-box" + (wide ? " wide" : ""));
        box.setAttribute("role", "dialog");
        box.setAttribute("aria-modal", "true");
        overlay.appendChild(box);
        document.body.appendChild(overlay);
        overlay.classList.add("show");

        let closed = false;
        let onClose = null;
        const state = {
            overlay: overlay,
            box: box,
            close: function (value) {
                if (closed) return;
                closed = true;
                document.removeEventListener("keydown", onKey);
                overlay.remove();
                if (onClose) onClose(value);
            },
            whenClosed: new Promise(function (resolve) { onClose = resolve; })
        };
        function onKey(event) { if (event.key === "Escape") state.close(null); }
        document.addEventListener("keydown", onKey);
        overlay.addEventListener("mousedown", function (event) { if (event.target === overlay) state.close(null); });
        return state;
    }

    function ask(options) {
        const w = openWindow(false);
        const form = el("form");
        form.noValidate = true;
        w.box.appendChild(form);
        form.appendChild(el("h3", "", options.title));
        if (options.text) form.appendChild(el("p", "vf-text", options.text));

        const inputs = {};
        options.fields.forEach(function (f, index) {
            const id = "vf" + Date.now() + "_" + index;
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
            input.className = "vf-field";
            if (f.placeholder) input.placeholder = f.placeholder;
            if (f.value !== undefined && f.value !== null) input.value = f.value;
            inputs[f.key] = input;
            form.append(label, input);
        });

        const error = el("p", "vf-error");
        error.setAttribute("role", "alert");
        const actions = el("div", "vf-actions");
        const cancel = el("button", "vf-btn plain", "Cancel");
        cancel.type = "button";
        const ok = el("button", "vf-btn", options.confirmLabel || "Save");
        ok.type = "submit";
        actions.append(cancel, ok);
        form.append(error, actions);

        cancel.addEventListener("click", function () { w.close(null); });
        form.addEventListener("submit", function (event) {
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
            w.close(values);
        });

        const first = form.querySelector("input, select, textarea");
        if (first) first.focus();
        return w.whenClosed;
    }

    function show(options) {
        const w = openWindow(!!options.wide);
        w.box.appendChild(el("h3", "", options.title));
        const body = el("div");
        w.box.appendChild(body);
        if (typeof options.build === "function") options.build(body, w.close);
        const actions = el("div", "vf-actions");
        const close = el("button", "vf-btn plain", options.closeLabel || "Close");
        close.type = "button";
        close.addEventListener("click", function () { w.close(null); });
        actions.appendChild(close);
        w.box.appendChild(actions);
        close.focus();
        return w.whenClosed;
    }

    global.ValcityForm = { ask: ask, show: show, el: el };
})(window);
