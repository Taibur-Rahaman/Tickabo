<?php

namespace App\Modules\Validation\Http\Controllers;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Validation\Services\SnapshotService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Serves the PWA gate scanner (Task 6): the page shell, its manifest and its service worker.
 * No build step: plain Blade + vanilla JS in public/scanner-assets/.
 *
 * OD-050 (Phase 3A staff auth): GET /scanner is a sign-in-only shell. An anonymous visitor gets the
 * splash + the staff sign-in form and nothing else — no scan view, tabs, setup steps, connect button or
 * gate-code form. The full app shell is GET /scanner/app, behind auth:sanctum + active, so only a
 * signed-in account ever receives it; the app fetches it with the bearer token in a header (never a URL)
 * and caches it encrypted-at-rest in IndexedDB only as a shell (no secrets, no data) so a signed-in
 * staff member can still open it offline. Signing out drops the cached shell and reloads to the
 * sign-in-only shell.
 *
 * The manifest and service worker go through Laravel (not as raw files in public/) so the Content-Type,
 * no-cache and Service-Worker-Allowed headers are guaranteed on any host. Hostinger's LiteSpeed does not
 * reliably map .webmanifest, and a long-cached sw.js would pin users to an old scanner.
 * The page holds no secrets: only the API base URL and the PUBLIC snapshot verification key.
 */
final class ScannerPageController
{
    private const ASSETS = ['core.js', 'app.js', 'app.css', 'icon.svg', 'vendor/jsQR.js'];

    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data: blob:; "
        ."media-src 'self' blob: mediastream:; connect-src 'self'; worker-src 'self'; manifest-src 'self'; "
        ."object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function page(Request $request, SnapshotService $snapshots, AccessControl $access): Response|RedirectResponse
    {
        // Brief M2 (owner order): the scanner must not open before staff login.
        // A signed-out plain GET /scanner gets a server-side 302 to the Staff
        // tab and NO scanner HTML shell. The shell is served only when this
        // browser has completed a staff sign-in (non-sensitive flag cookie set
        // by the login page / scanner after staff auth — the shell holds no
        // data and /scanner/app still requires a staff bearer <redacted>), when a
        // valid staff bearer <redacted> is presented, or on an organizer connect
        // link (?event=) which keeps its onboarding shell.
        $user = $request->user('sanctum');
        $staffBearer = $user !== null && $access->hasRole($user, Role::STAFF) && ! $user->isStaffFrozen();
        if (! $staffBearer && ! $request->filled('event') && $request->cookie('tickabo_staff_shell') !== '1') {
            return redirect('/login?tab=staff&next=/scanner', 302)
                ->withHeaders(['Cache-Control' => 'no-store, private']);
        }

        return response()->view('scanner', $this->shellData($snapshots))
            ->withHeaders($this->securityHeaders() + ['Cache-Control' => 'no-cache']);
    }

    /**
     * OD-050: the full scanner app, for a signed-in account only (route middleware: auth:sanctum + active).
     * A fragment, not a page: the sign-in shell injects it into #appRoot after sign-in (or from its encrypted
     * IndexedDB copy when offline). It carries no secrets and no data — the same public config the shell
     * already holds; every API call the app then makes is authenticated separately.
     */
    public function app(SnapshotService $snapshots): Response
    {
        return response()->view('scanner-app', $this->shellData($snapshots))
            ->withHeaders($this->securityHeaders() + ['Cache-Control' => 'no-cache, no-store, must-revalidate']);
    }

    private function shellData(SnapshotService $snapshots): array
    {
        return [
            'version' => $this->version(),
            'apiBase' => rtrim(url('/api'), '/'),
            'snapshotPublicKey' => $snapshots->publicKey(),
            'snapshotMaxHours' => (int) config('tickabo.offline.snapshot_ttl_hours'),
        ];
    }

    public function manifest(): Response
    {
        return response(file_get_contents(resource_path('pwa/manifest.webmanifest')), 200, [
            'Content-Type' => 'application/manifest+json; charset=utf-8',
            'Cache-Control' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function serviceWorker(): Response
    {
        // The version is derived from the asset contents, so every deploy that changes an asset refreshes the cache.
        $js = str_replace('__TICKABO_SCANNER_VERSION__', $this->version(), file_get_contents(resource_path('pwa/sw.js')));

        return response($js, 200, [
            'Content-Type' => 'text/javascript; charset=utf-8',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Service-Worker-Allowed' => '/scanner',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function version(): string
    {
        $hash = hash_init('sha256');
        foreach (self::ASSETS as $file) {
            $path = public_path('scanner-assets/'.$file);
            hash_update($hash, is_file($path) ? (string) hash_file('sha256', $path) : $file);
        }
        hash_update($hash, (string) hash_file('sha256', resource_path('views/scanner.blade.php')));
        hash_update($hash, (string) hash_file('sha256', resource_path('views/scanner-app.blade.php')));
        hash_update($hash, (string) hash_file('sha256', resource_path('pwa/sw.js')));

        return substr(hash_final($hash), 0, 12);
    }

    private function securityHeaders(): array
    {
        return [
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Permissions-Policy' => 'camera=(self), microphone=(), geolocation=()',
        ];
    }
}
