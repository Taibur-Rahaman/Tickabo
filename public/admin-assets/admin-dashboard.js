/* Tickabo admin console (Phase 4 wholesale admin panel, Brief B §3A). Vanilla JS, no build step.
 * The new panel from the approved tickabo-admin-dashboard-sample (v2): sidebar pages, top bar search, KPI cards,
 * pending-approval queues, recent orders and gate scans, all organizers, all events, payment gateways, users/roles/
 * devices — every one a live read, or an honest empty state. Nothing here is sample data.
 * PATCH-13: the sign-in is the shared panel session (/panel-assets/session.js): one sign-in survives reloads, other
 * panels and tabs (token AES-GCM encrypted in IndexedDB, never Web Storage, never a URL). This page is a login
 * shell until session.js mounts its signed-in markup with the token.
 * Super Admin sees every section; an Admin sees only the sections their grants allow — a section whose list call
 * answers 403 stays hidden. Everyone else is signed straight back out.
 * Synchronized with the organizer dashboard (Brief B §3C): orders, events, revenue and scans are read through the
 * same server-side read model; approvals, connect requests, payouts and refunds are the same records. A decision
 * made here re-reads the counts, and the 30 s sync poll picks up what an organizer did in the meantime.
 */
(function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    // Brief K: one missing element must never kill the rest of the wiring (the Studio lesson of
    // 2026-12-09) — every panel listener goes through on(), so Orders View/PDF, event/category
    // edit and the rest stay bound even if an earlier section is absent from the mounted markup.
    const on = (id, evName, fn) => { const n = $(id); if (n) n.addEventListener(evName, fn); };
    const meta = (n) => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
    const API = meta('tickabo-api');
    const S = { token: null, page: 'dashboard', loaded: {}, canResetPassword: false, ordersPage: 1, ordersLast: 1, eventsPage: 1, eventsLast: 1, organizersPage: 1, organizersLast: 1, usersPage: 1, usersLast: 1, devicesPage: 1, devicesLast: 1, activityPage: 1, activityLast: 1, staffPage: 1, staffLast: 1, connectPage: 1, connectLast: 1, approvalsPage: 1, approvalsLast: 1, analyticsView: 'event', analyticsPage: 1, analyticsLast: 1, analyticsDays: 30, analyticsEvent: '', adminOrderEvents: null, draftsPage: 1, draftsLast: 1, draftOrganizers: [], pollTimer: null, balanceOrganizer: null, balanceEvent: null, eventFeeLoaded: null };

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
        let res;
        try {
            res = await fetch(API + path, {
                method: opts.method || 'GET', headers, body: opts.body ? JSON.stringify(opts.body) : undefined,
                credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
            });
        } catch (e) { return { status: 0, ok: false, data: {} }; } // Brief K: offline is an answer, not a thrown dead button
        let data = null;
        try { data = await res.json(); } catch (e) { /* empty */ }
        return { status: res.status, ok: res.ok, data: data || {} };
    }

    function handleError(r) {
        if (r.status === 0) { banner('No connection. Check the network and try again.', 'warn'); return true; }
        if (r.status === 401) { expiredOut(); return true; }
        if (r.status === 403) { banner('This account cannot do that.', 'bad'); return true; }
        if (r.status === 422) { banner((r.data && r.data.message) || 'Check the request.', 'warn'); return true; }
        if (r.status === 429) { banner('Too many requests. Wait a minute.', 'warn'); return true; }
        // Brief G item 14 (§I3): show the server's real reason when it sent one — the
        // old "Something went wrong (409)." hid e.g. the 409 "Not enough tickets available."
        // / "This ticket type is no longer available on the same terms." message.
        if (!r.ok) { banner((r.data && r.data.message) || ('Something went wrong (' + r.status + ').'), 'bad'); return true; }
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
        S.canResetPassword = r.data.actor_is_super_admin === true;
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
            // Brief F point 21: failed/succeeded payment counts per user.
            cell(tr, String(u.payments_failed ?? 0), 'num');
            cell(tr, String(u.payments_succeeded ?? 0), 'num');
            cell(tr, u.created_at ? localTime(u.created_at) : '');
            const actions = document.createElement('td');
            const btn = document.createElement('button');
            btn.className = 'btn small';
            btn.type = 'button';
            btn.textContent = 'Change role';
            btn.dataset.action = 'change-role';
            btn.dataset.id = u.id;
            btn.dataset.name = u.name;
            btn.dataset.email = u.email;
            actions.appendChild(btn);
            // Brief F point 12: Super Admin only — the list says so (actor_is_super_admin).
            if (S.canResetPassword) {
                const reset = document.createElement('button');
                reset.className = 'btn small';
                reset.type = 'button';
                reset.textContent = 'Send password reset';
                reset.dataset.action = 'reset-password';
                reset.dataset.id = u.id;
                reset.dataset.name = u.name;
                reset.dataset.email = u.email;
                actions.appendChild(document.createTextNode(' '));
                actions.appendChild(reset);
            }
            tr.appendChild(actions);
        });
    }

    // Brief F point 20: the first page can be server-rendered, so the row buttons are handled by
    // one delegated listener on the table body — it works for server rows and live rows alike.
    function usersBodyClick(ev) {
        const btn = ev.target.closest('button[data-action]');
        if (!btn || !$('usersBody').contains(btn)) return;
        const u = { id: btn.dataset.id, name: btn.dataset.name, email: btn.dataset.email };
        const tr = btn.closest('tr');
        if (btn.dataset.action === 'change-role') openRoleChange(tr, u);
        else if (btn.dataset.action === 'reset-password') openPasswordReset(tr, u);
    }

    function openRoleChange(tr, u) {
        closeRoleChange();
        closePasswordReset();
        const row = document.createElement('tr');
        row.id = 'roleRow';
        const td = document.createElement('td');
        td.colSpan = 8;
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

    // Brief F point 12: Super Admin only — send the standard password-reset email to this user.
    // The admin never learns or sets the password; the user picks their own from the emailed link.
    function openPasswordReset(tr, u) {
        closePasswordReset();
        closeRoleChange();
        const row = document.createElement('tr');
        row.id = 'resetRow';
        const td = document.createElement('td');
        td.colSpan = 6;
        td.className = 'decision';
        const label = document.createElement('div');
        label.className = 'muted small';
        label.textContent = 'Send a password reset email to ' + u.name + ' (' + u.email + ')? They choose their own new password from the link. Their current password keeps working until they use it.';
        const confirm = document.createElement('button');
        confirm.className = 'btn primary small';
        confirm.type = 'button';
        confirm.textContent = 'Send reset email';
        const cancel = document.createElement('button');
        cancel.className = 'btn small';
        cancel.type = 'button';
        cancel.textContent = 'Cancel';
        cancel.addEventListener('click', closePasswordReset);
        confirm.addEventListener('click', () => sendPasswordReset(u));
        td.append(label, confirm, ' ', cancel);
        row.appendChild(td);
        tr.after(row);
        confirm.focus();
    }

    function closePasswordReset() {
        const old = document.getElementById('resetRow');
        if (old) old.remove();
    }

    async function sendPasswordReset(u) {
        const r = await api('/admin/users/' + u.id + '/password-reset', { method: 'POST' });
        if (handleError(r)) return;
        closePasswordReset();
        banner((r.data && r.data.message) || ('Password reset email sent to ' + u.email + '.'), 'ok');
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

    // Brief E follow-up item 7: open a new organizer account (name, email, password). The server
    // creates a separate account + organizer and grants the organizer role only.
    async function createOrganizer(ev) {
        ev.preventDefault();
        const msg = $('orgCreateMsg');
        msg.textContent = '';
        const r = await api('/admin/organizers', { method: 'POST', body: {
            name: $('orgName').value.trim(),
            email: $('orgEmail').value.trim(),
            password: $('orgPassword').value,
        } });
        if (handleError(r)) return;
        $('orgCreateForm').reset();
        banner('Organizer account created for ' + r.data.data.email + '. They sign in on the Organizer side.', 'ok');
        msg.textContent = 'Created — they sign in on the Organizer side.';
        S.usersPage = 1;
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

    // ------------------------------------------------------------------ KPIs (Phase 4)
    // Real counts from GET /api/admin/stats. A metric the caller may not see comes back
    // null and its card stays hidden; 403 (no grant at all) hides the whole section.
    // Brief G item 24: the "Total orders" KPI is the ALL-orders total (d.orders_total),
    // the same definition as the Orders page header (summary.orders). Gross revenue
    // stays paid-only.

    function money(minor) {
        const taka = (Number(minor) || 0) / 100;
        return '৳' + taka.toLocaleString('en-US', { maximumFractionDigits: taka % 1 ? 2 : 0 });
    }

    // Brief G item 10 (§H3): the Balance page shows currency to two decimals
    // everywhere (৳1,500.20, never ৳1,500.2). The shared money() trims trailing
    // zeros elsewhere on the dashboard (Orders totals stay ৳15,002), so only the
    // Balance renderers below use this formatter.
    function money2(minor) {
        const taka = (Number(minor) || 0) / 100;
        return '৳' + taka.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function pendingText(n) { return (n || 0) + ' pending'; }

    // Brief N items 3+6: fill an organizer dropdown from {id,name,email} options,
    // keeping the current pick when it is still offered.
    function fillOrganizerOptions(sel, options, allLabel) {
        const current = sel.value;
        sel.textContent = '';
        const all = document.createElement('option');
        all.value = '';
        all.textContent = allLabel;
        sel.appendChild(all);
        (options || []).forEach((o) => {
            const opt = document.createElement('option');
            opt.value = o.id;
            opt.textContent = o.name + (o.email ? ' (' + o.email + ')' : '');
            sel.appendChild(opt);
        });
        sel.value = (options || []).some((o) => o.id === current) ? current : '';
    }

    const debounceTimers = {};
    function debounced(key, fn) {
        clearTimeout(debounceTimers[key]);
        debounceTimers[key] = setTimeout(fn, 300);
    }

    async function loadKpis() {
        $('section-kpis').hidden = false;
        $('kpiSkel').hidden = false;
        const r = await api('/admin/stats');
        $('kpiSkel').hidden = true;
        if (r.status === 403) { $('section-kpis').hidden = true; return; }
        if (handleError(r)) { $('section-kpis').hidden = true; return; }
        const d = r.data.data || {};
        let shown = 0;
        const set = (cardId, numId, value, text) => {
            if (value === null || value === undefined) { $(cardId).hidden = true; return; }
            $(numId).textContent = text === undefined ? String(value) : text;
            $(cardId).hidden = false;
            shown++;
        };
        set('kpiEventsCard', 'kpiEvents', d.events);
        set('kpiOrganizersCard', 'kpiOrganizers', d.organizers);
        set('kpiOrdersCard', 'kpiOrders', d.orders_total);
        set('kpiRevenueCard', 'kpiRevenue', d.gross_revenue_minor, money(d.gross_revenue_minor));
        if (!shown) $('section-kpis').hidden = true;
        // The two queue counts sit on the queue cards (and the sidebar), not as KPI cards.
        if (d.pending_event_approvals !== null && d.pending_event_approvals !== undefined) {
            $('kpiApprovals').textContent = pendingText(d.pending_event_approvals);
            sideCount('navApprovals', d.pending_event_approvals);
        }
        if (d.pending_organizer_applications !== null && d.pending_organizer_applications !== undefined) {
            $('kpiApplicants').textContent = pendingText(d.pending_organizer_applications);
            sideCount('navApplicants', d.pending_organizer_applications);
        }
    }

    function sideCount(id, n) {
        const el = $(id);
        if (!el) return;
        el.textContent = String(n || 0);
        el.hidden = !n;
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
        return total;
    }

    // Payout + refund queues: the same real queue APIs their pages use; a count, never a made-up one.
    async function loadSmallQueue(liveId, countId, path) {
        const r = await api(path + '?status=pending&per_page=1');
        if (r.status === 403 || r.status === 404) { $(liveId).hidden = true; return; }
        if (handleError(r)) { $(liveId).hidden = true; return; }
        const total = (r.data.meta && r.data.meta.total) || 0;
        $(countId).textContent = pendingText(total);
        $(liveId).hidden = false;
    }

    async function loadQueues() {
        const approvals = await loadQueue('queueApprovalsLive', 'approvalsCount', '/admin/event-approval-requests', 'queueApprovalsSkel');
        const applicants = await loadQueue('queueApplicantsLive', 'applicantsCount', '/admin/organizer-applications', 'queueApplicantsSkel');
        if (approvals !== undefined) { $('kpiApprovals').textContent = pendingText(approvals); sideCount('navApprovals', approvals); }
        if (applicants !== undefined) { $('kpiApplicants').textContent = pendingText(applicants); sideCount('navApplicants', applicants); }
        await loadSmallQueue('queuePayoutsLive', 'payoutsCount', '/admin/payout-requests');
        await loadSmallQueue('queueRefundsLive', 'refundsCount', '/admin/refund-requests');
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
        const d = r.data.data || {};
        $('feeInput').value = d.event_opening_fee_bdt || 0;
        $('feeInfo').textContent = d.event_opening_fee_bdt ? 'Current fee: ৳' + d.event_opening_fee_bdt + ' per new event.' : 'No fee is set (৳0). Set one when the amount is decided.';
        if (d.platform_fee_percent !== undefined) $('platformFeePercent').textContent = d.platform_fee_percent + '% (read-only)';
        // Brief F point 16: the per-event discount form lives on this page (Super Admin only, same gate).
        $('section-event-fee').hidden = false;
        await loadEventFeeEvents();
        await loadDiscountedEvents();
    }

    // ------------------------------------------------------------------ per-event platform-fee discount (Brief F 16)
    // One event only, never the whole organizer; either a discounted percent or a fixed amount off the fee.

    async function loadEventFeeEvents() {
        const sel = $('eventFeeSelect');
        const r = await api('/admin/events?per_page=100');
        sel.textContent = '';
        const first = document.createElement('option');
        first.value = '';
        if (handleError(r)) return;
        const rows = (r.data.data || []).filter((e) => e.status !== 'cancelled');
        first.textContent = rows.length ? 'Choose an event' : 'No events yet';
        sel.appendChild(first);
        rows.forEach((e) => { const o = document.createElement('option'); o.value = e.id; o.textContent = e.code + ' · ' + e.title; sel.appendChild(o); });
        if (rows.length) { sel.value = rows[0].id; await loadEventFee(); }
    }

    function eventFeeText(d) {
        if (!d.has_discount) return d.event_code + ' · ' + d.event_title + ': no discount — the platform fee is the default ' + d.default_fee_percent + '%.';
        if (d.platform_fee_percent_override !== null && d.platform_fee_percent_override !== undefined) {
            return d.event_code + ' · ' + d.event_title + ': discounted fee ' + d.platform_fee_percent_override + '% (default ' + d.default_fee_percent + '%). Applies to this event only.';
        }
        return d.event_code + ' · ' + d.event_title + ': ৳' + (d.platform_fee_discount_amount_minor / 100) + ' off the platform fee (default ' + d.default_fee_percent + '%). Applies to this event only.';
    }

    // Brief G item 17 (§K1): "Discounted events" list at the bottom of the fee page, with a total count.
    // Computed from stored discounts via the list API — never hardcoded. The count line always renders
    // ("0 events on discount" when none); the table shows only when at least one event is discounted.

    function discountedFeeText(d) {
        if (d.platform_fee_percent_override !== null && d.platform_fee_percent_override !== undefined) {
            return d.platform_fee_percent_override + '% (default ' + d.default_fee_percent + '%)';
        }
        return '৳' + (d.platform_fee_discount_amount_minor / 100) + ' off the fee (default ' + d.default_fee_percent + '%)';
    }

    async function loadDiscountedEvents() {
        const section = $('section-discounted-events');
        section.hidden = false;
        const r = await api('/admin/events/platform-fee-discounts');
        if (handleError(r)) return;
        const rows = (r.data && r.data.data) || [];
        const total = (r.data && typeof r.data.total === 'number') ? r.data.total : rows.length;
        $('discountedEventsCount').textContent = total + (total === 1 ? ' event' : ' events') + ' on discount';
        const body = $('discountedEventsBody');
        body.textContent = '';
        rows.forEach((d) => {
            const tr = document.createElement('tr');
            const eventCell = document.createElement('td');
            eventCell.textContent = d.event_code + ' · ' + d.event_title;
            const feeCell = document.createElement('td');
            feeCell.textContent = discountedFeeText(d);
            tr.appendChild(eventCell);
            tr.appendChild(feeCell);
            body.appendChild(tr);
        });
        $('discountedEventsTableWrap').hidden = rows.length === 0;
        $('discountedEventsEmpty').hidden = rows.length !== 0;
    }

    async function loadEventFee() {
        // Brief G item 18 (§K2): switching events must never leave a stale green
        // "saved" toast on screen — the banner belongs to the previous event's save,
        // not to this selector change. Clear it before loading the new event.
        banner('');
        const id = $('eventFeeSelect').value;
        if (!id) { $('eventFeeInfo').textContent = ''; $('eventFeePercent').value = ''; $('eventFeeAmount').value = ''; S.eventFeeLoaded = null; return; }
        const r = await api('/admin/events/' + encodeURIComponent(id) + '/platform-fee');
        if (handleError(r)) { S.eventFeeLoaded = null; return; }
        const d = r.data.data || {};
        $('eventFeePercent').value = d.platform_fee_percent_override === null || d.platform_fee_percent_override === undefined ? '' : d.platform_fee_percent_override;
        $('eventFeeAmount').value = d.platform_fee_discount_amount_minor === null || d.platform_fee_discount_amount_minor === undefined ? '' : (d.platform_fee_discount_amount_minor / 100);
        // Brief G item 18 (§K2): remember what the server just loaded, so a later submit can tell
        // a real change from a re-save of the same values.
        S.eventFeeLoaded = { pct: d.platform_fee_percent_override ?? null, amt: d.platform_fee_discount_amount_minor ?? null };
        $('eventFeeInfo').textContent = eventFeeText(d);
    }

    async function saveEventFee(ev) {
        ev.preventDefault();
        const id = $('eventFeeSelect').value;
        if (!id) { banner('Choose an event first.', 'warn'); return; }
        const pct = $('eventFeePercent').value === '' ? null : Number($('eventFeePercent').value);
        const amt = $('eventFeeAmount').value === '' ? null : Math.round(Number($('eventFeeAmount').value) * 100);
        if (pct !== null && amt !== null) { banner('Set either a discounted percent or a fixed amount off — not both.', 'warn'); return; }
        if (pct !== null && !(pct >= 0 && pct <= 10)) { banner('The discounted fee must be between 0% and 10%.', 'warn'); return; }
        if (amt !== null && !(amt >= 0)) { banner('The fixed amount off must be ৳0 or more.', 'warn'); return; }
        // Brief G item 18 (§K2): the "saved" toast must fire only on an actual save. A submit
        // carrying exactly the values already loaded (e.g. a submit triggered while merely
        // changing the event selector, with no save intended) is a no-op, not a save: skip the
        // PUT and say so, instead of claiming the discount was saved.
        const loaded = S.eventFeeLoaded;
        if (loaded && pct === loaded.pct && amt === loaded.amt) { banner('Nothing to save — the discount is already as shown.', ''); return; }
        const r = await api('/admin/events/' + encodeURIComponent(id) + '/platform-fee', { method: 'PUT', body: { platform_fee_percent_override: pct, platform_fee_discount_amount_minor: amt } });
        if (handleError(r)) return;
        const saved = r.data.data || {};
        S.eventFeeLoaded = { pct: saved.platform_fee_percent_override ?? null, amt: saved.platform_fee_discount_amount_minor ?? null };
        $('eventFeeInfo').textContent = eventFeeText(r.data.data || {});
        await loadDiscountedEvents();
        banner('Per-event fee discount saved.', 'ok');
    }

    async function clearEventFee(ev) {
        ev.preventDefault();
        const id = $('eventFeeSelect').value;
        if (!id) { banner('Choose an event first.', 'warn'); return; }
        const r = await api('/admin/events/' + encodeURIComponent(id) + '/platform-fee', { method: 'PUT', body: { platform_fee_percent_override: null, platform_fee_discount_amount_minor: null } });
        if (handleError(r)) return;
        $('eventFeePercent').value = '';
        $('eventFeeAmount').value = '';
        const cleared = r.data.data || {};
        S.eventFeeLoaded = { pct: cleared.platform_fee_percent_override ?? null, amt: cleared.platform_fee_discount_amount_minor ?? null };
        $('eventFeeInfo').textContent = eventFeeText(r.data.data || {});
        await loadDiscountedEvents();
        banner('Discount cleared — the event is back to the default 10%.', 'ok');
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
        $('activityRetryBtn').hidden = true;
        const p = new URLSearchParams();
        p.set('page', String(S.activityPage));
        p.set('per_page', '25');
        // Brief F point 19: the fetch is retried ONCE on a network failure or a 5xx — the log used to
        // stay blank until a manual refresh. A failed fetch never wipes the server-rendered first page.
        let r;
        try { r = await api('/admin/activity?' + p.toString()); } catch (e) { r = { status: 0, ok: false, data: {} }; }
        if (!r.ok && (r.status === 0 || r.status >= 500)) {
            await new Promise((resolve) => setTimeout(resolve, 800));
            try { r = await api('/admin/activity?' + p.toString()); } catch (e) { r = { status: 0, ok: false, data: {} }; }
        }
        if (r.status === 403) { $('section-activity').hidden = true; return; }
        if (!r.ok) {
            if (r.status !== 401) { $('activityInfo').textContent = 'Activity could not be loaded just now — the entries below are from the page load.'; $('activityRetryBtn').hidden = false; }
            handleError(r);
            return;
        }
        body.textContent = '';
        const rows = r.data.data || [];
        S.activityLast = (r.data.meta && r.data.meta.last_page) || 1;
        const total = (r.data.meta && r.data.meta.total) || 0;
        $('activityInfo').textContent = total ? ('Page ' + S.activityPage + ' of ' + S.activityLast + ' · ' + total + ' entries, newest first') : 'No activity yet.';
        $('activityPrevBtn').disabled = S.activityPage <= 1;
        $('activityNextBtn').disabled = S.activityPage >= S.activityLast;
        rows.forEach((a) => {
            const tr = body.insertRow();
            tr.className = 'activity-row';
            tr.setAttribute('data-activity', a.id || '');
            cell(tr, a.created_at ? localTime(a.created_at) : '');
            cell(tr, a.action);
            cell(tr, a.result);
            cell(tr, (a.actor && a.actor.name) || '—');
            cell(tr, a.event_code ? (a.resource_type + ' · ' + a.event_code) : (a.resource_type + (a.resource_id ? ' · ' + a.resource_id : '')));
            // Row detail (Brief F point 19): the reason/metadata — e.g. a callback rejection's reason —
            // reads here instead of needing a database read.
            const detail = body.insertRow();
            detail.className = 'activity-detail';
            detail.hidden = true;
            const td = document.createElement('td');
            td.colSpan = 5;
            const meta = a.metadata || {};
            if (meta.reason) {
                const reason = document.createElement('p');
                const b = document.createElement('b');
                b.textContent = 'Reason: ';
                reason.appendChild(b);
                reason.appendChild(document.createTextNode(String(meta.reason)));
                td.appendChild(reason);
            }
            if (meta && Object.keys(meta).length) {
                const pre = document.createElement('pre');
                pre.className = 'meta-pre';
                pre.textContent = JSON.stringify(meta, null, 2);
                td.appendChild(pre);
            }
            const idLine = document.createElement('p');
            idLine.className = 'muted small';
            idLine.textContent = 'Entry ' + (a.id || '') + (a.created_at ? ' · ' + localTime(a.created_at) : '');
            td.appendChild(idLine);
            detail.appendChild(td);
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

    // ------------------------------------------------------------------ console pages (Phase 4 wholesale panel)
    // One page at a time, picked from the sidebar (#hash). The dashboard loads at sign-in; the list pages load the
    // first time they are opened, and again whenever they are reopened (no stale copy is kept between visits).

    const PAGES = ['dashboard', 'analytics', 'organizers', 'approvals', 'events', 'studio', 'orders', 'balance', 'custom-ticket', 'fee', 'qr-rules', 'service-charge', 'settings', 'colors', 'users', 'staff', 'activity'];

    // ------------------------------------------------------------------ theme colours (Brief E §3)
    // GET/PUT/DELETE /api/admin/brand-theme. After a change the page re-links /theme.css with the new version, so
    // this page shows the new colours at once; every other page picks them up on its next load.
    function applyThemeVersion(version) {
        document.querySelectorAll('link[rel="stylesheet"][href^="/theme.css"]').forEach((l) => { l.href = '/theme.css?v=' + encodeURIComponent(version); });
    }
    // Brief E follow-up item 6: the hex textbox next to each picker. Picker input writes the textbox;
    // typing a valid #RRGGBB in the textbox writes the picker. An invalid textbox value is marked and
    // never reaches the picker (the server also rejects it with 422 on save).
    const HEX_RE = /^#[0-9A-Fa-f]{6}$/;
    function syncHexFromPicker(picker) {
        const hex = document.querySelector('#colorsForm input[data-hex-for="' + picker.dataset.color + '"]');
        if (hex) { hex.value = picker.value.toUpperCase(); hex.removeAttribute('aria-invalid'); }
    }
    function syncPickerFromHex(hex) {
        const v = hex.value.trim();
        if (!HEX_RE.test(v)) { hex.setAttribute('aria-invalid', 'true'); return; }
        hex.removeAttribute('aria-invalid');
        hex.value = v.toUpperCase();
        const picker = document.querySelector('#colorsForm input[data-color="' + hex.dataset.hexFor + '"]');
        if (picker) picker.value = v.toLowerCase();
    }
    function showColors(d) {
        document.querySelectorAll('#colorsForm input[data-color]').forEach((i) => { if (d.colors && d.colors[i.dataset.color]) { i.value = d.colors[i.dataset.color].toLowerCase(); syncHexFromPicker(i); } });
        $('colorsInfo').textContent = d.is_default ? 'Using the default colours.' : 'Using your own colours. Reset to default goes back to the original look.';
        if (d.version) applyThemeVersion(d.version);
    }
    async function loadColors() {
        const r = await api('/admin/brand-theme');
        if (r.status === 403) { $('colorsInfo').textContent = 'Only a Super Admin or an Admin with home page rights can change the colours.'; return; }
        if (handleError(r)) return;
        showColors(r.data.data || {});
    }
    async function saveColors(ev) {
        ev.preventDefault();
        const colors = {};
        document.querySelectorAll('#colorsForm input[data-color]').forEach((i) => { colors[i.dataset.color] = i.value.toUpperCase(); });
        const r = await api('/admin/brand-theme', { method: 'PUT', body: { colors } });
        if (r.status === 422) {
            const errs = (r.data && r.data.errors) || {};
            const first = Object.keys(errs).map((k) => errs[k][0])[0];
            banner(first || 'Check the colours.', 'warn');
            return;
        }
        if (handleError(r)) return;
        showColors(r.data.data || {});
        banner('Colours saved. All pages use them now.', 'good');
    }
    async function resetColors() {
        if (!window.confirm('Go back to the default colours?')) return;
        const r = await api('/admin/brand-theme', { method: 'DELETE' });
        if (handleError(r)) return;
        showColors(r.data.data || {});
        banner('Back to the default colours.', 'good');
    }

    function showPage(name) {
        if (PAGES.indexOf(name) < 0) name = 'dashboard';
        S.page = name;
        document.querySelectorAll('.page[data-page]').forEach((p) => { p.hidden = p.dataset.page !== name; });
        document.querySelectorAll('.side-link').forEach((a) => {
            if (a.dataset.page === name) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current');
        });
        // Brief K: a failing page loader must not surface as an unhandled rejection
        // or stop the page switch; the section keeps its empty state.
        const run = (fn) => { try { const r = fn(); if (r && r.catch) r.catch(() => {}); } catch (e) { /* empty state stays */ } };
        if (name === 'orders') run(loadOrders);
        else if (name === 'balance') run(loadBalance);
        else if (name === 'custom-ticket') run(loadCustomTicketOptions);
        else if (name === 'analytics') run(loadAnalytics);
        else if (name === 'events') run(loadEvents);
        else if (name === 'organizers') run(loadOrganizers);
        else if (name === 'studio') run(loadStudioEvents);
        else if (name === 'colors') run(loadColors);
        // Brief K: every sidebar page re-reads its data when opened — a page that only
        // loaded at sign-in looked dead/stale when its sidebar link was clicked again.
        else if (name === 'dashboard') { [loadKpis, loadQueues, loadRecentOrders, loadRecentScans, loadDashOrganizers, loadDashEvents, loadGateways].forEach(run); }
        else if (name === 'approvals') run(loadApprovals);
        else if (name === 'users') { run(loadUsers); run(loadDevices); }
        else if (name === 'staff') { run(loadStaff); run(loadConnect); }
        else if (name === 'activity') run(loadActivity);
        else if (name === 'fee' || name === 'settings') run(loadSettings);
        window.scrollTo(0, 0);
    }

    function routeFromHash() { showPage((location.hash || '#dashboard').slice(1)); }

    function statusCell(tr, status, label) {
        const td = cell(tr, label || String(status || '').replace(/_/g, ' '));
        td.className = 'status-' + status;
        return td;
    }

    function emptyRow(body, cols, text) {
        const tr = body.insertRow();
        const td = cell(tr, text, 'muted');
        td.colSpan = cols;
    }

    function codeTitle(tr, code, title) {
        const td = document.createElement('td');
        const b = document.createElement('b');
        b.textContent = title || '';
        const sub = document.createElement('span');
        sub.className = 'sub mono';
        sub.textContent = code || '';
        td.append(b, sub);
        tr.appendChild(td);
        return td;
    }

    // ---- orders (shared read model: the same rows the organizer's Orders page reads, platform-wide here)

    function orderRow(body, o, full) {
        const tr = body.insertRow();
        cell(tr, o.code, 'mono');
        cell(tr, o.paid_at ? localTime(o.paid_at) : (o.created_at ? localTime(o.created_at) : '—'));
        codeTitle(tr, o.event && o.event.code, o.event && o.event.title);
        if (full) cell(tr, o.organizer ? (o.organizer.name || '') : '—');
        if (full) cell(tr, o.customer ? (o.customer.name || '') + (o.customer.email ? ' · ' + o.customer.email : '') : '—');
        cell(tr, o.tickets, 'num');
        cell(tr, money(o.total_minor), 'num');
        statusCell(tr, o.status);
        // Brief J: every paid order's tickets can be viewed and downloaded as PDFs from here.
        if (full) {
            const td = document.createElement('td');
            if (o.status === 'paid' && o.code) {
                const b = document.createElement('button');
                b.type = 'button';
                b.className = 'btn';
                b.textContent = 'View / PDF';
                b.dataset.order = o.code;
                td.appendChild(b);
            }
            tr.appendChild(td);
        }
    }

    // Brief E follow-up item 1: the organizer dropdown is filled from the per-organizer totals the orders
    // endpoint returns, so it lists exactly the organizers that have orders under the current status/search.
    function fillOrganizerFilter(totals) {
        const sel = $('fOrderOrganizer');
        const current = sel.value;
        sel.textContent = '';
        const all = document.createElement('option');
        all.value = '';
        all.textContent = 'All';
        sel.appendChild(all);
        (totals || []).forEach((t) => {
            const o = document.createElement('option');
            o.value = t.organizer.id;
            o.textContent = t.organizer.name + ' (' + t.orders + ')';
            sel.appendChild(o);
        });
        sel.value = (totals || []).some((t) => t.organizer.id === current) ? current : '';
    }

    function showOrganizerTotals(totals, summary) {
        const el = $('ordersOrganizerTotals');
        const parts = [];
        // Brief F point 13: the summary covers the EXACT rows below it (after every filter), so it
        // can never disagree with them. Brief G item 5 (§F defect 1): the per-organizer lines are
        // the breakdown over that same exact set — the wider organizer_totals still feed the
        // dropdown only, and are never shown here.
        if (summary) parts.push(summary.orders + ' orders · ' + summary.orders_paid + ' paid · ' + money(summary.gross_minor || 0) + ' (all matching orders)');
        if (totals && totals.length) parts.push(totals.map((t) => t.organizer.name + ': ' + t.orders + ' orders · ' + t.orders_paid + ' paid · ' + money(t.gross_minor)).join('  |  '));
        el.textContent = parts.join(' — ');
    }

    // Brief F point 13: the event filter's options come from the admin events list (cached after the first load).
    async function fillOrderEventFilter() {
        const sel = $('fOrderEvent');
        if (!S.adminOrderEvents) {
            // Brief G §F2: a stalled or failed prefetch must never fail the orders list — it only
            // fills the Event dropdown, so it fails silent and leaves "All events" in place.
            let r;
            try {
                r = await api('/admin/events?per_page=100');
            } catch (e) { return; }
            if (!r.ok) return;
            S.adminOrderEvents = Array.isArray(r.data.data) ? r.data.data : [];
        }
        const current = sel.value;
        sel.textContent = '';
        const all = document.createElement('option');
        all.value = '';
        all.textContent = 'All events';
        sel.appendChild(all);
        S.adminOrderEvents.forEach((e) => {
            const o = document.createElement('option');
            o.value = e.id;
            o.textContent = e.title + ' (' + e.code + ')';
            sel.appendChild(o);
        });
        sel.value = S.adminOrderEvents.some((e) => e.id === current) ? current : '';
    }

    async function loadRecentOrders() {
        const body = $('recentOrdersBody');
        $('section-recent-orders').hidden = false;
        const r = await api('/admin/orders?per_page=5');
        if (r.status === 403) { $('section-recent-orders').hidden = true; return; }
        if (handleError(r)) { body.textContent = ''; return; }
        body.textContent = '';
        const rows = r.data.data || [];
        if (!rows.length) emptyRow(body, 6, 'No orders yet.');
        rows.forEach((o) => orderRow(body, o, false));
    }

    async function loadOrders() {
        const body = $('ordersBody');
        // Brief G §F2: read the filters BEFORE the event options refill — rebuilding the
        // select below must not drop a chosen event between reading the filters and fetching.
        const status = $('fOrderStatus').value;
        const organizer = $('fOrderOrganizer').value;
        const event = $('fOrderEvent').value;
        const from = $('fOrderFrom').value;
        const to = $('fOrderTo').value;
        const q = $('fOrderQ').value.trim();
        // The event filter's options refill in the background. Awaiting /admin/events first
        // left the orders table empty whenever that call stalled or failed on a direct deep
        // link (/admin#orders), while every other console page renders its own data straight
        // away. The list no longer waits for it; a dead prefetch just leaves "All events".
        fillOrderEventFilter().catch(() => {});
        const p = new URLSearchParams();
        if (status) p.set('status', status);
        if (organizer) p.set('organizer_id', organizer);
        if (event) p.set('event_id', event);
        if (from) p.set('from', from);
        if (to) p.set('to', to);
        if (q) p.set('q', q);
        p.set('page', String(S.ordersPage));
        p.set('per_page', '25');
        // A network failure fetching the list used to die silently (unhandled rejection, empty
        // table, no message); say so plainly so the admin retries by reopening Orders.
        const r = await api('/admin/orders?' + p.toString()).catch(() => null);
        if (!r) { body.textContent = ''; $('ordersInfo').textContent = 'Orders could not be loaded. Open Orders again to retry.'; return; }
        if (r.status === 403) { body.textContent = ''; $('ordersInfo').textContent = 'This account has no platform-wide orders grant.'; return; }
        if (handleError(r)) { body.textContent = ''; return; }
        body.textContent = '';
        const rows = r.data.data || [];
        fillOrganizerFilter(r.data.organizer_totals);
        showOrganizerTotals(r.data.organizer_breakdown, r.data.summary);
        S.ordersLast = (r.data.meta && r.data.meta.last_page) || 1;
        const total = (r.data.meta && r.data.meta.total) || 0;
        $('ordersInfo').textContent = total ? ('Page ' + S.ordersPage + ' of ' + S.ordersLast + ' · ' + total + ' orders, newest first') : 'No orders match.';
        $('ordersPrevBtn').disabled = S.ordersPage <= 1;
        $('ordersNextBtn').disabled = S.ordersPage >= S.ordersLast;
        if (!rows.length) emptyRow(body, 9, 'No orders match.');
        rows.forEach((o) => orderRow(body, o, true));
        loadDrafts().catch(() => {}); // Brief N item 5: Incomplete/Drafts under the orders list
    }

    // ---- Brief N item 5: incomplete-checkout drafts + unified lead export (admin-only API).
    function draftParams() {
        const p = new URLSearchParams();
        const completeness = $('fDraftCompleteness').value;
        p.set('completeness', completeness);
        p.set('status', completeness === 'incomplete' ? 'incomplete' : 'all');
        p.set('purchased_before', $('fDraftPurchased').value);
        p.set('archived', $('fDraftArchived').value);
        if ($('fDraftOrganizer').value) p.set('organizer_id', $('fDraftOrganizer').value);
        else if ($('fDraftOrganizerQ').value.trim()) p.set('organizer_q', $('fDraftOrganizerQ').value.trim());
        if ($('fDraftEvent').value) p.set('event_id', $('fDraftEvent').value);
        if ($('fDraftFrom').value) p.set('from', $('fDraftFrom').value);
        if ($('fDraftTo').value) p.set('to', $('fDraftTo').value);
        return p;
    }

    function fillDraftSelect(id, options, allLabel, label) {
        const sel = $(id);
        const current = sel.value;
        sel.textContent = '';
        const all = document.createElement('option');
        all.value = ''; all.textContent = allLabel; sel.appendChild(all);
        (options || []).forEach((o) => {
            const opt = document.createElement('option');
            opt.value = o.id; opt.textContent = label(o); sel.appendChild(opt);
        });
        sel.value = (options || []).some((o) => o.id === current) ? current : '';
    }

    async function loadDrafts() {
        const body = $('draftsBody');
        if (!body) return;
        const p = draftParams();
        p.set('page', String(S.draftsPage));
        p.set('per_page', '25');
        const r = await api('/admin/checkout-drafts?' + p.toString()).catch(() => null);
        if (!r) { body.textContent = ''; $('draftsInfo').textContent = 'Drafts could not be loaded. Open Orders again to retry.'; return; }
        if (r.status === 403) { body.textContent = ''; $('draftsInfo').textContent = 'This account has no platform-wide orders grant.'; return; }
        if (handleError(r)) { body.textContent = ''; return; }
        if (Array.isArray(r.data.organizers) && r.data.organizers.length) S.draftOrganizers = r.data.organizers;
        fillDraftSelect('fDraftOrganizer', S.draftOrganizers, 'All organizers', (o) => o.name);
        fillDraftSelect('fDraftEvent', r.data.events, 'All events', (e) => e.title + ' (' + e.code + ')');
        body.textContent = '';
        const rows = r.data.data || [];
        S.draftsLast = (r.data.meta && r.data.meta.last_page) || 1;
        const total = (r.data.meta && r.data.meta.total) || 0;
        $('draftsInfo').textContent = total
            ? ('Page ' + S.draftsPage + ' of ' + S.draftsLast + ' · ' + total + ' drafts, newest first. Archived, never deleted.')
            : 'No drafts match. Half-filled checkouts appear here as buyers type.';
        $('draftsPrevBtn').disabled = S.draftsPage <= 1;
        $('draftsNextBtn').disabled = S.draftsPage >= S.draftsLast;
        if (!rows.length) emptyRow(body, 11, 'No drafts match.');
        rows.forEach((d) => {
            const tr = body.insertRow();
            cell(tr, d.name || '—');
            cell(tr, d.phone || '—', 'mono');
            cell(tr, d.email || '—');
            codeTitle(tr, d.event && d.event.code, d.event && d.event.title);
            cell(tr, d.organizer ? d.organizer.name : '—');
            cell(tr, d.category || '—');
            cell(tr, d.quantity, 'num');
            cell(tr, d.updated_at ? localTime(d.updated_at) : '—');
            statusCell(tr, d.converted ? 'paid' : 'pending_payment',
                (d.converted ? 'Converted' + (d.order_code ? ' · ' + d.order_code : '') : 'Incomplete') + (d.archived ? ' · archived' : ''));
            cell(tr, d.purchased_before ? 'Yes' : 'No');
            const td = document.createElement('td');
            const b = document.createElement('button');
            b.type = 'button'; b.className = 'btn';
            b.textContent = d.archived ? 'Unarchive' : 'Archive';
            b.dataset.draftArchive = d.id;
            b.dataset.archived = d.archived ? '1' : '';
            td.appendChild(b);
            tr.appendChild(td);
        });
    }

    async function exportDrafts() {
        const btn = $('draftsExportBtn');
        btn.disabled = true;
        try {
            const res = await fetch(API + '/admin/checkout-drafts/export.csv?' + draftParams().toString(), {
                headers: { Accept: 'text/csv', Authorization: 'Bearer ' + S.token },
                credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
            });
            if (!res.ok) { banner(res.status === 403 ? 'This account cannot export leads.' : 'Export failed (' + res.status + ').', 'bad'); return; }
            const blob = await res.blob();
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url; a.download = 'checkout-leads.csv';
            document.body.appendChild(a); a.click(); a.remove();
            window.setTimeout(() => URL.revokeObjectURL(url), 5000);
            banner('Lead list exported (full phone numbers included).', 'good');
        } catch (e) {
            banner('No connection. Check the network and try again.', 'warn');
        } finally { btn.disabled = false; }
    }

    function topSearch(ev) {
        ev.preventDefault();
        $('fOrderQ').value = $('topSearchInput').value.trim();
        S.ordersPage = 1;
        if (location.hash !== '#orders') location.hash = '#orders'; else loadOrders();
    }

    // ---- balance (Brief F point 25, Group E): money held on the platform.
    // Totals (money in + commission to Tickabo) with a date filter — this month,
    // lifetime, or a custom from–to range — then per organizer; clicking an
    // organizer drills into their events, clicking an event shows its ticket
    // breakdown. All figures come from GET /api/admin/balance (paid orders only).

    function balanceParams() {
        const p = new URLSearchParams();
        const range = $('fBalanceRange').value || 'lifetime';
        p.set('range', range);
        if (range === 'custom') {
            if ($('fBalanceFrom').value) p.set('from', $('fBalanceFrom').value);
            if ($('fBalanceTo').value) p.set('to', $('fBalanceTo').value);
        }
        if ($('fBalanceOrganizerQ').value.trim()) p.set('organizer_q', $('fBalanceOrganizerQ').value.trim());
        if (S.balanceOrganizer) p.set('organizer_id', S.balanceOrganizer);
        if (S.balanceEvent) p.set('event_id', S.balanceEvent);
        return p;
    }

    // Brief G item 8 (§H1): the custom-range error banner must clear as soon
    // as the filter state is valid again — range changed away from custom, or
    // both custom dates now filled — instead of lingering until the next
    // successful load.
    function balanceRangeValid() {
        const range = $('fBalanceRange').value || 'lifetime';
        return range !== 'custom' || ($('fBalanceFrom').value && $('fBalanceTo').value);
    }

    function showBalanceTotals(t) {
        $('balGross').textContent = money2(t.gross_minor);
        $('balCommission').textContent = money2(t.commission_minor);
        $('balNet').textContent = money2(t.net_minor);
        $('balHeld').textContent = money2(t.balance_minor);
        $('balPayouts').textContent = money2(t.payouts_sent_minor);
    }

    function categoryText(cats) {
        if (!cats || !cats.length) return '—';
        return cats.map((c) => (c.ticket_type ? c.ticket_type.name : '') + ' × ' + c.tickets_sold + ' (' + money2(c.gross_minor) + ')').join(' · ');
    }

    // Brief G item 11 (§H4): the organizer dropdown is filled from the per-organizer rows the
    // balance endpoint returns, so it lists exactly the organizers with paid orders in scope —
    // the same pattern as the Orders page's Organizer filter.
    function fillBalanceOrganizerFilter(organizers) {
        const sel = $('fBalanceOrganizer');
        const current = sel.value;
        sel.textContent = '';
        const all = document.createElement('option');
        all.value = '';
        all.textContent = 'All';
        sel.appendChild(all);
        (organizers || []).forEach((o) => {
            const opt = document.createElement('option');
            opt.value = o.organizer.id;
            opt.textContent = o.organizer.name + ' (' + o.orders_paid + ' paid)';
            sel.appendChild(opt);
        });
        sel.value = (organizers || []).some((o) => o.organizer.id === current) ? current : '';
    }

    // Brief N item 6: cleared payments, date + amount each time (sent payouts only).
    function renderBalanceHistory(rows) {
        const body = $('balanceHistoryBody');
        if (!body) return;
        body.textContent = '';
        if (!rows.length) { emptyRow(body, 5, 'No cleared payments in this range yet.'); return; }
        rows.forEach((h) => {
            const tr = body.insertRow();
            cell(tr, h.cleared_at ? new Date(h.cleared_at).toLocaleString() : '—');
            cell(tr, h.organizer ? (h.organizer.name || '—') : '—');
            cell(tr, h.event ? (h.event.title + ' (' + h.event.code + ')') : '— (organizer level)');
            cell(tr, money2(h.amount_minor), 'num');
            cell(tr, h.method || '—');
        });
    }

    async function loadBalance() {
        // Brief G item 9 (§H2): a non-custom range has no From/To — clear any
        // stale custom dates so the fields cannot contradict the subtitle
        // ("Range: lifetime") and the lifetime totals.
        if (($('fBalanceRange').value || 'lifetime') !== 'custom') {
            $('fBalanceFrom').value = '';
            $('fBalanceTo').value = '';
        }
        // Brief G item 8 (§H1): a fresh load supersedes any earlier error
        // banner — the 422 "custom range needs both dates" toast must not
        // survive a successful apply or a return to Lifetime. If this load
        // itself fails, handleError() below re-shows the fresh message.
        banner('');
        const r = await api('/admin/balance?' + balanceParams().toString());
        if (r.status === 403) { $('balanceInfo').textContent = 'This account has no platform-wide orders grant.'; return; }
        if (handleError(r)) return;
        const d = r.data.data || {};
        showBalanceTotals(d.totals || {});
        if (Array.isArray(d.organizer_options)) fillOrganizerOptions($('fBalanceOrganizer'), d.organizer_options, 'All');
        renderBalanceHistory(d.payment_history || []);
        // Brief G item 11 (§H4): keep the dropdown showing the drilled-in organizer (its option
        // came from the last full-view fill); the full view refills the options below.
        if (S.balanceOrganizer) {
            const sel = $('fBalanceOrganizer');
            if (sel.querySelector('option[value="' + S.balanceOrganizer + '"]')) sel.value = S.balanceOrganizer;
        }
        const range = d.range || 'lifetime';
        $('balanceInfo').textContent = 'Money held on the platform, after the platform commission. Paid orders only. Range: ' + range + '.';
        const detail = $('section-balance-detail');
        const body = $('balanceBody');
        body.textContent = '';
        if (S.balanceEvent && d.categories) {
            // Event drill-down: one row, with the per-category breakdown.
            $('balanceCrumb').textContent = (d.event ? d.event.title : 'Event') + ' — use “All organizers” to go back.';
            detail.hidden = false;
            const db = $('balanceDetailBody');
            db.textContent = '';
            const tr = db.insertRow();
            codeTitle(tr, d.event && d.event.code, d.event && d.event.title);
            cell(tr, d.totals.orders_paid, 'num');
            cell(tr, d.totals.tickets_sold, 'num');
            cell(tr, money2(d.totals.gross_minor), 'num');
            cell(tr, money2(d.totals.commission_minor), 'num');
            cell(tr, money2(d.totals.net_minor), 'num');
            cell(tr, money2(d.totals.payouts_sent_minor), 'num');
            cell(tr, money2(d.totals.balance_minor), 'num');
            cell(tr, categoryText(d.categories));
            cell(tr, '');
            emptyRow(body, 8, 'Showing one event above. Clear the drill-down to see all organizers.');
            return;
        }
        detail.hidden = true;
        if (S.balanceOrganizer && d.events) {
            $('balanceCrumb').textContent = (d.organizer ? d.organizer.name : 'Organizer') + ' — ' + d.events.length + ' event(s). Use “All organizers” to go back.';
            const db = $('balanceDetailBody');
            db.textContent = '';
            detail.hidden = false;
            if (!d.events.length) emptyRow(db, 10, 'No events with paid orders in this range.');
            d.events.forEach((ev) => {
                const tr = db.insertRow();
                codeTitle(tr, ev.event && ev.event.code, ev.event && ev.event.title);
                cell(tr, ev.orders_paid, 'num');
                cell(tr, ev.tickets_sold, 'num');
                cell(tr, money2(ev.gross_minor), 'num');
                cell(tr, money2(ev.commission_minor), 'num');
                cell(tr, money2(ev.net_minor), 'num');
                cell(tr, money2(ev.payouts_sent_minor), 'num');
                cell(tr, money2(ev.remaining_minor), 'num');
                cell(tr, categoryText(ev.categories));
                const actions = document.createElement('td');
                const btn = document.createElement('button');
                btn.className = 'btn small';
                btn.type = 'button';
                btn.textContent = 'Tickets';
                btn.addEventListener('click', () => { S.balanceEvent = ev.event.id; loadBalance(); });
                actions.appendChild(btn);
                tr.appendChild(actions);
            });
            emptyRow(body, 8, 'Showing one organizer above. Clear the drill-down to see all organizers.');
            return;
        }
        $('balanceCrumb').textContent = '';
        const rows = d.organizers || [];
        if (!Array.isArray(d.organizer_options)) fillBalanceOrganizerFilter(rows);
        if (!rows.length) emptyRow(body, 8, 'No paid orders in this range yet.');
        rows.forEach((o) => {
            const tr = body.insertRow();
            cell(tr, o.organizer ? (o.organizer.name || '') : '—');
            cell(tr, o.events_count, 'num');
            cell(tr, o.orders_paid, 'num');
            cell(tr, o.tickets_sold, 'num');
            cell(tr, money2(o.gross_minor), 'num');
            cell(tr, money2(o.commission_minor), 'num');
            cell(tr, money2(o.balance_minor), 'num');
            const actions = document.createElement('td');
            const btn = document.createElement('button');
            btn.className = 'btn small';
            btn.type = 'button';
            btn.textContent = 'Events';
            btn.addEventListener('click', () => { S.balanceEvent = null; S.balanceOrganizer = o.organizer.id; loadBalance(); });
            actions.appendChild(btn);
            tr.appendChild(actions);
        });
    }

    // ---- custom ticket (Brief F point 24, Group E): admin-only exceptional tickets.
    // Cascading selects (organizer → event → category) from
    // GET /api/admin/complimentary-tickets/options, then POST to generate.
    // Name / phone / email are all optional; quantity 1–100 per generation.

    function fillSelect(sel, items, label, valueOf) {
        sel.textContent = '';
        const first = document.createElement('option');
        first.value = '';
        first.textContent = label;
        sel.appendChild(first);
        (items || []).forEach((it) => {
            const o = document.createElement('option');
            o.value = valueOf(it);
            o.textContent = it.title ? (it.title + (it.code ? ' (' + it.code + ')' : '')) : (it.name || '');
            if (it.status && it.status !== 'published' && sel === $('ctEvent')) o.textContent += ' — ' + it.status;
            if (it.price_minor !== undefined && sel === $('ctType')) o.textContent += ' — ' + money(it.price_minor) + ' · ' + it.available + ' left';
            sel.appendChild(o);
        });
    }

    async function loadCustomTicketOptions() {
        const r = await api('/admin/complimentary-tickets/options');
        if (r.status === 403) { $('ctInfo').textContent = 'This account cannot generate custom tickets.'; return; }
        if (handleError(r)) return;
        fillSelect($('ctOrganizer'), (r.data.data || {}).organizers, 'Select an organizer', (o) => o.id);
        $('ctEvent').disabled = true;
        $('ctType').disabled = true;
    }

    async function loadCustomTicketEvents() {
        const orgId = $('ctOrganizer').value;
        fillSelect($('ctEvent'), [], 'Select an event', (e) => e.id);
        fillSelect($('ctType'), [], 'Select a category', (t) => t.id);
        $('ctType').disabled = true;
        if (!orgId) { $('ctEvent').disabled = true; return; }
        const r = await api('/admin/complimentary-tickets/options?organizer_id=' + encodeURIComponent(orgId));
        if (handleError(r)) return;
        fillSelect($('ctEvent'), (r.data.data || {}).events, 'Select an event', (e) => e.id);
        $('ctEvent').disabled = false;
    }

    async function loadCustomTicketTypes() {
        const eventId = $('ctEvent').value;
        fillSelect($('ctType'), [], 'Select a category', (t) => t.id);
        if (!eventId) { $('ctType').disabled = true; return; }
        const r = await api('/admin/complimentary-tickets/options?event_id=' + encodeURIComponent(eventId));
        if (handleError(r)) return;
        fillSelect($('ctType'), (r.data.data || {}).ticket_types, 'Select a category', (t) => t.id);
        $('ctType').disabled = false;
    }

    // Brief J (item 1 + addendum): a row per ticket with View (the PDF in a new tab) and Download PDF, both
    // signed short-lived links from the server, and one ZIP for the whole batch. The bearer token never goes
    // into a link: the server signs each URL, so a plain <a> downloads.
    function ticketFileRows(tb, files) {
        tb.textContent = '';
        const tickets = (files && files.tickets) || [];
        if (!tickets.length) { emptyRow(tb, 4, 'No tickets.'); return; }
        tickets.forEach((t) => {
            const tr = tb.insertRow();
            cell(tr, t.public_code, 'mono');
            cell(tr, t.ticket_type);
            statusCell(tr, t.status);
            const td = document.createElement('td');
            if (t.view_url && t.pdf_url) {
                const view = document.createElement('a');
                view.className = 'btn'; view.href = t.view_url; view.target = '_blank'; view.rel = 'noopener'; view.textContent = 'View';
                const dl = document.createElement('a');
                dl.className = 'btn primary'; dl.href = t.pdf_url; dl.rel = 'noopener'; dl.setAttribute('download', ''); dl.textContent = 'Download PDF';
                td.append(view, ' ', dl);
            } else {
                td.textContent = 'No PDF (ticket not usable)';
                td.className = 'muted';
            }
            tr.appendChild(td);
        });
    }

    function zipButton(a, files) {
        if (files && files.zip_url) { a.href = files.zip_url; a.setAttribute('download', ''); a.hidden = false; }
        else { a.removeAttribute('href'); a.hidden = true; }
    }

    function linksNote(files) {
        return files && files.links_expire_at ? ' Download links work until ' + localTime(files.links_expire_at) + '; reopen for fresh ones.' : '';
    }

    function clearCustomTicketResult() {
        $('section-custom-ticket').hidden = true;
        $('ctResultBody').textContent = '';
        $('ctOrderInfo').textContent = '';
        zipButton($('ctZipBtn'), null);
    }

    // Brief J addendum: generation runs ONLY from a click on the Generate button (type="button"). The form
    // itself never generates: its submit event (Enter in a field, any browser auto-submit) is swallowed.
    async function generateCustomTicket() {
        if (S.ctBusy) return;
        if (!$('ctOrganizer').value || !$('ctEvent').value || !$('ctType').value) {
            banner('Pick the organizer, the event and the ticket category, then press Generate tickets.', 'warn');
            return;
        }
        const body = {
            organizer_id: $('ctOrganizer').value,
            event_id: $('ctEvent').value,
            ticket_type_id: $('ctType').value,
            quantity: Number($('ctQuantity').value) || 1,
        };
        if ($('ctName').value.trim()) body.name = $('ctName').value.trim();
        if ($('ctPhone').value.trim()) body.phone = $('ctPhone').value.trim();
        if ($('ctEmail').value.trim()) body.email = $('ctEmail').value.trim();
        S.ctBusy = true;
        const btn = $('ctGenerateBtn');
        btn.disabled = true;
        btn.textContent = 'Generating…';
        let r;
        try {
            r = await api('/admin/complimentary-tickets', { method: 'POST', body });
        } finally {
            S.ctBusy = false;
            btn.disabled = false;
            btn.textContent = 'Generate tickets';
        }
        if (r.status === 422) {
            const errs = (r.data && r.data.errors) || {};
            const first = Object.keys(errs).map((k) => errs[k][0])[0];
            banner(first || (r.data && r.data.message) || 'Check the form.', 'warn');
            return;
        }
        if (handleError(r)) return;
        const d = r.data.data || {};
        $('section-custom-ticket').hidden = false;
        ticketFileRows($('ctResultBody'), d.files);
        zipButton($('ctZipBtn'), d.files);
        $('ctOrderInfo').textContent = 'Order ' + (d.order_code || '') + ' · ' + (d.quantity || 0) + ' ticket(s) · ' + (d.ticket_type ? d.ticket_type.name : '') + ' · ৳0 · no payment. The tickets are fully valid at the gate. The order is also on the Orders page.' + linksNote(d.files);
        banner((d.quantity || 0) + ' ticket(s) generated for ' + (d.event ? d.event.title : '') + '.', 'ok');
    }

    // Brief J addendum: any paid order's tickets (an admin-generated one included) open from the Orders page.
    async function openOrderTickets(code) {
        const r = await api('/admin/orders/' + encodeURIComponent(code) + '/tickets');
        if (handleError(r)) return;
        const d = r.data.data || {};
        $('otTitle').textContent = 'Order ' + (d.public_code || code) + (d.event ? ' · ' + d.event.title : '');
        ticketFileRows($('otBody'), d);
        zipButton($('otZipBtn'), d);
        $('otInfo').textContent = ((d.tickets || []).length) + ' ticket(s).' + linksNote(d);
        $('section-order-tickets').hidden = false;
        $('section-order-tickets').scrollIntoView({ block: 'nearest' });
    }

    // ---- analytics (Brief E follow-up items 3-4: event view + organizer view, same page, real numbers only)
    // The endpoint answers 403 for accounts without the platform-wide orders grant; the page then says so
    // instead of showing an empty table.
    // Brief G item 21 (§N1): a day-wise view + a bar chart. The chart is the shared .chart-bars CSS bars
    // (public/panel-assets/console.css) — no new JS dependency. Day-wise reads GET /api/admin/sales
    // (daily gross from paid orders, optionally one event); the other views bar the table rows' revenue.

    function gateUsageText(gates) {
        if (!gates || !gates.length) return 'No scans yet.';
        return gates.map((g) => g.name + ': ' + g.admissions + ' in / ' + g.scans + ' scans').join(' · ');
    }

    function renderAnalyticsBars(items, isDate) {
        const max = items.reduce((m, p) => Math.max(m, p.value), 0);
        const bars = $('analyticsChartBars');
        bars.textContent = '';
        items.forEach((p) => {
            const bar = document.createElement('span');
            bar.className = 'chart-bar' + (p.value ? '' : ' zero');
            bar.title = p.title;
            // Height through the CSSOM (CSP: no inline style attribute in markup).
            bar.style.height = max ? Math.max(2, Math.round(p.value / max * 100)) + '%' : '0';
            bars.appendChild(bar);
        });
        $('analyticsChartMax').textContent = money(max);
        $('analyticsChartMid').textContent = max ? money(Math.round(max / 2)) : '';
        const fmt = (iso) => { const t = new Date(iso + 'T00:00:00'); return isNaN(t) ? iso : t.toLocaleDateString(undefined, { day: 'numeric', month: 'short' }); };
        if (items.length && isDate) { $('analyticsChartFrom').textContent = fmt(items[0].label); $('analyticsChartTo').textContent = fmt(items[items.length - 1].label); }
        else { $('analyticsChartFrom').textContent = ''; $('analyticsChartTo').textContent = ''; }
    }

    // Brief F point 13: the event filter's options come from the admin events list (cached after the first load).
    async function fillAnalyticsEventFilter() {
        const sel = $('analyticsEvent');
        if (!S.adminOrderEvents) {
            const r = await api('/admin/events?per_page=100');
            if (!r.ok) return;
            S.adminOrderEvents = r.data.data || [];
        }
        const current = sel.value;
        sel.textContent = '';
        const all = document.createElement('option');
        all.value = '';
        all.textContent = 'All events';
        sel.appendChild(all);
        S.adminOrderEvents.forEach((e) => {
            const o = document.createElement('option');
            o.value = e.id;
            o.textContent = e.title + ' (' + e.code + ')';
            sel.appendChild(o);
        });
        sel.value = S.adminOrderEvents.some((e) => e.id === current) ? current : '';
    }

    async function loadAnalytics() {
        const view = S.analyticsView;
        $('analyticsDayBtn').className = 'btn' + (view === 'day' ? ' primary' : '');
        $('analyticsEventBtn').className = 'btn' + (view === 'event' ? ' primary' : '');
        $('analyticsOrganizerBtn').className = 'btn' + (view === 'organizer' ? ' primary' : '');
        $('analyticsDayFilters').hidden = view !== 'day';
        $('section-analytics-day').hidden = view !== 'day';
        $('section-analytics-event').hidden = view !== 'event';
        $('section-analytics-organizer').hidden = view !== 'organizer';
        $('analyticsPager').hidden = view === 'day';
        if (view === 'day') {
            $('analyticsChartTitle').textContent = 'Sales by day';
            await fillAnalyticsEventFilter();
            S.analyticsEvent = $('analyticsEvent').value;
            S.analyticsDays = Number($('analyticsDays').value) || 30;
            const p = new URLSearchParams();
            p.set('days', String(S.analyticsDays));
            if (S.analyticsEvent) p.set('event', S.analyticsEvent);
            const r = await api('/admin/sales?' + p.toString());
            if (r.status === 403) { $('analyticsInfo').textContent = 'This account has no platform-wide orders grant.'; return; }
            if (handleError(r)) return;
            const d = r.data.data || {};
            const series = d.series || [];
            renderAnalyticsBars(series.map((s) => ({ label: s.date, value: s.gross_minor, title: s.date + ': ' + money(s.gross_minor) + ' · ' + s.orders + ' orders' })), true);
            $('analyticsChartInfo').textContent = 'Daily gross from paid orders · total ' + money(d.total_minor || 0) + ' in the last ' + (d.days || S.analyticsDays) + ' days.';
            $('analyticsInfo').textContent = series.length ? ('Day-wise · ' + series.length + ' days · total ' + money(d.total_minor || 0)) : 'No paid orders in this window.';
            const fmt = (iso) => { const t = new Date(iso + 'T00:00:00'); return isNaN(t) ? iso : t.toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }); };
            const body = $('analyticsDayBody');
            body.textContent = '';
            if (!series.length) emptyRow(body, 4, 'No paid orders in this window.');
            series.forEach((s) => {
                const tr = body.insertRow();
                cell(tr, fmt(s.date));
                cell(tr, String(s.orders || 0), 'num');
                cell(tr, String(s.tickets || 0), 'num');
                cell(tr, money(s.gross_minor), 'num');
            });
            return;
        }
        const p = new URLSearchParams();
        p.set('view', view);
        p.set('page', String(S.analyticsPage));
        p.set('per_page', '25');
        const r = await api('/admin/analytics?' + p.toString());
        if (r.status === 403) { $('analyticsInfo').textContent = 'This account has no platform-wide orders grant.'; return; }
        if (handleError(r)) return;
        const rows = r.data.data || [];
        S.analyticsLast = (r.data.meta && r.data.meta.last_page) || 1;
        const total = (r.data.meta && r.data.meta.total) || 0;
        $('analyticsInfo').textContent = total
            ? ('Page ' + S.analyticsPage + ' of ' + S.analyticsLast + ' · ' + total + (view === 'event' ? ' events' : ' organizers'))
            : (view === 'event' ? 'No events yet.' : 'No organizers yet.');
        $('analyticsPrevBtn').disabled = S.analyticsPage <= 1;
        $('analyticsNextBtn').disabled = S.analyticsPage >= S.analyticsLast;
        if (view === 'event') {
            $('analyticsChartTitle').textContent = 'Sales by event';
            renderAnalyticsBars(rows.map((a) => ({ label: a.event ? a.event.code : '', value: a.revenue_minor || 0, title: (a.event ? a.event.title : '') + ': ' + money(a.revenue_minor || 0) + ' · ' + (a.orders_paid || 0) + ' paid orders' })), false);
            $('analyticsChartInfo').textContent = rows.length ? 'Gross from paid orders per event · total ' + money(rows.reduce((m, a) => m + (a.revenue_minor || 0), 0)) + '.' : 'No events yet.';
            const body = $('analyticsEventBody');
            body.textContent = '';
            if (!rows.length) emptyRow(body, 6, 'No events yet.');
            rows.forEach((a) => {
                const tr = body.insertRow();
                codeTitle(tr, a.event && a.event.code, a.event && a.event.title);
                cell(tr, a.organizer ? (a.organizer.name || '') : '—');
                cell(tr, a.tickets_sold, 'num');
                cell(tr, money(a.revenue_minor), 'num');
                cell(tr, a.check_ins, 'num');
                cell(tr, gateUsageText(a.gates));
            });
        } else {
            $('analyticsChartTitle').textContent = 'Sales by organizer';
            renderAnalyticsBars(rows.map((a) => ({ label: a.organizer ? a.organizer.name : '', value: a.revenue_minor || 0, title: (a.organizer ? a.organizer.name : '') + ': ' + money(a.revenue_minor || 0) + ' · ' + (a.orders_paid || 0) + ' paid orders' })), false);
            $('analyticsChartInfo').textContent = rows.length ? 'Gross from paid orders per organizer · total ' + money(rows.reduce((m, a) => m + (a.revenue_minor || 0), 0)) + '.' : 'No organizers yet.';
            const body = $('analyticsOrganizerBody');
            body.textContent = '';
            if (!rows.length) emptyRow(body, 5, 'No organizers yet.');
            rows.forEach((a) => {
                const tr = body.insertRow();
                cell(tr, a.organizer ? (a.organizer.name || '') : '—');
                cell(tr, a.events, 'num');
                cell(tr, a.tickets_sold, 'num');
                cell(tr, money(a.revenue_minor), 'num');
                cell(tr, a.check_ins, 'num');
            });
        }
    }

    // ---- gate scans (shared read model)

    const RESULT_LABEL = { valid: 'Valid — entered', already_used: 'Already used — blocked', invalid: 'Not a valid ticket', wrong_event: 'Wrong event', ticket_not_active: 'Ticket not active', review_required: 'Needs review', event_ended: 'Event ended' };

    async function loadRecentScans() {
        const body = $('recentScansBody');
        $('section-recent-scans').hidden = false;
        const r = await api('/admin/scans?limit=8');
        if (r.status === 403) { $('section-recent-scans').hidden = true; return; }
        if (handleError(r)) { body.textContent = ''; return; }
        body.textContent = '';
        const rows = r.data.data || [];
        if (!rows.length) emptyRow(body, 5, 'No gate scans yet.');
        rows.forEach((v) => {
            const tr = body.insertRow();
            codeTitle(tr, v.ticket_type || '', v.ticket || 'Unknown ticket').querySelector('b').className = 'mono';
            cell(tr, (v.event ? v.event.code : '') + ' · ' + (v.gate || ''));
            cell(tr, v.mode === 'offline' ? 'Offline, synced' : 'Online');
            statusCell(tr, v.result, RESULT_LABEL[v.result] || v.result);
            cell(tr, v.at ? localTime(v.at) : '');
        });
    }

    // ---- organizers

    function organizerRow(body, o, joined) {
        const tr = body.insertRow();
        cell(tr, o.name);
        statusCell(tr, o.status === 'active' ? 'active' : 'revoked', o.status);
        cell(tr, o.events, 'num');
        cell(tr, o.orders_paid, 'num');
        cell(tr, money(o.gross_minor), 'num');
        if (joined) cell(tr, o.created_at ? localTime(o.created_at) : '');
    }

    async function loadDashOrganizers() {
        const body = $('dashOrganizersBody');
        const r = await api('/admin/organizers?per_page=5');
        if (r.status === 403) { $('section-top-organizers').hidden = true; return; }
        if (handleError(r)) return;
        $('section-top-organizers').hidden = false;
        body.textContent = '';
        const rows = r.data.data || [];
        if (!rows.length) emptyRow(body, 5, 'No organizer accounts yet.');
        rows.forEach((o) => organizerRow(body, o, false));
    }

    async function loadOrganizers() {
        const body = $('organizersBody');
        const r = await api('/admin/organizers?per_page=25&page=' + S.organizersPage);
        if (r.status === 403) { body.textContent = ''; $('organizersInfo').textContent = 'This account has no users grant.'; return; }
        if (handleError(r)) return;
        body.textContent = '';
        const rows = r.data.data || [];
        S.organizersLast = (r.data.meta && r.data.meta.last_page) || 1;
        const total = (r.data.meta && r.data.meta.total) || 0;
        $('organizersInfo').textContent = total ? total + (total === 1 ? ' organizer in the system' : ' organizers in the system') : 'No organizer accounts yet.';
        $('organizersPrevBtn').disabled = S.organizersPage <= 1;
        $('organizersNextBtn').disabled = S.organizersPage >= S.organizersLast;
        if (!rows.length) emptyRow(body, 6, 'No organizer accounts yet.');
        rows.forEach((o) => organizerRow(body, o, true));
    }

    // ---- events (all, cancelled included)

    function eventStatus(e) {
        if (e.status === 'cancelled') return ['cancelled', 'Cancelled'];
        if (e.ended) return ['ended', 'Ended'];
        return [e.status, e.status === 'published' ? 'Published' : 'Draft'];
    }

    function eventRow(body, e, full) {
        const tr = body.insertRow();
        codeTitle(tr, e.code, e.title);
        cell(tr, e.starts_at ? localTime(e.starts_at) : '');
        cell(tr, (e.organizer ? e.organizer.name : '') + (e.venue ? ' · ' + e.venue : ''));
        cell(tr, e.sold + ' sold of ' + e.capacity);
        if (full) cell(tr, e.approval_status ? e.approval_status : '—');
        const st = eventStatus(e);
        statusCell(tr, st[0], st[1]);
        if (full) {
            const td = document.createElement('td');
            const a = document.createElement('a');
            a.className = 'btn small';
            a.href = '/admin/events/' + e.id + '/theme';
            a.textContent = 'Studio';
            // Brief J (addendum): same hand-over rule as the Studio page's Open button.
            a.addEventListener('click', (ev) => { if (ev.button === 0 && !ev.ctrlKey && !ev.metaKey && !ev.shiftKey) { ev.preventDefault(); openStudioUrl(a.href); } });
            td.appendChild(a);
            tr.appendChild(td);
        }
    }

    async function loadDashEvents() {
        const body = $('dashEventsBody');
        const r = await api('/admin/events?per_page=5');
        if (r.status === 403) { $('section-top-events').hidden = true; return; }
        if (handleError(r)) return;
        $('section-top-events').hidden = false;
        body.textContent = '';
        const rows = r.data.data || [];
        const total = (r.data.meta && r.data.meta.total) || 0;
        $('dashEventsInfo').textContent = total + (total === 1 ? ' event in the system' : ' events in the system') + ' · ' + ((r.data.meta && r.data.meta.published_now) || 0) + ' published now';
        if (!rows.length) emptyRow(body, 5, 'No events yet.');
        rows.forEach((e) => eventRow(body, e, false));
    }

    async function loadEvents() {
        const body = $('eventsBody');
        const p = new URLSearchParams();
        if ($('fEventStatus').value) p.set('status', $('fEventStatus').value);
        if ($('fEventQ').value.trim()) p.set('q', $('fEventQ').value.trim());
        if ($('fEventOrganizer').value) p.set('organizer_id', $('fEventOrganizer').value);
        else if ($('fEventOrganizerQ').value.trim()) p.set('organizer_q', $('fEventOrganizerQ').value.trim());
        p.set('page', String(S.eventsPage));
        p.set('per_page', '25');
        const r = await api('/admin/events?' + p.toString());
        if (r.status === 403) { body.textContent = ''; $('eventsInfo').textContent = 'This account has no platform-wide events grant.'; return; }
        if (handleError(r)) return;
        body.textContent = '';
        const rows = r.data.data || [];
        if (r.data.organizers) fillOrganizerOptions($('fEventOrganizer'), r.data.organizers, 'All organizers');
        S.eventsLast = (r.data.meta && r.data.meta.last_page) || 1;
        const total = (r.data.meta && r.data.meta.total) || 0;
        $('eventsInfo').textContent = total ? ('Page ' + S.eventsPage + ' of ' + S.eventsLast + ' · ' + total + ' events · ' + ((r.data.meta && r.data.meta.published_now) || 0) + ' published now') : 'No events match.';
        $('eventsPrevBtn').disabled = S.eventsPage <= 1;
        $('eventsNextBtn').disabled = S.eventsPage >= S.eventsLast;
        if (!rows.length) emptyRow(body, 7, 'No events match.');
        rows.forEach((e) => eventRow(body, e, true));
    }

    // ---- Ticket Design Studio (admin placement): event picker -> /admin/events/{id}/theme

    async function loadStudioEvents() {
        const sel = $('studioEvent');
        const r = await api('/admin/events?per_page=100');
        sel.textContent = '';
        const first = document.createElement('option');
        first.value = '';
        if (r.status === 403) { first.textContent = 'This account cannot list events'; sel.appendChild(first); return; }
        if (handleError(r)) return;
        const rows = (r.data.data || []).filter((e) => e.status !== 'cancelled');
        first.textContent = rows.length ? 'Choose an event' : 'No events yet';
        sel.appendChild(first);
        rows.forEach((e) => { const o = document.createElement('option'); o.value = e.id; o.textContent = e.code + ' · ' + e.title; sel.appendChild(o); });
    }

    function openStudio(ev) {
        ev.preventDefault();
        const id = $('studioEvent').value;
        if (!id) { banner('Choose an event first.', 'warn'); return; }
        openStudioUrl('/admin/events/' + encodeURIComponent(id) + '/theme');
    }

    // Brief J (addendum): the Studio opens on THIS admin sign-in, never a second one. The sign-in is normally in the
    // browser's panel store, so the Studio opens in this tab and picks it up. When this browser could not store it
    // (memory only), the Studio opens in a new tab instead and this console hands the sign-in over (session.js).
    function openStudioUrl(url) {
        const keeps = window.TickaboSession && TickaboSession.persistent ? TickaboSession.persistent() : true;
        if (keeps) { location.href = url; return; }
        const w = window.open(url, '_blank');
        if (!w) location.href = url;
    }

    // ---- payment gateways summary (Super Admin only; the full panel is /admin/payment-gateways)

    async function loadGateways() {
        const body = $('gatewaysBody');
        const r = await api('/admin/payment-gateways');
        if (r.status === 403 || r.status === 404) { $('section-gateways').hidden = true; return; }
        if (handleError(r)) return;
        $('section-gateways').hidden = false;
        body.textContent = '';
        const rows = Array.isArray(r.data.data) ? r.data.data : [];
        if (!rows.length) emptyRow(body, 4, 'No gateway is set up.');
        rows.forEach((g) => {
            const tr = body.insertRow();
            cell(tr, g.display_name || g.key);
            cell(tr, g.kind === 'demo' ? 'Simulated (demo driver, never real money)' : (g.mode || '—'));
            cell(tr, g.charge_percent === null || g.charge_percent === undefined ? '—' : g.charge_percent + '%');
            statusCell(tr, g.enabled ? 'active' : 'revoked', g.enabled ? 'Enabled' : (g.configured ? 'Configured, off' : (g.driver_available === false ? 'No driver yet' : 'Not set up')));
        });
    }

    // ---- users, roles & devices summary

    async function loadDevicesPending() {
        const r = await api('/admin/devices?status=pending&per_page=1');
        if (r.status === 403) { $('section-roles').hidden = true; return; }
        if (handleError(r)) return;
        $('section-roles').hidden = false;
        $('devicesPending').textContent = String((r.data.meta && r.data.meta.total) || 0);
    }

    // ---- who is signed in (top bar + sidebar)

    function showWho(me) {
        const name = me.name || me.email || '';
        const roles = (me.roles || []).map((a) => a.role);
        const role = roles.indexOf('super_admin') >= 0 ? 'Super Admin' : 'Admin';
        const initials = name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0].toUpperCase()).join('') || 'A';
        $('who').textContent = name;
        ['topName', 'sideName'].forEach((id) => { $(id).textContent = name; });
        ['topRole', 'sideRole'].forEach((id) => { $(id).textContent = role; });
        ['topAvatar', 'sideAvatar'].forEach((id) => { $(id).textContent = initials; });
    }

    // ---- language (Settings): stored on the account (PUT /api/auth/me/locale), so it survives reload + re-login

    async function saveLanguage(ev) {
        ev.preventDefault();
        const r = await api('/auth/me/locale', { method: 'PUT', body: { locale: $('languageSelect').value } });
        if (handleError(r)) return;
        location.reload(); // the panel re-renders in the stored language
    }

    function toggleBell() {
        const open = $('bellPanel').hidden;
        $('bellPanel').hidden = !open;
        $('bellBtn').setAttribute('aria-expanded', open ? 'true' : 'false');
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

    // Brief K2: no valid token (first visit, logout, expired) goes to the unified
    // /login instead of the embedded form; a wrong-role refusal message keeps the
    // shell so the account sees why. next= returns here after sign-in.
    function redirectToLogin() {
        location.replace('/login?next=' + encodeURIComponent(location.pathname));
    }

    function signedOut(msg) {
        if (!msg || (typeof TickaboSession !== 'undefined' && msg === TickaboSession.refusal(401))) return redirectToLogin();
        stopSyncPoll();
        S.token = null;
        $('view-login').hidden = false;
        $('view-dashboard').hidden = true;
        $('logoutBtn').hidden = true;
        document.body.classList.remove('console-on');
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
            const r = await api('/auth/login', { method: 'POST', body: { email, password, portal: (window.TickaboSession && TickaboSession.portal ? TickaboSession.portal() : 'customer'), token_name: 'admin-dashboard' } });
            if (r.status !== 200) return banner(r.status === 429 ? 'Too many attempts. Wait a minute.' : (r.status === 403 && r.data && r.data.message ? r.data.message : 'Sign-in failed.'), 'bad');
            if (typeof TickaboSession === 'undefined') return banner('Sign-in could not load. Refresh the page and try again.', 'bad');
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
            const roles = me.data.data.roles || [];
            const isAdmin = roles.some((a) => a.role === 'super_admin' || a.role === 'admin');
            if (!isAdmin) return signedOut('This account cannot see the admin dashboard.');
            showWho(me.data.data);
            $('view-login').hidden = true;
            $('view-dashboard').hidden = false;
            $('logoutBtn').hidden = false;
            document.body.classList.add('console-on');
            routeFromHash();
            // Phase 4 (shared nav): the server answers with this account's own area nav (or none).
            if (window.TickaboPanelNav) window.TickaboPanelNav.show(S.token, logout);
            banner('');
            S.usersPage = 1;
            S.devicesPage = 1;
            S.activityPage = 1;
            S.staffPage = 1;
            S.connectPage = 1;
            S.approvalsPage = 1;
            S.ordersPage = 1;
            S.eventsPage = 1;
            S.organizersPage = 1;
            // Brief K: each loader is isolated — one failing read (bad shape, one endpoint
            // down) must not leave every later section empty and its buttons looking dead.
            for (const load of [loadKpis, loadQueues, loadRecentOrders, loadRecentScans, loadDashOrganizers, loadDashEvents, loadGateways, loadDevicesPending, loadApprovals, loadUsers, loadDevices, loadActivity, loadSettings, loadConnect, loadStaff]) {
                try { await load(); } catch (e) { /* that section keeps its empty state; the rest still load */ }
            }
            // Admin–organizer sync (Phase 4, p4-4; MISMATCH-030): the approval counts and the
            // connect-request list re-fetch every 30 s while signed in, so an organizer's new
            // request — or their answer to one — appears without a reload. A tick never runs
            // while an approve/decline row is open, or while this tab is hidden.
            stopSyncPoll();
            S.pollTimer = setInterval(() => {
                if (!S.token || document.hidden || document.getElementById('connectRow')) return;
                loadQueues();
                loadConnect();
                if (S.page === 'dashboard') { loadKpis(); loadRecentOrders(); loadRecentScans(); }
            }, 30000);
        } catch (e) { banner('No connection.', 'warn'); }
    }

    async function logout() {
        S.token = null;
        await TickaboSession.signOut(); // revokes the token on the server, forgets it, signs out the other tabs
        signedOut();
    }

    // Brief K: bind by id, skipping a missing element instead of throwing — one absent
    // node used to abort this whole callback and leave every later button dead.

    // The panel's elements arrive with the mount (they are not in the login shell): wire them each time.
    if (typeof TickaboSession !== 'undefined') TickaboSession.onMount(() => {
        on('userSearch', 'submit', (ev) => { ev.preventDefault(); closeRoleChange(); closePasswordReset(); S.usersPage = 1; loadUsers(); });
        on('usersBody', 'click', usersBodyClick);
        on('orgCreateForm', 'submit', createOrganizer);
        on('usersPrevBtn', 'click', () => { if (S.usersPage > 1) { S.usersPage--; loadUsers(); } });
        on('usersNextBtn', 'click', () => { if (S.usersPage < S.usersLast) { S.usersPage++; loadUsers(); } });
        on('deviceFilters', 'submit', (ev) => { ev.preventDefault(); closeRevoke(); S.devicesPage = 1; loadDevices(); });
        on('devicesPrevBtn', 'click', () => { if (S.devicesPage > 1) { S.devicesPage--; loadDevices(); } });
        on('devicesNextBtn', 'click', () => { if (S.devicesPage < S.devicesLast) { S.devicesPage++; loadDevices(); } });
        on('activityPrevBtn', 'click', () => { if (S.activityPage > 1) { S.activityPage--; loadActivity(); } });
        on('activityNextBtn', 'click', () => { if (S.activityPage < S.activityLast) { S.activityPage++; loadActivity(); } });
        on('activityRetryBtn', 'click', () => loadActivity());
        // Brief F point 19: row detail — clicking a row (server-rendered or fetched) expands its
        // reason/metadata below it. Delegated on the body, which the mount replaces each time.
        on('activityBody', 'click', (ev) => {
            const tr = ev.target.closest ? ev.target.closest('tr.activity-row') : null;
            if (!tr) return;
            const detail = tr.nextElementSibling;
            if (detail && detail.classList.contains('activity-detail')) detail.hidden = !detail.hidden;
        });
        on('connectPrevBtn', 'click', () => { if (S.connectPage > 1) { closeConnectRow(); S.connectPage--; loadConnect(); } });
        on('connectNextBtn', 'click', () => { if (S.connectPage < S.connectLast) { closeConnectRow(); S.connectPage++; loadConnect(); } });
        on('staffPrevBtn', 'click', () => { if (S.staffPage > 1) { S.staffPage--; loadStaff(); } });
        on('staffNextBtn', 'click', () => { if (S.staffPage < S.staffLast) { S.staffPage++; loadStaff(); } });
        on('approvalsPrevBtn', 'click', () => { if (S.approvalsPage > 1) { closeApprovalDecision(); S.approvalsPage--; loadApprovals(); } });
        on('approvalsNextBtn', 'click', () => { if (S.approvalsPage < S.approvalsLast) { closeApprovalDecision(); S.approvalsPage++; loadApprovals(); } });
        on('feeForm', 'submit', saveFee);
        on('eventFeeForm', 'submit', saveEventFee);
        on('eventFeeSelect', 'change', loadEventFee);
        on('eventFeeClear', 'click', clearEventFee);
        // Phase 4 console: sidebar pages, top bar, list pages, settings.
        // Brief K: sidebar + "view all" links switch the page directly. Relying on
        // hashchange alone made a click on the current page's link (same hash) a dead
        // button, and a stale hash could leave the wrong page showing.
        document.querySelectorAll('.side-link[data-page], [data-goto]').forEach((a) => a.addEventListener('click', (ev) => {
            if (!S.token) return;
            ev.preventDefault();
            const page = a.dataset.page || a.dataset.goto;
            if (location.hash !== '#' + page) history.pushState({}, '', location.pathname + '#' + page);
            showPage(page);
        }));
        on('topSearch', 'submit', topSearch);
        on('bellBtn', 'click', toggleBell);
        on('consoleSignOut', 'click', logout);
        on('ordersFilter', 'submit', (ev) => { ev.preventDefault(); S.ordersPage = 1; loadOrders(); });
        // Brief F points 24–25 (Group E): balance filter + drill-down reset, custom-ticket form.
        on('balanceFilter', 'submit', (ev) => { ev.preventDefault(); loadBalance(); });
        // Brief G item 8 (§H1): clear the stale custom-range error banner as
        // soon as the filter state becomes valid again (range changed away
        // from custom, or both dates filled) — do not wait for Show.
        ['fBalanceRange', 'fBalanceFrom', 'fBalanceTo'].forEach((id) => on(id, 'change', () => { if (balanceRangeValid()) banner(''); }));
        // Brief G item 11 (§H4): the organizer dropdown applies as soon as it is selected, like
        // the Orders page's event filter; "All" (empty value) restores the full view.
        on('fBalanceOrganizer', 'change', () => { S.balanceOrganizer = $('fBalanceOrganizer').value || null; S.balanceEvent = null; loadBalance(); });
        on('balanceReset', 'click', () => { S.balanceOrganizer = null; S.balanceEvent = null; $('fBalanceOrganizer').value = ''; $('fBalanceOrganizerQ').value = ''; loadBalance(); });
        on('fBalanceOrganizerQ', 'input', () => debounced('balanceOrgQ', () => { if (!S.balanceOrganizer) loadBalance(); else { S.balanceOrganizer = null; S.balanceEvent = null; loadBalance(); } }));
        on('customTicketForm', 'submit', (ev) => { ev.preventDefault(); });
        on('ctGenerateBtn', 'click', generateCustomTicket);
        // Picking a value only refills the next list and clears the last result; it never generates.
        on('ctOrganizer', 'change', () => { clearCustomTicketResult(); loadCustomTicketEvents(); });
        on('ctEvent', 'change', () => { clearCustomTicketResult(); loadCustomTicketTypes(); });
        on('ctType', 'change', clearCustomTicketResult);
        on('ordersBody', 'click', (ev) => {
            const b = ev.target.closest('button[data-order]');
            if (b) openOrderTickets(b.dataset.order);
        });
        on('otCloseBtn', 'click', () => { $('section-order-tickets').hidden = true; });
        on('draftsFilter', 'submit', (ev) => { ev.preventDefault(); S.draftsPage = 1; loadDrafts(); });
        on('draftsExportBtn', 'click', exportDrafts);
        // Organizer search narrows the dropdown as you type; picking one applies it.
        on('fDraftOrganizerQ', 'input', () => {
            const q = $('fDraftOrganizerQ').value.trim().toLowerCase();
            fillDraftSelect('fDraftOrganizer',
                S.draftOrganizers.filter((o) => !q || o.name.toLowerCase().indexOf(q) >= 0),
                'All organizers', (o) => o.name);
        });
        on('fDraftOrganizer', 'change', () => { S.draftsPage = 1; loadDrafts(); });
        on('draftsBody', 'click', async (ev) => {
            const b = ev.target.closest('button[data-draft-archive]');
            if (!b) return;
            b.disabled = true;
            const r = await api('/admin/checkout-drafts/' + encodeURIComponent(b.dataset.draftArchive) + '/archive',
                { method: 'PATCH', body: { archived: !b.dataset.archived } });
            if (!handleError(r)) loadDrafts();
            else b.disabled = false;
        });
        on('draftsPrevBtn', 'click', () => { if (S.draftsPage > 1) { S.draftsPage--; loadDrafts(); } });
        on('draftsNextBtn', 'click', () => { if (S.draftsPage < S.draftsLast) { S.draftsPage++; loadDrafts(); } });
        on('ordersPrevBtn', 'click', () => { if (S.ordersPage > 1) { S.ordersPage--; loadOrders(); } });
        on('ordersNextBtn', 'click', () => { if (S.ordersPage < S.ordersLast) { S.ordersPage++; loadOrders(); } });
        on('analyticsDayBtn', 'click', () => { S.analyticsView = 'day'; loadAnalytics(); });
        on('analyticsEventBtn', 'click', () => { S.analyticsView = 'event'; S.analyticsPage = 1; loadAnalytics(); });
        on('analyticsOrganizerBtn', 'click', () => { S.analyticsView = 'organizer'; S.analyticsPage = 1; loadAnalytics(); });
        on('analyticsDays', 'change', () => { loadAnalytics(); });
        on('analyticsEvent', 'change', () => { loadAnalytics(); });
        on('analyticsPrevBtn', 'click', () => { if (S.analyticsPage > 1) { S.analyticsPage--; loadAnalytics(); } });
        on('analyticsNextBtn', 'click', () => { if (S.analyticsPage < S.analyticsLast) { S.analyticsPage++; loadAnalytics(); } });
        on('eventsFilter', 'submit', (ev) => { ev.preventDefault(); S.eventsPage = 1; loadEvents(); });
        on('fEventOrganizer', 'change', () => { S.eventsPage = 1; loadEvents(); });
        on('fEventOrganizerQ', 'input', () => debounced('eventOrgQ', () => { $('fEventOrganizer').value = ''; S.eventsPage = 1; loadEvents(); }));
        on('eventsClear', 'click', () => { $('fEventStatus').value = ''; $('fEventQ').value = ''; $('fEventOrganizerQ').value = ''; $('fEventOrganizer').value = ''; S.eventsPage = 1; loadEvents(); });
        on('eventsPrevBtn', 'click', () => { if (S.eventsPage > 1) { S.eventsPage--; loadEvents(); } });
        on('eventsNextBtn', 'click', () => { if (S.eventsPage < S.eventsLast) { S.eventsPage++; loadEvents(); } });
        on('organizersPrevBtn', 'click', () => { if (S.organizersPage > 1) { S.organizersPage--; loadOrganizers(); } });
        on('organizersNextBtn', 'click', () => { if (S.organizersPage < S.organizersLast) { S.organizersPage++; loadOrganizers(); } });
        on('studioForm', 'submit', openStudio);
        on('languageForm', 'submit', saveLanguage);
        on('colorsForm', 'submit', saveColors);
        on('colorsReset', 'click', resetColors);
        document.querySelectorAll('#colorsForm input[data-color]').forEach((p) => p.addEventListener('input', () => syncHexFromPicker(p)));
        document.querySelectorAll('#colorsForm input[data-hex-for]').forEach((h) => h.addEventListener('input', () => syncPickerFromHex(h)));
    });

    document.addEventListener('DOMContentLoaded', () => {
        $('loginForm').addEventListener('submit', login);
        $('logoutBtn').addEventListener('click', logout);
        window.addEventListener('hashchange', () => { if (S.token) routeFromHash(); });
        if (typeof TickaboSession !== 'undefined') TickaboSession.start(enter, signedOut);
    });
})();
