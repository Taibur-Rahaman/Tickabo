# Authorization and RBAC — Tickabo

## 1. Roles

- **Super Admin:** full platform administration, including configuration and privileged account/device operations.
- **Admin:** explicitly granted administrative permissions; do not assume every Admin has Super Admin powers.
- **Organizer:** event-scoped management for events owned/assigned to the organizer.
- **Staff:** validation-only capabilities within assigned event, gate, and approved device scope.
- **Customer:** own profile, orders, payments, and issued tickets, subject to privacy rules.

## 2. Authorization principles

- Enforce authorization server-side on every request and sensitive operation.
- Use deny-by-default permission checks.
- A role name alone is insufficient; validate resource ownership and scope.
- Never trust role, event ID, gate ID, organizer ID, or device status sent by the client without resolving and checking them server-side.
- Prevent insecure direct object references by checking ownership/scope after loading each resource.
- Changes to roles, permissions, event assignments, and device status must be audited.
- Use least privilege and separate administrative duties where practical.

## 3. Scope intersections

### Organizer operations
Organizer access requires:
- active user
- required permission
- organizer membership/ownership
- event belongs to that organizer or is explicitly assigned
- event state allows the requested operation

### Staff validation
A validation attempt must satisfy all of:
- active authenticated staff account
- active staff assignment to the event
- assignment includes the requested gate
- device is approved and not revoked
- device is permitted for that event/operational context
- requested action is allowed for the staff permission set

The effective rule is: **staff ∩ device ∩ event ∩ gate**. Any failed condition denies validation.

### Device states
- `pending`: cannot validate.
- `approved`: may validate only within granted scope and freshness requirements.
- `revoked`: cannot perform new validation or sync operations except a narrowly scoped recovery/revocation-reporting endpoint if explicitly designed.
- Additional states such as lost, suspended, or expired may be added after workflow approval.

## 4. Permission matrix (high-level)

| Capability | Super Admin | Admin | Organizer | Staff | Customer |
|---|---|---|---|---|---|
| Platform configuration | Yes | Scoped/explicit | No | No | No |
| Manage administrative accounts | Yes | Explicitly granted | No | No | No |
| Manage organizers | Yes | Explicitly granted | Own profile only | No | No |
| Create/manage event | Yes | Scoped | Own/assigned event | No | No |
| Configure ticket inventory | Yes | Scoped | Own/assigned event | No | No |
| View platform-wide reports | Yes | Explicitly granted | No | No | No |
| View own event reports | Yes | Scoped | Own/assigned event | No | No |
| Validate tickets | Explicitly for operations | Explicitly for operations | Not by default | Assigned scope only | No |
| Override validation | Explicit permission only | Explicit permission only | Not by default | Not by default; approval required | No |
| View own orders/tickets | Support access audited | Support access audited | No | No | Yes |
| Approve/revoke devices | Yes | Explicitly granted | Proposed workflow unresolved | No | No |
| Activity history (audit, read-only) | Yes, platform-wide | `admin.activity.view` only (platform-wide) | Own organizers' resources (`activity.view`, default) | No | No |

This matrix is a baseline; exact permission keys and administrative scopes require approval.

### Activity history (Task 8, OD-027)

Read-only views over `audit_logs`. There is no endpoint that edits, deletes or re-records an audit row, and a successful read writes nothing.

**Organizer** (`activity.view`, an organizer default):
- `GET /api/organizer/activity` lists rows whose resource belongs to one of the caller's organizers: the organizer itself, its events, and the ticket types, gates, staff assignments, orders, payments, tickets and validation events of those events, its devices, and sync batches from its devices.
- Visibility is decided at query time from `(resource_type, resource_id)` only. Rows that do not resolve to one of the caller's organizers are hidden: user rows (logins, password changes, role changes), platform devices, rows with no resource id, and rows naming an unknown id. Filters are ANDed with that scope, so `event_id`, `actor_user_id` or `action` pointing at another organizer returns an empty page.
- `GET /api/organizer/events/{event}/activity` lists rows about one event and the things inside it. Another organizer's event, an unknown id and a non-UUID all return 404 (the cross-organizer attempt is audited as `organizer.access_denied`).
- Customers, staff and admins without an organizer role get 403 (audited). An organizer-role holder with no organizer in scope gets `200 {"data": [], "meta": …}`.
- Rows show `actor: {id, name}` (never email), `actor_device_id`, `resource_type`, `resource_id`, the resolved `event_id`/`event_code`, `is_approval`, and metadata (redacted when written, and redacted again on read). IP addresses and correlation ids are not shown.

**Admin**: `GET /api/admin/activity` requires Super Admin or an Admin with the explicit platform-wide grant `admin.activity.view` (in `ADMIN_GRANTABLE`; no other admin grant implies it). It sees every row, including user rows, and adds `organizer_id` per row plus an `organizer_id` filter. A refusal is audited as `admin.activity_list` (denied).

Filters on all three: `action` (comma-separated, up to 20), `approvals=1`, `resource_type`, `event_id`, `actor_user_id`, `from`, `to` (a date-only `to` covers the whole UTC day), `result` (success|denied|failure|info), `per_page` (default 20, max 100), `page`. Newest first.

Approval actions (`approvals=1`, `is_approval: true`): `device.approved`, `device.revoked`, `device.key_updated`, `staff.assigned`, `staff.revoked`, `event.published`, `event.unpublished`, `event.cancelled`, `order.refunded`, `validation.override_admit`. Everything else is general activity. See OD-027.

## 5. Required authorization tests

- Organizer A cannot read/update Organizer B's event, ticket types, inventory, orders, or reports.
- Staff cannot validate for an unassigned event or gate.
- Staff on a pending or revoked device cannot validate.
- Changing event/gate IDs in requests does not bypass scope checks.
- Customer A cannot read Customer B's order or ticket.
- A limited Admin cannot use ungranted Super Admin capabilities.
- Unauthorized override attempts are denied and logged.
- Revoked sessions/tokens/devices cannot continue privileged operations.
- API errors do not leak whether a secret credential exists when that distinction would aid abuse.
- Organizer A cannot see Organizer B's activity rows through the list, the per-event view (404) or any filter (`ActivityHistoryTest`).

## 6. Open workflow questions

Device enrollment/approval, organizer verification, admin permission granularity, staff multi-event assignments, emergency override, and lost-device recovery are unresolved. Record decisions in `OPEN_DECISIONS.md` before implementation.
## 7. Bootstrap (operator CLI only — Task 7)

The API can only grant roles from an existing Super Admin, so the first accounts are created on the server with artisan. These commands have no HTTP route. They run at the same trust level as `tickabo:snapshot-key` and `tickabo:simulate-payment`: whoever can run artisan already controls `.env` and the database.

```
php artisan tickabo:make-super-admin owner@example.com --name="Owner"
php artisan tickabo:make-organizer "Dhaka Live Events" --user-email=rafi@example.com --user-name="Rafi"
```

- `tickabo:make-super-admin {email} {--name=} {--password=}` creates the user if missing (as a Customer, like self-registration) and adds the platform-wide `super_admin` role.
  - Without `--password`, a 24-character password is generated and printed once, never logged or audited. Change it after first login.
  - For an existing user it only adds the role. The password is never changed.
  - Running it again is a no-op success. A previously revoked Super Admin role is re-activated.
- `tickabo:make-organizer {name} {--user-email=} {--user-name=}` creates the organizer (active) if no organizer has that exact name, otherwise reuses it. With `--user-email`, it creates the user if missing (generated password printed once) and adds the organizer-scoped `organizer` role for that organizer.
- Every change is audited with `actor_user_id = null` and `reason: "bootstrap"` in the payload. Role grants are `admin.role_change` and new organizers are `organizer.created`. A re-run that changes nothing writes nothing.

Device keys: `PATCH /api/admin/devices/{device}` (Super Admin, or an Admin with `devices.manage`) sets or replaces a device's Ed25519 `public_key` and optionally its `name`; nothing else.
- Use it when the phone generated its keypair after the device was registered.
- Offline events already signed with the previous key fail verification on sync, because the server always checks the current key. Sync the phone's queue before changing its key.
- A revoked device cannot get a new key (409); register a new device instead.

### Gate Codes (Task 14, OD-030)

**Organizer** (`staff.manage` on the event's organizer; same 403-and-audit convention as the Task 5 staff endpoints):
- `POST /api/organizer/events/{event}/gate-codes` `{gate_id, expires_at?}` issues the code and returns the plain code once.
- `GET /api/organizer/events/{event}/gate-codes` lists codes (never the code itself or its hash).
- `POST /api/organizer/events/{event}/gate-codes/{id}/revoke` `{reason}` revokes the code and every assignment made with it.

**Staff (any signed-in, active account):** `POST /api/scanner/join` `{code, public_key?, device_name?, event_id?, gate_id?}`.
- It sends no device headers, or the phone's current ones.
- One transaction: staff role if missing, device (reused or new, approved automatically), assignment for the code's event + gate.
- It returns the device token (new devices only, once) and the signed snapshot.

Nobody can self-assign without a code: the Task 5 assignment endpoint still needs `staff.manage`.

Validation checks are unchanged. Every online scan and snapshot request needs an active assignment within its window, and offline sync re-checks the assignment when the batch arrives. So removal or code revocation stops validation at once, including scans made from a still-valid snapshot.

## Admin sign-in shell (OD-041)

`GET /admin/login` is the one shared admin sign-in page (OD-037: the admin sign-in lives on the admin sign-in page only, never on a public page). It signs in through `POST /api/auth/login` (`throttle:login`; failures audited as `auth.login`), checks the role with `GET /api/auth/me`, and goes to the `?next=` destination (allow-listed to `/admin/*` paths only). The shell grants nothing: every admin API enforces Super Admin or an Admin with the explicit grant, so a customer, organizer or staff account signing in here still gets 403 from the admin APIs and is signed straight back out. Since PATCH-13 an admin's token joins the shared panel session (below), so the destination page opens signed in; a non-admin signing in here is still revoked at once and never stored. No public page links to `/admin/login`; the admin dashboard and approval-queue pages link to it from the start.

## Panel session: login-shell + token handoff (PATCH-13, MISMATCH-049)

Owner decision 2026-11-30 (~12:37 +06): login-shell + token handoff. Cookie SPA rejected. Distinct from DECISION-2 (scanner gate UI).

**Shell.** Every panel page (admin, organizer, theme, customer — the routes carrying `panel.shell` in `routes/web.php`) is one URL with two answers. A plain navigation never carries an `Authorization` header and no page sets a cookie, so it always gets the **login shell**: `<meta name="tickabo-session" content="shell">`, the sign-in form, and every `[data-panel-part]` element empty — no panel markup, no data, no token. A request with a valid bearer token of an active account gets the **signed-in page** (`content="signed-in"`, panel parts filled, `Cache-Control: no-store, private`). Both answers carry `Vary: Authorization`. Middleware: `App\Modules\Identity\Http\Middleware\PanelShell`. Role and ownership rules are unchanged: page controllers (e.g. the organizer dashboard's 403/404) and every API still enforce them server-side.

**Handoff.** Sign-in is the existing `POST /api/auth/login`. The token reaches the browser in that JSON response body only (`Cache-Control: no-store`) — never in a URL, never in HTML, never in a cookie, never in a log (nothing logs request headers or bodies; the audit log records user/IP only).

**Persistence.** `public/panel-assets/session.js` stores the token AES-GCM-encrypted with a non-extractable key in IndexedDB (database `tickabo-session`) — the scanner PWA's scheme (`public/scanner-assets/app.js`), in a separate database so the scanner's store is never touched. `expires_at` (720 min, `config/sanctum.php`) is stored beside it; an expired sign-in is dropped at load without a request.

**Mount.** On every page load `session.js` reads the token back and requests the same URL (or `<meta name="tickabo-mount">`, used by `/organizer/events/{code}` → `/organizer`) with `Authorization: Bearer …` and `X-Tickabo-Panel: mount`, then moves the panel parts into the shell. The server's answer decides: signed-in → mounted; shell → the token is no longer valid and is deleted; 403/404 → this page refuses this account, the sign-in is kept for the others. `/account/tickets/{code}` answers the mount header with its signed-in page; without it a holder's bearer request still gets the themed ticket (Task 24).

**Sign-out.** `TickaboSession.signOut()` calls `POST /api/auth/logout` (deletes the token server-side), deletes it from IndexedDB, empties the panel and tells other tabs (BroadcastChannel), which reload to the shell. A 401 from any API drops the stored token only if it is still the stored one. A different account signing in replaces — and revokes — the previous token.

**Home page (Phase 5 / Brief C).** `GET /` is not a panel shell — no `panel.shell`, no `tickabo-session` state of its own, the same HTML for everyone, no cookie — but it loads `session.js` to read this browser's stored sign-in and show a signed-in customer's profile menu. Its `<meta name="tickabo-mount">` points at `GET /account/menu?lang=<page language>`, which `PanelShell` answers like any panel page: the customer menu (Profile / My tickets / Order history / Sign out, customer links only, whatever the account's role) for a valid token of an active account, an empty slot for anything else (the stored token is then dropped). A plain navigation to `/account/menu` is redirected to `/account`. The home page's artwork-upload sign-in is this same session (it used to keep a separate memory-only token). For the same reason as the panels, the production home page now sends a strict CSP (`script-src 'self'`, no inline script); the `?preview=demo` view does not.

**Not covered.** Script running on the origin (XSS) can use the stored key, as on the scanner; the strict CSP (`script-src 'self'`, no inline script) is the defence. Without IndexedDB/Web Crypto (some private modes) the token falls back to page memory (pre-PATCH-13 behaviour).

**Scanner.** Untouched: `/scanner` keeps bearer + device tokens in its own encrypted store and its offline snapshot/sync. For Brief A (Phase 3A): the sign-in form, the encrypted persistence and the server-side revoke are reusable as they are. The server-side *mount* is not, on its own: it needs the network, so an offline reload of a mounted `/scanner` would get the shell without its scan UI. Brief A must keep the scan UI available offline (for example: mount online, and when the mount request fails with no network, fall back to the service-worker-cached signed-in page for a device that already holds a stored sign-in). That is a decision for Brief A, flagged to the PM, not made here.

## Dashboard read lists (Phase 4 wholesale panels, Brief B)

The new admin console and organizer dashboard read through one shared read model (`App\Modules\Orders\Services\SalesReadModel`), so both panels compute every order, revenue, ticket and scan figure the same way. All routes are read-only.

| Route | Who | Notes |
|---|---|---|
| `GET /api/admin/orders` | Super Admin, or an Admin with a platform-wide `orders.view` grant | `?status=`, `?q=` an exact order (OR-…) or ticket (TK-…) code |
| `GET /api/admin/events` | Super Admin, or an Admin with platform-wide `events.search` | every event, **cancelled included** (unlike `GET /api/admin/homepage/events`) |
| `GET /api/admin/organizers` | Super Admin, or an Admin with `admin.users.view` | events, paid orders and paid gross per organizer |
| `GET /api/admin/scans` | Super Admin, or an Admin with platform-wide `events.view` | latest gate scans; never a credential |
| `GET /api/admin/stats` | per-metric grants (unchanged) | adds `orders_paid`, `gross_revenue_minor`, `tickets_sold` — platform-wide `orders.view` only |
| `GET /api/organizer/sales` | organizer, own events (`orders.view` scope) | 1–90 daily buckets (Asia/Dhaka) of paid gross + ticket categories |
| `GET /api/organizer/recent-scans` | organizer, own events (`events.view` scope) | same rows as `GET /api/admin/scans`, scoped |

The four admin lists also require the Admin or Super Admin role: `orders.view` and `events.view` are organizer defaults too, so a grant alone never opens a platform-wide list. A refusal is 403 + an `admin.access_denied` audit row. Revenue is paid orders only. `GET /api/admin/platform-settings` also returns `platform_fee_percent` (config `PLATFORM_FEE_PERCENT`) read-only; nothing writes it.

The Ticket Design Studio has two placements on one component: `/organizer/events/{event}/theme` (organizer theme API) and `/admin/events/{event}/theme` (admin theme API, `events.theme` grant, admin-only background upload). Neither page uses the other's API.
