<?php

namespace Tests\Feature\BriefK;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Brief K lane 3: ticket view / ticket edit fixes.
 * - My Tickets + the on-screen ticket carry a working per-ticket Download PDF.
 * - No live-looking PDF button when nothing is downloadable.
 * - Panel scripts/styles are cache-versioned (a stale cached script = dead buttons).
 * - Event edit (title/venue/dates) exists in the organizer UI and persists via PATCH.
 * - Dashboard wiring is guarded so one missing element cannot kill later buttons.
 */
class TicketViewEditFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $holder;

    private Ticket $ticket;

    private $event;

    private $type;

    private User $host;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer('Dhaka Live');
        [$this->event, $gate, $this->type] = $this->publishedEvent($org);
        $this->host = $this->user(Role::ORGANIZER, $org->id);
        $this->holder = $this->user(Role::CUSTOMER);
        [$this->ticket] = $this->paidTicket($this->type, $this->holder);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    public function test_my_tickets_carries_a_working_per_ticket_pdf_download(): void
    {
        $html = $this->as($this->holder)->get('/account')->assertOk()->getContent();
        $this->assertMatchesRegularExpression(
            '#href="([^"]*/api/ticket-files/tickets/'.$this->ticket->public_code.'/pdf[^"]*)" download>Download PDF</a>#',
            $html, 'My Tickets shows a per-ticket Download PDF');
        preg_match('#href="([^"]*/api/ticket-files/tickets/'.$this->ticket->public_code.'/pdf[^"]*)" download>#', $html, $m);
        $pdf = $this->get(html_entity_decode($m[1]))->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_on_screen_ticket_page_carries_download_pdf_and_anonymous_shell_does_not(): void
    {
        $anon = $this->get('/account/tickets/'.$this->ticket->public_code)->assertOk()->getContent();
        $this->assertStringNotContainsString('ticketPdfBtn', $anon);
        $this->assertStringNotContainsString('ticket-files', $anon);

        $html = $this->as($this->holder)
            ->withHeaders(['X-Tickabo-Panel' => 'mount'])
            ->get('/account/tickets/'.$this->ticket->public_code)->assertOk()->getContent();
        $this->assertStringContainsString('id="ticketPdfBtn"', $html);
        $this->assertStringContainsString('Download PDF', $html);
        preg_match('#id="ticketPdfBtn"[^>]*href="([^"]+)"#', $html, $m);
        $this->assertNotEmpty($m[1] ?? null);
        $pdf = $this->get(html_entity_decode($m[1]))->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_no_pdf_button_when_the_ticket_is_no_longer_usable(): void
    {
        $this->ticket->update(['status' => Ticket::STATUS_CONSUMED]);
        $html = $this->as($this->holder)->get('/account')->assertOk()->getContent();
        $this->assertStringNotContainsString('ticket-files/tickets/'.$this->ticket->public_code, $html,
            'a used ticket gets no per-ticket PDF link');
        $this->assertStringNotContainsString('Download tickets (PDF)', $html,
            'a paid order with no usable ticket gets no order PDF button (it answered 422)');
    }

    public function test_panel_assets_are_cache_versioned(): void
    {
        foreach (['/account', '/account/tickets/'.$this->ticket->public_code, '/admin', '/organizer'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertMatchesRegularExpression('#/panel-assets/session\.js\?v=[0-9a-f]{16}#', $html, "{$url}: session.js versioned");
            $this->assertDoesNotMatchRegularExpression('#src="/panel-assets/(session|nav)\.js"#', $html, "{$url}: no unversioned panel script");
        }
        $account = $this->get('/account')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#/account-assets/account\.js\?v=[0-9a-f]{16}#', $account);
        $admin = $this->get('/admin')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#/panel-assets/console\.css\?v=[0-9a-f]{16}#', $admin, 'admin CSS versioned');
        $this->assertMatchesRegularExpression('#/admin-assets/admin-dashboard\.css\?v=[0-9a-f]{16}#', $admin);
        $org = $this->get('/organizer')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#/organizer-assets/dashboard\.css\?v=[0-9a-f]{16}#', $org, 'organizer CSS versioned');
    }

    public function test_event_edit_persists_title_venue_and_dates(): void
    {
        $starts = now()->addDays(30)->setTime(18, 0);
        $ends = now()->addDays(30)->setTime(23, 0);
        // A draft (nothing sold on this one) so title/dates may change.
        $org = $this->organizer('Edit Org');
        [$draft] = $this->publishedEvent($org);
        $host = $this->user(Role::ORGANIZER, $org->id);
        $draft->update(['status' => 'draft']);

        $this->as($host)->patchJson('/api/organizer/events/'.$draft->id, [
            'title' => 'Renamed Night', 'venue' => 'New Venue, Dhaka',
            'starts_at' => $starts->toIso8601String(), 'ends_at' => $ends->toIso8601String(),
        ])->assertOk()->assertJsonPath('data.title', 'Renamed Night')
            ->assertJsonPath('data.venue', 'New Venue, Dhaka');
        $fresh = $draft->fresh();
        $this->assertSame('Renamed Night', $fresh->title);
        $this->assertSame($starts->timestamp, $fresh->starts_at->timestamp);

        // The form + wiring exist in the organizer event page.
        $html = $this->as($this->host)->get('/organizer')->assertOk()->getContent();
        foreach (['eventEditForm', 'evEditTitle', 'evEditVenue', 'evEditStarts', 'evEditEnds'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html, "edit form field {$id}");
        }
        $js = file_get_contents(public_path('organizer-assets/dashboard.js'));
        $this->assertStringContainsString("on('eventEditForm', 'submit', saveEventEdit)", $js);
    }

    public function test_dashboard_wiring_is_guarded_and_admin_api_survives_offline(): void
    {
        $admin = file_get_contents(public_path('admin-assets/admin-dashboard.js'));
        $this->assertStringContainsString("on('ordersBody', 'click'", $admin, 'Orders View/PDF wiring is guarded');
        $this->assertStringContainsString("on('otCloseBtn', 'click'", $admin);
        $this->assertStringContainsString('status: 0', $admin, 'offline fetch is an answer, not a throw');
        $org = file_get_contents(public_path('organizer-assets/dashboard.js'));
        $this->assertStringContainsString("on('typeEditForm', 'submit', saveType)", $org, 'category edit wiring is guarded');
        $this->assertStringContainsString("on('categoryForm', 'submit', saveCategory)", $org);
    }

    public function test_studio_save_guards(): void
    {
        $js = file_get_contents(public_path('organizer-assets/event-theme.js'));
        $this->assertStringContainsString('accent2: S.data.theme.accent2 || S.data.theme.strip_to', $js,
            'custom theme accent2 survives load-then-save');
        $this->assertStringContainsString('box.dataset.stored', $js, 'typed terms are not wiped by a re-render');
        $this->assertStringContainsString('printNowBtn.dataset.wired', $js, 'print modal wired once, not per mount');
        $this->assertStringContainsString('if (S.saving) return;', $js, 'double-click save guard');
    }

    public function test_my_tickets_grouping_date_block_copy_and_counts(): void
    {
        $html = $this->as($this->holder)->get('/account')->assertOk()->getContent();
        $this->assertStringContainsString('ticket-date', $html, 'date block on the ticket card');
        $this->assertStringContainsString('/artwork/'.$this->event->public_code.'/header', $html, 'event image on the card');
        $this->assertStringContainsString('data-copy="'.$this->ticket->public_code.'"', $html, 'copy button for the ticket code');
        $this->assertStringContainsString('data-order-head=', $html, 'tickets grouped under their order');
        $this->assertStringContainsString('Valid — not used yet', $html);
        $this->assertStringContainsString('Tickets (all time)', $html, 'stat reconciles with the upcoming-only badge');
        $this->assertStringContainsString('data-stat="paid-orders">1<', $html, 'paid orders, not gateway payments');
        $this->assertStringNotContainsString('Payments succeeded', $html);
    }

    public function test_past_event_ticket_is_ended_with_no_qr_or_pdf(): void
    {
        $this->event->update(['starts_at' => now()->subDays(3), 'ends_at' => now()->subDays(3)->addHours(4)]);
        $html = $this->as($this->holder)->get('/account')->assertOk()->getContent();
        $this->assertStringContainsString('Event ended', $html);
        $this->assertStringNotContainsString('Valid — not used yet', $html);
        $this->assertStringNotContainsString('ticket-files/tickets/'.$this->ticket->public_code, $html);
        // On-screen ticket: no QR image for an ended event.
        $ticketHtml = $this->as($this->holder)->get('/account/tickets/'.$this->ticket->public_code)->assertOk()->getContent();
        $this->assertStringNotContainsString('data:image/png;base64', $ticketHtml, 'no QR after the event');
    }

    public function test_not_verified_profile_has_a_verify_button(): void
    {
        $this->holder->forceFill(['email_verified_at' => null])->save();
        $html = $this->as($this->holder->fresh())->get('/account')->assertOk()->getContent();
        $this->assertStringContainsString('id="verifyEmailBtn"', $html);
        $this->assertStringContainsString('Send verification email', $html);
        $js = file_get_contents(public_path('account-assets/account.js'));
        $this->assertStringContainsString('/auth/email/verification-notification', $js);
    }

    public function test_lookup_english_default_toggle_code_help_and_no_self_loop(): void
    {
        $html = $this->get('/tickets/lookup')->assertOk()->getContent();
        $this->assertStringContainsString('Find your tickets', $html, 'English default');
        $this->assertStringContainsString('/locale/bn?next=/tickets/lookup', $html, 'Bangla toggle');
        $this->assertStringContainsString('id="lk-code-help"', $html, 'code-format help');
        $this->assertStringContainsString('OR-AB12CD34EF', $html);
        $this->assertStringNotContainsString('href="#events"', $html, 'no dead self-loop anchors');
        $this->assertStringContainsString('href="/#events"', $html);
        $bn = $this->withHeaders(['Cookie' => 'tickabo_locale=bn'])->get('/tickets/lookup?lang=bn')->assertOk()->getContent();
        $this->assertStringContainsString('আপনার টিকিট খুঁজুন', $bn);
    }

    public function test_ticket_page_language_toggle(): void
    {
        $html = $this->get('/account/tickets/'.$this->ticket->public_code)->assertOk()->getContent();
        $this->assertStringContainsString('/locale/bn?next=/account', $html);
        $this->assertStringContainsString('Sign in to see your ticket', $html, 'English default');
    }
}
