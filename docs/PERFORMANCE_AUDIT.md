# Tickabo — Performance Audit

- **Date:** 2026-12-03
- **Base:** main HEAD `38e67e95` (PR #50 merge), live at tickabo.replypilotai.shop
- **Scope:** read-only audit. No code was changed, no test suite was run, nothing was measured live. Where a number was never measured, this doc says "not measured" — no figures are guessed.
- **Standing constraints (owner decisions, not audit findings):** Hostinger Cloud Startup shared hosting, PHP 8.3, MariaDB; no Redis, no CDN, no paid services inside the app. Any item that needs one of those is marked NEEDS OWNER DECISION, not silently assumed.

## সারাংশ (Bengali summary)

৩০টা পারফরম্যান্স আইটেম কোডের সাথে মিলিয়ে দেখা হয়েছে। ১৩টা ইতিমধ্যে করা আছে (pagination, database index, select-only-columns, PayStation timeout, parallel request, lazy image, self-hosted font, SSR, কোনো third-party script নেই, code splitting, unused dependency নেই, N+1 নেই, server আর database একই হোস্টে)। ৭টা করা যায় (gzip compression, browser caching header, WebP-তে ছবি, skeleton loading, duplicate API call বন্ধ করা, optimistic UI, slow phone/network-এ টেস্ট)। ৪টা Tickabo-র জন্য প্রযোজ্য না (AI streaming — AI নেই; list virtualization — সব list paginated; connection pooling — PHP-তে হয় না; re-render বন্ধ করা — কোনো reactive framework নেই)। ৬টার জন্য মালিকের সিদ্ধান্ত লাগবে (CDN, background queue, Redis, OpenTelemetry, load balancing, real-user speed tracking) — কারণ এগুলোর জন্য টাকা লাগতে পারে বা হোস্টিং প্ল্যান বদলাতে হতে পারে।

সবচেয়ে দামি তিনটা কাজ: (1) gzip compression — একটা `.htaccess` লাইন, সব পেজ ছোট হবে; (2) browser caching header — versioned URL আগেই আছে, শুধু header বাকি; (3) upload-এর সময় ছবি WebP-তে বদলে দেওয়া — হোমপেজের ছবিগুলোই সবচেয়ে ভারী।

The only performance number ever measured on this codebase (for context, not from this audit): API login p95 132 ms on staging, measured 2026-11-28 for the unmerged PATCH-10 API login fix. Everything else in this doc is "not measured".

## Summary table

| # | Item | Verdict | Effort |
|---|------|---------|--------|
| 1 | Skeleton loading screens | APPLICABLE | Low–Medium |
| 2 | Serve images as WebP/AVIF | APPLICABLE | Medium |
| 3 | Prevent duplicate API calls | APPLICABLE | Low |
| 4 | Debounce search/autocomplete + pagination | ALREADY DONE (pagination); debounce N/A | — |
| 5 | Serve static files from a CDN | NEEDS OWNER DECISION | Low–Medium + decision |
| 6 | Move slow tasks to a background job queue | NEEDS OWNER DECISION | Medium |
| 7 | Fix N+1 queries | ALREADY DONE (hot paths) | Low (verification sweep) |
| 8 | Enable Brotli or gzip compression | APPLICABLE | Low |
| 9 | Cache frequently accessed data with Redis | NEEDS OWNER DECISION | N/A on current hosting |
| 10 | Remove unused dependencies | ALREADY DONE | — |
| 11 | Set timeouts on external API calls | ALREADY DONE | — |
| 12 | Stream AI responses token by token | NOT APPLICABLE | — |
| 13 | Update the UI before the server responds (optimistic UI) | APPLICABLE | Low–Medium |
| 14 | Lazy-load images | ALREADY DONE (mostly) | — |
| 15 | Run independent requests in parallel | ALREADY DONE | — |
| 16 | Add database indexes | ALREADY DONE | — |
| 17 | Trace slow backend requests with OpenTelemetry | NEEDS OWNER DECISION | Medium + decision |
| 18 | Place servers near the database | ALREADY DONE | — |
| 19 | Render pages at server or build time (SSR/SSG) | ALREADY DONE | — |
| 20 | Load third-party scripts after page load | ALREADY DONE | — |
| 21 | Split JavaScript page by page (code splitting) | ALREADY DONE | — |
| 22 | Virtualize long lists | NOT APPLICABLE | — |
| 23 | Select only needed columns | ALREADY DONE | — |
| 24 | Use database connection pooling | NOT APPLICABLE | — |
| 25 | Stop unnecessary re-renders | NOT APPLICABLE | — |
| 26 | Enable browser caching | APPLICABLE | Low |
| 27 | Load-balance traffic across multiple instances | NEEDS OWNER DECISION | High + cost |
| 28 | Self-host fonts and limit weights | ALREADY DONE | — |
| 29 | Track real-user speed (RUM) | NEEDS OWNER DECISION | Low + decision |
| 30 | Test on slow phones and networks | APPLICABLE | Low (process) |

Verdict counts: ALREADY DONE 13 · APPLICABLE 7 · NOT APPLICABLE 4 · NEEDS OWNER DECISION 6.

---

## 1. Skeleton loading screens — APPLICABLE (Low–Medium)

**Evidence:** a search for `skeleton` across `resources/`, `public/` and `app/` returns zero hits. The JavaScript-driven panels (organizer dashboard, customer account) fetch data after page load and render into empty containers — e.g. `public/organizer-assets/dashboard.js` writes into `#orderList` via `innerHTML` (lines 52–54) with no loading placeholder, and `public/account-assets/account.js` fetches orders + tickets on load the same way.

**What implementation would involve:** add lightweight CSS skeleton blocks (grey pulsing placeholders matching the card/list shape) in the Blade shells for the organizer dashboard, customer account, admin dashboard and event-approval queues, shown until the first fetch resolves; remove them on render. No backend change. This is perceived performance only — it does not make anything faster, it makes waiting feel shorter.

## 2. Serve images as WebP/AVIF — APPLICABLE (Medium)

**Evidence:** uploads already accept WebP — `app/Modules/Tickets/Themes/BannerStore.php:147-148` and `app/Modules/Marketplace/Artwork/ArtworkStore.php` validate PNG/JPEG/WebP by header — and both stores downscale with GD (`imagecopyresampled`, `store_max_width` 2480 for ticket banners, 1600/1920 for homepage artwork). But the re-encode step writes **PNG or JPEG only** (`BannerStore.php:178` and `ArtworkStore.php:177`: `$png ? imagepng($out, null, 9) : imagejpeg($out, null, 85)`), so a WebP upload is stored back as JPEG (unless it was a PNG). AVIF appears nowhere in the repo. There is no `srcset` / responsive-variant generation; the single stored file is served at every size.

**What implementation would involve:** in `ArtworkStore::encode()` and `BannerStore` (same pattern in both), encode to WebP with `imagewebp()` when GD supports it (keep PNG only where transparency matters), keep the existing max-width downscale and 2 MB upload cap, and keep the `?v=` cache-busting URL. AVIF needs `imageavif()` (PHP 8.1+, GD with AVIF support) — check the live server supports it first; WebP alone is the safe win. Optionally generate a small + large variant and serve with `srcset`. No schema change; stored files keep their existing URLs.

## 3. Prevent duplicate API calls — APPLICABLE (Low)

**Evidence:** there is no in-flight request deduplication anywhere in the repo (no `dedupe`/`dedup`/in-flight map in any JS). What exists is per-call timeout, not dedup: the scanner's `api()` wraps every fetch in an `AbortController` with an 8-second timeout (`public/scanner-assets/app.js:150`). The scanner also polls on a 30-second `setInterval` (`app.js:1256-1257`: `sync(false)` + snapshot refresh), so a slow sync can overlap the next tick.

**What implementation would involve:** a tiny shared helper in the per-page JS (or in the scanner's `api()`): key in-flight GETs by method + URL, return the same promise to concurrent callers, and clear the key on settle; guard the scanner's 30-second poll so a new sync never starts while one is running. Small, frontend-only change.

## 4. Debounce search/autocomplete + pagination — ALREADY DONE (pagination); debounce N/A

**Evidence — pagination:** every list API paginates with metadata: `app/Modules/Validation/Http/Controllers/ValidationOpsController.php:48-61` (`paginate`, `per_page` max 200), `app/Modules/Validation/Http/Controllers/ScannerController.php:46-64` (cursor pagination for recent scans), `app/Modules/Tickets/Http/Controllers/CustomerTicketController.php:32-45` (max 100), `app/Modules/Orders/Http/Controllers/RefundRequestQueueController.php:263-265` and `PayoutRequestController.php:308`, and `app/Modules/Events/Services/PublicEventListing.php` (20 per page). The public event list is also cached (see item 9 note).

**Evidence — debounce:** there is **no autocomplete and no live search** to debounce. Homepage search is a plain GET form submit — `app/Modules/Marketplace/Http/Controllers/HomePageController.php:42` and `EventListPageController.php:14,33-41` read `?q=` server-side; `public/marketplace-assets/home.js:30-35` only focuses the input, it never fetches on keystroke. Debounce becomes applicable only if a live-search/autocomplete feature is added later (then: ~250–300 ms debounce + abort of the previous request).

## 5. Serve static files from a CDN — NEEDS OWNER DECISION (Low–Medium + decision)

**Evidence:** no `ASSET_URL` and no CDN reference in `.env.example`, `config/app.php` or `config/filesystems.php`. All static assets (`public/marketplace-assets/`, `public/scanner-assets/`, artwork under `/artwork/...`) are served from the same Hostinger host as the app.

**What implementation would involve:** the free path is Cloudflare's free tier (DNS nameservers change, then static-asset caching rules) — that is a DNS/hosting decision, not a code change, and it also touches the domain the live site runs on. A paid CDN is excluded by the standing no-paid-services decision. No code change is needed either way; the decision is the owner's (DNS change + who manages it).

## 6. Move slow tasks to a background job queue — NEEDS OWNER DECISION (Medium)

**Evidence:** `QUEUE_CONNECTION=sync` (`.env.example:38`) and `.env.example:35` states it plainly: "No Redis, no queue worker: everything runs synchronously on shared hosting." There is no `dispatch()` and no `ShouldQueue` anywhere in `app/`. Mail is **deliberately** synchronous: `app/Modules/Tickets/Mail/TicketsIssuedMail.php:18` and `app/Modules/Identity/Mail/PasswordResetMail.php:13` both note the mail is NOT queued because QR PNGs encode raw credentials and reset links carry plain tokens that must not be serialised into a `jobs` table.

**What implementation would involve:** the candidates for backgrounding are PDF generation (signed order PDFs are built synchronously on request) and image re-encode on upload — not mail, which must stay synchronous by design. On shared hosting there is no supervisor/long-running worker; the viable pattern is the database queue driver plus a cron-driven `queue:work --once --stop-when-empty` (same zero-code spirit as the 2026-12-03 scheduler cron fix). That needs the owner's decision: it adds a queue table, a cron line, and failure/visibility handling (a failed PDF job must be visible, not silent).

## 7. Fix N+1 queries — ALREADY DONE on the hot paths (Low verification sweep)

**Evidence:** eager loading is used where lists are rendered: `app/Modules/Identity/Services/ProfilePresenter.php:15` (`->with('role')`), `app/Modules/Identity/Services/AccessControl.php:115`, `app/Modules/Identity/Http/Controllers/Admin/UserAdminController.php:54`, `app/Modules/Identity/Http/Controllers/Admin/OrganizerApplicationQueueController.php:78` (`->with('user:id,name,email')`), `app/Modules/Events/Http/Controllers/OrganizerEventController.php:25` (`->with('approvalRequests')`), `app/Modules/Events/Http/Controllers/Admin/EventApprovalQueueController.php:73` (`->with('event:id,organizer_id,title,public_code')`). The hottest query, `app/Modules/Events/Services/PublicEventListing.php`, is exemplary: explicit 7-column select, one gateway query per page (`offeredFor()` on the page's IDs, not per event), `paginate()`, and a 60-second cache.

**Caveat:** no full N+1 sweep was done in this audit (that needs query logging on staging with realistic data). Recommended verification only: enable `DB::listen` query logging on a staging copy, click through organizer dashboard / admin queues / customer account, and confirm no repeated per-row queries. No fix is known to be needed.

## 8. Enable Brotli or gzip compression — APPLICABLE (Low)

**Evidence:** `public/.htaccess` is stock Laravel (rewrite rules only) — no `mod_deflate`, no `mod_brotli`, no compression directives anywhere in the repo. Whether Hostinger's Apache compresses by default was **not measured** (no live response-header check was done in this audit).

**What implementation would involve:** add `mod_deflate` rules for `text/html`, CSS, JS, JSON, SVG and XML to `public/.htaccess` (one small, well-known block), then verify live with a response-header check (`Content-Encoding: gzip` / `br`). Brotli (`mod_brotli`) is generally not available on shared Apache — gzip via `mod_deflate` is the realistic option. Zero code risk; if Hostinger already compresses, the check will show it and nothing needs to change.

## 9. Cache frequently accessed data with Redis — NEEDS OWNER DECISION (N/A on current hosting)

**Evidence:** Redis is not installed and not configured: it is absent from `composer.json` `require` (no `predis/predis`, no `phpredis`), `.env.example:35` says "No Redis, no queue worker", and `CACHE_STORE=database` (`config/cache.php:18`, `.env.example:39`). The only `redis` hits in the repo are Laravel's own framework defaults in `config/queue.php`, `config/database.php` and `config/session.php` — unused. Caching already exists on the database store: `app/Modules/Events/Services/EventListCache.php` (public event list, 60-second TTL, invalidated on every event change) and `app/Modules/Marketplace/Services/HomepageContent.php:32` (`Cache::remember` for homepage settings), plus `Cache::lock` for ticket-email dedup (`app/Modules/Tickets/Services/TicketEmailDelivery.php:114`).

**Why it needs a decision:** Redis is not available on Hostinger shared hosting. Getting it means a hosting-plan change (VPS or a Redis add-on) — cost + owner decision. The database cache already covers the hottest read (event list); Redis would mainly cut a few milliseconds per cached read, not fix any known bottleneck. Not measured: cache hit rates were never recorded.

## 10. Remove unused dependencies — ALREADY DONE

**Evidence:** `composer.json` `require` has exactly two packages — `laravel/framework` and `laravel/sanctum` — both used everywhere (Sanctum tokens for the API/scanner auth). `require-dev` has five standard tools (`fakerphp/faker`, `mockery/mockery`, `nunomaduro/collision`, `phpunit/phpunit`, `laravel/pint`), all used by the test suite. There is **no `package.json` at all** — zero JavaScript dependencies. There is nothing to remove.

## 11. Set timeouts on external API calls — ALREADY DONE

**Evidence:** the PayStation gateway sets an explicit timeout on every HTTP call — `app/Modules/Orders/Payments/Drivers/PayStationGateway.php:45,71,113,157` (`timeoutSeconds` default 15, `Http::...->timeout($this->timeoutSeconds)` on both `initiate-payment` and the status check), configurable per gateway in the admin panel from 1–60 seconds (`app/Modules/Orders/Services/GatewaySettingsService.php:168,171`; `app/Modules/Orders/Http/Controllers/Admin/PaymentGatewayAdminController.php:98`). The fake gateway uses 10 seconds. The scanner's JS API layer also times out every call after 8 seconds (`public/scanner-assets/app.js:150`). No external call in the repo was found without a timeout.

## 12. Stream AI responses token by token — NOT APPLICABLE

**Evidence:** Tickabo has no AI features. There is no LLM call, no AI endpoint, no streaming response anywhere in the repo (no AI/LLM/OpenAI references in `app/`, `config/` or `routes/`). Nothing to stream.

## 13. Update the UI before the server responds (optimistic UI) — APPLICABLE (Low–Medium)

**Evidence:** a search for `optimistic` across `resources/`, `public/` and `app/` returns zero hits. Every mutating action waits for the server round-trip before the UI changes (e.g. publish, approve/decline in the organizer dashboard; connect-request approve in the scanner flow).

**What implementation would involve:** per action, not global: on click, immediately flip the button/label to the expected state (e.g. "Publishing…", status chip to "Published") and roll back with an error toast if the request fails. Start with the two highest-frequency actions — organizer Publish and staff connect approve/decline. Keep the server as the source of truth; the UI change is provisional until the response confirms it.

## 14. Lazy-load images — ALREADY DONE (mostly)

**Evidence:** featured event images load the first one eagerly and the rest lazily — `resources/views/marketplace/homepage.blade.php:201` (`loading="{{ $si === 0 ? 'eager' : 'lazy' }}"`). Promo and footer artwork are lazy (`homepage.blade.php:264, 344, 492`). The only images without `loading="lazy"` are the hero background and header artwork (`homepage.blade.php:125, 129`) — correctly eager, since they are above the fold on first paint.

**What implementation would involve:** nothing. If a future page adds below-the-fold images, copy the same `loading="lazy"` pattern (and keep `width`/`height` attributes, as the header image already has, to avoid layout shift).

## 15. Run independent requests in parallel — ALREADY DONE

**Evidence:** independent fetches already run concurrently: `public/account-assets/account.js:77` loads orders and tickets together (`Promise.all([api('/orders'), api('/tickets')])`); the scanner loads assignments and connect status together (`public/scanner-assets/app.js:1247`: `Promise.all([loadAssignments(), pollConnect()])`) and resolves snapshot event lookups in parallel (`app.js:417`); the service worker caches fonts in parallel (`resources/pwa/sw.js:30,38`).

## 16. Add database indexes — ALREADY DONE

**Evidence:** indexes are extensive and deliberate across `database/migrations/`, including composite indexes on the exact columns the hot queries filter by: `staff_connect_requests` (`[requested_event_id, status]`, `[event_id, status]`, `[user_id, created_at]`), `event_approval_requests` (`[status, created_at]`), `organizer_applications` (`[status, created_at]`), `payout_requests` (`[organizer_id, requested_at]`, `[status, requested_at]`), `refund_requests` (`[event_id, status]`), `gate_codes` (`[event_id, gate_id, status]`), validation/audit tables (`[event_id, server_received_at]`, `[ticket_id, server_received_at]`, `[gate_id, server_received_at]`, `[needs_review, event_id]`, `[resource_type, resource_id]`, `[actor_user_id, created_at]`, `[action, created_at]`), `order_idempotency_keys` (`expires_at`, unique `[user_id, key_hash]`), plus uniques on `ref_code`, `code_hash`, `invoice_number`, `trx_id`, emails and keys. No missing-index evidence was found in the audited queries. Verification only: a slow-query-log check on live would confirm nothing is missing under real load — not measured.

## 17. Trace slow backend requests with OpenTelemetry — NEEDS OWNER DECISION (Medium + decision)

**Evidence:** no OpenTelemetry, no Telescope, no Sentry in `composer.json`, `config/` or `app/` (the only "otel"-like hits were false positives on the word "entry"). There is no request tracing at all today — slow requests are found only via the Laravel log and the weekly log glance.

**What implementation would involve:** OpenTelemetry needs a collector + a backend to receive traces. That cannot run on shared hosting, so the realistic options are an external APM (paid) or a self-hosted collector elsewhere (another server + cost). The free in-stack alternative, which needs no decision: enable MariaDB's slow-query log on the live database and add query-duration logging on staging (`DB::listen`). Recommend starting with the slow-query log before paying for tracing.

## 18. Place servers near the database — ALREADY DONE

**Evidence:** the app and MariaDB run on the same Hostinger server — `config/database.php` defaults `DB_HOST` to `127.0.0.1` for both the `mysql` and `mariadb` connections. Caveat: the live `.env` is not in the repo, so the live `DB_HOST` value itself is not verifiable from code; but on Hostinger shared hosting the database is local to the account by construction, so app-to-DB latency is local. Nothing to move.

## 19. Render pages at server or build time (SSR/SSG) — ALREADY DONE

**Evidence:** every page is server-rendered Blade — homepage, event pages, dashboards, scanner setup, account pages. There is no SPA and no client-side page rendering; JavaScript only enhances already-rendered HTML (menu, carousel, FAQ, fetch-and-fill panels). This is SSR by construction; SSG (build-time static pages) does not fit a site whose event list changes on every publish.

## 20. Load third-party scripts after page load — ALREADY DONE

**Evidence:** there are **no third-party scripts at all**. Every `<script src>` in `resources/views/` is same-origin (`/marketplace-assets/…`, `/organizer-assets/…`, `/scanner-assets/…`, `/account-assets/…`, etc., all with `defer` or loaded at the end of the page), and there is no external `href`/`src` (`http…`) in any Blade view — no Google Analytics, no Facebook pixel, no ad scripts, no chat widget. Nothing to defer, because nothing third-party is loaded.

## 21. Split JavaScript page by page (code splitting) — ALREADY DONE

**Evidence:** there is no bundler (no `package.json`, no Vite config) and no global JS bundle. Each page loads only its own small vanilla JS file with `defer` — e.g. `resources/views/marketplace/homepage.blade.php:79` loads `/marketplace-assets/home.js` only; the organizer dashboard loads `dashboard.js`, the scanner loads `core.js` + `app.js`, the account page loads `account.js`, and so on (22 small files under `public/*-assets/`). This is code splitting done by hand, and it already achieves the goal: a homepage visitor never downloads dashboard or scanner code.

## 22. Virtualize long lists — NOT APPLICABLE

**Evidence:** no virtualization library exists and none is needed: every list in the app is server-paginated (typically 25–50 rows per page, max 200 — see item 4), so no DOM list is ever long enough to need virtualization. The one large dataset, the scanner's offline snapshot (up to 10,000 tickets), is data looked up by scan, never rendered as a list.

## 23. Select only needed columns — ALREADY DONE

**Evidence:** list endpoints select explicit column lists instead of `SELECT *`: `app/Modules/Tickets/Http/Controllers/CustomerTicketController.php:131` and `app/Modules/Tickets/Http/Controllers/CustomerAccountPageController.php:86` (ticket columns), `app/Modules/Orders/Http/Controllers/OrganizerOrderController.php:45,93`, `app/Modules/Orders/Http/Controllers/PayoutRequestController.php:298` (`LIST_COLUMNS`), `app/Modules/Orders/Http/Controllers/RefundRequestQueueController.php:258`, `app/Modules/Identity/Http/Controllers/Admin/UserAdminController.php:43` (`['id', 'name', 'email', 'status', 'created_at']`), `app/Modules/Validation/Services/ScanPresenter.php:22`, and `app/Modules/Events/Services/PublicEventListing.php` (7 columns). Aggregates use `select` + `groupBy` + `pluck` rather than loading rows (`app/Modules/Audit/Services/OrganizerHistory.php:134-138`).

## 24. Use database connection pooling — NOT APPLICABLE

**Evidence:** `config/database.php` is stock Laravel with no pooling options. PHP's model is one short-lived MySQL connection per request (localhost, closed at request end); Laravel has no connection pool, and no pooler (ProxySQL, PgBouncer-style) can run on shared hosting. The per-request connection is already the cheapest possible shape here — there is no pool to add.

## 25. Stop unnecessary re-renders — NOT APPLICABLE

**Evidence:** there is no reactive framework (no Vue/React/Livewire/Alpine) — the frontend is vanilla JS that re-renders a list only after a fresh fetch (e.g. `public/organizer-assets/dashboard.js:52-54` rebuilds the order list from the latest response). The only periodic re-render is the scanner's status chips every 30 seconds (`public/scanner-assets/app.js:1256`), which is a few small DOM nodes — not measured as a problem, and not worth optimising without evidence.

## 26. Enable browser caching — APPLICABLE (Low)

**Evidence:** `public/.htaccess` sets **no** `Cache-Control` or `Expires` headers for static assets — a repeat visitor revalidates everything. Two things already help: asset URLs are versioned, so a deploy safely busts caches (`?v={{ $assetVersion }}` on JS, and `app/Modules/Marketplace/Artwork/ArtworkStore.php::url()` appends `?v=` + a hash prefix of the stored path), and the scanner's service worker caches its app shell + fonts for offline use (`resources/pwa/sw.js`, `SHELL` + `FONTS` lists). But the main site's CSS/JS/images have no long-cache headers.

**What implementation would involve:** add far-future `Expires`/`Cache-Control: public, max-age=31536000, immutable` for `public/*-assets/` and uploaded artwork in `public/.htaccess` (or the root `.htaccess` the deploy adds), keeping the existing `?v=` versioning so changed files still bust the cache. Then verify live with response headers. One small config change, no code.

## 27. Load-balance traffic across multiple instances — NEEDS OWNER DECISION (High + cost)

**Evidence:** Tickabo runs on a single Hostinger Cloud Startup instance; there is no second instance, no load balancer, and nothing in the code assumes multiple app servers.

**Why it needs a decision:** multi-instance means a hosting-plan change (VPS/cloud + load balancer + cost), plus work the single-server setup currently avoids — shared sessions (database/file sessions already used, so this part is fine), shared cache (database cache works across instances), and shared file storage for uploads/artwork (currently local disk — would need shared storage or an object store). That is a real project with real monthly cost, only justified if traffic outgrows one 4-CPU server. Not measured: no load test against the live server exists (the only load test was staging-only, 2026-11-24, 500 concurrent purchases on this VM).

## 28. Self-host fonts and limit weights — ALREADY DONE

**Evidence:** Hind Siliguri is self-hosted as woff2 in exactly three weights — 400/600/700 — with `font-display: swap`, served from `/marketplace-assets/fonts/` and pre-cached by the scanner service worker (`resources/pwa/sw.js` `FONTS` list; `public/scanner-assets/app.css:4-13` documents the choice: "Bangla glyphs from the Hind Siliguri files already shipped with the site (self-hosted, no third-party request)"). No Google Fonts request exists anywhere in the repo. Known gap (not a verdict change): Inter is **not** shipped — `app.css:6` notes "no Inter font file is in the repository", so Latin text falls back to the phone/system UI font. Shipping Inter woff2 (400/600/700) is an optional follow-up if the design wants real Inter; it was already a noted deviation in the homepage redo.

## 29. Track real-user speed (RUM) — NEEDS OWNER DECISION (Low + decision)

**Evidence:** no RUM anywhere — no `web-vitals`, no beacon, no analytics script (see item 20: no third-party scripts at all). Real-user speed is **not measured** today; the only numbers that exist are staging test-suite timings, not user experience.

**What implementation would involve:** the free path is Cloudflare Web Analytics (adds a small beacon script — needs the same DNS decision as item 5) or a tiny self-hosted endpoint that records `performance.now()` timings on page load. Either way it is an owner decision (a third-party beacon, or a new endpoint + storage), not a code-only change. Recommend deciding this together with item 5, since both ride on the same Cloudflare-or-not choice.

## 30. Test on slow phones and networks — APPLICABLE (Low, process)

**Evidence:** no device/network testing exists in the repo or docs — no throttling profile, no test-device list, no recorded result. Not measured.

**What implementation would involve:** no code change to start. Process: (1) Chrome DevTools network throttling (Slow 4G / Fast 3G) on the homepage, event page, checkout and scanner, recording load + time-to-interactive; (2) one real low-end Android phone (the Samsung A14 the team already uses as a test device) on mobile data for the same flows, especially scanner offline sync; (3) write the results into `docs/` so the next audit has a baseline. Repeat after the applicable items above land, to prove they helped.

---

## What to implement first (PM recommendation)

1. **#8 gzip compression** — one `.htaccess` block, every page and asset gets smaller, zero code risk. Verify with live response headers.
2. **#26 browser caching headers** — versioned URLs already exist, so far-future caching is safe; repeat visits become near-free.
3. **#2 WebP on upload** — homepage and event artwork are the heaviest bytes on the site; converting at upload (GD is already there) cuts image weight the most.
4. Next: **#1 skeleton screens** (perceived speed on the JS dashboards) and **#13 optimistic UI** (publish / approve actions), then **#3 request dedup** — all small frontend work, no backend risk.

Owner decisions to take separately: **#5 CDN + #29 RUM** (one Cloudflare-or-not decision covers both), **#6 queue** (PDF/snapshot only — mail stays synchronous by design), **#9 Redis** and **#27 load balancing** (both need a hosting-plan change; neither fixes a known bottleneck today), **#17 tracing** (start with the free MariaDB slow-query log first).
