<?php

namespace Tests\Feature\Orders;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderContact;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * OD-038 follow-up: a guest order is claimed into the account only after the buyer verifies the same
 * email. Registration alone links nothing; verification links the orders (and their tickets) and the
 * guest code+email lookup keeps working for orders that are still guests.
 */
class GuestOrderClaimTest extends TestCase
{
    use RefreshDatabase;

    private const BUYER = ['name' => 'Rahim Uddin', 'phone' => '+880 1712-345678', 'email' => 'Rahim.Uddin@Example.test'];
    private const EMAIL = 'rahim.uddin@example.test'; // as stored: trimmed, lower-cased
    private const PASSWORD = 'Dhaka-Concert-2026';

    private function freeType(): TicketType
    {
        [$event] = $this->publishedEvent();

        return TicketType::create([
            'event_id' => $event->id, 'name' => 'Guest list', 'price_minor' => 0, 'is_complimentary' => true, 'currency' => 'BDT',
            'total_quantity' => 50, 'max_per_order' => 4, 'status' => 'on_sale',
        ]);
    }

    private function guestOrder(TicketType $type, array $buyer = []): Order
    {
        $res = $this->postJson('/api/guest/orders', [
            'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]],
            'buyer' => $buyer + self::BUYER,
        ])->assertCreated();

        return Order::query()->where('public_code', $res->json('data.public_code'))->firstOrFail();
    }

    private function register(string $email): array
    {
        $res = $this->postJson('/api/auth/register', ['name' => 'Rahim Uddin', 'email' => $email, 'password' => self::PASSWORD])
            ->assertCreated();

        return [User::query()->where('email', strtolower($email))->firstOrFail(), (string) $res->json('token')];
    }

    /** The path part of a signed URL, as the test client needs it. */
    private function path(string $url): string
    {
        return (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
    }

    private function verifyUrl(User $user, ?string $hash = null): string
    {
        return URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id, 'hash' => $hash ?? sha1($user->email),
        ]);
    }

    public function test_registration_sends_a_verification_email_but_claims_nothing(): void
    {
        Notification::fake();
        $order = $this->guestOrder($this->freeType());

        [$user, $token] = $this->register(self::BUYER['email']);

        Notification::assertSentTo($user, VerifyEmail::class);
        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertNull($order->fresh()->user_id);
        $this->assertSame(self::EMAIL, $order->fresh()->buyer_email);
        $this->getJson('/api/orders', ['Authorization' => 'Bearer '.$token])->assertOk()
            ->assertJsonMissing(['public_code' => $order->public_code]);
        $this->assertSame(0, AuditLog::query()->where('action', 'order.guest_claimed')->count());
    }

    public function test_verification_claims_the_matching_guest_orders_and_their_tickets(): void
    {
        $order = $this->guestOrder($this->freeType());
        $other = $this->guestOrder($this->freeType(), ['email' => 'other@example.test']);
        [$user, $token] = $this->register(self::BUYER['email']);

        $this->get($this->path($this->verifyUrl($user)))->assertOk()->assertSee('Email verified');

        $claimed = $order->fresh();
        $this->assertSame($user->id, $claimed->user_id);
        $this->assertNull($claimed->buyer_name);
        $this->assertNull($claimed->buyer_email);
        $this->assertNull($claimed->buyer_phone);
        // MISMATCH-013 (PM decision 2026-12-08): the guest phone is preserved on the claimed order —
        // moved to contact_phone (OD-043), so the ticket and the profile still show it.
        $this->assertSame('01712345678', $claimed->contact_phone);
        $this->assertSame('01712345678', OrderContact::of($claimed)->phone);
        $this->assertSame($user->id, Ticket::query()->where('order_id', $order->id)->value('holder_user_id'));
        $this->assertNotNull($user->fresh()->email_verified_at);
        // The claimed order now shows in the account; the other guest's order stays a guest order.
        $this->getJson('/api/orders', ['Authorization' => 'Bearer '.$token])->assertOk()
            ->assertJsonFragment(['public_code' => $order->public_code]);
        $this->getJson('/api/tickets', ['Authorization' => 'Bearer '.$token])->assertOk()
            ->assertJsonFragment(['order_code' => $order->public_code]);
        $this->assertNull($other->fresh()->user_id);
        $this->assertSame('other@example.test', $other->fresh()->buyer_email);
        // The unclaimed guest order is untouched: its phone stays in buyer_phone, contact_phone stays empty.
        $this->assertSame('01712345678', $other->fresh()->buyer_phone);
        $this->assertNull($other->fresh()->contact_phone);
        // One audit row per claimed order, order code only — never the email address.
        $log = AuditLog::query()->where('action', 'order.guest_claimed')->firstOrFail();
        $this->assertSame('success', $log->result);
        $this->assertSame($user->id, $log->actor_user_id);
        $this->assertSame($order->id, $log->resource_id);
        $this->assertSame(['order_code' => $order->public_code], $log->metadata);
        $this->assertStringNotContainsStringIgnoringCase(self::EMAIL, (string) json_encode($log->metadata));
        $this->getJson('/api/auth/me', ['Authorization' => 'Bearer '.$token])->assertOk()
            ->assertJsonPath('data.email_verified_at', $user->fresh()->email_verified_at->toIso8601String());
    }

    public function test_verification_claims_nothing_for_a_different_email(): void
    {
        $order = $this->guestOrder($this->freeType());
        [$user] = $this->register('someone.else@example.test');

        $this->get($this->path($this->verifyUrl($user)))->assertOk();

        $this->assertNull($order->fresh()->user_id);
        $this->assertSame(self::EMAIL, $order->fresh()->buyer_email);
        $this->assertSame(0, AuditLog::query()->where('action', 'order.guest_claimed')->count());
    }

    public function test_verifying_twice_claims_nothing_twice(): void
    {
        $order = $this->guestOrder($this->freeType());
        [$user] = $this->register(self::BUYER['email']);

        $this->get($this->path($this->verifyUrl($user)))->assertOk()->assertSee('Email verified');
        $this->get($this->path($this->verifyUrl($user)))->assertOk()->assertSee('already verified');

        $this->assertSame($user->id, $order->fresh()->user_id);
        $this->assertSame(1, AuditLog::query()->where('action', 'order.guest_claimed')->count());
    }

    public function test_guest_lookup_keeps_working_for_unclaimed_orders_and_stops_for_claimed_ones(): void
    {
        $claimed = $this->guestOrder($this->freeType());
        $stillGuest = $this->guestOrder($this->freeType(), ['email' => 'other@example.test']);
        [$user] = $this->register(self::BUYER['email']);
        $this->get($this->path($this->verifyUrl($user)))->assertOk();

        // A claimed order answers 404 on the guest lookup, exactly like any account order.
        $this->postJson('/api/guest/orders/lookup', ['public_code' => $claimed->public_code, 'email' => self::EMAIL])
            ->assertNotFound();
        // An unclaimed order still answers through code + email.
        $this->postJson('/api/guest/orders/lookup', ['public_code' => $stillGuest->public_code, 'email' => 'other@example.test'])
            ->assertOk()->assertJsonPath('data.public_code', $stillGuest->public_code);
    }

    public function test_resend_sends_again_until_verified_then_reports_already_verified(): void
    {
        Notification::fake();
        // Refresh so the model carries every column: a factory model has no email_verified_at attribute
        // until it is re-read, and strict mode throws on the missing attribute (a guard-loaded user in
        // production always has the full row).
        $user = User::factory()->create(['email' => self::EMAIL]);
        $user->refresh();

        $this->actingAs($user, 'sanctum')->postJson('/api/auth/email/verification-notification')
            ->assertOk()->assertJson(['message' => 'Verification link sent.']);
        Notification::assertSentTimes(VerifyEmail::class, 1);

        $this->get($this->path($this->verifyUrl($user)))->assertOk();

        // Re-fetch: the in-memory model is still unverified, while a real request loads the user fresh.
        $this->actingAs($user->fresh(), 'sanctum')->postJson('/api/auth/email/verification-notification')
            ->assertOk()->assertJson(['message' => 'Email already verified.']);
        Notification::assertSentTimes(VerifyEmail::class, 1);
    }

    public function test_a_wrong_hash_is_rejected(): void
    {
        $order = $this->guestOrder($this->freeType());
        [$user] = $this->register(self::BUYER['email']);

        $this->get($this->path($this->verifyUrl($user, str_repeat('0', 40))))->assertForbidden();

        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertNull($order->fresh()->user_id);
    }
}
