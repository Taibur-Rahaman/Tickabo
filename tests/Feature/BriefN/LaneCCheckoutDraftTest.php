<?php

namespace Tests\Feature\BriefN;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\CheckoutDraft;
use App\Modules\Orders\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Brief N item 5 (Lane C): incomplete-checkout draft leads — capture/update/dedupe, no card
 * data ever stored, conversion on completed order, admin-only list/export/archive, export
 * filters incl. purchased-before, archive-never-delete. All data here is synthetic.
 */
class LaneCCheckoutDraftTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-session-token-0001';

    private function capture(Event $event, array $fields = [], string $token = self::TOKEN)
    {
        return $this->postJson('/api/checkout-drafts', $fields + [
            'session_token' => $token,
            'event_id' => $event->id,
            'name' => 'Test Buyer',
            'phone' => '+880 1712-000001',
            'email' => 'Buyer.One@Example.test',
            'locale' => 'bn',
        ]);
    }

    private function paidGuestOrder(TicketType $type, string $phone, string $email, array $extra = []): Order
    {
        $res = $this->postJson('/api/guest/orders', [
            'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]],
            'buyer' => ['name' => 'Test Buyer', 'phone' => $phone, 'email' => $email],
        ] + $extra)->assertCreated();
        $order = Order::query()->where('public_code', $res->json('data.public_code'))->firstOrFail();
        if ($order->status !== Order::STATUS_PAID) {
            $this->payCallback($order)->assertOk();
        }

        return $order->fresh();
    }

    public function test_capture_creates_then_updates_one_draft_per_session_and_event(): void
    {
        [$event, , $type] = $this->publishedEvent();

        $this->capture($event, ['items' => [['ticket_type_id' => $type->id, 'quantity' => 2]]])
            ->assertOk()->assertJsonPath('data.stored', true)
            ->assertJsonPath('data.status', 'incomplete');

        $draft = CheckoutDraft::query()->sole();
        $this->assertSame('01712000001', $draft->phone); // full number, normalized
        $this->assertSame('buyer.one@example.test', $draft->email);
        $this->assertSame('Test Buyer', $draft->name);
        $this->assertSame($event->organizer_id, $draft->organizer_id);
        $this->assertSame(2, $draft->quantity);
        $this->assertSame('General', $draft->items[0]['name']);
        $this->assertSame('bn', $draft->locale);
        // The raw session token is never stored, only its hash.
        $this->assertSame(hash('sha256', self::TOKEN), $draft->session_token_hash);

        // Typing continues: same session + event updates the same row, never a second lead.
        $this->capture($event, ['phone' => '01812000002', 'items' => [['ticket_type_id' => $type->id, 'quantity' => 3]]])
            ->assertOk();
        $this->assertSame(1, CheckoutDraft::query()->count());
        $draft->refresh();
        $this->assertSame('01812000002', $draft->phone);
        $this->assertSame(3, $draft->quantity);

        // A different session is a different lead; an emptied field keeps the last entered value.
        $this->capture($event, ['name' => '', 'phone' => '', 'email' => ''], 'test-session-token-0002')
            ->assertOk()->assertJsonPath('data.stored', false);
        $this->assertSame(1, CheckoutDraft::query()->count());
    }

    public function test_card_and_payment_fields_are_never_stored(): void
    {
        [$event] = $this->publishedEvent();

        $res = $this->capture($event, [
            'card_number' => '4111111111111111',
            'card_cvv' => '123',
            'card_expiry' => '12/30',
            'payment' => ['method' => 'card', 'pan' => '4111111111111111'],
            'gateway' => 'paystation',
        ])->assertOk();
        $res->assertDontSee('4111111111111111');

        $row = (array) DB::table('checkout_drafts')->sole();
        $stored = json_encode($row);
        $this->assertStringNotContainsString('4111111111111111', $stored);
        $this->assertStringNotContainsString('card', strtolower($stored));
        $this->assertArrayNotHasKey('card_number', $row);
    }

    public function test_capture_requires_a_published_event(): void
    {
        [$event] = $this->publishedEvent();
        $event->forceFill(['status' => Event::STATUS_DRAFT])->save();
        $this->capture($event)->assertNotFound();
        $this->assertSame(0, CheckoutDraft::query()->count());
    }

    public function test_draft_converts_only_when_the_order_completes(): void
    {
        [$event, , $type] = $this->publishedEvent();
        $this->capture($event)->assertOk();

        // Placing the order (pending payment) links it but does NOT convert the lead yet.
        $res = $this->postJson('/api/guest/orders', [
            'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]],
            'buyer' => ['name' => 'Test Buyer', 'phone' => '01712000001', 'email' => 'buyer.one@example.test'],
            'checkout_session_token' => self::TOKEN,
        ])->assertCreated();
        $order = Order::query()->where('public_code', $res->json('data.public_code'))->firstOrFail();
        $draft = CheckoutDraft::query()->sole();
        $this->assertSame($order->id, $draft->order_id);
        $this->assertSame(CheckoutDraft::STATUS_INCOMPLETE, $draft->status);

        // Verified payment completes the order: the draft converts.
        $this->payCallback($order)->assertOk();
        $draft->refresh();
        $this->assertSame(CheckoutDraft::STATUS_CONVERTED, $draft->status);
        $this->assertNotNull($draft->converted_at);
        $this->assertSame($order->id, $draft->order_id);
    }

    public function test_conversion_matches_by_phone_or_email_without_a_session_link(): void
    {
        [$event, , $type] = $this->publishedEvent();
        // Two drafts from other sessions: one shares the phone, one shares only the email.
        $this->capture($event, ['email' => 'other@example.test'], 'test-session-token-0011')->assertOk();
        $this->capture($event, ['phone' => '01912000009'], 'test-session-token-0012')->assertOk();
        // An unrelated draft must stay incomplete.
        $this->capture($event, ['phone' => '01612000008', 'email' => 'unrelated@example.test'], 'test-session-token-0013')->assertOk();

        $this->paidGuestOrder($type, '01712000001', 'buyer.one@example.test');

        $byToken = CheckoutDraft::query()->get()->keyBy('session_token_hash');
        $this->assertSame(CheckoutDraft::STATUS_CONVERTED, $byToken[hash('sha256', 'test-session-token-0011')]->status);
        $this->assertSame(CheckoutDraft::STATUS_CONVERTED, $byToken[hash('sha256', 'test-session-token-0012')]->status);
        $this->assertSame(CheckoutDraft::STATUS_INCOMPLETE, $byToken[hash('sha256', 'test-session-token-0013')]->status);
    }

    public function test_admin_list_is_admin_only_and_shows_full_contact_details(): void
    {
        [$event, , $type] = $this->publishedEvent();
        $this->capture($event, ['items' => [['ticket_type_id' => $type->id, 'quantity' => 2]]])->assertOk();
        $draft = CheckoutDraft::query()->sole();

        $this->getJson('/api/admin/checkout-drafts')->assertUnauthorized();
        $this->getJson('/api/admin/checkout-drafts/export.csv')->assertUnauthorized();
        $this->patchJson("/api/admin/checkout-drafts/{$draft->id}/archive")->assertUnauthorized();

        foreach ([Role::CUSTOMER, Role::ORGANIZER, Role::ADMIN] as $role) {
            $user = $this->user($role); // Admin without the orders.view grant is refused too
            $this->actingAs($user, 'sanctum')->getJson('/api/admin/checkout-drafts')->assertForbidden();
            $this->actingAs($user, 'sanctum')->getJson('/api/admin/checkout-drafts/export.csv')->assertForbidden();
            $this->actingAs($user, 'sanctum')->patchJson("/api/admin/checkout-drafts/{$draft->id}/archive")->assertForbidden();
        }

        $admin = $this->user(Role::SUPER_ADMIN);
        $res = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/checkout-drafts')->assertOk();
        $row = $res->json('data.0');
        $this->assertSame('Test Buyer', $row['name']);
        $this->assertSame('01712000001', $row['phone']); // full phone, admin-only
        $this->assertSame('buyer.one@example.test', $row['email']);
        $this->assertSame($event->title, $row['event']['title']);
        $this->assertNotEmpty($row['organizer']['name']);
        $this->assertSame(2, $row['quantity']);
        $this->assertFalse($row['converted']);
        $this->assertNotEmpty($res->json('organizers'));
        $this->assertNotEmpty($res->json('events'));
    }

    public function test_export_filters_complete_incomplete_purchased_organizer_event_and_date(): void
    {
        $orgA = $this->organizer('Alpha Events');
        $orgB = $this->organizer('Beta Events');
        [$pastEvent, , $pastType] = $this->publishedEvent($orgA);
        [$eventA, , $typeA] = $this->publishedEvent($orgA);
        [$eventB] = $this->publishedEvent($orgB);
        $admin = $this->user(Role::SUPER_ADMIN);
        $export = fn (array $params = []) => $this->actingAs($admin, 'sanctum')
            ->get('/api/admin/checkout-drafts/export.csv?'.http_build_query($params))
            ->assertOk()->streamedContent();

        // Returning buyer: paid for a past event, now half-filled checkout on event A.
        $this->paidGuestOrder($pastType, '01712000001', 'buyer.one@example.test');
        $this->travel(1)->minutes();
        $this->capture($eventA, ['items' => [['ticket_type_id' => $typeA->id, 'quantity' => 2]]])->assertOk();
        // New buyer: incomplete on event B, never purchased.
        $this->capture($eventB, ['name' => 'New Buyer', 'phone' => '01812000003', 'email' => 'new@example.test'],
            'test-session-token-0021')->assertOk();
        // Complete buyer on event A (no draft).
        $this->paidGuestOrder($typeA, '01912000004', 'complete@example.test');

        $both = $export();
        $this->assertStringContainsString('phone,name,email,event,event_code,organizer,status,purchased_before', $both);
        $this->assertStringContainsString('01712000001', $both); // full phone in the SMS list
        $this->assertStringContainsString('01812000003', $both);
        $this->assertStringContainsString('01912000004', $both);
        $this->assertStringContainsString(',incomplete,yes,', $both); // returning buyer's draft
        $this->assertStringContainsString(',incomplete,no,', $both);  // new buyer's draft
        $this->assertStringContainsString(',complete,', $both);

        $incomplete = $export(['completeness' => 'incomplete']);
        $this->assertStringContainsString('01712000001', $incomplete);
        $this->assertStringNotContainsString('01912000004', $incomplete);

        $complete = $export(['completeness' => 'complete']);
        $this->assertStringContainsString('01912000004', $complete);
        $this->assertStringNotContainsString('01812000003', $complete);

        $purchased = $export(['completeness' => 'incomplete', 'purchased_before' => 'yes']);
        $this->assertStringContainsString('01712000001', $purchased);
        $this->assertStringNotContainsString('01812000003', $purchased);
        $notPurchased = $export(['completeness' => 'incomplete', 'purchased_before' => 'no']);
        $this->assertStringContainsString('01812000003', $notPurchased);
        $this->assertStringNotContainsString('01712000001', $notPurchased);

        // Organizer dropdown id + organizer search text both narrow the list.
        $byOrganizer = $export(['organizer_id' => $orgB->id]);
        $this->assertStringContainsString('01812000003', $byOrganizer);
        $this->assertStringNotContainsString('01712000001', $byOrganizer);
        $bySearch = $export(['organizer_q' => 'Beta']);
        $this->assertStringContainsString('01812000003', $bySearch);
        $this->assertStringNotContainsString('01912000004', $bySearch);

        $byEvent = $export(['event_id' => $eventA->id, 'completeness' => 'incomplete']);
        $this->assertStringContainsString('01712000001', $byEvent);
        $this->assertStringNotContainsString('01812000003', $byEvent);

        $tomorrow = now()->addDay()->toDateString();
        $this->assertStringNotContainsString('01712000001', $export(['from' => $tomorrow]));
        $this->assertStringContainsString('01712000001', $export(['to' => $tomorrow]));
    }

    public function test_archive_never_deletes_and_archived_filter_works(): void
    {
        [$event] = $this->publishedEvent();
        $this->capture($event)->assertOk();
        $draft = CheckoutDraft::query()->sole();
        $admin = $this->user(Role::SUPER_ADMIN);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/checkout-drafts/{$draft->id}/archive", ['archived' => true])
            ->assertOk()->assertJsonPath('data.archived', true);
        $this->assertTrue($draft->fresh()->archived);
        $this->assertNotNull($draft->fresh()->archived_at);

        // Still listed/exportable under archived filters; no delete route exists.
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/checkout-drafts?archived=yes')
            ->assertOk()->assertJsonPath('meta.total', 1);
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/checkout-drafts?archived=no')
            ->assertOk()->assertJsonPath('meta.total', 0);
        $csv = $this->actingAs($admin, 'sanctum')
            ->get('/api/admin/checkout-drafts/export.csv?archived=yes')->assertOk()->streamedContent();
        $this->assertStringContainsString('01712000001', $csv);
        $delete = $this->actingAs($admin, 'sanctum')->deleteJson("/api/admin/checkout-drafts/{$draft->id}");
        $this->assertContains($delete->status(), [404, 405]); // no delete route exists

        // The model itself refuses deletion, so no future code path can drop a lead.
        try {
            $draft->fresh()->delete();
            $this->fail('CheckoutDraft::delete() must be refused');
        } catch (\LogicException) {
            $this->assertSame(1, CheckoutDraft::query()->count());
        }
    }

    public function test_checkout_page_and_admin_orders_carry_the_draft_ui(): void
    {
        [$event] = $this->publishedEvent();
        $page = $this->get('/events/'.$event->public_code.'/checkout')->assertOk();
        $page->assertSee('data-event-id="'.$event->id.'"', false);

        $guestJs = file_get_contents(public_path('marketplace-assets/guest.js'));
        $this->assertStringContainsString('/checkout-drafts', $guestJs);
        $this->assertStringContainsString('800', $guestJs); // debounce after typing stops
        $this->assertStringNotContainsString('card_number', strtolower($guestJs));

        $admin = $this->user(Role::SUPER_ADMIN);
        $this->panelPage('/admin', $admin)->assertOk()
            ->assertSee('Incomplete / Drafts')
            ->assertSee('fDraftOrganizerQ', false)
            ->assertSee('draftsExportBtn', false);
    }
}
