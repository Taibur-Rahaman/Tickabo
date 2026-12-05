# Tickabo — Deploy Runbook (PM document, v1.0 — 2026-11-25)

Status: **ready to use**. Covers the live site at
https://tickabo.replypilotai.shop/ (Laravel 13 monolith + PWA scanner,
Hostinger Cloud Startup, PHP 8.3, SSL on, MySQL `u661931912_tickabo`, app path
`/home/u661931912/domains/replypilotai.shop/public_html/tickabo` — a subfolder
of the PARENT domain's public_html, not `domains/tickabo.replypilotai.shop/`).

Related docs: `docs/BACKUP_RESTORE.md` (restore before/after a bad deploy),
`docs/RUNBOOK_INCIDENT.md` (triage when a deploy goes wrong),
`docs/SCALING_PLAN.md` §5 (Phase 1 deploy work).

## 0. Facts that are easy to get wrong

- **Repo is PRIVATE** (owner made it private 2026-11-23 ~22:58). Unauthenticated
  `git clone` / API calls 404. Use the authenticated GitHub App connector
  (snapshot push) — it still works. Never ask for the GitHub password in chat.
- **SSH from the VM does not work** (VM egress proxy resets port 65002). All
  server work goes through hPanel File Manager / phpMyAdmin via the browser.
- **No composer and no terminal in hPanel.** All artisan commands run through a
  temporary one-time PHP script in `public/` (e.g. `run-cache.php`), loaded
  once in the browser, deleted immediately after.
- **The cron is already set**: every-minute `artisan tickabo:run-due` (proven
  2026-11-23 as `schedule:run`; the runner replaced it 2026-12-03 because
  `schedule:run` needs `proc_open`, disabled on Hostinger). Do not create a second one.
- **9 backup folders sit in the app root** from the Task 7 deploy
  (`app.4636`, `bootstrap.9473`, `config.2302`, `database.408`, `docs.3841`,
  `public.5998`, `resources.3687`, `routes.4123`, `storage.2978`). They are not
  referenced by the app. User chose 2026-11-23 to KEEP them — do not delete.
- **Server fixes already applied** (do not re-apply): sodium PHP extension
  enabled; root `.htaccess` has the `RewriteCond %{REQUEST_URI}!^/public/`
  line; `public/` perms 755 recursive; `bootstrap/cache` folder created;
  `default.php` (Coming soon) deleted.

## 1. Update deploy — manual zip (current fallback, used for Tasks 7 + 8)

1. Build a code-only zip from the working copy. Exclude: `vendor/`, `.git/`,
   `.env`, `tests/`, `*.muse-github-snapshot-sync.json*`,
   `bootstrap/cache/packages.php`, `bootstrap/cache/services.php`.
2. Upload via hPanel File Manager, extract into a NEW subfolder (never into
   the live folder directly).
3. Move CONTENTS into the live app **file by file with Replace**. Do NOT move
   whole folders — the File Browser's folder move renames instead of merging
   and creates numeric-suffix backup folders. Verify `.env` and `vendor/`
   are untouched.
4. Run a temp `public/run-cache.php` (bootstrap + `Artisan::call('config:cache')`
   + `Artisan::call('route:cache')`, expect exit=0 for both). Load it once,
   delete it immediately, confirm it is gone.
5. Delete the zip and the extraction subfolder.
6. Verify live: homepage returns
   `{"app":"Tickabo","api":"https://tickabo.replypilotai.shop/api"}`,
   `/scanner` 200, `/api/events` 200, `public/scanner-assets/vendor/jsQR.js` 200.
7. **Save discipline:** after EVERY PHP/CSS file change in the File Manager,
   scroll down, click Save/Update, wait for and confirm the success message,
   and only then close the tab. Never close a tab with unsaved changes.

## 2. Update deploy — Git deploy (hPanel)

- hPanel Git deploy is connected via the Hostinger GitHub App (Tickabo added
  to its repository access 2026-11-24).
- **Current state: the deployment points at the TEST folder
  `public_html/tickabo-git-test`.** Test deploy passed 2026-11-24 18:24
  (untracked `.env`/vendor markers survive; vendor auto-populates; test URL
  500s as expected with no real `.env`/DB).
- **To deploy live:** change the deploy directory back to
  `public_html/tickabo`. Manual zip (§1) remains the fallback.
- **Never deploy mid-event without the owner's explicit call.**

## 3. Rollback

1. If the bad deploy came from Git, re-deploy the previous known-good commit
   (or point the deploy back and re-run). If it came from the manual zip,
   re-run §1 with a zip built from the previous known-good main commit.
2. If data is damaged, restore from Hostinger's daily automated backup
   (22:20, files + `u661931912_tickabo`) — follow `docs/BACKUP_RESTORE.md`
   exactly, including the warning: the restore dropdown DEFAULTS to another
   database (`u661931912_Jyhs5`) — select `u661931912_tickabo` manually.
3. Re-run §1 step 4 (config + route cache) and §1 step 6 (verification).
   If the site still fails, follow `docs/RUNBOOK_INCIDENT.md`.

## Notes

- No secrets in this file. The DB password lives in hPanel + the server
  `.env` only (it was reset once during the first deploy; the current value
  is not recorded anywhere else).
- Simulated payments on live run the same temp-script way:
  `public/run-payment.php` calling
  `tickabo:simulate-payment` — load once, delete immediately.
- PWA needs HTTPS (active) + WebCrypto Ed25519 (current Chrome/Android,
  Safari 17+, Firefox 129+; older browsers = online-only).
