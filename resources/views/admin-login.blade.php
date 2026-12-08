<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Admin sign-in</title>
    {{-- Phase 3.5 (OD-041). Non-secret runtime config only: the API base and the server-validated ?next=
         destination (an /admin/* path, or the default). The page itself holds no data; sign-in goes through
         POST /api/auth/login and the role is checked with GET /api/auth/me. PATCH-13: an admin's token joins
         the shared panel session (never Web Storage, never a URL), so ?next= opens signed in. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session')
    <meta name="tickabo-next" content="{{ $next }}">
    <link rel="stylesheet" href="/history-assets/history.css">
    <script src="/admin-assets/admin-login.js" defer></script>
    @include('partials.theme')
</head>
<body>
<header class="bar">
    @include('partials.brand', ['page' => 'Admin'])
    <div id="who" class="muted small"></div>
    <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
</header>

<div id="banner" class="banner" hidden></div>

<main>
    <section id="view-login">
        <h2>Admin sign-in</h2>
        <p class="muted">Only a Super Admin or an Admin can use the admin pages. This is the one shared admin sign-in page.</p>
        <form id="loginForm" class="stack" autocomplete="on">
            <input id="loginEmail" class="input" type="email" placeholder="Email" aria-label="Email" required>
            <input id="loginPassword" class="input" type="password" placeholder="Password" aria-label="Password" required>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
        <p class="muted small"><a href="/reset-password">Forgot your password?</a></p>
    </section>

    <section id="view-done" hidden>
        <h2>Signed in</h2>
        <p id="doneText" class="muted">Continuing to the admin page…</p>
        <p><a id="doneLink" class="btn primary" href="{{ $next }}">Continue</a></p>
    </section>
</main>
</body>
</html>
