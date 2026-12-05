# Tickabo — Backup & Restore Runbook (PM document, v1.0 — 2026-11-24)

Status: **in place and restore-tested**. This runbook covers OD-024
(RPO 24 h, RTO ~4 h) from `docs/SCALING_PLAN.md` §5 item 4.

## 1. What backs up Tickabo today

**Hostinger automated backups** (Cloud Startup plan, included, no extra setup).
Verified live in hPanel 2026-11-24:

- Frequency: **daily, at 22:20** (+06). Latest at time of writing: 2026-11-23 22:20.
- Scope: **files + MySQL database** (`u661931912_tickabo`) in the same backup.
- Retention: the Backups page does not state a number, but on 2026-11-24 it
  listed 19 restorable file backups going back to 2026-10-11 — daily backups
  from 2026-11-23 back to 2026-11-08, then weekly (Sunday) backups
  2026-11-01, 2026-10-25, 2026-10-18, 2026-10-11. About **44 days** of
  history. (One day, 2026-11-09, is missing from the list; no reason given.)
- Restore: **one-click** "Restore files" and "Restore database" in hPanel
  (Backups page for tickabo.replypilotai.shop). "Download files" and
  "Download database" are also available.
- Manual backup: a "Create backup" button exists, usable **once every 24 h**.
- Exclusions (per the page): "Backup plugin archives, cache, and database
  export files are excluded to keep backups light."
- Where the backups live: Hostinger's own backup storage, separate from the
  web server — this is the off-server copy OD-024 requires. No second
  off-server copy is scheduled (see §5).

This already satisfies RPO 24 h: the worst case is losing at most one day of
data (everything since the last 22:20 backup).

## 2. Restore steps (live site)

Use these when files or the database are lost or corrupted. Do it from hPanel
(Backups page), signed in as the omixsolutions Google account.

### Database restore

1. Open the Backups page for tickabo.replypilotai.shop.
2. Pick the backup time from the "Backup time and type" dropdown. Prefer the
   most recent backup **before** the bad event, not after it.
3. Under "Restore and download", choose **Database backup**.
4. **Check the Database dropdown: it defaults to another database on the
   account (`u661931912_Jyhs5`). Select `u661931912_tickabo` before you
   click anything.** Restoring the wrong database is the one easy mistake here.
5. Click "Restore database" and confirm. Wait for the success message.
6. Verify (§3), then run the smoke test (§4).

### Files restore

1. Same page, same backup time.
2. "Restore files" restores everything; "Show files" restores only selected
   files (use it when only one file is broken, e.g. a bad deploy).
3. After a full files restore, re-run the cache refresh the same way deploys
   do: temporary `public/run-cache.php` (bootstrap + `config:cache` +
   `route:cache`, expect exit=0 for both), load once, delete immediately.
4. Verify (§3), then run the smoke test (§4).

### After any restore

- If the restore was to an older backup, **re-apply any code deploys that
  happened after that backup** (the repo `main` branch is the source of
  truth; redeploy from it with the manual zip method in the deploy runbook).
- Check the Laravel scheduler cron is still present
  (`* * * * * /usr/bin/php .../tickabo/artisan tickabo:run-due`). A files
  restore does not touch hPanel cron jobs, but verify anyway.
- Tell the organizer(s) what was restored and to which point in time, so
  they know which orders/tickets may need re-checking.

## 3. Verification queries (after a restore)

Run against the restored database (phpMyAdmin, or a scratch restore — see §6).
These are the numbers a healthy restore shows (test data, 2026-11-24):

```sql
SELECT COUNT(*) FROM information_schema.tables
  WHERE table_schema = 'u661931912_tickabo';   -- expect 24

SELECT 'users' t, COUNT(*) c FROM users
UNION ALL SELECT 'events', COUNT(*) FROM events
UNION ALL SELECT 'ticket_types', COUNT(*) FROM ticket_types
UNION ALL SELECT 'orders', COUNT(*) FROM orders
UNION ALL SELECT 'tickets', COUNT(*) FROM tickets
UNION ALL SELECT 'audit_logs', COUNT(*) FROM audit_logs
UNION ALL SELECT 'validation_events', COUNT(*) FROM validation_events
UNION ALL SELECT 'devices', COUNT(*) FROM devices;

SELECT public_code, title, status FROM events;          -- expect EV-VZYRWC, published
SELECT public_code, status FROM tickets;                -- expect the 5 test tickets
```

If the counts are far below what the live site had (e.g. tickets missing or
`audit_logs` at 0), the wrong backup time or the wrong database was restored —
stop and re-check the dropdown in §2 before doing anything else.

## 4. Smoke test (after a restore, before the next event)

1. `https://tickabo.replypilotai.shop/` returns
   `{"app":"Tickabo","api":"https://tickabo.replypilotai.shop/api"}`.
2. `https://tickabo.replypilotai.shop/scanner` returns 200.
3. `GET /api/events` returns 200.
4. One test scan (or a staff login) works. Do not run a real paid order to
   test — a scan is enough.

## 5. What is NOT backed up this way, and what to do about it

- **Server `.env` secrets** (APP_KEY, TICKET_QR_SECRET,
  SIMULATED_PAYMENT_SECRET, OFFLINE_SNAPSHOT_SIGNING_SECRET_KEY, DB
  password): these live only in the server `.env` + hPanel. A files restore
  brings back the `.env` file itself, so a normal restore is fine. But if
  the whole account were lost, the secrets would be lost with it. Keep a
  copy of the `.env` values in the owner's password manager (do this once,
  by hand — never commit `.env` to the repo).
- **A second off-server copy** (e.g. a weekly database download to another
  machine) is **not scheduled**. Reason: downloading from hPanel needs an
  interactive hPanel sign-in, which cannot run unattended on a schedule, so
  a scheduled job would fail every week on sign-in. The Hostinger automated
  backups already live in separate Hostinger storage, which is what OD-024
  asks for. If a service-account or API route for downloading backups ever
  appears, add a weekly off-server copy then. Until then, take a manual
  "Download database" copy whenever hPanel is open for other work and keep
  it with the project files.
- **Custom backup scripts on the server do not work**: `shell_exec` is
  disabled in PHP on this hosting (verified 2026-11-24 — a test script
  stopped at the first `shell_exec` call), so no PHP script can invoke
  `mysqldump`, `tar` or `gzip`. Do not build one. The Hostinger backups are
  the backup mechanism.

## 6. Restore test record

- **2026-11-24 (first restore test, before the first real event):**
  downloaded the 2026-11-23 22:20 database backup for `u661931912_tickabo`
  (20 KB `.sql.gz`) from hPanel and restored it into a scratch MariaDB
  database on a separate machine — nothing was restored on the live server.
  Result: **PASS**. 24 tables, 3 users, 1 event (EV-VZYRWC, "Tickabo Test
  Concert", published), 1 ticket type, 3 orders, 5 tickets (all consumed,
  matching the live phone test), 44 audit rows, 25 validation events, 1
  device. The audit count (44) is one below the live count at the time (45)
  because the backup predates the last live activity — consistent, not a loss.
- **Next restore test:** quarterly, and always before the first real paid
  event if more than a quarter has passed since the last test. Same method:
  download the latest database backup, restore to scratch, run §3.
