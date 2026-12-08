<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Admin / Organizer Login</title>
    {{-- Brief E §4: the one "Admin / Organizer Login" page. Two sides; each side signs in to its own portal through
         POST /api/auth/login with `portal`, which refuses an account without that role (§5). No data, no token and no
         panel address in this page: the sign-in answer names where to go next. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session', ['portal' => 'admin organizer'])
    <script src="/panel-assets/portal-login.js" defer></script>
    @include('partials.theme')
</head>
<body class="tk-page tk-auth">
<header class="bar tk-header">
    @include('partials.brand', ['page' => ''])
    <nav class="tk-header__links" aria-label="Main menu">
        <a href="/events">Events</a>
        <a href="/#calendar">Calendar</a>
        <a href="/account">Customer login</a>
    </nav>
</header>

<div id="banner" class="banner" role="status" aria-live="polite" hidden></div>

<main class="tk-auth__main">
    <h1 class="tk-auth__title">Are you Admin or Organizer?</h1>
    <p class="muted tk-auth__lead">Pick your side and sign in. Buying tickets? Use <a href="/account">customer login</a> instead.</p>

    <div class="tk-split">
        <section class="tk-side{{ $side === 'admin' ? ' is-picked' : '' }}" id="side-admin" aria-labelledby="adminTitle">
            <div class="tk-side__head">
                <span class="tk-side__icon" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6l-8-3Z"/></svg></span>
                <div><h2 id="adminTitle">Admin</h2><p class="muted small">Run the whole platform.</p></div>
            </div>
            <form id="form-admin" class="stack" data-portal="admin" autocomplete="on">
                <label>Email <input class="input" name="email" type="email" autocomplete="username" required></label>
                <label>Password <input class="input" name="password" type="password" autocomplete="current-password" required></label>
                <button class="btn primary" type="submit">Sign in as Admin</button>
                <p class="tk-form-msg small" role="status" data-msg></p>
            </form>
        </section>

        <section class="tk-side{{ $side === 'organizer' ? ' is-picked' : '' }}" id="side-organizer" aria-labelledby="orgTitle">
            <div class="tk-side__head">
                <span class="tk-side__icon" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="17" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg></span>
                <div><h2 id="orgTitle">Organizer</h2><p class="muted small">Create events and sell tickets.</p></div>
            </div>
            <form id="form-organizer" class="stack" data-portal="organizer" autocomplete="on">
                <label>Email <input class="input" name="email" type="email" autocomplete="username" required></label>
                <label>Password <input class="input" name="password" type="password" autocomplete="current-password" required></label>
                <button class="btn primary" type="submit">Sign in as Organizer</button>
                <p class="tk-form-msg small" role="status" data-msg></p>
            </form>
            <p class="muted small">No organizer account yet? <a href="/organizers">Apply to become an organizer</a>.</p>
        </section>
    </div>
    <p class="muted small tk-auth__foot"><a href="/reset-password">Forgot your password?</a></p>
</main>
</body>
</html>
