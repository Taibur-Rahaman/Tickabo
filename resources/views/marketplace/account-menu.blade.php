{{-- Phase 5 / Brief C (owner correction 2026-11-29): the home page header's profile menu, GET /account/menu.
     Not a page anyone opens. /panel-assets/session.js on the home page asks for it with this browser's stored bearer
     token (<meta name="tickabo-mount">) and moves the contents of #accountMenu into the header's empty #accountMenu.
     PanelShell decides who gets it: the menu for a valid token of an active account, an empty slot for anyone else.
     Every word is a home page text ($t: config/homepage.php group "account", admin-editable; English in
     lang/en/homepage.php), in the home page's language; nothing is typed here. Customer links only: never an admin
     or organizer link, never a panel URL. DECISION-9 recorded defaults (blanket approval 2026-12-06, not owner
     answers): no profile editing and no guest-order claim entry point anywhere in the profile. --}}
@php
    use App\Modules\Marketplace\Support\Display;

    $x = fn (string $key): string => (string) ($t[$key] ?? '');
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="robots" content="noindex, nofollow">
    <meta name="tickabo-session" content="{{ $menu !== null ? 'signed-in' : 'shell' }}">
</head>
<body>
<div id="accountMenu" data-panel-part>@if ($menu !== null)
    <details class="account-menu" data-account-menu>
        <summary class="account-chip" aria-label="{{ $x('account.menu_label') }}">
            <span class="account-avatar" aria-hidden="true">{{ $menu['initial'] }}</span>
            <span class="account-first" aria-hidden="true">{{ $menu['first_name'] }}</span>
            <svg class="chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9.5 6 6 6-6"/></svg>
        </summary>
        <div class="account-panel">
            <p class="account-who">
                <span class="account-avatar" aria-hidden="true">{{ $menu['initial'] }}</span>
                <span class="account-id"><b>{{ $menu['name'] }}</b><small>{{ $menu['email'] }}</small></span>
            </p>
            <nav class="account-links" aria-label="{{ $x('account.menu_label') }}">
                <a href="/account#profile" data-account-link="profile">{{ $x('account.profile') }}</a>
                <a href="/account#tickets" data-account-link="tickets">{{ $x('account.tickets') }}@if ($menu['upcoming'] > 0)<span class="account-count" aria-hidden="true">{{ Display::digits($menu['upcoming']) }}</span><span class="sr-only">{{ Display::count($menu['upcoming']) }} {{ $x('account.upcoming') }}</span>@endif</a>
                <a href="/account#orders" data-account-link="orders">{{ $x('account.orders') }}</a>
            </nav>
            <button class="account-signout" type="button" data-account-signout>{{ $x('account.signout') }}</button>
        </div>
    </details>
@endif</div>
</body>
</html>
