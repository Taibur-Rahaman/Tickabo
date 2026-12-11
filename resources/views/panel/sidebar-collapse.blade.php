{{-- Brief G item 39 (§O): "Collapse sidebar" control, on EVERY page with a sidebar — admin console,
     organizer panel, customer account. Included at the foot of each sidebar (panel.admin-sidebar,
     panel.organizer-sidebar, the two inline sidebars in organizer-event-theme, and nav.bar for the
     panel-nav sidebar).
     Collapsed form — ICON-ONLY RAIL, not hide-fully: the owner's screenshot shows a panel icon +
     "Collapse sidebar" label, and the rail keeps this control itself on screen, so clicking the same
     button expands the sidebar back. The toggle is /panel-assets/session.js (body.sidebar-collapsed,
     this page only — the choice is kept in memory and written nowhere, so a fresh navigation opens
     the sidebar expanded again); the shell keeps its side padding in the collapsed state too
     (item 7 link — the .pages / main padding is untouched by the collapse). --}}
<button class="sidebar-collapse" type="button" data-sidebar-collapse aria-expanded="true">
    @include('panel.icon', ['name' => 'collapse'])
    <span data-collapse-label>Collapse sidebar</span>
</button>
