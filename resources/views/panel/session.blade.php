{{-- PATCH-13 (MISMATCH-049): the panel session. Include in <head> BEFORE the page's own script (both are deferred,
     so they run in document order). tickabo-session says which answer this is: "shell" for an anonymous visitor
     (sign-in form only, every [data-panel-part] empty) or "signed-in" for a request that carried a valid bearer
     token. Never a token in here: the server only ever reads it from the Authorization header. --}}
<meta name="tickabo-session" content="{{ ($signedIn ?? false) ? 'signed-in' : 'shell' }}">
<script src="/panel-assets/session.js" defer></script>
