{{-- PATCH-13 (MISMATCH-049): the panel session. Include in <head> BEFORE the page's own script (both are deferred,
     so they run in document order). tickabo-session says which answer this is: "shell" for an anonymous visitor
     (sign-in form only, every [data-panel-part] empty) or "signed-in" for a request that carried a valid bearer
     token. Never a token in here: the server only ever reads it from the Authorization header.
     Brief E §5: tickabo-portal names the portal this page's sign-in is for (session.js keeps one sign-in per portal;
     POST /api/auth/login checks the account's role for it).
     Brief K: session.js carries a cache-busting stamp. public/.htaccess serves every .js as
     "max-age=31536000, immutable", so the unversioned URL pinned browsers to the pre-Brief-J session.js for a
     year — the Studio sign-in fix never reached the owner's Chrome. A changed file must mean a changed URL. --}}
@php
    $tkPath = '/'.trim(request()->path(), '/');
    $tkPortal = $portal ?? match (true) {
        $tkPath === '/refund-requests' => 'admin organizer',
        $tkPath === '/payout-requests' || $tkPath === '/admin' || str_starts_with($tkPath, '/admin/') => 'admin',
        $tkPath === '/organizer' || str_starts_with($tkPath, '/organizer/') => 'organizer',
        default => 'customer',
    };
    $tkSessionVersion = is_file($tkSessionFile = public_path('panel-assets/session.js')) ? filemtime($tkSessionFile) : 0;
@endphp
<meta name="tickabo-session" content="{{ ($signedIn ?? false) ? 'signed-in' : 'shell' }}">
<meta name="tickabo-portal" content="{{ $tkPortal }}">
<script src="/panel-assets/session.js?v={{ $tkSessionVersion }}" defer></script>
