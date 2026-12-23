<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Staff registration</title>
    {{-- Brief N item 11 (backup): staff self-register with the event code. The request stays
         pending until the organizer accepts and assigns a gate; Staff-tab sign-in is refused
         while pending/rejected. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    <script src="/panel-assets/staff-register.js?v={{ \App\Support\AssetVersion::for('panel-assets/staff-register.js') }}" defer></script>
    @include('partials.theme')
</head>
<body class="tk-page">
<main class="tk-login">
    <section class="tk-login-card">
        <div class="tk-login-formcol">
            <h1 class="tk-login-title">Register as event staff</h1>
            <p class="tk-login-lead">Use the event code from your organizer (like EV-XXXXXX). The organizer accepts your request and assigns your gate; then sign in on the Staff tab.</p>
            <form id="staffRegisterForm" class="tk-login-form" autocomplete="on" novalidate>
                <div class="tk-login-field"><label class="tk-login-label" for="srName">Full name</label>
                    <input class="tk-login-input" id="srName" name="name" type="text" autocomplete="name" required></div>
                <div class="tk-login-field"><label class="tk-login-label" for="srPhone">Mobile number</label>
                    <input class="tk-login-input" id="srPhone" name="phone" type="tel" autocomplete="tel" placeholder="01712345678" required></div>
                <div class="tk-login-field"><label class="tk-login-label" for="srEmail">Email address</label>
                    <input class="tk-login-input" id="srEmail" name="email" type="email" autocomplete="email" placeholder="you@example.com" required></div>
                <div class="tk-login-field"><label class="tk-login-label" for="srPassword">Password</label>
                    <input class="tk-login-input" id="srPassword" name="password" type="password" autocomplete="new-password" required></div>
                <div class="tk-login-field"><label class="tk-login-label" for="srEventCode">Event code</label>
                    <input class="tk-login-input" id="srEventCode" name="event_code" type="text" placeholder="EV-XXXXXX" required></div>
                <p class="tk-login-msg" id="srMsg" role="alert" aria-live="polite"></p>
                <button class="tk-login-submit" id="srSubmit" type="submit"><span class="tk-login-submit-text">Send staff request</span></button>
            </form>
            <p class="tk-login-foot">Already accepted? <a href="/login?tab=staff&amp;next=/scanner">Sign in on the Staff tab</a></p>
        </div>
    </section>
</main>
</body>
</html>
