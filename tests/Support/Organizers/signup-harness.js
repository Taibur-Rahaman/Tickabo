// Test helper (Task 25): runs the real public/marketplace-assets/organizers.js against a small stand-in for the
// page, submits the sign-up form once, and reports what the script sent and what the page shows afterwards.
// stdin:  {"form": {"data-endpoint": "...", ...}, "values": {"name": "", "email": "", "password": ""},
//          "response": {"status": 201, "json": {...}} | null}      (null = the request never gets an answer)
// stdout: {"requests": [...], "form_hidden": bool, "done_hidden": bool, "done_email": "", "summary": "",
//          "field_errors": {...}, "password_value": ""}
// The stand-in has no localStorage, sessionStorage, cookie or location: a script that reaches for one fails here.
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const input = JSON.parse(fs.readFileSync(0, 'utf8'));

class El {
    constructor(attrs = {}) {
        this.attrs = { ...attrs };
        this.hidden = 'hidden' in attrs;
        this.textContent = '';
        this.value = '';
        this.type = attrs.type || '';
        this.disabled = false;
        this.checked = false;
        this.listeners = {};
        this.found = {};
        this.focused = false;
        this.classList = { add() {}, remove() {} };
    }
    get dataset() {
        const out = {};
        for (const [k, v] of Object.entries(this.attrs)) {
            if (k.startsWith('data-')) out[k.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase())] = v;
        }
        return out;
    }
    getAttribute(name) { return name in this.attrs ? this.attrs[name] : null; }
    setAttribute(name, value) { this.attrs[name] = String(value); }
    removeAttribute(name) { delete this.attrs[name]; }
    addEventListener(type, fn) { (this.listeners[type] = this.listeners[type] || []).push(fn); }
    querySelector(selector) { return this.found[selector] || (this.found[selector] = new El()); }
    focus() { this.focused = true; }
}

const form = new El(input.form);
form.elements = { name: new El(), email: new El(), password: new El({ type: 'password' }) };
for (const [field, value] of Object.entries(input.values)) form.elements[field].value = value;
form.found['button[type="submit"]'] = Object.assign(new El(), { textContent: 'submit' });
form.found['[data-signup-reveal]'] = new El({ hidden: '' });
form.found['[data-needs-js]'] = new El();
const done = new El({ hidden: '' });

const requests = [];
function fetchStub(url, options) {
    requests.push({ url, method: options.method, headers: options.headers, body: JSON.parse(options.body), credentials: options.credentials });
    if (input.response === null) return Promise.reject(new TypeError('Failed to fetch'));
    return Promise.resolve({ status: input.response.status, json: () => Promise.resolve(input.response.json) });
}

const document = {
    querySelector(selector) {
        if (selector === '[data-signup]') return form;
        if (selector === '[data-signup-done]') return done;
        return null; // the gate demo is not under test here
    },
};
const sandbox = { document, fetch: fetchStub };
sandbox.window = sandbox;
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../../public/marketplace-assets/organizers.js'), 'utf8'), sandbox);

(form.listeners.submit || []).forEach((fn) => fn({ preventDefault() {} }));

setTimeout(() => {
    const fieldErrors = {};
    for (const field of ['name', 'email', 'password']) {
        const note = form.found['[data-error-for="' + field + '"]'];
        if (note && !note.hidden) fieldErrors[field] = note.textContent;
    }
    const summary = form.found['[data-signup-error]'];
    process.stdout.write(JSON.stringify({
        requests,
        form_hidden: form.hidden,
        done_hidden: done.hidden,
        done_email: done.querySelector('[data-signup-email]').textContent,
        summary: summary && !summary.hidden ? summary.textContent : '',
        field_errors: fieldErrors,
        password_value: form.elements.password.value,
        needs_js_note_hidden: form.found['[data-needs-js]'].hidden,
    }));
}, 20);
