/* Tickabo admin dashboard (Phase 4 slice 1: KPI cards + event-approvals queue section).
 * Vanilla JS, no build step.
 * PATCH-13: the sign-in is the shared panel session (/panel-assets/session.js): one sign-in survives reloads, other
 * panels and tabs (token AES-GCM encrypted in IndexedDB, never Web Storage, never a URL). This page is a login
 * shell until session.js mounts its signed-in markup with the token.
 * All data comes from the authenticated API; the page itself holds nothing.
 * Super Admin sees every section; an Admin sees only the sections their grants allow —
 * a section whose list call answers 403 stays hidden. Everyone else is signed straight back out.
 * Fix 3 (OD-043): what exists stays real — activity log + staff assignments are real sections on
 * existing APIs, and each approval queue calls its real queue API. The two queue Coming Soon cards
 * are gone: both flows merged (Phases 3.1 + 3.2) and their APIs answer 200. Only the validation
 * override has no list API yet, so it has no card on this page.
 */
(function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const meta = (n) => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
    const API = meta('tickabo-api');
    const S = { token: null, usersPage: 1, usersLast: 1, devicesPage: 1, devicesLast: 1, activityPage: 1, activityLast: 1, staffPage: 1, staffLast: 1, connectPage: 1, connectLast: 1, approvalsPage: 1, approvalsLast: 1, pollTimer: null };

    function banner(text, kind) {
        const b = $('banner');
        b.textContent = text || '';
        b.className = 'banner ' + (kind || '');
        b.hidden = !text;
    }

    async function api(path, opts) {
        opts = opts || {};
        const headers = { Accept: 'application/json' };
        if (S.token) headers.Authorization = 'Bearer ' + S.token;
        if (opts.body) headers['Content-Type'] = 'application/json';
        const res = await fetch(API + path, {
            method: opts.method || 'GET', headers, body: opts.body ? JSON.stringify(opts.body) : undefined,
            credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
        });
        let data = null;
        try { data = await res.json(); } catch (e) { /* empty */ }
        return { status: res.status, ok: res.ok, data: data || {} };
    }

    function handleError(r) {
        if (r.status === 401) { expiredOut(); return true; }
        if (r.status === 403) { banner('This account cannot do that.', 'bad'); return true; }
        if (r.status === 422) { banner((r.data && r.data.message) || 'Check the request.', 'warn'); return true; }
        if (r.status === 429) { banner('Too many requests. Wait a minute.', 'warn'); return true; }
        if (!r.ok) { banner('Something went wrong (' + r.status + ').', 'bad'); return true; }
        return false;
    }

    function cell(tr, text, cls) {
        const td = document.createElement('td');
        td.textContent = text === null || text === undefined ? '' : String(text);
        if (cls) td.className = cls;
        tr.appendChild(td);
        return td;
    }

    function localTime(iso) {
        const d = new Date(iso);
        return isNaN(d) ? iso : d.toLocaleString();
    }

    // ------------------------------------------------------------------ users

    function rolesText(roles) {
        return (roles || []).map((r) => r.role + (r.scope_type ? (' (' + r.scope_type + ')') : '')).join(', ');
    }

    async function loadUsers() {
        const body = $('usersBody');
        // Skeleton (audit #1): unhide the section BEFORE the fetch so the placeholder
        // rows in the shell are visible while it resolves. A 403 re-hides it (below);
        // any other error clears the placeholders so they never sit there stuck.
        $('section-users').hidden = false;
        const p = new URLSearchParams();
        if ($('qUser').value.trim()) p.set('q', $('qUser').value.trim());
        p.set('page', String(S.usersPage));
        p.set('per_page', '25');
        const r = await api('/admin/users?' + p.toString());
        if (r.status === 403) { $('section-users').hidden = true; return; }
        if (handleError(r)) { body.textContent = ''; return; }
        body.textContent = '';
        const rows = r.data.data || [];
        S.usersLast = (r.data.meta && r.data.meta.last_page) || 1;
        const total = (r.data.meta && r.data.meta.total) || 0;
        $('usersInfo').textContent = total ? ('Page ' + S.usersPage + ' of ' + S.usersLast + ' · ' + total + ' users, oldest first') : 'No users match this search.';
        $('usersPrevBtn').disabled = S.usersPage <= 1;
        $('usersNextBtn').disabled = S.usersPage >= S.usersLast;
        rows.forEach((u) => {
            const tr = body.insertRow();
            cell(tr, u.name);
            cell(tr, u.email);
            cell(tr, u.status);
            cell(tr, rolesText(u.roles));
            cell(tr, u.created_at ? localTime(u.created_at) : '');
            const actions = document.createElement('td');
            const btn = document.createElement('button');
            btn.className = 'btn small';
            btn.type = 'button';
            btn.textContent = 'Change role';
            btn.addEventListener('click', () => openRoleChange(tr, u));
            actions.appendChild(btn);
            tr.appendChild(actions);
        });
    }

    function openRoleChange(tr, u) {
        closeRoleChange();
        const row = document.createElement('tr');
        row.id = 'roleRow';
        const td = document.createElement('td');
        td.colSpan = 6;
        td.className = 'decision';
        const label = document.createElement('div');
        label.className = 'muted small';
        label.textContent = 'Change a role for ' + u.name + ' (' + u.email + '). Assign adds the role; revoke removes it. Organizer ID scopes an organizer/staff role to one organizer; permissions (comma-separated) apply to the admin role only.';
        const action = document.createElement('select');
        action.className = 'input';
        ['assign', 'revoke'].forEach((v) => { const o = document.createElement('option'); o.value = v; o.textContent = v; action.appendChild(o); });
        const role = document.createElement('select');
        role.className = 'input';
        ['super_admin', 'admin', 'organizer', 'staff', 'customer'].forEach((v) => { const o = document.createElement('option'); o.value = v; o.textContent = v; role.appendChild(o); });
        const org = document.createElement('input');
        org.className = 'input';
        org.type = 'text';
        org.placeholder = 'Organizer ID (optional)';
        org.setAttribute('aria-label', 'Organizer ID');
        const perms = document.createElement('input');
        perms.className = 'input';
        perms.type = 'text';
        perms.placeholder = 'Permissions, comma-separated (optional)';
        perms.setAttribute('aria-label', 'Permissions');
        const confirm = document.createElement('button');
        confirm.className = 'btn primary small';
        confirm.type = 'button';
        confirm.textContent = 'Confirm';
        const cancel = document.createElement('button');
        cancel.className = 'btn small';
        cancel.type = 'button';
        cancel.textContent = 'Cancel';
        cancel.addEventListener('click', closeRoleChange);
        confirm.addEventListener('click', () => changeRole(u, action.value, role.value, org.value.trim(), perms.value.trim()));
        td.append(label, action, ' ', role, ' ', org, ' ', perms, ' ', confirm, ' ', cancel);
        row.appendChild(td);
        tr.after(row);
        action.focus();
    }

    function closeRoleChange() {
        const old = document.getElementById('roleRow');
        if (old) old.remove();
    }

    async function changeRole(u, action, role, organizerId, permsText) {
        const body = { action, role };
        if (organizerId) body.organizer_id = organizerId;
        if (permsText) body.permissions = permsText.split(',').map((s) => s.trim()).filter(Boolean);
        const r = await api('/admin/users/' + u.id + '/roles', { method: 'POST', body });
        if (handleError(r)) return;
        closeRoleChange();
        banner('Role ' + action + 'd: ' + role + ' for ' + u.email + '.', 'ok');
        await loadUsers();
    }

    // ---------------------------------------------------------------- devices

    async function loadDevices() {
        const body = $('devicesBody');
        // Skeleton (audit #1): unhide the section BEFORE the fetch; see loadUsers.
        $('section-devices').hidden = false;
        const p = new URLSearchParams();
        if ($('fDeviceStatus').value) p.set('status', $('fDeviceStatus').value);
        p.set('page', String(S.devicesPage));
        p.set('per_page', '25');
        const r = await api('/admin/devices?' + p.toString());
        if (r.status === 403) { $('section-devices').hidden = true; return; }
        if (handleError(r)) { body.textContent = ''; return; }
        body.textContent = '';
        const rows = r.data.data || [];
        S.devicesLast = (r.data.meta && r.data.meta.last_page) || 1;
        const total = (r.data.meta && r.data.meta.total) || 0;
        $('devicesInfo').textContent = total ? ('Page ' + S.devicesPage + ' of ' + S.devicesLast + ' · ' + total + ' devices, newest first') : 'No devices match these filters.';
        $('devicesPrevBtn').disabled = S.devicesPage <= 1;
        $('devicesNextBtn').disabled = S.devicesPage >= S.devicesLast;
        rows.forEach((d) => {
            const tr = body.insertRow();
            cell(tr, d.name);
            cell(tr, d.organizer_id || 'Platform');
            const statusTd = cell(tr, d.status);
            statusTd.className = 'status-' + d.status;
            cell(tr, d.has_public_key ? 'Yes' : 'No');
            cell(tr, d.approved_at ? localTime(d.approved_at) : '—');
            cell(tr, d.last_seen_at ? localTime(d.last_seen_at) : '—');
            const actions = document.createElement('td');
            if (d.status === 'pending') {
                const ap = document.createElement('button');
                ap.className = 'btn small approve';
                ap.type = 'button';
                ap.textContent = 'Approve';
                ap.addEventListener('click', () => decideDevice(d, true));
                actions.append(ap, ' ');
            }
            if (d.status !== 'revoked') {
                const rj = document.createElement('button');
                rj.className = 'btn small reject';
                rj.type = 'button';
                rj.textContent = 'Revoke';
                rj.addEventListener('click', () => openRevoke(tr, d));
                actions.appendChild(rj);
            }
            tr.appendChild(actions);
        });
    }

    function openRevoke(tr, d) {
        closeRevoke();
        const row = document.createElement('tr');
        row.id = 'revokeRow';
        const td = document.createElement('td');
        td.colSpan = 7;
        td.className = 'decision';
        const label = document.createElement('div');
        label.className = 'muted small';
        label.textContent = 'Revoke device "' + d.name + '"? A revoked device cannot be re-approved; register a new one instead. A reason is required.';
        const input = document.createElement('input');
        input.className = 'input';
        input.type = 'text';
        input.maxLength = 500;
        input.placeholder = 'Why is this device revoked?';
        input.setAttribute('aria-label', 'Revoke reason');
        const confirm = document.createElement('button');
        confirm.className = 'btn primary small';
        confirm.type = 'button';
        confirm.textContent = 'Confirm revoke';
        const cancel = document.createElement('button');
        cancel.className = 'btn small';
        cancel.type = 'button';
        cancel.textContent = 'Cancel';
        cancel.addEventListener('click', closeRevoke);
        confirm.addEventListener('click', () => decideDevice(d, false, input.value.trim()));
        td.append(label, input, ' ', confirm, ' ', cancel);
        row.appendChild(td);
        tr.after(row);
        input.focus();
    }

    function closeRevoke() {
        const old = document.getElementById('revokeRow');
        if (old) old.remove();
    }

    async function decideDevice(d, approve, reason) {
        if (!approve && (!reason || reason.length < 3)) { banner('A reason is required to revoke a device.', 'warn'); return; }
        const body = approve ? {} : { reason };
        const r = await api('/admin/devices/' + d.id + '/' + (approve ? 'approve' : 'revoke'), { method: 'POST', body });
        if (handleError(r)) return;
        if (r.status === 409) { banner((r.data && r.data.message) || 'This device can no longer be decided.', 'warn'); return; }
        closeRevoke();
        banner(approve ? 'Device approved.' : 'Device revoked.', 'ok');
        await loadDevices();
    }

    // ------------------------------------------------------------------ KPIs (Phase 4 slice 1)
    // Real counts from GET /api/admin/stats. A metric the caller may not see comes back
    // null and its card stays hidden; 403 (no grant at all) hides the whole section.
    // No orders/revenue card: there is no admin orders endpoint, so it is left out.

    async function loadKpis() {
        $('section-kpis').hidden = false;
        $('kpiSkel').hidden = false;
        const r = await api('/admin/stats');
        $('kpiSkel').hidden = true;
        if (r.status === 403) { $('section-kpis').hidden = true; return; }
        if (handleError(r)) { $('section-kpis').hidden = true; return; }
        const d = r.data.data || {};
        let shown = 0;
        const set = (cardId, numId, value) => {
            if (value === null || value === undefined) { $(cardId).hidden = true; return; }
            $(numId).textContent = String(value);
            $(cardId).hidden = false;
            shown++;
        };
        set('kpiEventsCard', 'kpiEvents', d.events);
        set('kpiOrganizersCard', 'kpiOrganizers', d.organizers);
        set('kpiApprovalsCard', 'kpiApprovals', d.pending_event_approvals);
        set('kpiApplicantsCard', 'kpiApplicants', d.pending_organizer_applications);
        if (!shown) $('section-kpis').hidden = true;
    }

    // ------------------------------------------------------------------ queues (Fix 3, OD-043)
    // Real queue APIs: 200 -> live count + link to the queue page; 404 -> the flow is not
    // there, so the queue stays hidden; 403 -> no grant, hide it. (The Coming Soon fallback
    // is gone: both flows merged in Phases 3.1 + 3.2.)

    async function loadQueue(liveId, countId, path, skelId) {
        // Skeleton (audit #1): show the placeholder card while the first fetch resolves.
        // Every exit path below hides the skeleton again.
        $(skelId).hidden = false;
        const r = await api(path + '?status=pending&per_page=1');
        if (r.status === 404) { $(liveId).hidden = true; $(skelId).hidden = true; return; }
        if (r.status === 403) { $(liveId).hidden = true; $(skelId).hidden = true; return; }
        if (handleError(r)) { $(liveId).hidden = true; $(skelId).hidden = true; return; }
        const total = (r.data.meta && r.data.meta.total) || 0;
        $(countId).textContent = total === 1 ? '1 pending' : total + ' pending';
        $(liveId).hidden = false;
        $(skelId).hidden = true;
    }

    async function loadQueues() {
        await loadQueue('queueApprovalsLive', 'approvalsCount', '/admin/event-approval-requests', 'queueApprovalsSkel');
        await loadQueue('queueApplicantsLive', 'applicantsCount', '/admin/organizer-applications', 'queueApplicantsSkel');
    }

    // ------------------------------------------------------------------ event approvals (Phase 4 slice 1, OD-037)
    // The pending requests themselves, decided here on the dashboard. Same API calls as
    // the full queue page: record-payment (fee note required), approve (fee > 0 needs the
    // payment recorded first; reason optional), reject (reason required). A decision reloads
    // this table and the KPI + queue counts, so the dashboard never shows a stale number.

    async function loadApprovals() {
        const body = $('approvalsBody');
        // Skeleton (audit #1): unhide the section BEFORE the fetch; see loadUsers.
        $('section-approvals').hidden = false;
        const r = await api('/admin/event-approval-requests?status=pending&per_page=10&page=' + S.approvalsPage);
        if (r.status === 403) { $('section-approvals').hidden = true; return; }
        if (handleError(r)) { body.textContent = ''; return; }
        body.textContent = '';
        const rows = r.data.data || [];
        S.approvalsLast = (r.data.meta && r.data.meta.last_page) || 1;
        const total = (r.data.meta && r.data.meta.total) || 0;
        $('approvalsInfo').textContent = total ? ('Page ' + S.approvalsPage + ' of ' + S.approvalsLast + ' · ' + total + ' pending, newest first') : 'No event-approval requests are pending.';
        $('approvalsPrevBtn').disabled = S.approvalsPage <= 1;
        $('approvalsNextBtn').disabled = S.approvalsPage >= S.approvalsLast;
        rows.forEach((req) => {
            const tr = body.insertRow();
            cell(tr, req.created_at ? localTime(req.created_at) : '');
            cell(tr, req.event ? (req.event.title || '') : '');
            cell(tr, req.organizer ? req.organizer.name : '');
            cell(tr, req.fee_amount_bdt, 'num');
            cell(tr, req.fee_paid_at ? localTime(req.fee_paid_at) : '—');
            cell(tr, req.fee_payment_note || '');
            const statusTd = cell(tr, req.status);
            statusTd.className = 'status-' + req.status;
            const actions = document.createElement('td');
            if (req.status === 'pending') {
                actions.append(button('Record payment', '', () => openApprovalDecision(tr, req, 'pay')), ' ');
                actions.append(button('Approve', 'approve', () => openApprovalDecision(tr, req, 'approve')), ' ');
                actions.appendChild(button('Reject', 'reject', () => openApprovalDecision(tr, req, 'reject')));
            }
            tr.appendChild(actions);
        });
    }

    function openApprovalDecision(tr, req, kind) {
        closeApprovalDecision();
        const row = document.createElement('tr');
        row.id = 'approvalDecisionRow';
        const td = document.createElement('td');
        td.colSpan = 8;
        td.className = 'decision';
        const label = document.createElement('div');
        label.className = 'muted small';
        label.textContent = kind === 'pay'
            ? 'Record the manual fee payment for this event (bKash TrxID or "cash/manual"). The request stays pending until approved.'
            : kind === 'approve'
                ? 'Approve — the organizer can then publish the event. A fee above zero needs the payment recorded first. Reason is optional.'
                : 'Reject — the organizer may request again. A reason is required.';
        const input = document.createElement('input');
        input.className = 'input';
        input.type = 'text';
        input.maxLength = 500;
        input.placeholder = kind === 'pay' ? 'bKash TrxID or cash/manual' : kind === 'approve' ? 'Reason (optional)' : 'Why is this request rejected?';
        input.setAttribute('aria-label', 'Decision note');
        const confirm = button('Confirm ' + (kind === 'pay' ? 'record payment' : kind), 'primary', () => decideApproval(req, kind, input.value.trim()));
        td.append(label, input, ' ', confirm, ' ', button('Cancel', '', closeApprovalDecision));
        row.appendChild(td);
        tr.after(row);
        input.focus();
    }

    function closeApprovalDecision() {
        const old = document.getElementById('approvalDecisionRow');
        if (old) old.remove();
    }

    async function decideApproval(req, kind, note) {
        if (kind !== 'approve' && note.length < 3) { banner(kind === 'pay' ? 'A payment note is required.' : 'A reason is required to reject a request.', 'warn'); return; }
        const path = '/admin/event-approval-requests/' + req.id + '/' + (kind === 'pay' ? 'record-payment' : kind);
        const body = {};
        if (kind === 'pay') body.fee_payment_note = note;
        else if (note) body.reason = note;
        const r = await api(path, { method: 'POST', body });
        if (handleError(r)) return;
        if (r.status === 422) {
            banner((r.data && r.data.message) || 'This request can no longer be decided.', 'warn');
            return;
        }
        closeApprovalDecision();
        banner(kind === 'pay' ? 'Payment recorded.' : kind === 'approve' ? 'Request approved.' : 'Request rejected.', 'ok');
        await loadApprovals();
        await loadKpis();
        await loadQueues();
    }

    // ------------------------------------------------------------------ platform settings (portal QA #14)
    // The event-opening fee (Super Admin only): 403 -> no grant, the section stays hidden.

    async function loadSettings() {
        const r = await api('/admin/platform-settings');
        if (r.status === 403) { $('section-settings').hidden = true; return; }
        if (handleError(r)) return;
        $('section-settings').hidden = false;
        $('feeInput').value = (r.data.data && r.data.data.event_opening_fee_bdt) || 0;
        $('feeInfo').textContent = 'Charged when an event is opened. The 10% platform fee itself is not editable here.';
    }

    async function saveFee(ev) {
        ev.preventDefault();
        const value = parseInt($('feeInput').value, 10);
        if (!Number.isInteger(value) || value < 0) { banner('Enter a fee of ৳0 or more.', 'warn'); return; }
        const r = await api('/admin/platform-settings', { method: 'PUT', body: { event_opening_fee_bdt: value } });
        if (handleError(r)) return;
        $('feeInput').value = r.data.data.event_opening_fee_bdt;
        $('feeInfo').textContent = 'Saved. Event-opening fee is now ৳' + r.data.data.event_opening_fee_bdt + '.';
        banner('Event-opening fee saved.', 'ok');
    }

    // ------------------------------------------------------------------ activity (Fix 3: real, was Soon)

    async function loadActivity() {
        const body = $('activityBody');
        // Skeleton (audit #1): unhide the section BEFORE the fetch; see loadUsers.
        $('section-activity').hidden = false;
        const p = new URLSearchParams();
        p.set('page', String(S.activityPage));
        p.set('per_page', '25');
        const r = await api('/admin/activity?' + p.toString());
        if (r.status === 403) { $('section-activity').hidden = true; return; }
        if (handleError(r)) { body.textContent = ''; return; }
        body.textContent = '';
        const rows = r.data.data || [];
        S.activityLast = (r.data.meta && r.data.meta.last_page) || 1;
        const total = (r.data.meta && r.data.meta.total) || 0;
        $('activityInfo').textContent = total ? ('Page ' + S.activityPage + ' of ' + S.activityLast + ' · ' + total + ' entries, newest first') : 'No activity yet.';
        $('activityPrevBtn').disabled = S.activityPage <= 1;
        $('activityNextBtn').disabled = S.activityPage >= S.activityLast;
        rows.forEach((a) => {
            const tr = body.insertRow();
            cell(tr, a.created_at ? localTime(a.created_at) : '');
            cell(tr, a.action);
            cell(tr, a.result);
            cell(tr, (a.actor && a.actor.name) || '—');
            cell(tr, a.event_code ? (a.resource_type + ' · ' + a.event_code) : (a.resource_type + (a.resource_id ? ' · ' + a.resource_id : '')));
        });
    }

    // ------------------------------------------------------------------ staff connect requests (OD-047)
    // People who tapped "connect as staff" in the scanner app. Approve = event code + one of its gates; the phone
    // that asked then sets itself up. 403 (no platform-wide staff.manage grant) keeps the section hidden.

    function button(text, cls, onClick) {
        const b = document.createElement('button');
        b.className = 'btn small' + (cls ? ' ' + cls : '');
        b.type = 'button';
        b.textContent = text;
        b.addEventListener('click', onClick);
        return b;
    }

    async function loadConnect() {
        const body = $('connectBody');
        // Skeleton (audit #1): unhide the section BEFORE the fetch; see loadUsers.
        $('section-connect').hidden = false;
        const r = await api('/admin/staff-connect-requests?per_page=25&page=' + S.connectPage);
        if (r.status === 403) { $('section-connect').hidden = true; return; }
        if (handleError(r)) { body.textContent = ''; return; }
        body.textContent = '';
        const rows = r.data.data || [];
        S.connectLast = (r.data.meta && r.data.meta.last_page) || 1;
        const total = (r.data.meta && r.data.meta.total) || 0;
        $('connectInfo').textContent = total ? ('Page ' + S.connectPage + ' of ' + S.connectLast + ' · ' + total + ' open requests, newest first') : 'No connect requests are waiting.';
        $('connectPrevBtn').disabled = S.connectPage <= 1;
        $('connectNextBtn').disabled = S.connectPage >= S.connectLast;
        rows.forEach((c) => {
            const tr = body.insertRow();
            cell(tr, c.user && c.user.name ? c.user.name + ' (' + c.user.email + ')' : '—');
            cell(tr, c.device_name || 'Phone');
            cell(tr, c.code);
            const asked = c.event || c.requested_event;
            // MISMATCH-050: a first-time request from plain /scanner names no event — say so
            // honestly instead of the old dead label, which reads like a broken lookup.
            cell(tr, asked ? asked.code + ' · ' + asked.title + (c.gate ? ' · ' + c.gate.name : '') : 'No event requested yet');
            const statusTd = cell(tr, c.status === 'approved' ? 'approved, waiting for the phone' : c.status);
            statusTd.className = 'status-' + c.status;
            const actions = document.createElement('td');
            if (c.status === 'pending') actions.append(button('Approve', 'approve', () => openConnectApprove(tr, c)), ' ');
            actions.appendChild(button(c.status === 'approved' ? 'Take back' : 'Decline', 'reject', () => openConnectDecline(tr, c)));
            tr.appendChild(actions);
        });
    }

    function closeConnectRow() {
        const old = document.getElementById('connectRow');
        if (old) old.remove();
    }

    function connectRow(tr, text) {
        closeConnectRow();
        const row = document.createElement('tr');
        row.id = 'connectRow';
        const td = document.createElement('td');
        td.colSpan = 6;
        td.className = 'decision';
        const label = document.createElement('div');
        label.className = 'muted small';
        label.textContent = text;
        td.appendChild(label);
        row.appendChild(td);
        tr.after(row);
        return td;
    }

    function openConnectApprove(tr, c) {
        const who = (c.user && c.user.name) || 'this person';
        const td = connectRow(tr, 'Connect ' + who + ' as staff. Type the event code, load its gates, pick one and confirm. The phone that asked then sets itself up for that gate.');
        const code = document.createElement('input');
        code.className = 'input';
        code.type = 'text';
        code.maxLength = 9;
        code.placeholder = 'Event code, EV-XXXXXX';
        code.setAttribute('aria-label', 'Event code');
        if (c.requested_event) code.value = c.requested_event.code;
        const gate = document.createElement('select');
        gate.className = 'input';
        gate.setAttribute('aria-label', 'Gate');
        gate.disabled = true;
        const fill = (items, placeholder) => {
            gate.textContent = '';
            const first = document.createElement('option');
            first.value = '';
            first.textContent = placeholder;
            gate.appendChild(first);
            items.forEach((g) => { const o = document.createElement('option'); o.value = g.id; o.textContent = g.name; gate.appendChild(o); });
            gate.disabled = !items.length;
            if (items.length === 1) gate.value = items[0].id;
        };
        fill([], 'Load the gates first');
        const load = async () => {
            const typed = code.value.trim();
            if (!typed) { banner('Type the event code first.', 'warn'); return; }
            const r = await api('/admin/staff-connect-requests/gates?event=' + encodeURIComponent(typed));
            if (r.status === 404) { fill([], 'Load the gates first'); banner('No event has that code.', 'warn'); return; }
            if (handleError(r)) return;
            const active = (r.data.data.gates || []).filter((g) => g.status === 'active');
            fill(active, active.length ? 'Choose a gate' : 'This event has no active gate');
            banner(r.data.data.event.title + ': ' + active.length + (active.length === 1 ? ' active gate.' : ' active gates.'), 'ok');
        };
        const confirm = button('Confirm', 'primary', async () => {
            if (!gate.value) { banner('Load the gates and choose one.', 'warn'); return; }
            const r = await api('/admin/staff-connect-requests/' + c.id + '/approve', { method: 'POST', body: { event: code.value.trim(), gate_id: gate.value } });
            if (r.status === 404) { banner('That request or event was not found.', 'warn'); return; }
            if (handleError(r)) return;
            closeConnectRow();
            banner('Approved. The phone finishes the setup by itself; the person then appears under staff assignments.', 'ok');
            await loadConnect();
        });
        td.append(code, ' ', button('Load gates', '', load), ' ', gate, ' ', confirm, ' ', button('Cancel', '', closeConnectRow));
        code.focus();
        if (code.value) load();
    }

    function openConnectDecline(tr, c) {
        const takeBack = c.status === 'approved';
        const td = connectRow(tr, takeBack ? 'Take this approval back? The phone has not finished the setup, so nothing was granted. The person can ask again.' : 'Decline this request? The person is told it was declined (not the reason) and can ask again.');
        const input = document.createElement('input');
        input.className = 'input';
        input.type = 'text';
        input.maxLength = 500;
        input.placeholder = 'Reason (optional)';
        input.setAttribute('aria-label', 'Reason');
        const confirm = button(takeBack ? 'Confirm take back' : 'Confirm decline', 'primary', async () => {
            const reason = input.value.trim();
            if (reason && reason.length < 3) { banner('A reason needs at least 3 characters, or leave it empty.', 'warn'); return; }
            const r = await api('/admin/staff-connect-requests/' + c.id + '/decline', { method: 'POST', body: reason ? { reason } : {} });
            if (handleError(r)) return;
            closeConnectRow();
            banner(takeBack ? 'Approval taken back.' : 'Request declined.', 'ok');
            await loadConnect();
        });
        td.append(input, ' ', confirm, ' ', button('Cancel', '', closeConnectRow));
        input.focus();
    }

    // ------------------------------------------------------------------ staff (Fix 3: real, was Soon)

    async function loadStaff() {
        const body = $('staffBody');
        // Skeleton (audit #1): unhide the section BEFORE the fetch; see loadUsers.
        $('section-staff').hidden = false;
        const p = new URLSearchParams();
        p.set('page', String(S.staffPage));
        p.set('per_page', '25');
        const r = await api('/admin/staff-assignments?' + p.toString());
        if (r.status === 403) { $('section-staff').hidden = true; return; }
        if (handleError(r)) { body.textContent = ''; return; }
        body.textContent = '';
        const rows = r.data.data || [];
        S.staffLast = (r.data.meta && r.data.meta.last_page) || 1;
        const total = (r.data.meta && r.data.meta.total) || 0;
        $('staffInfo').textContent = total ? ('Page ' + S.staffPage + ' of ' + S.staffLast + ' · ' + total + ' assignments, newest first') : 'No staff assignments yet.';
        $('staffPrevBtn').disabled = S.staffPage <= 1;
        $('staffNextBtn').disabled = S.staffPage >= S.staffLast;
        rows.forEach((a) => {
            const tr = body.insertRow();
            cell(tr, (a.user && a.user.name ? a.user.name + ' (' + a.user.email + ')' : '—'));
            cell(tr, (a.event && a.event.code ? a.event.code + ' · ' + a.event.title : '—'));
            cell(tr, (a.gate && a.gate.name) || '—');
            cell(tr, (a.device && a.device.name + ' (' + a.device.status + ')') || '—');
            const statusTd = cell(tr, a.status);
            statusTd.className = 'status-' + a.status;
            const actions = document.createElement('td');
            if (a.status === 'active') {
                const rj = document.createElement('button');
                rj.className = 'btn small reject';
                rj.type = 'button';
                rj.textContent = 'Revoke';
                rj.addEventListener('click', () => openStaffRevoke(tr, a));
                actions.appendChild(rj);
            }
            tr.appendChild(actions);
        });
    }

    function openStaffRevoke(tr, a) {
        closeStaffRevoke();
        const row = document.createElement('tr');
        row.id = 'staffRevokeRow';
        const td = document.createElement('td');
        td.colSpan = 6;
        td.className = 'decision';
        const label = document.createElement('div');
        label.className = 'muted small';
        label.textContent = 'Revoke this staff assignment? The staff member cannot scan for this event any more. A reason is required.';
        const input = document.createElement('input');
        input.className = 'input';
        input.type = 'text';
        input.maxLength = 500;
        input.placeholder = 'Why is this assignment revoked?';
        input.setAttribute('aria-label', 'Revoke reason');
        const confirm = document.createElement('button');
        confirm.className = 'btn primary small';
        confirm.type = 'button';
        confirm.textContent = 'Confirm revoke';
        const cancel = document.createElement('button');
        cancel.className = 'btn small';
        cancel.type = 'button';
        cancel.textContent = 'Cancel';
        cancel.addEventListener('click', closeStaffRevoke);
        confirm.addEventListener('click', () => revokeStaff(a, input.value.trim()));
        td.append(label, input, ' ', confirm, ' ', cancel);
        row.appendChild(td);
        tr.after(row);
        input.focus();
    }

    function closeStaffRevoke() {
        const old = document.getElementById('staffRevokeRow');
        if (old) old.remove();
    }

    async function revokeStaff(a, reason) {
        if (!reason || reason.length < 3) { banner('A reason is required to revoke a staff assignment.', 'warn'); return; }
        const r = await api('/admin/staff-assignments/' + a.id + '/revoke', { method: 'POST', body: { reason } });
        if (handleError(r)) return;
        closeStaffRevoke();
        banner('Staff assignment revoked.', 'ok');
        await loadStaff();
    }

    // ------------------------------------------------------------------ login

    function stopSyncPoll() {
        if (S.pollTimer !== null) { clearInterval(S.pollTimer); S.pollTimer = null; }
    }

    // PATCH-13: the server answered 401, so this token is dead everywhere: drop it from the shared session too.
    function expiredOut() {
        TickaboSession.expired(S.token);
        signedOut(TickaboSession.refusal(401));
    }

    function signedOut(msg) {
        stopSyncPoll();
        S.token = null;
        $('view-login').hidden = false;
        $('view-dashboard').hidden = true;
        $('logoutBtn').hidden = true;
        if (window.TickaboPanelNav) window.TickaboPanelNav.hide(); // Phase 4: the shared nav goes with the sign-in
        $('who').textContent = '';
        banner(msg || '', msg ? 'warn' : '');
    }

    async function login(ev) {
        ev.preventDefault();
        const email = $('loginEmail').value.trim();
        const password = $('loginPassword').value;
        $('loginPassword').value = '';
        try {
            S.token = null;
            const r = await api('/auth/login', { method: 'POST', body: { email, password, token_name: 'admin-dashboard' } });
            if (r.status !== 200) return banner(r.status === 429 ? 'Too many attempts. Wait a minute.' : 'Sign-in failed.', 'bad');
            const s = await TickaboSession.adopt(r.data);
            if (s.status !== 200) return signedOut(TickaboSession.refusal(s.status));
            await enter(s.token);
        } catch (e) { banner('No connection.', 'warn'); }
    }

    async function enter(token) {
        S.token = token;
        try {
            const me = await api('/auth/me');
            if (!me.ok) return signedOut('Could not read your account. Please sign in again.');
            $('who').textContent = me.data.data.name || '';
            const roles = me.data.data.roles || [];
            const isAdmin = roles.some((a) => a.role === 'super_admin' || a.role === 'admin');
            if (!isAdmin) return signedOut('This account cannot see the admin dashboard.');
            $('view-login').hidden = true;
            $('view-dashboard').hidden = false;
            $('logoutBtn').hidden = false;
            // Phase 4 (shared nav): the server answers with this account's own area nav (or none).
            if (window.TickaboPanelNav) window.TickaboPanelNav.show(S.token, logout);
            banner('');
            S.usersPage = 1;
            S.devicesPage = 1;
            S.activityPage = 1;
            S.staffPage = 1;
            S.connectPage = 1;
            S.approvalsPage = 1;
            await loadKpis();
            await loadQueues();
            await loadApprovals();
            await loadUsers();
            await loadDevices();
            await loadActivity();
            await loadSettings();
            await loadConnect();
            await loadStaff();
            // Admin–organizer sync (Phase 4, p4-4; MISMATCH-030): the approval counts and the
            // connect-request list re-fetch every 30 s while signed in, so an organizer's new
            // request — or their answer to one — appears without a reload. A tick never runs
            // while an approve/decline row is open, or while this tab is hidden.
            stopSyncPoll();
            S.pollTimer = setInterval(() => {
                if (!S.token || document.hidden || document.getElementById('connectRow')) return;
                loadQueues();
                loadConnect();
            }, 30000);
        } catch (e) { banner('No connection.', 'warn'); }
    }

    async function logout() {
        S.token = null;
        await TickaboSession.signOut(); // revokes the token on the server, forgets it, signs out the other tabs
        signedOut();
    }

    // The panel's elements arrive with the mount (they are not in the login shell): wire them each time.
    TickaboSession.onMount(() => {
        $('userSearch').addEventListener('submit', (ev) => { ev.preventDefault(); closeRoleChange(); S.usersPage = 1; loadUsers(); });
        $('usersPrevBtn').addEventListener('click', () => { if (S.usersPage > 1) { S.usersPage--; loadUsers(); } });
        $('usersNextBtn').addEventListener('click', () => { if (S.usersPage < S.usersLast) { S.usersPage++; loadUsers(); } });
        $('deviceFilters').addEventListener('submit', (ev) => { ev.preventDefault(); closeRevoke(); S.devicesPage = 1; loadDevices(); });
        $('devicesPrevBtn').addEventListener('click', () => { if (S.devicesPage > 1) { S.devicesPage--; loadDevices(); } });
        $('devicesNextBtn').addEventListener('click', () => { if (S.devicesPage < S.devicesLast) { S.devicesPage++; loadDevices(); } });
        $('activityPrevBtn').addEventListener('click', () => { if (S.activityPage > 1) { S.activityPage--; loadActivity(); } });
        $('activityNextBtn').addEventListener('click', () => { if (S.activityPage < S.activityLast) { S.activityPage++; loadActivity(); } });
        $('connectPrevBtn').addEventListener('click', () => { if (S.connectPage > 1) { closeConnectRow(); S.connectPage--; loadConnect(); } });
        $('connectNextBtn').addEventListener('click', () => { if (S.connectPage < S.connectLast) { closeConnectRow(); S.connectPage++; loadConnect(); } });
        $('staffPrevBtn').addEventListener('click', () => { if (S.staffPage > 1) { S.staffPage--; loadStaff(); } });
        $('staffNextBtn').addEventListener('click', () => { if (S.staffPage < S.staffLast) { S.staffPage++; loadStaff(); } });
        $('approvalsPrevBtn').addEventListener('click', () => { if (S.approvalsPage > 1) { closeApprovalDecision(); S.approvalsPage--; loadApprovals(); } });
        $('approvalsNextBtn').addEventListener('click', () => { if (S.approvalsPage < S.approvalsLast) { closeApprovalDecision(); S.approvalsPage++; loadApprovals(); } });
        $('feeForm').addEventListener('submit', saveFee);
    });

    document.addEventListener('DOMContentLoaded', () => {
        $('loginForm').addEventListener('submit', login);
        $('logoutBtn').addEventListener('click', logout);
        TickaboSession.start(enter, signedOut);
    });
})();
