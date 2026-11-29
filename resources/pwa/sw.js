/* Tickabo gate scanner service worker (Task 6).
 * Caches the app shell so the scanner opens with no network. API calls are NEVER cached or intercepted:
 * scans, snapshots and sync always go straight to the network (the app itself handles offline).
 */
'use strict';

const VERSION = '__TICKABO_SCANNER_VERSION__';
const CACHE = 'tickabo-scanner-' + VERSION;
const SHELL = [
    '/scanner',
    '/scanner/manifest.webmanifest',
    '/scanner-assets/core.js?v=' + VERSION,
    '/scanner-assets/app.js?v=' + VERSION,
    '/scanner-assets/app.css?v=' + VERSION,
    '/scanner-assets/icon.svg',
    '/scanner-assets/vendor/jsQR.js?v=' + VERSION,
];
// OD-047: the scanner's Bangla text uses the Hind Siliguri files the site already ships. They are kept for
// offline use, but they are not part of the shell: a missing font file must never stop the scanner installing
// (the page then falls back to the phone's own Bangla font).
const FONTS = [
    '/marketplace-assets/fonts/hind-siliguri-bengali-400-normal.woff2',
    '/marketplace-assets/fonts/hind-siliguri-bengali-600-normal.woff2',
    '/marketplace-assets/fonts/hind-siliguri-bengali-700-normal.woff2',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE)
            .then((c) => c.addAll(SHELL).then(() => Promise.all(FONTS.map((url) => c.add(url).catch(() => {})))))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((k) => k.startsWith('tickabo-scanner-') && k !== CACHE).map((k) => caches.delete(k))))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    const req = event.request;
    const url = new URL(req.url);
    if (req.method !== 'GET' || url.origin !== self.location.origin || url.pathname.startsWith('/api/')) {
        return; // let the browser handle it; never cache API traffic
    }
    if (url.pathname === '/scanner') {
        // Network first so a deploy reaches the gate as soon as it is online; cached shell when offline.
        event.respondWith(
            fetch(req).then((res) => {
                if (res.ok) {
                    const copy = res.clone();
                    caches.open(CACHE).then((c) => c.put('/scanner', copy));
                }
                return res;
            }).catch(() => caches.match('/scanner'))
        );
        return;
    }
    if (url.pathname.startsWith('/scanner-assets/') || url.pathname === '/scanner/manifest.webmanifest' || FONTS.includes(url.pathname)) {
        event.respondWith(caches.match(req).then((hit) => hit || fetch(req)));
    }
});
