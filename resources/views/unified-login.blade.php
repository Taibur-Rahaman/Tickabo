<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Log in</title>
    {{-- Brief K unified login (owner add-on 2026-12-19): ONE sign-in for customer, organizer and
         admin. No side to pick: POST /api/auth/login with portal=unified detects the role
         server-side and names where to land; the page then seeds the account's other portal
         sign-ins (POST /api/auth/portal) so panels/Studio share the one sign-in. This page
         carries no panel address and no data. Skin: login-design-spec.md (white/ink/orange,
         no shadows, 48% form / 52% visual panel). --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session', ['portal' => 'admin organizer customer'])
    {{-- Versioned — .htaccess caches .js immutable for a year, so a login fix needs a new URL. --}}
    <script src="/panel-assets/unified-login.js?v={{ is_file(public_path('panel-assets/unified-login.js')) ? filemtime(public_path('panel-assets/unified-login.js')) : 0 }}" defer></script>
    @include('partials.theme')
</head>
<body class="tk-page tk-login-page">
@php $bn = app()->getLocale() === 'bn'; @endphp
<header class="tk-login-header">
    <a class="tk-login-logo" href="/" aria-label="Tickabo home">tickabo<span class="tk-login-ticket" aria-hidden="true"></span></a>
    <nav class="tk-login-lang" aria-label="{{ $bn ? 'ভাষা' : 'Language' }}">
        <a href="/locale/en?next=/login" lang="en" @if (! $bn) aria-current="true" class="is-on" @endif>EN</a>
        <a href="/locale/bn?next=/login" lang="bn" @if ($bn) aria-current="true" class="is-on" @endif>বাংলা</a>
    </nav>
</header>

<div id="banner" class="banner" role="status" aria-live="polite" hidden></div>

<main class="tk-login">
    <section class="tk-login-card" aria-labelledby="loginTitle">
        <div class="tk-login-formcol">
            <h1 class="tk-login-title" id="loginTitle">{{ $bn ? 'আবার স্বাগতম।' : 'Welcome back.' }}</h1>
            <p class="tk-login-lead">{{ $bn ? 'Tickabo-তে চালিয়ে যেতে সাইন ইন করুন।' : 'Sign in to continue to Tickabo.' }}</p>

            <div class="tk-login-signedin" id="signedInBox" hidden>
                <p class="tk-login-signedin-text" id="signedInText"></p>
                <button class="tk-login-submit" id="continueBtn" type="button">{{ $bn ? 'চালিয়ে যান' : 'Continue' }}</button>
                <button class="tk-login-switch" id="switchAccountBtn" type="button">{{ $bn ? 'অন্য অ্যাকাউন্ট দিয়ে সাইন ইন করুন' : 'Sign in with a different account' }}</button>
            </div>

            <form id="loginForm" class="tk-login-form" autocomplete="on" novalidate>
                <div class="tk-login-field">
                    <label class="tk-login-label" for="loginEmail">{{ $bn ? 'ইমেইল ঠিকানা' : 'Email address' }}</label>
                    <input class="tk-login-input" id="loginEmail" name="email" type="email" autocomplete="username"
                           placeholder="you@example.com" required>
                </div>
                <div class="tk-login-field">
                    <label class="tk-login-label" for="loginPassword">{{ $bn ? 'পাসওয়ার্ড' : 'Password' }}</label>
                    <div class="tk-login-passwrap">
                        <input class="tk-login-input" id="loginPassword" name="password" type="password" autocomplete="current-password"
                               placeholder="{{ $bn ? 'আপনার পাসওয়ার্ড লিখুন' : 'Enter your password' }}" required>
                        <button class="tk-login-eye" id="showPasswordBtn" type="button" aria-pressed="false"
                                aria-label="{{ $bn ? 'পাসওয়ার্ড দেখান' : 'Show password' }}">
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                        </button>
                    </div>
                </div>
                <div class="tk-login-row">
                    <a class="tk-login-forgot" href="/reset-password">{{ $bn ? 'পাসওয়ার্ড ভুলে গেছেন?' : 'Forgot password?' }}</a>
                </div>
                <p class="tk-login-msg" id="loginMsg" role="alert" aria-live="polite"></p>
                <button class="tk-login-submit" id="loginSubmit" type="submit"><span class="tk-login-submit-text">{{ $bn ? 'সাইন ইন করুন' : 'Sign in' }}</span></button>
            </form>

            <p class="tk-login-foot">
                {{ $bn ? 'Tickabo-তে নতুন?' : 'New to Tickabo?' }}
                <a href="/account">{{ $bn ? 'অ্যাকাউন্ট খুলুন' : 'Create an account' }}</a>
            </p>
            <p class="tk-login-foot tk-login-foot--sub">
                {{ $bn ? 'আয়োজক?' : 'Organizer?' }}
                <a href="/organizers">{{ $bn ? 'আয়োজক হতে আবেদন করুন' : 'Apply to become an organizer' }}</a>
            </p>
        </div>

        {{-- Visual panel: no concert photo asset exists in the repo, so this is a CSS
             gradient stage-glow panel in the same layout (spec fallback) — never the mockup. --}}
        <div class="tk-login-visual" aria-hidden="true">
            <div class="tk-login-visual-panel">
                <p class="tk-login-visual-caption">{{ $bn ? 'ভালো মুহূর্ত এখান থেকেই শুরু।' : 'Good moments start here.' }}</p>
            </div>
        </div>
    </section>
    <p class="tk-login-copy">© 2026 Tickabo</p>
</main>
</body>
</html>
