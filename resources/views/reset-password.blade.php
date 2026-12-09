<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Reset password</title>
    {{-- Task 23. Non-secret runtime config only. The reset token is read from the query string by the
         page script at submit time; it is never rendered into this page. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    <link rel="stylesheet" href="/reset-password-assets/reset-password.css">
    <script src="/reset-password-assets/reset-password.js" defer></script>
    @include('partials.theme')
</head>
<body>
<header class="bar">@include('partials.brand', ['page' => ''])</header>
<main>
    @if ($hasLink)
    <section id="view-form">
        <h2>Reset your password</h2>
        <p class="muted">Choose a new password for {{ $email }}.</p>
        <form id="resetForm" class="stack" autocomplete="off">
            <label>Email
                <input id="resetEmail" class="input" type="email" value="{{ $email }}" aria-label="Email" required>
            </label>
            <label>New password
                <input id="resetPassword" class="input" type="password" autocomplete="new-password" aria-label="New password" required>
            </label>
            <p class="muted small">At least 12 characters, with upper and lower case letters and a number.</p>
            <label>Confirm new password
                <input id="resetConfirm" class="input" type="password" autocomplete="new-password" aria-label="Confirm new password" required>
            </label>
            <button class="btn primary" type="submit">Reset password</button>
        </form>
        <div id="banner" class="banner" hidden></div>
    </section>
    <section id="view-done" hidden>
        <h2>Password reset</h2>
        <p id="doneText"></p>
    </section>
    @else
    <section id="view-error">
        <h2>This reset link is incomplete</h2>
        <p class="muted">The link is missing its token or email address. Use the full link from your reset email, or ask for a new one below.</p>
        {{-- Brief F point 11: a bare /reset-password used to be a dead end. It now offers the
             working path forward — the standard forgot-password flow — instead. --}}
        <form id="forgotForm" class="stack" autocomplete="on">
            <label>Email
                <input id="forgotEmail" class="input" type="email" autocomplete="email" aria-label="Email" required>
            </label>
            <button class="btn primary" type="submit">Send a new reset link</button>
        </form>
        <div id="banner" class="banner" hidden></div>
    </section>
    <section id="view-done" hidden>
        <h2>Password reset</h2>
        <p id="doneText"></p>
    </section>
    @endif
</main>
</body>
</html>
