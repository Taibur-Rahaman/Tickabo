'use strict';
/* Brief N item 11 (backup): staff self-register -> pending request to the organizer. */
(function () {
    var form = document.getElementById('staffRegisterForm');
    if (!form) return;
    var api = (document.querySelector('meta[name="tickabo-api"]') || {}).content || '/api';
    var msg = document.getElementById('srMsg');
    var params = new URLSearchParams(location.search);
    if (params.get('event')) document.getElementById('srEventCode').value = params.get('event');
    form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        msg.textContent = '';
        var body = {
            name: document.getElementById('srName').value.trim(),
            phone: document.getElementById('srPhone').value.trim(),
            email: document.getElementById('srEmail').value.trim(),
            password: document.getElementById('srPassword').value,
            event_code: document.getElementById('srEventCode').value.trim()
        };
        document.getElementById('srPassword').value = '';
        fetch(api + '/staff/register', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify(body)
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (data) {
                if (r.ok) {
                    msg.textContent = (data.data && data.data.message) || 'Your staff request is pending. The organizer will accept it and assign your gate.';
                    form.reset();
                    return;
                }
                var errors = data.errors || {};
                var first = Object.keys(errors).map(function (k) { return errors[k][0]; })[0];
                msg.textContent = first || data.message || 'Registration failed. Check the details and try again.';
            });
        }).catch(function () { msg.textContent = 'No connection. Try again when you are online.'; });
    });
})();
