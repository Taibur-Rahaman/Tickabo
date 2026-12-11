{{-- Phase 4 console icons: inline stroke SVG (CSP img-src 'self' — no icon font, no external image). Decorative only. --}}
<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
@switch($name)
    @case('grid')<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>@break
    @case('chart')<path d="M3 3v18h18"/><path d="M7 15l4-5 3 3 5-6"/>@break
    @case('user-plus')<circle cx="9" cy="8" r="4"/><path d="M2 21c0-4 3-6 7-6s7 2 7 6"/><path d="M19 8v6M16 11h6"/>@break
    @case('users')<circle cx="9" cy="8" r="4"/><path d="M2 21c0-4 3-6 7-6s7 2 7 6"/><path d="M16 4a4 4 0 0 1 0 8M22 21c0-3-2-5-4-6"/>@break
    @case('check')<circle cx="12" cy="12" r="9"/><path d="M8 12l3 3 5-6"/>@break
    @case('calendar')<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>@break
    @case('cart')<circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M2 3h3l2.5 12h12L22 7H6"/>@break
    @case('refund')<path d="M3 12a9 9 0 1 0 3-6.7"/><path d="M3 4v5h5"/>@break
    @case('wallet')<rect x="3" y="6" width="18" height="14" rx="2"/><path d="M3 10h18M16 15h2"/><path d="M6 6V4h11v2"/>@break
    @case('percent')<path d="M19 5L5 19"/><circle cx="7" cy="7" r="2.5"/><circle cx="17" cy="17" r="2.5"/>@break
    @case('card')<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M6 15h4"/>@break
    @case('qr')<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><path d="M14 14h3v3h-3zM20 14v1M14 20h1M18 18h3v3"/>@break
    @case('layout')<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M9 9v12"/>@break
    @case('bag')<path d="M5 8h14l-1 13H6L5 8z"/><path d="M9 8V6a3 3 0 0 1 6 0v2"/>@break
    @case('gear')<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3h0a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8v0a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>@break
    @case('phone')<rect x="7" y="2" width="10" height="20" rx="2"/><path d="M11 18h2"/>@break
    @case('shield')<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6l8-3z"/>@break
    @case('activity')<path d="M3 12h4l3-8 4 16 3-8h4"/>@break
    @case('palette')<path d="M12 3a9 9 0 1 0 0 18c1 0 1.5-.7 1.5-1.5 0-.9-.6-1.2-.6-2 0-.9.7-1.5 1.6-1.5H17a4 4 0 0 0 4-4c0-5-4-9-9-9z"/><circle cx="7.5" cy="11" r="1"/><circle cx="10" cy="7" r="1"/><circle cx="15" cy="7" r="1"/>@break
    @case('plus')<circle cx="12" cy="12" r="9"/><path d="M12 8v8M8 12h8"/>@break
    @case('ticket')<path d="M3 8a2 2 0 0 0 0 4v4h18v-4a2 2 0 0 1 0-4V4H3v4z"/><path d="M14 4v16" stroke-dasharray="2 2"/>@break
    @case('seat')<path d="M4 21v-6h16v6"/><path d="M6 15V7a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v8"/>@break
    @case('star')<path d="M12 3l2.8 5.7 6.2.9-4.5 4.4 1 6.2L12 17.3 6.5 20.2l1-6.2L3 9.6l6.2-.9L12 3z"/>@break
    @case('megaphone')<path d="M3 11v2a1 1 0 0 0 1 1h2l5 4V6L6 10H4a1 1 0 0 0-1 1z"/><path d="M15 9a4 4 0 0 1 0 6M18 6a8 8 0 0 1 0 12"/>@break
    @case('search')<circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/>@break
    @case('bell')<path d="M6 8a6 6 0 0 1 12 0c0 7 3 8 3 8H3s3-1 3-8"/><path d="M10 20a2 2 0 0 0 4 0"/>@break
    @case('receipt')<path d="M6 2h12v20l-3-2-3 2-3-2-3 2V2z"/><path d="M9 7h6M9 11h6M9 15h4"/>@break
    @case('home')<path d="M3 11l9-8 9 8"/><path d="M5 10v10h14V10"/>@break
    {{-- Brief G item 39 (§O): the "Collapse sidebar" icon — the owner's screenshot pattern: a panel
         with a left-pointing arrow. Mirrored (scaleX(-1)) by CSS in the collapsed state, so the same
         button reads as "expand". --}}
    @case('collapse')<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16"/><path d="M7 9l-3 3 3 3"/>@break
    {{-- Brief G item 39 (§O): sign-out icon, so the foot's Sign out button stays usable (icon-only)
         when the sidebar is collapsed to its rail. --}}
    @case('logout')<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5"/><path d="M21 12H9"/>@break
    @default<circle cx="12" cy="12" r="9"/>
@endswitch
</svg>
