# Tickabo gate scanner assets (Task 6)

Served as-is: no build step, no npm, no CDN at runtime. Page: `GET /scanner`. Manifest: `GET /scanner/manifest.webmanifest`. Service worker: `GET /scanner/sw.js`. The last two are served by Laravel, so the content type and no-cache headers are right on any host.

## Login gate (Phase 3A, Brief A)

`GET /scanner` serves a **login-only shell**: the sign-in form plus the status light and words
(OD-047). No scan view, camera button, manual QR input, tabs, setup steps, connect button or
gate-code form is in that HTML, and no data is either — every data call is authenticated anyway.

The scanner UI itself is `GET /scanner/app`, served only to a request carrying a valid bearer
token (`auth:sanctum` + `active`, rate limited). No session/cookie/CSRF is introduced: the
server cannot tell a signed-in visitor from a stranger on a plain navigation, so the gate is
the login-shell + token handoff the owner decided for the session fix (PATCH-13 brief §1) —
the app fetches the UI with the token it already keeps encrypted in IndexedDB, and injects it
into `#appRoot`. A 401 on that fetch clears the stored token and the login shell returns.

Offline: the fetched copy is cached in IndexedDB keyed by the shell version, so a signed-in
phone still opens and scans offline; sign-out deletes the cached copy. The service worker
caches the login shell network-first (a deploy reaches the gate as soon as it is online) and
never caches `/scanner/app` or any `/api/` traffic.

| File | What it is |
|---|---|
| `core.js` | Pure protocol logic: hashing, canonical string, Ed25519 sign/verify, snapshot checks, offline decision. Also loadable in Node for review. |
| `app.js` | UI, IndexedDB storage, camera, online/offline scanning, queue and sync. |
| `app.css` | Styles (high contrast, large touch targets). |
| `icon.svg` | PWA icon (SVG — same mark as the PNGs, redrawn so it travels through the text-only snapshot push). |
| `vendor/jsQR.js` | QR decoder fallback, loaded only when the browser has no native `BarcodeDetector` (e.g. iOS Safari, desktop Firefox). |

## Vendored decoder

- Package: [jsQR](https://github.com/cozmo/jsQR) 1.4.0, `dist/jsQR.js`, unmodified. Apache License 2.0.
- npm tarball SHA-1 `8efb8d0a7cc6863cb6d95116b9069123ce9eb2d1` (matches the registry's `dist.shasum`).
- File SHA-256 `bc40c8a15196236b2314db0856f72ca0b49980cd5413b8c852a7349f5fee0859` (asserted by `ScannerPageTest`).
- Why this one: a single self-contained file with no dependencies and no `eval` (it runs under the page's strict CSP), widely used. It's 257 KB unminified, but only downloaded on browsers without `BarcodeDetector`, then cached by the service worker.
