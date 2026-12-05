<?php

/*
| Phase 4 wholesale panels (Brief B): the static chrome of the new admin console and organizer dashboard —
| sidebar, page titles, KPI labels, Coming Soon cards, settings. Default English; lang/bn/panel.php carries the
| Bengali. The panel controllers render in the signed-in user's stored language (users.locale), so the choice
| made in Settings follows the account across reloads, sign-outs and devices.
*/
return [
    'admin_console' => 'Admin Console',
    'organizer_account' => 'Organizer account',
    'tagline' => 'Discover. Book. Experience.',
    'home' => 'Home',
    'sign_out' => 'Sign out',
    'search_admin' => 'Search orders by ID or ticket code…',
    'search_organizer' => 'Search your orders by order code…',
    'search' => 'Search',
    'notifications' => 'Notifications',
    'no_notifications' => 'No new notifications.',
    'notifications_soon' => 'Notifications are not built yet (Coming Soon). Queues and lists on this page are always live.',
    'coming_soon' => 'Coming Soon',
    'open' => 'Open',
    'view_all' => 'View all',
    'refresh' => 'Refresh',

    // sidebar groups + items (admin)
    'g_overview' => 'Overview',
    'g_organizers' => 'Organizers',
    'g_events' => 'Events',
    'g_sales' => 'Sales & Finance',
    'g_system' => 'System',
    'g_access' => 'People & access',
    'dashboard' => 'Dashboard',
    'analytics' => 'Analytics',
    'organizer_applications' => 'Organizer Applications',
    'all_organizers' => 'All Organizers',
    'event_approvals' => 'Event Approvals',
    'all_events' => 'All Events',
    'orders' => 'Orders',
    'refund_requests' => 'Refund Requests',
    'payout_requests' => 'Payout Requests',
    'platform_fee' => 'Platform Fee Settings',
    'payment_gateways' => 'Payment Gateways',
    'qr_rules' => 'QR Security Rules',
    'homepage_layout' => 'Homepage Layout & Sections',
    'service_charge' => 'Service Charge',
    'settings' => 'Settings',
    'users_devices' => 'Users, roles & devices',
    'staff_scanners' => 'Staff & scanners',
    'activity_log' => 'Activity log',
    'ticket_studio' => 'Ticket Design Studio',

    // sidebar (organizer)
    'g_event_management' => 'Event Management',
    'g_sales_ops' => 'Sales & Operations',
    'g_finance_settings' => 'Finance & Settings',
    'my_events' => 'My Events',
    'create_event' => 'Create Event',
    'ticket_types' => 'Ticket Types',
    'seating' => 'Seating & Capacity',
    'attendees' => 'Attendees',
    'qr_checkin' => 'QR Check-in',
    'coupons' => 'Coupons & Discounts',
    'promotions' => 'Promotions',
    'revenue_payouts' => 'Revenue & Payouts',
    'team' => 'Team Management',

    // overview
    'dashboard_overview' => 'Dashboard Overview',
    'total_events' => 'Total events',
    'total_organizers' => 'Total organizers',
    'total_orders' => 'Total orders',
    'gross_revenue' => 'Gross revenue',
    'total_orders_org' => 'Total Orders',
    'tickets_sold' => 'Tickets Sold',
    'gross_revenue_org' => 'Gross Revenue',
    'tickets_checked_in' => 'Tickets Checked In',
    'pending_approvals' => 'Pending approvals',
    'pending_approvals_note' => 'Queues with nothing waiting show their real empty state.',
    'recent_orders' => 'Recent orders',
    'recent_scans' => 'Recent gate scans',
    'sales_30' => 'Sales — Last 30 Days',
    'ticket_categories' => 'Ticket Categories',
    'gate_scan_activity' => 'Gate Scan Activity',
    'events' => 'Events',

    // coming soon (honest)
    'soon_analytics' => 'There is no analytics module in the system yet. The figures on the dashboard come straight from the live records, not from an analytics module.',
    'soon_qr_rules' => 'There is no QR rules store in the system yet. What exists is a per-scan validation override (decided on a single scan), not a rules list — so no rules are shown here.',
    'soon_seating' => 'Tickabo does not have a seating or capacity-map model yet. Capacity is set per ticket type (see Ticket Types).',
    'soon_coupons' => 'Tickabo does not have coupons or discounts yet. Promo codes are not approved for v1 (DECISION-7), so nothing here takes or gives a discount.',
    'soon_promotions' => 'Tickabo does not have a promotions module yet. Promo codes are not approved for v1 (DECISION-7).',
    'soon_studio_pdf' => 'Test PDF download, template versions and T&C editing are not built yet (Coming Soon).',

    // settings
    'language' => 'Language',
    'language_note' => 'Your language for every Tickabo panel. It is saved on your account, so it stays after reload, sign-out and sign-in.',
    'lang_en' => 'English',
    'lang_bn' => 'বাংলা (Bengali)',
    'save_language' => 'Save language',
    'account' => 'Account',
];
