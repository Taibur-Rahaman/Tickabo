<?php

use App\Modules\Audit\Http\Controllers\ActivityController;
use App\Modules\Audit\Http\Controllers\HistoryController;
use App\Modules\Events\Http\Controllers\Admin\EventApprovalQueueController;
use App\Modules\Events\Http\Controllers\Admin\EventPlatformFeeAdminController;
use App\Modules\Events\Http\Controllers\Admin\PlatformSettingAdminController;
use App\Modules\Events\Http\Controllers\EventApprovalRequestController;
use App\Modules\Events\Http\Controllers\EventLifecycleController;
use App\Modules\Events\Http\Controllers\GateCodeController;
use App\Modules\Events\Http\Controllers\GateController;
use App\Modules\Events\Http\Controllers\TicketTypeGateController;
use App\Modules\Events\Http\Controllers\OrganizerEventController;
use App\Modules\Events\Http\Controllers\OrganizerStatsController;
use App\Modules\Events\Http\Controllers\StaffAssignmentController;
use App\Modules\Events\Http\Controllers\StaffConnectRequestController;
use App\Modules\Events\Http\Controllers\StaffTeamController;
use App\Modules\Events\Http\Controllers\PublicEventController;
use App\Modules\Identity\Http\Controllers\AccountController;
use App\Modules\Identity\Http\Controllers\Admin\AdminStatsController;
use App\Modules\Identity\Http\Controllers\Admin\DeviceAdminController;
use App\Modules\Identity\Http\Controllers\Admin\OrganizerApplicationQueueController;
use App\Modules\Identity\Http\Controllers\Admin\UserAdminController;
use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Http\Controllers\EmailVerificationController;
use App\Modules\Identity\Http\Controllers\LocaleController;
use App\Modules\Identity\Http\Controllers\OrganizerApplicationController;
use App\Modules\Identity\Http\Controllers\PasswordResetController;
use App\Modules\Inventory\Http\Controllers\OrganizerTicketTypeController;
use App\Modules\Inventory\Http\Controllers\TicketTypeController;
use App\Modules\Orders\Http\Controllers\Admin\AdminBalanceController;
use App\Modules\Orders\Http\Controllers\Admin\AdminComplimentaryTicketController;
use App\Modules\Orders\Http\Controllers\Admin\AdminSalesController;
use App\Modules\Orders\Http\Controllers\Admin\PaymentGatewayAdminController;
use App\Modules\Orders\Http\Controllers\Admin\AdminCheckoutDraftController;
use App\Modules\Orders\Http\Controllers\CheckoutDraftController;
use App\Modules\Orders\Http\Controllers\CheckoutTicketsController;
use App\Modules\Orders\Http\Controllers\EventPaymentGatewayController;
use App\Modules\Orders\Http\Controllers\GuestOrderController;
use App\Modules\Orders\Http\Controllers\OrderController;
use App\Modules\Orders\Http\Controllers\OrganizerBalanceController;
use App\Modules\Orders\Http\Controllers\OrganizerOrderController;
use App\Modules\Orders\Http\Controllers\OrganizerSalesController;
use App\Modules\Orders\Http\Controllers\PaymentCallbackController;
use App\Modules\Orders\Http\Controllers\PaymentReturnController;
use App\Modules\Orders\Http\Controllers\PayoutRequestController;
use App\Modules\Orders\Http\Controllers\RefundRequestController;
use App\Modules\Orders\Http\Controllers\RefundRequestQueueController;
use App\Modules\Tickets\Http\Controllers\AccountOrderPdfController;
use App\Modules\Tickets\Http\Controllers\CustomerTicketController;
use App\Modules\Tickets\Http\Controllers\GuestTicketPdfController;
use App\Modules\Tickets\Http\Controllers\OrderTicketPdfController;
use App\Modules\Tickets\Http\Controllers\TicketFileController;
use App\Modules\Validation\Http\Controllers\MyAssignmentsController;
use App\Modules\Validation\Http\Controllers\GateJoinController;
use App\Modules\Validation\Http\Controllers\ScannerController;
use App\Modules\Validation\Http\Controllers\StaffConnectController;
use App\Modules\Validation\Http\Controllers\ValidationOpsController;
use Illuminate\Support\Facades\Route;

/*
| Deny-by-default: every route is inside the authenticated group unless it is listed in
| Tests\Feature\Security\RouteProtectionTest::PUBLIC_ROUTES. That test fails the build if a new
| route is added without authentication.
*/

// ---- Public (each has its own server-side protection) ----
Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('auth.login');
Route::post('auth/register', [AccountController::class, 'register'])->middleware('throttle:register')->name('auth.register');
        // Brief N item 11 (backup): staff self-register with the event code -> pending request,
        // no staff role until the organizer accepts (Staff tab/scanner refused while pending/rejected).
        Route::post('staff/register', [StaffTeamController::class, 'selfRegister'])->middleware('throttle:register')->name('staff.register');
Route::post('auth/password/forgot', [PasswordResetController::class, 'forgot'])->middleware('throttle:password-forgot')->name('auth.password.forgot');
Route::post('auth/password/reset', [PasswordResetController::class, 'reset'])->middleware('throttle:password-reset')->name('auth.password.reset');
// Task 26: a customer asks for a refund (Pending record only — never executes a refund). Public, rate limited.
Route::post('refund-requests', [RefundRequestController::class, 'store'])->middleware('throttle:refund-request')->name('refund-requests.store');
Route::get('events', [PublicEventController::class, 'index'])->middleware('throttle:public-read')->name('events.public.index');
Route::get('events/{code}', [PublicEventController::class, 'show'])->middleware('throttle:public-read')->name('events.public.show');
Route::get('events/{code}/ticket-types', [PublicEventController::class, 'ticketTypes'])->middleware('throttle:public-read')->name('events.public.ticket-types');
// Server-to-server payment provider callback: HMAC signature required, rate limited.
Route::post('payments/simulated/callback', PaymentCallbackController::class)->defaults('driver', 'simulated')->middleware('throttle:payment-callback')->name('payments.simulated.callback');
// OD-026: one callback URL per registered driver (e.g. /api/payments/eps/callback), no route edits per gateway.
Route::post('payments/{driver}/callback', PaymentCallbackController::class)->where('driver', '[a-z][a-z0-9_-]{0,29}')->middleware('throttle:payment-callback')->name('payments.callback');
// Task 9: some providers (PayStation) send the customer's browser back with a GET carrying only unsigned hints.
// Same controller and driver verification: the driver confirms with the provider's status API before anything changes.
Route::get('payments/{driver}/callback', PaymentCallbackController::class)->where('driver', '[a-z][a-z0-9_-]{0,29}')->middleware('throttle:payment-callback')->name('payments.callback.redirect');
// Task 20 (OD-033): the FAKE PayStation provider, in-app, for demos. 404 unless the `fake` driver is registered and
// allowed to boot. Same request/response shapes as PayStation; demo data only.
Route::prefix('fake-paystation')->middleware('throttle:payment-callback')->group(function () {
    Route::post('initiate-payment', [\App\Modules\Orders\Payments\FakeProvider\FakePayStationController::class, 'initiate'])->name('fake-paystation.initiate');
    Route::post('transaction-status', [\App\Modules\Orders\Payments\FakeProvider\FakePayStationController::class, 'status'])->name('fake-paystation.status');
    Route::get('checkout/{invoice}', [\App\Modules\Orders\Payments\FakeProvider\FakePayStationController::class, 'checkout'])->name('fake-paystation.checkout');
    Route::post('checkout/{invoice}', [\App\Modules\Orders\Payments\FakeProvider\FakePayStationController::class, 'act'])->name('fake-paystation.act');
});
// Task 28 (OD-035): guest checkout. Buy without an account; no users row is ever created.
// Order creation: same order path as POST /api/orders, limited per buyer email + IP and per IP.
Route::post('guest/orders', [GuestOrderController::class, 'store'])->middleware('throttle:guest-orders')->name('guest.orders.store');
// The guest's way back to their tickets: order code + buyer email in the BODY. 404 unless both match.
Route::post('guest/orders/lookup', [GuestOrderController::class, 'lookup'])->middleware('throttle:guest-lookup')->name('guest.orders.lookup');
// A guest ticket's PDF entry pass. Only a signed, expiring URL from a successful lookup opens it (checked in the controller).
Route::get('guest/tickets/{code}/pdf', GuestTicketPdfController::class)->middleware('throttle:ticket-pdf')->name('guest.tickets.pdf');
// Portal QA #10: an account order's PDF behind a short-lived signed URL, so the plain anchor on
// /account downloads (a browser sends no bearer token). Issued only inside the owner's own
// authenticated order list and server-rendered /account page; checked in the controller.
Route::get('orders/{code}/tickets.pdf/signed', AccountOrderPdfController::class)->middleware('throttle:ticket-pdf')->name('orders.tickets.pdf.signed');
// Brief J: each ticket's own PDF and an order's ZIP of them, behind short-lived signed links. The links are handed
// out only by the post-purchase page (checkout token) and the admin console; checked in the controller.
Route::get('ticket-files/tickets/{code}/pdf', [TicketFileController::class, 'ticket'])->middleware('throttle:ticket-file')->name('ticket-files.ticket');
Route::get('ticket-files/orders/{code}/zip', [TicketFileController::class, 'orderZip'])->middleware('throttle:ticket-zip')->name('ticket-files.order-zip');
// Brief J: the post-purchase page. The buyer's browser proves the order with the checkout token it got when it
// created the order (in the BODY, never a URL) and gets that order's tickets with the signed links above.
Route::post('checkout/orders/{code}/tickets', CheckoutTicketsController::class)->middleware('throttle:checkout-tickets')->name('checkout.orders.tickets');

// OD-046: the home page footer's "new event updates" form. Stores the email once; sends nothing. Public, rate limited per IP.
// Brief N item 5: incomplete-checkout draft-lead capture. Public write-only, rate limited per
// session + IP; allow-listed fields only (name/phone/email/event/category-qty/locale), never
// card/payment data. Reading drafts back is admin-only (below).
Route::post('checkout-drafts', [CheckoutDraftController::class, 'store'])->middleware('throttle:checkout-drafts')->name('checkout-drafts.store');

Route::post('newsletter/subscribe', [\App\Modules\Marketplace\Http\Controllers\NewsletterController::class, 'subscribe'])->middleware('throttle:newsletter')->name('newsletter.subscribe');

// ---- Authenticated (Sanctum token + active account, re-checked on every request) ----
Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
    Route::post('auth/logout/all', [AuthController::class, 'logoutAll'])->name('auth.logout.all');
    // Brief H H-F2: swap this sign-in for another portal's token without a fresh sign-in.
    // The role is re-resolved fresh from the database, so a role granted since the token was
    // issued (e.g. an approved organizer application) takes effect here.
    Route::post('auth/portal', [AuthController::class, 'switchPortal'])->middleware('throttle:portal-switch')->name('auth.portal.switch');
    Route::get('auth/me', [AccountController::class, 'me'])->name('auth.me');
    // Phase 4 language: the caller's own stored language (en|bn). The choice lives on the user
    // record, so it survives sign-out/sign-in; the response also sets the tickabo_locale cookie.
    Route::put('auth/me/locale', [LocaleController::class, 'update'])->name('auth.me.locale');
    // OD-038: re-send the verification email to the caller's own address (6 per minute).
    Route::post('auth/email/verification-notification', [EmailVerificationController::class, 'resend'])->middleware('throttle:email-verification')->name('auth.email.verification-notification');
    Route::post('auth/password/change', [AccountController::class, 'changePassword'])->middleware('throttle:password-change')->name('auth.password.change');

    // Phase 3.2 (OD-037): organizer applicant flow — any signed-in user may apply; approval is admin-only.
    Route::post('organizer-applications', [OrganizerApplicationController::class, 'store'])->name('organizer-applications.store');
    Route::get('organizer-applications/mine', [OrganizerApplicationController::class, 'mine'])->name('organizer-applications.mine');

    // Admin (Super Admin, or Admin with an explicit permission grant; Organizer may register own-organizer devices only)
    // Brief E §5: the admin API takes an admin-portal sign-in only (EnsurePortal); the device list and device
    // requests are the one exception, because an organizer registers its own devices through them (OD-013).
    Route::prefix('admin')->middleware('throttle:admin')->group(function () {
        Route::get('devices', [DeviceAdminController::class, 'index'])->middleware('portal:admin,organizer')->name('admin.devices.index');
        Route::post('devices', [DeviceAdminController::class, 'store'])->middleware('portal:admin,organizer')->name('admin.devices.store');
    });
    Route::prefix('admin')->middleware(['throttle:admin', 'portal:admin'])->group(function () {
        // Phase 4 slice 1: dashboard KPI counts (real counts only, per-grant; see AdminStatsController).
        Route::get('stats', [AdminStatsController::class, 'show'])->name('admin.stats.show');
        // Phase 4 wholesale admin panel (Brief B §3A): platform-wide read lists on the shared SalesReadModel
        // (the organizer dashboard reads the same model). Read-only; each needs its own platform-wide grant.
        Route::get('orders', [AdminSalesController::class, 'orders'])->name('admin.orders.index');
        // Brief N item 5: Incomplete/Drafts leads + unified complete/incomplete CSV export +
        // archive (never delete). Same orders.view gate as the orders list, checked in-controller.
        Route::get('checkout-drafts', [AdminCheckoutDraftController::class, 'index'])->name('admin.checkout-drafts.index');
        Route::get('checkout-drafts/export.csv', [AdminCheckoutDraftController::class, 'export'])->name('admin.checkout-drafts.export');
        Route::patch('checkout-drafts/{draft}/archive', [AdminCheckoutDraftController::class, 'archive'])->name('admin.checkout-drafts.archive');
        // Brief F points 24–25 (Group E): admin balance dashboard + admin-only complimentary tickets.
        Route::get('balance', [AdminBalanceController::class, 'show'])->name('admin.balance.show');
        Route::get('complimentary-tickets/options', [AdminComplimentaryTicketController::class, 'options'])->name('admin.complimentary-tickets.options');
        Route::post('complimentary-tickets', [AdminComplimentaryTicketController::class, 'store'])->name('admin.complimentary-tickets.store');
        // Brief J: any order's tickets with signed per-ticket PDF (download + view) and ZIP links, for the Custom
        // Ticket results and the Orders page. Same admin gate as the complimentary-ticket endpoints.
        Route::get('orders/{code}/tickets', [AdminComplimentaryTicketController::class, 'orderTickets'])->name('admin.orders.tickets');
        // Brief E follow-up items 3-4: event view + organizer view analytics, same page.
        Route::get('analytics', [AdminSalesController::class, 'analytics'])->name('admin.analytics.index');
        // Brief G item 21 (§N1): platform-wide daily sales series for the analytics day-wise view + bar chart.
        Route::get('sales', [AdminSalesController::class, 'sales'])->name('admin.sales.index');
        Route::get('events', [AdminSalesController::class, 'events'])->name('admin.events.index');
        Route::get('organizers', [AdminSalesController::class, 'organizers'])->name('admin.organizers.index');
        Route::get('scans', [AdminSalesController::class, 'scans'])->name('admin.scans.index');
        Route::get('users', [UserAdminController::class, 'index'])->name('admin.users.index');
        // Brief E follow-up item 7: open a new organizer account (name, email, password).
        Route::post('organizers', [UserAdminController::class, 'createOrganizer'])->name('admin.organizers.store');
        Route::post('users/{user}/roles', [UserAdminController::class, 'changeRole'])->name('admin.users.roles');
        // Brief F point 12: Super Admin only — send the standard password-reset email to a user.
        Route::post('users/{user}/password-reset', [UserAdminController::class, 'resetPassword'])->name('admin.users.password-reset');
        Route::patch('devices/{device}', [DeviceAdminController::class, 'update'])->name('admin.devices.update');
        Route::post('devices/{device}/approve', [DeviceAdminController::class, 'approve'])->name('admin.devices.approve');
        Route::post('devices/{device}/revoke', [DeviceAdminController::class, 'revoke'])->name('admin.devices.revoke');
        Route::post('orders/{order}/refund', [OrganizerOrderController::class, 'adminRefund'])->name('admin.orders.refund');
        // Refund-request queue (panels audit §5 finding 2): list + approve/reject. Approve executes
        // RefundService; reject only marks the request. Same grant rule as adminRefund.
        Route::get('refund-requests', [RefundRequestQueueController::class, 'adminIndex'])->name('admin.refund-requests.index');
        Route::post('refund-requests/{refundRequest}/approve', [RefundRequestQueueController::class, 'adminApprove'])->name('admin.refund-requests.approve');
        Route::post('refund-requests/{refundRequest}/reject', [RefundRequestQueueController::class, 'adminReject'])->name('admin.refund-requests.reject');
        // Phase 3.2 (OD-037): organizer-application review queue. Super Admin, or Admin with an
        // organizer.applications.review grant. Approve creates the Organizer + grants the role.
        Route::get('organizer-applications', [OrganizerApplicationQueueController::class, 'adminIndex'])->name('admin.organizer-applications.index');
        Route::get('organizer-applications/{application}/document', [OrganizerApplicationQueueController::class, 'document'])->name('admin.organizer-applications.document');
        Route::post('organizer-applications/{application}/approve', [OrganizerApplicationQueueController::class, 'approve'])->name('admin.organizer-applications.approve');
        Route::post('organizer-applications/{application}/reject', [OrganizerApplicationQueueController::class, 'reject'])->name('admin.organizer-applications.reject');
        // Task 13 (OD-029): payout requests. Super Admin, or Admin with a platform-wide payouts.manage grant. The money is
        // sent by hand outside this system; these only record pending -> processing -> sent. Only `show` returns `details`.
        Route::get('payout-requests', [PayoutRequestController::class, 'adminIndex'])->name('admin.payout-requests.index');
        Route::get('payout-requests/{payoutRequest}', [PayoutRequestController::class, 'adminShow'])->name('admin.payout-requests.show');
        Route::post('payout-requests/{payoutRequest}/processing', [PayoutRequestController::class, 'adminProcessing'])->name('admin.payout-requests.processing');
        Route::post('payout-requests/{payoutRequest}/sent', [PayoutRequestController::class, 'adminSent'])->name('admin.payout-requests.sent');
        Route::post('payout-requests/{payoutRequest}/disburse', [PayoutRequestController::class, 'adminDisburse'])->name('admin.payout-requests.disburse');
        Route::post('payout-requests/{payoutRequest}/reject', [PayoutRequestController::class, 'adminReject'])->name('admin.payout-requests.reject');
        Route::get('staff-assignments', [StaffAssignmentController::class, 'adminIndex'])->name('admin.staff.index');
        Route::post('staff-assignments/{assignment}/revoke', [StaffAssignmentController::class, 'adminRevoke'])->name('admin.staff.revoke');
        // Brief M: admin freeze/unfreeze of a staff account (records retained, sign-in blocked).
        Route::post('staff/{user}/freeze', [StaffAssignmentController::class, 'adminFreeze'])->name('admin.staff.freeze');
        Route::post('staff/{user}/unfreeze', [StaffAssignmentController::class, 'adminUnfreeze'])->name('admin.staff.unfreeze');
        // OD-047: staff connect requests from the scanner app, platform-wide. Super Admin, or Admin with a platform-wide
        // staff.manage grant (403 + audit otherwise). Approving names the event (EV code or id) and one of its gates.
        Route::get('staff-connect-requests', [StaffConnectRequestController::class, 'adminIndex'])->name('admin.connect-requests.index');
        Route::get('staff-connect-requests/gates', [StaffConnectRequestController::class, 'adminGates'])->name('admin.connect-requests.gates');
        Route::post('staff-connect-requests/{connectRequest}/approve', [StaffConnectRequestController::class, 'adminApprove'])->name('admin.connect-requests.approve');
        Route::post('staff-connect-requests/{connectRequest}/decline', [StaffConnectRequestController::class, 'adminDecline'])->name('admin.connect-requests.decline');
        Route::post('validation-events/{validationEvent}/override', [ValidationOpsController::class, 'override'])->name('admin.validation.override');
        // Task 8 (OD-027): read-only activity history. No update/delete routes exist for audit rows.
        Route::get('activity', [ActivityController::class, 'admin'])->name('admin.activity.index');
        // Task 27 (OD-034): payment-gateway panel. Super Admin only (403 + audit for everyone else).
        Route::get('payment-gateways', [PaymentGatewayAdminController::class, 'index'])->name('admin.payment-gateways.index');
        Route::get('payment-gateways/{gateway}', [PaymentGatewayAdminController::class, 'show'])->where('gateway', '[a-z][a-z0-9_-]{0,29}')->name('admin.payment-gateways.show');
        Route::put('payment-gateways/{gateway}', [PaymentGatewayAdminController::class, 'update'])->where('gateway', '[a-z][a-z0-9_-]{0,29}')->name('admin.payment-gateways.update');
        // Each test reaches the provider's sandbox: admin throttle plus its own tighter limit.
        Route::post('payment-gateways/{gateway}/test-connection', [PaymentGatewayAdminController::class, 'testConnection'])->where('gateway', '[a-z][a-z0-9_-]{0,29}')
            ->middleware('throttle:gateway-test')->name('admin.payment-gateways.test');
        // Brief F point 17(b): the live test — the same read-only transaction-status call, against the live
        // host with the live merchant id. It never charges anything and never checks the password.
        Route::post('payment-gateways/{gateway}/test-connection-live', [PaymentGatewayAdminController::class, 'testLiveConnection'])->where('gateway', '[a-z][a-z0-9_-]{0,29}')
            ->middleware('throttle:gateway-test')->name('admin.payment-gateways.test-live');
        Route::put('events/{event}/payment-gateways', [PaymentGatewayAdminController::class, 'eventGateways'])->name('admin.events.payment-gateways');
        // OD-042 (Fix 2): admin override of an event's ticket theme (same body as the organizer route).
        // Super Admin, or Admin with a platform-wide events.theme grant.
        Route::get('events/{event}/ticket-theme', [\App\Modules\Tickets\Http\Controllers\Admin\AdminTicketThemeController::class, 'show'])->name('admin.ticket-theme.show');
        Route::put('events/{event}/ticket-theme', [\App\Modules\Tickets\Http\Controllers\Admin\AdminTicketThemeController::class, 'update'])->name('admin.ticket-theme.update');
        Route::post('events/{event}/ticket-theme/banner', [\App\Modules\Tickets\Http\Controllers\Admin\AdminTicketThemeController::class, 'uploadBanner'])->name('admin.ticket-theme.banner.store');
        Route::post('events/{event}/ticket-theme/banner/preset', [\App\Modules\Tickets\Http\Controllers\Admin\AdminTicketThemeController::class, 'usePresetBanner'])->name('admin.ticket-theme.banner.preset');
        Route::delete('events/{event}/ticket-theme/banner', [\App\Modules\Tickets\Http\Controllers\Admin\AdminTicketThemeController::class, 'removeBanner'])->name('admin.ticket-theme.banner.destroy');
        // FINAL A4 TICKET SPEC (owner 2026-11-28 ~09:10 +06): full-page background upload — Admin +
        // Moderator only (Super Admin / Admin with the events.theme grant). No organizer route exists.
        Route::post('events/{event}/ticket-theme/background', [\App\Modules\Tickets\Http\Controllers\Admin\AdminTicketThemeController::class, 'uploadBackground'])->name('admin.ticket-theme.background.store');
        Route::delete('events/{event}/ticket-theme/background', [\App\Modules\Tickets\Http\Controllers\Admin\AdminTicketThemeController::class, 'removeBackground'])->name('admin.ticket-theme.background.destroy');
        Route::get('events/{event}/ticket-theme/preview', [\App\Modules\Tickets\Http\Controllers\Admin\AdminTicketThemeController::class, 'preview'])->name('admin.ticket-theme.preview');
        // Phase 6 (Ticket Studio): background presets (same Admin + Moderator gate as the upload), the
        // admin-only Terms & Conditions, the event dropdown and the Sample Fest preview.
        Route::post('events/{event}/ticket-theme/background/preset', [\App\Modules\Tickets\Http\Controllers\Admin\AdminTicketThemeController::class, 'usePresetBackground'])->name('admin.ticket-theme.background.preset');
        Route::put('events/{event}/ticket-terms', [\App\Modules\Tickets\Http\Controllers\Admin\AdminTicketThemeController::class, 'updateTerms'])->name('admin.ticket-terms.update');
        Route::put('events/{event}/ticket-header-lines', [\App\Modules\Tickets\Http\Controllers\Admin\AdminTicketThemeController::class, 'updateHeaderLines'])->name('admin.ticket-header-lines.update');
        Route::get('ticket-studio/events', [\App\Modules\Tickets\Http\Controllers\Admin\AdminTicketThemeController::class, 'studioEvents'])->name('admin.ticket-studio.events');
        Route::get('ticket-studio/sample-preview', [\App\Modules\Tickets\Http\Controllers\Admin\AdminTicketThemeController::class, 'samplePreview'])->name('admin.ticket-studio.sample');
        // OD-046: the home page editor. Super Admin, or Admin with a platform-wide homepage.manage grant (403 + audit otherwise).
        // Texts, social links, section switches, featured events and the site images; then one event's own three images.
        Route::get('homepage', [\App\Modules\Marketplace\Http\Controllers\Admin\HomepageAdminController::class, 'show'])->name('admin.homepage.show');
        Route::put('homepage/texts', [\App\Modules\Marketplace\Http\Controllers\Admin\HomepageAdminController::class, 'updateTexts'])->name('admin.homepage.texts');
        Route::put('homepage/social', [\App\Modules\Marketplace\Http\Controllers\Admin\HomepageAdminController::class, 'updateSocial'])->name('admin.homepage.social');
        Route::put('homepage/sections', [\App\Modules\Marketplace\Http\Controllers\Admin\HomepageAdminController::class, 'updateSections'])->name('admin.homepage.sections');
        Route::put('homepage/featured', [\App\Modules\Marketplace\Http\Controllers\Admin\HomepageAdminController::class, 'updateFeatured'])->name('admin.homepage.featured');
        Route::get('homepage/events', [\App\Modules\Marketplace\Http\Controllers\Admin\HomepageAdminController::class, 'events'])->name('admin.homepage.events');
        Route::post('homepage/artwork/{slot}', [\App\Modules\Marketplace\Http\Controllers\Admin\HomepageAdminController::class, 'uploadArtwork'])->where('slot', '[a-z_]{1,30}')->name('admin.homepage.artwork.store');
        Route::delete('homepage/artwork/{slot}', [\App\Modules\Marketplace\Http\Controllers\Admin\HomepageAdminController::class, 'removeArtwork'])->where('slot', '[a-z_]{1,30}')->name('admin.homepage.artwork.destroy');
        Route::get('events/{event}/artwork', [\App\Modules\Marketplace\Http\Controllers\EventArtworkController::class, 'adminShow'])->name('admin.events.artwork.show');
        Route::post('events/{event}/artwork/{slot}', [\App\Modules\Marketplace\Http\Controllers\EventArtworkController::class, 'adminUpload'])->where('slot', '[a-z_]{1,30}')->name('admin.events.artwork.store');
        Route::delete('events/{event}/artwork/{slot}', [\App\Modules\Marketplace\Http\Controllers\EventArtworkController::class, 'adminRemove'])->where('slot', '[a-z_]{1,30}')->name('admin.events.artwork.destroy');
        // Brief E §3: the site colours (every page follows them). Super Admin, or Admin with homepage.manage.
        Route::get('brand-theme', [\App\Modules\Marketplace\Http\Controllers\BrandThemeController::class, 'show'])->name('admin.brand-theme.show');
        Route::put('brand-theme', [\App\Modules\Marketplace\Http\Controllers\BrandThemeController::class, 'update'])->name('admin.brand-theme.update');
        Route::delete('brand-theme', [\App\Modules\Marketplace\Http\Controllers\BrandThemeController::class, 'reset'])->name('admin.brand-theme.reset');
        // Phase 3.1 (OD-037): the event-opening fee setting. Super Admin only (403 + audit otherwise).
        Route::get('platform-settings', [PlatformSettingAdminController::class, 'index'])->name('admin.platform-settings.index');
        Route::put('platform-settings', [PlatformSettingAdminController::class, 'update'])->name('admin.platform-settings.update');
        // Brief F point 16: per-event platform-fee discount (admin only, never public). Super Admin only.
        // Brief G item 17 (§K1): the discounted-events list — registered before the {event} routes.
        Route::get('events/platform-fee-discounts', [EventPlatformFeeAdminController::class, 'index'])->name('admin.events.platform-fee-discounts.index');
        Route::get('events/{event}/platform-fee', [EventPlatformFeeAdminController::class, 'show'])->name('admin.events.platform-fee.show');
        Route::put('events/{event}/platform-fee', [EventPlatformFeeAdminController::class, 'update'])->name('admin.events.platform-fee.update');

        // Phase 3.1 (OD-037): event-approval queue — Super Admin / Admin with events.approval grant.
        Route::get('event-approval-requests', [EventApprovalQueueController::class, 'adminIndex'])->name('admin.event-approval-requests.index');
        Route::post('event-approval-requests/{approvalRequest}/record-payment', [EventApprovalQueueController::class, 'recordPayment'])->name('admin.event-approval-requests.record-payment');
        Route::post('event-approval-requests/{approvalRequest}/approve', [EventApprovalQueueController::class, 'approve'])->name('admin.event-approval-requests.approve');
        Route::post('event-approval-requests/{approvalRequest}/reject', [EventApprovalQueueController::class, 'reject'])->name('admin.event-approval-requests.reject');
    });

    // Customer
    Route::post('orders', [OrderController::class, 'store'])->middleware('throttle:orders')->name('orders.store');
    Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
    Route::get('orders/{code}', [OrderController::class, 'show'])->name('orders.show');
    Route::post('orders/{code}/cancel', [OrderController::class, 'cancel'])->name('orders.cancel');
    // Task 19 (OD-004 / A2): the order owner's PDF entry pass, one page per usable ticket. Generated on demand.
    Route::get('orders/{code}/tickets.pdf', OrderTicketPdfController::class)->middleware('throttle:ticket-pdf')->name('orders.tickets.pdf');

    // Task 4: the holder's own tickets (QR only here, only for the holder)
    Route::get('tickets', [CustomerTicketController::class, 'index'])->name('tickets.index');
    Route::get('tickets/{code}', [CustomerTicketController::class, 'show'])->name('tickets.show');
    // Task 15 (OD-031): the holder's ticket rendered in its event's theme (HTML).
    Route::get('tickets/{code}/view', [CustomerTicketController::class, 'view'])->name('tickets.view');
    Route::post('tickets/{code}/rotate', [CustomerTicketController::class, 'rotate'])->middleware('throttle:ticket-rotate')->name('tickets.rotate');
    // Browser return page after payment: read-only, never issues tickets.
    Route::get('payments/return/{code}', PaymentReturnController::class)->name('payments.return');

    // Organizer (scoped to own organizer)
    // Brief E §5: the organizer API takes an organizer-portal sign-in only (EnsurePortal).
    Route::prefix('organizer')->middleware('portal:organizer')->group(function () {
        Route::get('events', [OrganizerEventController::class, 'index'])->name('organizer.events.index');
        // Phase 4 first slice: KPI cards on the organizer dashboard home (real counts only).
        Route::get('stats', [OrganizerStatsController::class, 'show'])->name('organizer.stats.show');
        // Phase 4 wholesale organizer dashboard (Brief B §3B): 30-day sales + categories, latest gate scans.
        // Own events only; same SalesReadModel as the admin panel.
        Route::get('sales', [OrganizerSalesController::class, 'sales'])->name('organizer.sales.show');
        // Brief F point 1: event-wise analytics for the organizer's own events.
        Route::get('analytics', [OrganizerSalesController::class, 'analytics'])->name('organizer.analytics.show');
        // Brief F point 25 (Group E): the organizer's balance — total after commission + per-event breakdown.
        Route::get('balance', [OrganizerBalanceController::class, 'show'])->name('organizer.balance.show');
        Route::get('recent-scans', [OrganizerSalesController::class, 'recentScans'])->name('organizer.recent-scans.index');
        Route::post('events', [OrganizerEventController::class, 'store'])->name('organizer.events.store');
        Route::get('events/{event}', [OrganizerEventController::class, 'show'])->name('organizer.events.show');
        Route::post('events/{event}/ticket-types', [TicketTypeController::class, 'store'])->name('organizer.ticket-types.store');

        // Task 3: lifecycle, ticket types, gates, inventory (own organizer only; 403 + audit otherwise)
        Route::patch('events/{event}', [EventLifecycleController::class, 'update'])->name('organizer.events.update');
        // Task 15 (OD-031): ticket themes. Presentation only. DECISION-5 (Brief E fix): the
        // organizer PUT below only READS for organizers — update() refuses anyone without the
        // `events.theme` grant (403); theme changes go through the admin endpoint.
        Route::get('ticket-themes', [\App\Modules\Tickets\Http\Controllers\TicketThemeController::class, 'catalogue'])->name('organizer.ticket-themes.index');
        Route::get('events/{event}/ticket-theme', [\App\Modules\Tickets\Http\Controllers\TicketThemeController::class, 'show'])->name('organizer.ticket-theme.show');
        Route::put('events/{event}/ticket-theme', [\App\Modules\Tickets\Http\Controllers\TicketThemeController::class, 'update'])->name('organizer.ticket-theme.update');
        Route::post('events/{event}/ticket-theme/banner', [\App\Modules\Tickets\Http\Controllers\TicketThemeController::class, 'uploadBanner'])->name('organizer.ticket-theme.banner.store');
        Route::post('events/{event}/ticket-theme/banner/preset', [\App\Modules\Tickets\Http\Controllers\TicketThemeController::class, 'usePresetBanner'])->name('organizer.ticket-theme.banner.preset');
        Route::delete('events/{event}/ticket-theme/banner', [\App\Modules\Tickets\Http\Controllers\TicketThemeController::class, 'removeBanner'])->name('organizer.ticket-theme.banner.destroy');
        Route::get('events/{event}/ticket-theme/preview', [\App\Modules\Tickets\Http\Controllers\TicketThemeController::class, 'preview'])->name('organizer.ticket-theme.preview');
        // Phase 6 (Ticket Studio): own active/upcoming events for the dropdown, and the Sample Fest preview.
        Route::get('ticket-studio/events', [\App\Modules\Tickets\Http\Controllers\TicketThemeController::class, 'studioEvents'])->name('organizer.ticket-studio.events');
        Route::get('ticket-studio/sample-preview', [\App\Modules\Tickets\Http\Controllers\TicketThemeController::class, 'samplePreview'])->name('organizer.ticket-studio.sample');
        // OD-046: the event's own home page artwork (header, footer strip, promo poster). Own events only; 403 + audit otherwise.
        Route::get('events/{event}/artwork', [\App\Modules\Marketplace\Http\Controllers\EventArtworkController::class, 'organizerShow'])->name('organizer.events.artwork.show');
        Route::post('events/{event}/artwork/{slot}', [\App\Modules\Marketplace\Http\Controllers\EventArtworkController::class, 'organizerUpload'])->where('slot', '[a-z_]{1,30}')->name('organizer.events.artwork.store');
        Route::delete('events/{event}/artwork/{slot}', [\App\Modules\Marketplace\Http\Controllers\EventArtworkController::class, 'organizerRemove'])->where('slot', '[a-z_]{1,30}')->name('organizer.events.artwork.destroy');
        Route::post('events/{event}/publish', [EventLifecycleController::class, 'publish'])->name('organizer.events.publish');
        // Phase 3.1 (OD-037): approval request for the event (own draft only; one open request).
        Route::post('events/{event}/approval-request', [EventApprovalRequestController::class, 'store'])->name('organizer.events.approval-request.store');
        Route::get('events/{event}/approval-request', [EventApprovalRequestController::class, 'show'])->name('organizer.events.approval-request.show');
        Route::post('events/{event}/unpublish', [EventLifecycleController::class, 'unpublish'])->name('organizer.events.unpublish');
        Route::post('events/{event}/cancel', [EventLifecycleController::class, 'cancel'])->name('organizer.events.cancel');
        // Task 27 (OD-034): which globally configured + enabled gateways this event offers (own events; 404 otherwise).
        Route::get('events/{event}/payment-gateways', [EventPaymentGatewayController::class, 'show'])->name('organizer.events.payment-gateways.show');
        Route::put('events/{event}/payment-gateways', [EventPaymentGatewayController::class, 'update'])->name('organizer.events.payment-gateways.update');
        Route::get('events/{event}/ticket-types', [OrganizerTicketTypeController::class, 'index'])->name('organizer.ticket-types.index');
        Route::patch('events/{event}/ticket-types/{ticketType}', [OrganizerTicketTypeController::class, 'update'])->name('organizer.ticket-types.update');
        Route::post('events/{event}/ticket-types/{ticketType}/deactivate', [OrganizerTicketTypeController::class, 'deactivate'])->name('organizer.ticket-types.deactivate');
        Route::get('events/{event}/inventory', [OrganizerTicketTypeController::class, 'inventory'])->name('organizer.inventory');
        Route::get('events/{event}/gates', [GateController::class, 'index'])->name('organizer.gates.index');
        Route::post('events/{event}/gates', [GateController::class, 'store'])->name('organizer.gates.store');
        Route::patch('events/{event}/gates/{gate}', [GateController::class, 'update'])->name('organizer.gates.update');
        Route::post('events/{event}/gates/{gate}/deactivate', [GateController::class, 'deactivate'])->name('organizer.gates.deactivate');
        Route::delete('events/{event}/gates/{gate}', [GateController::class, 'destroy'])->name('organizer.gates.destroy');
        // OD-049: which gates admit which ticket categories (own events only; 403 + audit otherwise).
        Route::get('events/{event}/ticket-type-gates', [TicketTypeGateController::class, 'index'])->name('organizer.ticket-type-gates.index');
        Route::put('events/{event}/ticket-type-gates', [TicketTypeGateController::class, 'update'])->name('organizer.ticket-type-gates.update');

        // Task 4: orders, sold tickets, refunds (own events only; never QR credentials)
        Route::get('orders', [OrganizerOrderController::class, 'index'])->name('organizer.orders.index');
        // Refund-request queue (panels audit §5 finding 2): own events only, orders.refund scope.
        Route::get('refund-requests', [RefundRequestQueueController::class, 'organizerIndex'])->name('organizer.refund-requests.index');
        Route::post('refund-requests/{refundRequest}/approve', [RefundRequestQueueController::class, 'organizerApprove'])->name('organizer.refund-requests.approve');
        Route::post('refund-requests/{refundRequest}/reject', [RefundRequestQueueController::class, 'organizerReject'])->name('organizer.refund-requests.reject');
        // Task 13 (OD-029): the organizer asks for a payout and reads its own requests. A record only; no balance, no money.
        Route::post('payout-requests', [PayoutRequestController::class, 'store'])->middleware('throttle:payout-request')->name('organizer.payout-requests.store');
        Route::get('payout-requests', [PayoutRequestController::class, 'organizerIndex'])->name('organizer.payout-requests.index');
        Route::get('events/{event}/tickets', [OrganizerOrderController::class, 'eventTickets'])->name('organizer.tickets.index');
        Route::post('events/{event}/orders/{order}/refund', [OrganizerOrderController::class, 'refund'])->name('organizer.orders.refund');

        // Task 5: staff assignments, scan history, validation stats (own events only)
        Route::get('events/{event}/staff', [StaffAssignmentController::class, 'index'])->name('organizer.staff.index');
        Route::post('events/{event}/staff', [StaffAssignmentController::class, 'store'])->name('organizer.staff.store');
        Route::post('events/{event}/staff/{assignment}/revoke', [StaffAssignmentController::class, 'revoke'])->name('organizer.staff.revoke');
        // Brief M: organizer freeze/unfreeze, own-event staff only; auto_freeze_days sets the grace.
        Route::post('events/{event}/staff/{assignment}/freeze', [StaffAssignmentController::class, 'freeze'])->name('organizer.staff.freeze');
        Route::post('events/{event}/staff/{assignment}/unfreeze', [StaffAssignmentController::class, 'unfreeze'])->name('organizer.staff.unfreeze');
        // Brief N item 11: Organizer Team — create staff (generated ID + password shown once, printable
        // slips, assignment ready beforehand), reset password, freeze/unfreeze, accept/reject
        // self-registered staff requests. Own events only.
        Route::get('events/{event}/team', [StaffTeamController::class, 'index'])->name('organizer.team.index');
        Route::post('events/{event}/team', [StaffTeamController::class, 'store'])->name('organizer.team.store');
        Route::post('events/{event}/team/{assignment}/reset-password', [StaffTeamController::class, 'resetPassword'])->name('organizer.team.reset-password');
        Route::post('events/{event}/team/members/{user}/freeze', [StaffTeamController::class, 'freeze'])->name('organizer.team.freeze');
        Route::post('events/{event}/team/members/{user}/unfreeze', [StaffTeamController::class, 'unfreeze'])->name('organizer.team.unfreeze');
        Route::post('events/{event}/team/requests/{teamRequest}/accept', [StaffTeamController::class, 'accept'])->name('organizer.team.accept');
        Route::post('events/{event}/team/requests/{teamRequest}/reject', [StaffTeamController::class, 'reject'])->name('organizer.team.reject');
        // OD-047: staff connect requests sent from the scanner app ("connect me as staff"). Own events only. Approving
        // one picks the gate; the phone that asked then sets itself up. The list also takes ?code= (shown on that phone).
        // Phase 4: the dashboard inbox — the same visible rows across all of the organizer's own events, read-only.
        Route::get('connect-requests', [StaffConnectRequestController::class, 'inbox'])->middleware('throttle:organizer-connect-read')->name('organizer.connect-requests.inbox');
        Route::get('events/{event}/connect-requests', [StaffConnectRequestController::class, 'index'])->middleware('throttle:organizer-connect-read')->name('organizer.connect-requests.index');
        Route::post('events/{event}/connect-requests/{connectRequest}/approve', [StaffConnectRequestController::class, 'approve'])->name('organizer.connect-requests.approve');
        Route::post('events/{event}/connect-requests/{connectRequest}/decline', [StaffConnectRequestController::class, 'decline'])->name('organizer.connect-requests.decline');
        // Task 14 (OD-030): Gate Codes, one per event + gate. Issuing a code approves whoever joins with it.
        Route::get('events/{event}/gate-codes', [GateCodeController::class, 'index'])->name('organizer.gate-codes.index');
        Route::post('events/{event}/gate-codes', [GateCodeController::class, 'store'])->name('organizer.gate-codes.store');
        Route::post('events/{event}/gate-codes/{gateCode}/revoke', [GateCodeController::class, 'revoke'])->name('organizer.gate-codes.revoke');
        Route::get('events/{event}/scans', [ValidationOpsController::class, 'scans'])->name('organizer.scans.index');
        Route::get('events/{event}/validation-stats', [ValidationOpsController::class, 'stats'])->name('organizer.validation-stats');

        // Task 8 (OD-027): read-only activity history of own resources.
        Route::get('activity', [ActivityController::class, 'organizer'])->name('organizer.activity.index');
        Route::get('events/{event}/activity', [ActivityController::class, 'event'])->name('organizer.events.activity');

        // Task 17: readable history (plain-language entries + per-event scan summary). Read-only, same scope as above.
        Route::get('history', [HistoryController::class, 'index'])->name('organizer.history.index');
        Route::get('history/scan-summary', [HistoryController::class, 'scanSummary'])->name('organizer.history.scan-summary');
    });

    // Scanner (staff ∩ device ∩ event ∩ gate)
    Route::prefix('scanner')->group(function () {
        // Task 7: the caller's own assignments for the PWA picker (no device token needed during setup)
        // Task 14 (OD-030): join a gate with an organizer's Gate Code (no device headers required).
        Route::post('join', GateJoinController::class)->middleware('throttle:gate-code-join')->name('scanner.join');
        Route::get('assignments', MyAssignmentsController::class)->middleware('throttle:scanner-assignments')->name('scanner.assignments');
        // Brief N item 11: first sign-in binds this phone to a ready-made assignment (device approved at once).
        Route::post('assignments/{assignment}/claim-device', [StaffTeamController::class, 'claimDevice'])->middleware('throttle:staff-connect')->name('scanner.assignments.claim-device');
        // OD-047: "connect me as staff" (no device headers required). Ask, poll for the answer, then the phone that
        // asked finishes its own setup; or withdraw. Every route is about the caller's own request only.
        Route::post('connect-requests', [StaffConnectController::class, 'store'])->middleware('throttle:staff-connect')->name('scanner.connect.store');
        Route::get('connect-requests/current', [StaffConnectController::class, 'current'])->middleware('throttle:staff-connect-poll')->name('scanner.connect.current');
        Route::post('connect-requests/current/complete', [StaffConnectController::class, 'complete'])->middleware('throttle:staff-connect')->name('scanner.connect.complete');
        Route::delete('connect-requests/current', [StaffConnectController::class, 'cancel'])->middleware('throttle:staff-connect')->name('scanner.connect.cancel');
        Route::post('scan', [ScannerController::class, 'scan'])->middleware(['device', 'throttle:scan'])->name('scanner.scan');
        Route::get('events/{event}/scans', [ScannerController::class, 'recentScans'])->middleware(['device', 'throttle:scan'])->name('scanner.scans');
        Route::get('tickets/{code}', [ValidationOpsController::class, 'lookup'])->middleware(['device', 'throttle:scan'])->name('scanner.tickets.lookup');
        Route::get('snapshot', [ScannerController::class, 'snapshot'])->middleware(['device', 'throttle:sync'])->name('scanner.snapshot');
        // Revoked devices may still upload so evidence is kept — it is quarantined and never consumes tickets.
        Route::post('sync', [ScannerController::class, 'sync'])->middleware(['device:allow-revoked', 'throttle:sync'])->name('scanner.sync');
    });
});
