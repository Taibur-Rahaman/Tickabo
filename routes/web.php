<?php

use App\Modules\Orders\Http\Controllers\PayoutRequestController;
use App\Modules\Orders\Http\Controllers\RefundRequestController;
use App\Modules\Orders\Http\Controllers\RefundRequestQueueController;
use App\Modules\Audit\Http\Controllers\HistoryController;
use App\Modules\Events\Http\Controllers\Admin\EventApprovalQueueController;
use App\Modules\Events\Http\Controllers\EventApprovalRequestController;
use App\Modules\Identity\Http\Controllers\Admin\OrganizerApplicationQueueController;
use App\Modules\Identity\Http\Controllers\OrganizerApplicationController;
use App\Modules\Identity\Http\Controllers\Admin\AdminDashboardController;
use App\Modules\Identity\Http\Controllers\AdminLoginController;
use App\Modules\Identity\Http\Controllers\CustomerSignupController;
use App\Modules\Events\Http\Controllers\StaffTeamController;
use App\Modules\Identity\Http\Controllers\EmailVerificationController;
use App\Modules\Identity\Http\Controllers\LocaleController;
use App\Modules\Identity\Http\Controllers\ResetPasswordPageController;
use App\Modules\Marketplace\Http\Controllers\CalendarFileController;
use App\Modules\Marketplace\Http\Controllers\EventListPageController;
use App\Modules\Marketplace\Http\Controllers\EventPageController;
use App\Modules\Marketplace\Http\Controllers\GuestCheckoutPageController;
use App\Modules\Tickets\Http\Controllers\AccountTicketPageController;
use App\Modules\Tickets\Http\Controllers\CustomerAccountPageController;
use App\Modules\Marketplace\Http\Controllers\HomePageController;
use App\Modules\Marketplace\Http\Controllers\OrganizerLandingController;
use App\Modules\Validation\Http\Controllers\ScannerPageController;
use Illuminate\Support\Facades\Route;

// PATCH-13 (MISMATCH-049): every panel page below carries 'panel.shell'. An anonymous visitor gets the login shell
// only (sign-in form, no panel markup, no data); a request with a valid bearer token gets the panel. The browser keeps
// the token encrypted in IndexedDB (/panel-assets/session.js), so one sign-in survives reloads, panels and tabs.
// Still no session/cookie/CSRF middleware anywhere: the token travels only in the Authorization header.

// Task 22 (OD-033): public marketplace home page (Phase A sample, pending owner approval). Replaces the old JSON
// pointer. Read-only and cookie-free, so no session row or CSRF token per visitor; Phase B signup/checkout pages
// will need the 'web' middleware. /?preview=demo shows labelled sample events (config tickabo.marketplace).
Route::get('/', HomePageController::class)->withoutMiddleware('web');
// Brief E §3: the site colours as CSS variables, linked by every page. Public, read-only, cookie-free.
Route::get('/theme.css', [\App\Modules\Marketplace\Http\Controllers\BrandThemeController::class, 'css'])->withoutMiddleware('web')->name('brand-theme.css');
// Brief E: /calendar and /faq answered Not Found; they are sections of the home page, so send people there.
Route::redirect('/calendar', '/#calendar', 302)->withoutMiddleware('web');
Route::redirect('/faq', '/#faq', 302)->withoutMiddleware('web');
// Brief E §4: the one "Admin / Organizer Login" page from the site header. Two sides: Admin goes to the admin
// portal, Organizer to the organizer portal (each checked server-side by POST /api/auth/login's portal).
Route::get('/login', [\App\Modules\Identity\Http\Controllers\AdminLoginController::class, 'portal'])->withoutMiddleware('web')->middleware('panel.shell')->name('portal.login.page');
// Phase 4 language: the guest switch. Sets the tickabo_locale preference cookie and goes back
// (?next=, local path only). No session, no CSRF, no account needed; a signed-in user's stored
// choice is synced into the same cookie by the page scripts instead.
Route::get('/locale/{locale}', [LocaleController::class, 'show'])
    ->where('locale', 'en|bn')->withoutMiddleware('web')->name('locale.switch');
// OD-046: the redesigned home page's images. Public, read-only, cookie-free, rate limited per IP.
// /artwork/{code}/{slot}: one published event's own header / footer / promo image (no upload: the site's image).
// /artwork/site/{slot}: a site image an admin uploaded at /admin/homepage (hero background, default slot images).
Route::get('/artwork/site/{slot}', [\App\Modules\Marketplace\Http\Controllers\ArtworkController::class, 'site'])
    ->where('slot', '[a-z_]{1,30}')->withoutMiddleware('web')->middleware('throttle:artwork')->name('artwork.site');
Route::get('/artwork/{code}/{slot}', [\App\Modules\Marketplace\Http\Controllers\ArtworkController::class, 'event'])
    ->where(['code' => 'EV-[A-Z0-9]{6}', 'slot' => '[a-z_]{1,30}'])->withoutMiddleware('web')->middleware('throttle:artwork')->name('artwork.event');
// P1: the full public event list: text search (?q=), one date filter (?date=YYYY-MM-DD), 12 per page (?page=).
// Read-only and cookie-free like the home page; it takes free text, so it shares GET /api/events' rate limit.
Route::get('/events', EventListPageController::class)->withoutMiddleware('web')->middleware('throttle:public-read')->name('events.page');
// Task 22: "Add to Apple Calendar" (.ics with the ticket purchase link) for a published, upcoming event; 404 otherwise.
Route::get('/events/{code}/calendar.ics', CalendarFileController::class)->withoutMiddleware('web')->middleware('throttle:public-read');
// P1: the public event page the home card's "টিকিট কিনুন" links to. Published events only (404 otherwise); a started
// event renders as ended with no buy button. Read-only and cookie-free like the home page. The buy button links to
// /events/{public_code}/checkout, which is Task 28's route, not this one.
Route::get('/events/{public_code}', EventPageController::class)->withoutMiddleware('web')->name('events.show');

// Task 28 (OD-035): guest checkout, i.e. buy without an account. Public pages in the Task 22 design system; the order
// itself is POST /api/guest/orders and the ticket lookup is POST /api/guest/orders/lookup (both public, rate limited).
// No session/cookie/CSRF middleware: the pages hold no server-side state and send JSON to the API.
Route::get('/events/{code}/checkout', [GuestCheckoutPageController::class, 'checkout'])->withoutMiddleware('web')
    ->middleware('throttle:public-read')->name('guest.checkout.page');
// Brief K: the no-JavaScript twin of the guest checkout form (same order path as POST /api/guest/orders),
// so a dead/stale script can never make tickets unbuyable. Same rate limit as the JSON guest order route.
Route::post('/events/{code}/checkout', [GuestCheckoutPageController::class, 'submit'])->withoutMiddleware('web')
    ->middleware('throttle:guest-orders')->name('guest.checkout.submit');
Route::get('/tickets/lookup', [GuestCheckoutPageController::class, 'lookup'])->withoutMiddleware('web')
    ->middleware('throttle:public-read')->name('guest.lookup.page');
// Brief J: the post-purchase page. The browser that placed the guest order shows its tickets with a direct PDF
// download each (and one ZIP for several), using the checkout token it holds; no code entry, no email check.
Route::get('/orders/{code}/complete', [GuestCheckoutPageController::class, 'complete'])->withoutMiddleware('web')
    ->middleware('throttle:public-read')->name('guest.complete.page');

// Task 25 (OD-039): public organizer landing page with sign-up. A static shell like the home page: no session, cookie
// or CSRF. Its form posts name/email/password plus the organizer-signup flag to the existing POST /api/auth/register,
// which creates a Customer and files a pending organizer application for the admin queue; the organizer role stays admin-granted.
Route::get('/organizers', OrganizerLandingController::class)->withoutMiddleware('web')->name('organizers.landing');

// Brief L Lane A (HP-01/AC-01/OL-01): plain customer sign-up. "Create account" used to land on
// /organizers and file an organizer application; this page creates a Customer only (name, email,
// mandatory phone, password) through POST /api/auth/register with the customer_signup flag, then
// signs the new customer in and lands on /account. Organizer applications stay at /organizers.
Route::get('/signup', [CustomerSignupController::class, 'page'])->withoutMiddleware('web')->name('customer.signup.page');

        // Brief N item 11 (backup): staff self-register page (event code -> pending organizer request).
        Route::get('/staff-register', [StaffTeamController::class, 'page'])->withoutMiddleware('web')->name('staff.register.page');

// Task 23: the page the password-reset email links to (GET /reset-password?token=…&email=…).
// Public shell; the reset itself is POST /api/auth/password/reset. No session/cookie/CSRF middleware.
Route::get('/reset-password', [ResetPasswordPageController::class, 'page'])->withoutMiddleware('web')->name('password.reset.page');

// OD-038: the link in the verification email (Laravel's VerifyEmail notification, signed, 60 minutes).
// No session/cookie/CSRF middleware: the signed URL plus the hash are the whole proof. Verifying claims
// the buyer's guest orders into the account (Verified event); an already-verified address re-opens the page.
Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])->withoutMiddleware('web')
    ->middleware(['signed', 'throttle:verification-link'])->name('verification.verify');

// Phase 5 / Brief C (was P1, minimal): the customer's account as a profile — read-only Profile, My tickets
// (upcoming / past) and Order history, rendered for the bearer mount request (PATCH-13). Same shell pattern as
// Task 24: no session/cookie/CSRF middleware, inline sign-in.
Route::get('/account', [CustomerAccountPageController::class, 'page'])->withoutMiddleware('web')->middleware('panel.shell')->name('account.index');
// Phase 5 / Brief C (owner correction 2026-11-29: the customer logs in as a profile and stays on the marketplace).
// The home page header's profile menu, mounted by session.js with the bearer token (<meta name="tickabo-mount">).
// Menu for a valid token of an active account, empty shell for anyone else; a plain navigation goes to /account.
// No session/cookie/CSRF middleware.
Route::get('/account/menu', [CustomerAccountPageController::class, 'menu'])->withoutMiddleware('web')->middleware('panel.shell')->name('account.menu');

// Task 24: the account page ticket emails link to. A bearer-authenticated holder gets the themed
// ticket rendered server-side; anyone else gets the sign-in shell (the code alone grants nothing).
// No session/cookie/CSRF middleware.
Route::get('/account/tickets/{code}', [AccountTicketPageController::class, 'page'])->withoutMiddleware('web')->middleware('panel.shell')->name('account.tickets.show');

// Task 26: the customer refund-request page. Public shell; the request itself is POST /api/refund-requests.
// No session/cookie/CSRF middleware.
Route::get('/refund-request', [RefundRequestController::class, 'page'])->withoutMiddleware('web')->name('refund.request.page');

// Refund-request queue (panels audit §5 finding 2, §10 #2): one page for admin + organizer, same shell
// pattern as /organizer/history — sign in through /api/auth/login, then the list/approve/reject API
// above, with the bearer token. No session/cookie/CSRF middleware.
Route::get('/refund-requests', [RefundRequestQueueController::class, 'page'])->withoutMiddleware('web')->middleware(['panel.shell', 'portal:admin,organizer'])->name('refund.requests.page');
// Brief F point 14: the same queue inside /admin, in the full modern admin console shell. An admin
// who signs in on the old top-level page is moved here by the page script (see refund-queue.js);
// the old URL stays for organizers and bookmarks.
Route::get('/admin/refund-requests', [RefundRequestQueueController::class, 'adminPage'])->withoutMiddleware('web')->middleware(['panel.shell', 'portal:admin'])->name('admin.refund-requests.page');

// Task 13 (OD-029): payout-request list for Super Admin / Admin. Same shell pattern as /refund-requests: no data in
// the page; it signs in through /api/auth/login and uses /api/admin/payout-requests with the bearer token.
// No session/cookie/CSRF middleware.
Route::get('/payout-requests', [PayoutRequestController::class, 'page'])->withoutMiddleware('web')->middleware(['panel.shell', 'portal:admin'])->name('payout.requests.page');
// Brief F point 14: the same list inside /admin, in the full modern admin console shell. An admin
// who signs in on the old top-level page is moved here by the page script (see payout-requests.js);
// the old URL stays for bookmarks.
Route::get('/admin/payout-requests', [PayoutRequestController::class, 'adminPage'])->withoutMiddleware('web')->middleware(['panel.shell', 'portal:admin'])->name('admin.payout-requests.page');

// Phase 3.4 (admin dashboard sample): one page — approval-queue summary (coming soon slots),
// users/roles + devices (wired to the existing admin APIs). Same shell pattern as
// /admin/payment-gateways: no data in the page; sign in through /api/auth/login, then the
// API with the bearer token in memory only. No session/cookie/CSRF middleware.
Route::get('/admin', [AdminDashboardController::class, 'page'])->withoutMiddleware('web')->middleware(['panel.shell', 'portal:admin'])->name('admin.dashboard.page');

// Phase 3.1 (OD-037): event-approval pages. Same shell pattern as /refund-requests: no data in
// the page; sign in through /api/auth/login, then the API with the bearer token in memory only.
// No session/cookie/CSRF middleware.
Route::get('/admin/event-approvals', [EventApprovalQueueController::class, 'page'])->withoutMiddleware('web')->middleware(['panel.shell', 'portal:admin'])->name('admin.event-approvals.page');
Route::get('/organizer/events/{event}/approval', [EventApprovalRequestController::class, 'page'])->withoutMiddleware('web')->middleware(['panel.shell', 'portal:organizer'])->name('organizer.events.approval.page');

// Phase 3.2 (OD-037): organizer-application review queue + applicant status page. Same shell pattern as
// /refund-requests: no data in the page; sign in through /api/auth/login, then the API with the bearer token in memory only.
// No session/cookie/CSRF middleware.
Route::get('/admin/organizer-applications', [OrganizerApplicationQueueController::class, 'page'])->withoutMiddleware('web')->middleware(['panel.shell', 'portal:admin'])->name('admin.organizer-applications.page');
// OD-046: the home page editor (texts, images, social links, featured events). Same shell pattern: no data in the
// page; sign in through /api/auth/login, then /api/admin/homepage with the bearer token in memory only.
Route::get('/admin/homepage', [\App\Modules\Marketplace\Http\Controllers\Admin\HomepageAdminController::class, 'page'])->withoutMiddleware('web')->middleware(['panel.shell', 'portal:admin'])->name('admin.homepage.page');
Route::get('/organizer-application', [OrganizerApplicationController::class, 'page'])->withoutMiddleware('web')->middleware('panel.shell')->name('organizer-application.page');

// Task 6: PWA gate scanner. Brief M2: a signed-out plain GET /scanner is a server-side 302 to
// /login?tab=staff&next=/scanner with no shell at all; the shell serves only after staff sign-in
// (flag cookie / staff bearer) or on an organizer connect link (?event=).
// The full app shell comes from GET /scanner/app, which needs a bearer token (auth:sanctum + active),
// so only a signed-in staff member ever receives it. The token travels in a header, never in a URL.
// No session/cookie/CSRF middleware: the scanner talks to the API with bearer + device tokens only, and
// the bearer token persists encrypted in the phone's IndexedDB (app.js), so sign-in survives a reload.
Route::withoutMiddleware('web')->group(function () {
    Route::get('/scanner', [ScannerPageController::class, 'page'])->name('scanner.page');
    Route::get('/scanner/app', [ScannerPageController::class, 'app'])
        ->middleware(['auth:sanctum', 'active', 'portal:staff,scanner', 'throttle:scanner-app'])->name('scanner.app');
    Route::get('/scanner/manifest.webmanifest', [ScannerPageController::class, 'manifest'])->name('scanner.manifest');
    Route::get('/scanner/sw.js', [ScannerPageController::class, 'serviceWorker'])->name('scanner.sw');
});

// Task 17: the organizer's readable history (over the OD-027 activity log). The page is a public shell with no data
// in it; it signs in through /api/auth/login and reads /api/organizer/history with the bearer token, like /scanner.
// The CSV export needs the same bearer token (auth:sanctum + active). No session/cookie/CSRF middleware.
Route::withoutMiddleware('web')->group(function () {
    Route::get('/organizer/history', [HistoryController::class, 'page'])->middleware(['panel.shell', 'portal:organizer'])->name('organizer.history.page');
    Route::get('/organizer/history.csv', [HistoryController::class, 'csv'])
        ->middleware(['auth:sanctum', 'active', 'portal:organizer', 'throttle:history-csv'])->name('organizer.history.csv');
});

// Phase 3.3: the organizer dashboard. Same shell pattern as /organizer/history: no data in the page, it signs in
// through /api/auth/login and reads the existing /api/organizer/* endpoints with the bearer token. A request that
// carries a bearer token is checked here too: organizer role only (403 + audit), own events only (403 + audit),
// unknown event 404. No session/cookie/CSRF middleware. (Supersedes the OD-040 sample route for GET /organizer.)
Route::withoutMiddleware('web')->group(function () {
    Route::get('/organizer', [\App\Modules\Events\Http\Controllers\OrganizerDashboardController::class, 'dashboard'])
        ->middleware(['panel.shell', 'portal:organizer'])->name('organizer.dashboard.page');
    Route::get('/organizer/events/{code}', [\App\Modules\Events\Http\Controllers\OrganizerDashboardController::class, 'event'])
        ->middleware(['panel.shell', 'portal:organizer'])->name('organizer.dashboard.event.page');
});

// OD-042 (Fix 2): the theme-select picker — one theme per event, picked by the organizer, changeable
// by an admin. Public shell with no data in it, like /organizer/events/{event}/approval: it signs in
// through /api/auth/login, checks the role with /api/auth/me and reads the ticket-theme API with the
// bearer token. No session/cookie/CSRF middleware.
Route::get('/organizer/events/{event}/theme', [\App\Modules\Tickets\Http\Controllers\TicketThemePageController::class, 'page'])->withoutMiddleware('web')->middleware(['panel.shell', 'portal:organizer'])->name('organizer.event-theme.page');
// Phase 6 (Ticket Studio): the same Studio with no event in the URL — it opens on the first of the
// caller's own events, or on Sample Fest when there are none.
Route::get('/organizer/ticket-studio', [\App\Modules\Tickets\Http\Controllers\TicketThemePageController::class, 'studio'])->withoutMiddleware('web')->middleware(['panel.shell', 'portal:organizer'])->name('organizer.ticket-studio.page');

// Phase 4 (Brief B §3A): the admin placement of the Ticket Design Studio — the same Studio component as the organizer
// page above, fed by the admin theme API (events.theme grant, incl. the admin-only background upload). Role separation
// (OD-037): admins get their own page; the organizer page is never reused for them. Same shell pattern.
Route::get('/admin/events/{event}/theme', [\App\Modules\Tickets\Http\Controllers\TicketThemePageController::class, 'adminPage'])->withoutMiddleware('web')->middleware(['panel.shell', 'portal:admin'])->name('admin.event-theme.page');

// Task 27 (OD-034): Super Admin payment-gateway panel. Public shell with no data in it, like /organizer/history: it
// signs in through /api/auth/login and reads /api/admin/payment-gateways with the bearer token, which only a Super
// Admin can use. No session/cookie/CSRF middleware.
Route::get('/admin/payment-gateways', [\App\Modules\Orders\Http\Controllers\Admin\PaymentGatewayAdminController::class, 'page'])
    ->withoutMiddleware('web')->middleware(['panel.shell', 'portal:admin'])->name('admin.payment-gateways.page');

// Phase 3.5 (OD-041): the one shared admin sign-in shell. Public shell with no data in it, like /organizer/history:
// it signs in through /api/auth/login, checks the role with /api/auth/me and goes to the ?next= destination
// (allow-listed to /admin/* paths only, default /admin/payment-gateways). No session/cookie/CSRF middleware.
// The shell grants nothing — the admin APIs enforce Super Admin / Admin-with-grant on every call.
Route::get('/admin/login', [AdminLoginController::class, 'page'])->withoutMiddleware('web')->middleware('panel.shell')->name('admin.login.page');
