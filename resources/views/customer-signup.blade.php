<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · {{ __('public.signup_title') }}</title>
    {{-- Brief L Lane A (HP-01/AC-01/OL-01): plain customer sign-up. Separate from the
         organizer application at /organizers — this form posts name/email/phone/password
         plus customer_signup to POST /api/auth/register, which creates a Customer only
         (no organizer application, no role grant). On success the page adopts the
         customer token through session.js and lands on /account. Skin: the unified
         login's tk-login classes, with a page-only sheet for the taller form. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session', ['portal' => 'customer'])
    <script src="/panel-assets/customer-signup.js?v={{ \App\Support\AssetVersion::for('panel-assets/customer-signup.js') }}" defer></script>
    @include('partials.theme')
    <link rel="stylesheet" href="/panel-assets/customer-signup.css?v={{ \App\Support\AssetVersion::for('panel-assets/customer-signup.css') }}">
</head>
<body class="tk-page tk-login-page">
@php $bn = app()->getLocale() === 'bn'; @endphp
<header class="tk-login-header">
    <a class="tk-login-logo" href="/" aria-label="Tickabo home">tickabo<span class="tk-login-ticket" aria-hidden="true"></span></a>
    <nav class="tk-login-lang" aria-label="{{ $bn ? 'ভাষা' : 'Language' }}">
        <a href="/locale/en?next=/signup" lang="en" @if (! $bn) aria-current="true" class="is-on" @endif>EN</a>
        <a href="/locale/bn?next=/signup" lang="bn" @if ($bn) aria-current="true" class="is-on" @endif>বাংলা</a>
    </nav>
</header>

<main class="tk-login">
    <section class="tk-login-card tk-signup-card" aria-labelledby="signupTitle">
        <div class="tk-login-formcol tk-signup-formcol">
            <h1 class="tk-login-title tk-signup-title" id="signupTitle">{{ __('public.signup_heading') }}</h1>
            <p class="tk-login-lead">{{ __('public.signup_lead') }}</p>

            <form id="signupForm" class="tk-login-form tk-signup-form" method="post" action="/api/auth/register" autocomplete="on" novalidate
                  data-msg-name="{{ __('public.signup_msg_name') }}"
                  data-msg-email="{{ __('public.signup_msg_email') }}"
                  data-msg-phone="{{ __('public.signup_msg_phone') }}"
                  data-msg-password="{{ __('public.signup_msg_password') }}"
                  data-msg-password-leaked="{{ __('public.signup_msg_password_leaked') }}"
                  data-msg-duplicate="{{ __('public.signup_msg_duplicate') }}"
                  data-msg-throttled="{{ __('public.signup_msg_throttled') }}"
                  data-msg-network="{{ __('public.signup_msg_network') }}"
                  data-msg-server="{{ __('public.signup_msg_server') }}"
                  data-msg-creating="{{ __('public.signup_msg_creating') }}"
                  data-msg-done="{{ __('public.signup_msg_done') }}"
                  data-show-label="{{ __('public.signup_show_password') }}"
                  data-hide-label="{{ __('public.signup_hide_password') }}">
                <div class="tk-login-field">
                    <label class="tk-login-label" for="signupName">{{ __('public.signup_name') }}</label>
                    <input class="tk-login-input" id="signupName" name="name" type="text" autocomplete="name"
                           placeholder="{{ __('public.signup_name_placeholder') }}" required>
                    <p class="tk-signup-error" data-error-for="name" role="alert" hidden></p>
                </div>
                <div class="tk-login-field">
                    <label class="tk-login-label" for="signupEmail">{{ __('public.signup_email') }}</label>
                    <input class="tk-login-input" id="signupEmail" name="email" type="email" autocomplete="email"
                           placeholder="you@example.com" required>
                    <p class="tk-signup-error" data-error-for="email" role="alert" hidden></p>
                </div>
                <div class="tk-login-field">
                    <label class="tk-login-label" for="signupPhone">{{ __('public.signup_phone') }}</label>
                    <input class="tk-login-input" id="signupPhone" name="phone" type="tel" autocomplete="tel"
                           inputmode="tel" placeholder="01712345678" required>
                    <p class="tk-signup-error" data-error-for="phone" role="alert" hidden></p>
                </div>
                <div class="tk-login-field">
                    <label class="tk-login-label" for="signupPassword">{{ __('public.signup_password') }}</label>
                    <div class="tk-login-passwrap">
                        <input class="tk-login-input" id="signupPassword" name="password" type="password" autocomplete="new-password"
                               placeholder="{{ __('public.signup_password_placeholder') }}" required>
                        <button class="tk-login-eye" id="showPasswordBtn" type="button" aria-pressed="false"
                                aria-label="{{ __('public.signup_show_password') }}">
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                        </button>
                    </div>
                    <p class="tk-signup-hint">{{ __('public.signup_password_hint') }}</p>
                    <p class="tk-signup-error" data-error-for="password" role="alert" hidden></p>
                </div>
                <p class="tk-login-msg" id="signupMsg" role="alert" aria-live="polite"></p>
                <button class="tk-login-submit" id="signupSubmit" type="submit"><span class="tk-login-submit-text">{{ __('public.signup_submit') }}</span></button>
            </form>

            <p class="tk-login-foot">
                {{ __('public.signup_have_account') }}
                <a href="/login">{{ __('public.signup_sign_in') }}</a>
            </p>
            <p class="tk-login-foot tk-login-foot--sub">
                {{ __('public.signup_organizer_q') }}
                <a href="/organizers">{{ __('public.signup_organizer_apply') }}</a>
            </p>
        </div>

        <div class="tk-login-visual" aria-hidden="true">
            <div class="tk-login-visual-panel">
                <p class="tk-login-visual-caption">{{ __('public.signup_visual') }}</p>
            </div>
        </div>
    </section>
    <p class="tk-login-copy">© 2026 Tickabo</p>
</main>
</body>
</html>
