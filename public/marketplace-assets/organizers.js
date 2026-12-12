/* Tickabo organizer landing page (GET /organizers). Plain JS, no libraries, no build step.
   1. Gate demo: a sample ticket scanned at two sample gates. Runs entirely in the page; it calls nothing.
   2. Sign-up: sends name, email and password to the registration API named on the form, which always creates
      a Customer account and files a pending organizer application for it, so the admin queue sees the
      request. No role is sent, and nothing here can grant one: an admin approves the organizer role.
   Every word the visitor reads lives in the page markup (data attributes); this file holds behaviour only.
   Nothing is kept in Web Storage, in a cookie or in a URL. */
(function () {
    'use strict';

    /* ---------- 1. Gate demo ---------- */
    function demo(root) {
        var copy = root.dataset;
        var ticket = root.querySelector('[data-demo-ticket]');
        var live = root.querySelector('[data-demo-live]');
        var reset = root.querySelector('[data-demo-reset]');
        var gates = Array.prototype.slice.call(root.querySelectorAll('[data-demo-gate]'));
        var firstGate = null; // name of the gate that scanned the ticket first

        function show(gate, result, detail) {
            gate.setAttribute('data-result', result);
            gate.querySelector('[data-demo-verdict]').textContent = copy[result + 'Label'];
            gate.querySelector('[data-demo-detail]').textContent = detail;
        }
        function start() {
            firstGate = null;
            ticket.classList.remove('is-used');
            gates.forEach(function (gate) { gate.classList.remove('is-fresh'); show(gate, 'idle', ''); });
            reset.hidden = true;
            live.textContent = '';
        }
        function scan(gate) {
            var name = gate.getAttribute('data-demo-gate');
            var result, detail;
            if (firstGate === null) {
                firstGate = name;
                result = 'admit';
                detail = copy.admitDetail;
                ticket.classList.add('is-used');
            } else {
                result = 'refuse';
                detail = copy.refuseDetail.replace('{gate}', firstGate);
            }
            show(gate, result, detail);
            gate.classList.remove('is-fresh');
            void gate.offsetWidth; // restart the verdict animation when the same gate scans again
            gate.classList.add('is-fresh');
            reset.hidden = false;
            live.textContent = name + ': ' + copy[result + 'Label'] + '। ' + detail;
        }

        gates.forEach(function (gate) {
            var button = gate.querySelector('[data-demo-scan]');
            button.hidden = false;
            button.addEventListener('click', function () { scan(gate); });
        });
        reset.addEventListener('click', function () {
            start();
            gates[0].querySelector('[data-demo-scan]').focus();
        });
        root.querySelector('[data-demo-lead]').textContent = copy.leadLive;
        start();
    }

    /* ---------- 2. Sign-up ---------- */
    var BN_DIGITS = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'];
    function bnNumber(n) {
        return String(n).replace(/[0-9]/g, function (d) { return BN_DIGITS[+d]; });
    }
    // The server's password rule (12+ characters, upper and lower case letters, a number). Checked here only to
    // save a round trip; the server decides. A browser without Unicode classes skips this check.
    function passwordLooksValid(value) {
        if (Array.from(value).length < 12) return false;
        try {
            return new RegExp('\\p{Ll}', 'u').test(value) && new RegExp('\\p{Lu}', 'u').test(value) && new RegExp('\\p{N}', 'u').test(value);
        } catch (e) {
            return true;
        }
    }

    function signup(form, done) {
        var copy = form.dataset;
        var endpoint = form.getAttribute('data-endpoint');
        var inputs = { name: form.elements.name, email: form.elements.email, password: form.elements.password };
        var summary = form.querySelector('[data-signup-error]');
        var button = form.querySelector('button[type="submit"]');
        var buttonLabel = button.textContent;
        var busy = false;

        function fieldError(field, message) {
            var note = form.querySelector('[data-error-for="' + field + '"]');
            note.textContent = message;
            note.hidden = false;
            inputs[field].setAttribute('aria-invalid', 'true');
        }
        function clearErrors() {
            summary.hidden = true;
            summary.textContent = '';
            Object.keys(inputs).forEach(function (field) {
                var note = form.querySelector('[data-error-for="' + field + '"]');
                note.hidden = true;
                note.textContent = '';
                inputs[field].removeAttribute('aria-invalid');
            });
        }
        function fail(message) {
            summary.textContent = message;
            summary.hidden = false;
            summary.focus();
        }
        function failFields(fields) {
            fields.forEach(function (f) { fieldError(f[0], f[1]); });
            summary.textContent = copy.msgFields;
            summary.hidden = false;
            inputs[fields[0][0]].focus();
        }
        function setBusy(on) {
            busy = on;
            button.disabled = on;
            button.textContent = on ? copy.busyLabel : buttonLabel;
            if (on) { button.setAttribute('aria-busy', 'true'); } else { button.removeAttribute('aria-busy'); }
        }
        function succeed(email) {
            inputs.password.value = '';
            hideExisting();
            form.hidden = true;
            done.querySelector('[data-signup-email]').textContent = email;
            done.hidden = false;
            done.focus();
        }

        // Brief F point 10b: a duplicate-email sign-up must not dead-end — show the next step
        // (sign in with the existing account, check the application on /organizer-application).
        function showExisting() {
            var panel = document.querySelector('[data-signup-existing]');
            if (panel) { panel.hidden = false; panel.focus(); }
        }
        function hideExisting() {
            var panel = document.querySelector('[data-signup-existing]');
            if (panel) panel.hidden = true;
        }

        // Name, email and password, plus the organizer-signup flag: the registration API files a pending
        // organizer application for this account, so the admin queue sees the request. No role is sent,
        // and nothing here can grant one: an admin approves the organizer role.
        function payload() {
            return { name: inputs.name.value.trim(), email: inputs.email.value.trim(), password: inputs.password.value, organizer_signup: true };
        }
        function localProblems(data) {
            var problems = [];
            var nameLength = Array.from(data.name).length;
            if (nameLength < 2 || nameLength > 100) problems.push(['name', copy.msgName]);
            if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(data.email)) problems.push(['email', copy.msgEmail]);
            if (!passwordLooksValid(data.password)) problems.push(['password', copy.msgPassword]);
            return problems;
        }
        function serverProblems(errors) {
            var problems = [];
            if (errors.name) problems.push(['name', copy.msgName]);
            if (errors.email) problems.push(['email', copy.msgEmail]);
            if (errors.password) {
                var leaked = errors.password.join(' ').indexOf('data leak') !== -1;
                problems.push(['password', leaked ? copy.msgPasswordLeaked : copy.msgPassword]);
            }
            return problems;
        }

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (busy) return;
            clearErrors();
            hideExisting();
            var data = payload();
            var problems = localProblems(data);
            if (problems.length) { failFields(problems); return; }

            setBusy(true);
            fetch(endpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify(data),
                credentials: 'omit',
                cache: 'no-store'
            }).then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (json) {
                    return { status: response.status, json: json || {} };
                });
            }).then(function (reply) {
                setBusy(false);
                // 201: the account exists, as a Customer, and its organizer application is pending with
                // the admin. The reply also carries an API token; this page has no signed-in state, so
                // the token is never read, kept or sent anywhere.
                if (reply.status === 201) {
                    succeed((reply.json.data && reply.json.data.email) || data.email);
                    return;
                }
                if (reply.status === 422 && reply.json.errors) {
                    var fields = serverProblems(reply.json.errors);
                    if (fields.length) { failFields(fields); return; }
                }
                // H-I2: a 422 without field errors is a duplicate email — show the server's
                // clear message ("already registered — sign in or reset your password"), falling
                // back to the page's own wording only when the server sent none.
                if (reply.status === 422) { fail((reply.json && reply.json.message) || copy.msgRefused); showExisting(); return; }
                if (reply.status === 429) { fail(copy.msgThrottled.replace('{n}', bnNumber(parseInt(reply.json.retry_after, 10) || 60))); return; }
                fail(copy.msgServer);
            }, function () {
                setBusy(false);
                fail(copy.msgNetwork);
            });
        });

        var reveal = form.querySelector('[data-signup-reveal]');
        reveal.hidden = false;
        reveal.querySelector('input').addEventListener('change', function (event) {
            inputs.password.type = event.target.checked ? 'text' : 'password';
        });
        form.querySelector('[data-needs-js]').hidden = true;
    }

    var demoRoot = document.querySelector('[data-demo]');
    if (demoRoot) demo(demoRoot);
    var form = document.querySelector('[data-signup]');
    var donePanel = document.querySelector('[data-signup-done]');
    if (form && donePanel && window.fetch) signup(form, donePanel);
})();
