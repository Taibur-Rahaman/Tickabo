<?php

namespace Tests\Feature\Orders;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Tickets\Mail\TicketsIssuedMail;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Services\CredentialService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Support\PdfReader;
use Tests\Support\QrImageReader;
use Tests\TestCase;

/**
 * Task 28 (OD-035): guest checkout on the simulated driver. Buy without an account, get the tickets by email,
 * find them again with order code + email. The fake-driver walkthrough is in Payments\GuestFakePayStationTest.
 */
class GuestCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const BUYER = ['name' => 'Rahim Uddin', 'phone' => '+880 1712-345678', 'email' => 'Rahim.Uddin@Example.test'];
    private const EMAIL = 'rahim.uddin@example.test'; // as stored: trimmed, lower-cased
    private const PHONE = '01712345678';              // as stored: normalized

    /** @var list<string> every log line written during the test, message + JSON context */
    private array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['events']->listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logs[] = $e->message.' '.json_encode($e->context);
        });
    }

    // ---------------------------------------------------------------- helpers

    private function guestOrder(TicketType|array $types, int $qty = 1, array $buyer = [], array $headers = [], array $extra = []): TestResponse
    {
        $items = is_array($types) ? $types : [['ticket_type_id' => $types->id, 'quantity' => $qty]];

        return $this->postJson('/api/guest/orders', ['items' => $items, 'buyer' => $buyer + self::BUYER] + $extra, $headers);
    }

    private function freeType(Event $event, int $maxPerOrder = 4, int $total = 50): TicketType
    {
        return TicketType::create([
            'event_id' => $event->id, 'name' => 'Guest list', 'price_minor' => 0, 'is_complimentary' => true, 'currency' => 'BDT',
            'total_quantity' => $total, 'max_per_order' => $maxPerOrder, 'status' => 'on_sale',
        ]);
    }

    private function orderOf(TestResponse $res): Order
    {
        return Order::query()->where('public_code', $res->json('data.public_code'))->firstOrFail();
    }

    private function lookup(string $code, string $email): TestResponse
    {
        return $this->postJson('/api/guest/orders/lookup', ['public_code' => $code, 'email' => $email]);
    }

    /** The path part of a signed URL, as the test client needs it. */
    private function path(string $url): string
    {
        return (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
    }

    private function nothingWritten(TicketType ...$types): void
    {
        $this->assertSame(0, Order::query()->count());
        foreach ($types as $type) {
            $type->refresh();
            $this->assertSame([0, 0], [$type->reserved_quantity, $type->sold_quantity]);
        }
    }

    /** Makes the default mailer throw on every send, the way an unreachable SMTP server does (as in the Task 10 tests). */
    private function useBrokenMailer(): void
    {
        Mail::extend('tickabo-broken', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                $to = $message->getEnvelope()->getRecipients()[0]->getAddress();
                throw new TransportException("Expected response code \"250\" but got \"550\": mailbox <{$to}> unavailable.");
            }

            public function __toString(): string
            {
                return 'tickabo-broken://';
            }
        });
        config(['mail.mailers.broken' => ['transport' => 'tickabo-broken'], 'mail.default' => 'broken']);
    }

    /** The buyer's contact details must never reach a log line or the audit trail. */
    private function assertNoBuyerDataInLogsOrAudit(): void
    {
        $audit = (string) DB::table('audit_logs')->get()->toJson();
        foreach ([self::EMAIL, self::BUYER['email'], self::PHONE, '1712-345678', 'Rahim Uddin'] as $value) {
            $this->assertStringNotContainsStringIgnoringCase($value, $audit, 'buyer data in the audit trail');
            foreach ($this->logs as $line) {
                $this->assertStringNotContainsStringIgnoringCase($value, $line, 'buyer data in a log line');
            }
        }
    }

    // ---------------------------------------------------------------- the order

    public function test_guest_order_is_stored_without_an_account_and_answers_like_an_account_order(): void
    {
        [, , $type] = $this->publishedEvent(); // ৳500
        $res = $this->guestOrder($type, 2)->assertCreated()
            ->assertJsonPath('data.status', Order::STATUS_PENDING_PAYMENT)
            ->assertJsonPath('data.total_minor', 100000)
            ->assertJsonPath('data.payment.provider', 'simulated')
            ->assertJsonPath('data.payment.status', 'pending');

        $order = $this->orderOf($res);
        $this->assertNull($order->user_id);
        $this->assertTrue($order->isGuest());
        $this->assertSame(['Rahim Uddin', self::EMAIL, self::PHONE], [$order->buyer_name, $order->buyer_email, $order->buyer_phone]);
        $this->assertSame([2, 0], [$type->fresh()->reserved_quantity, $type->fresh()->sold_quantity]);
        $this->assertSame(0, User::query()->count(), 'no account is created for a guest');
        // Brief F point 21: order-created is no longer written to the audit log at all.
        $this->assertDatabaseMissing('audit_logs', ['action' => 'order.created', 'actor_user_id' => null, 'resource_id' => $order->id]);

        // Same body as POST /api/orders: the account endpoint answers with exactly these keys.
        $account = $this->actingAs($this->user(Role::CUSTOMER), 'sanctum')
            ->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]]])->assertCreated();
        // Brief J: plus the guest-only checkout token and post-purchase page (an account order has neither).
        $this->assertSame(array_keys($account->json('data')), array_values(array_diff(array_keys($res->json('data')), ['checkout_token', 'complete_url'])));
        $this->assertIsString($res->json('data.checkout_token'));
        $this->assertSame(url('/orders/'.$order->public_code.'/complete'), $res->json('data.complete_url'));
        $this->assertSame(array_keys($account->json('data.payment')), array_keys($res->json('data.payment')));
        // The response never echoes the buyer's contact details back.
        $this->assertStringNotContainsStringIgnoringCase('rahim', $res->getContent());
        $this->assertNoBuyerDataInLogsOrAudit();
    }

    public function test_account_checkout_is_unchanged_and_the_database_keeps_the_two_kinds_of_order_apart(): void
    {
        [, , $type] = $this->publishedEvent();
        $customer = $this->user(Role::CUSTOMER);
        $res = $this->actingAs($customer, 'sanctum')->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]]])
            ->assertCreated()
            ->assertJsonStructure(['data' => ['public_code', 'status', 'total_minor', 'currency', 'payment' => ['provider', 'reference', 'status', 'redirect_url'], 'created_at']]);
        $this->assertSame(['public_code', 'status', 'total_minor', 'currency', 'payment', 'pdf_url', 'created_at'], array_keys($res->json('data')));

        $order = $this->orderOf($res);
        $this->assertSame($customer->id, $order->user_id);
        $this->assertFalse($order->isGuest());
        $this->assertSame([null, null, null], [$order->buyer_name, $order->buyer_email, $order->buyer_phone]);

        // chk_orders_buyer: an order is an account's or a guest's, never both and never neither.
        foreach ([['buyer_email' => 'x@example.test'], ['user_id' => null]] as $bad) {
            try {
                DB::table('orders')->where('id', $order->id)->update($bad);
                $this->fail('The database accepted an order that is neither an account order nor a guest order.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_paid_guest_order_issues_tickets_emails_the_buyer_once_and_lookup_returns_them(): void
    {
        Mail::fake();
        [, , $type] = $this->publishedEvent();
        $order = $this->orderOf($this->guestOrder($type, 2)->assertCreated());

        // Before payment: the buyer can already find the order; there is nothing to download yet.
        $this->lookup($order->public_code, self::EMAIL)->assertOk()
            ->assertJsonPath('data.status', Order::STATUS_PENDING_PAYMENT)->assertJsonPath('data.tickets', [])
            ->assertJsonPath('data.pdf_links_expire_at', null);
        Mail::assertNothingSent();

        $this->payCallback($order)->assertOk()->assertJson(['outcome' => 'paid']);
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $tickets = Ticket::query()->where('order_id', $order->id)->orderBy('sequence')->get();
        $this->assertCount(2, $tickets);
        foreach ($tickets as $t) {
            $this->assertNull($t->holder_user_id);
            $this->assertSame([Ticket::STATUS_ISSUED, Ticket::EMAIL_SENT], [$t->status, $t->email_status]);
        }
        $this->assertSame([0, 2], [$type->fresh()->reserved_quantity, $type->fresh()->sold_quantity]);

        // One email, to buyer_email only, with every ticket, the PDF, and the guest lookup link (order code only).
        Mail::assertSentCount(1);
        /** @var TicketsIssuedMail $mail */
        $mail = Mail::sent(TicketsIssuedMail::class)->first();
        $this->assertTrue($mail->hasTo(self::EMAIL));
        $this->assertCount(1, $mail->to);
        $this->assertSame([[], []], [$mail->cc, $mail->bcc]);
        $this->assertSame($tickets->pluck('public_code')->all(), $mail->ticketCodes());
        $this->assertTrue($mail->hasEntryPassPdf());
        $this->assertTrue($mail->guest);
        $html = $mail->render();
        // Brief J: no verify-to-download link; the tickets are the attached PDFs.
        $this->assertStringNotContainsString('/tickets/lookup', $html);
        $this->assertStringNotContainsString('/account/tickets', $html);
        $this->assertStringContainsString('Keep this email: it holds your tickets.', $html);
        $this->assertStringNotContainsString('sign in', strtolower($html));
        preg_match_all('/href\s*=\s*"([^"]*)"/i', $html, $links);
        foreach ($links[1] as $link) {
            $this->assertStringNotContainsStringIgnoringCase('rahim', $link, 'the buyer email is never in a URL');
        }
        // The PDF names the buyer as holder (there is no account to take a name from).
        $this->assertCount(2, $mail->ticketPdfs, 'one PDF per ticket');
        foreach ($mail->ticketPdfs as $pdf) {
            $pages = (new PdfReader($pdf))->pages();
            $this->assertCount(1, $pages);
            $this->assertStringContainsString('Rahim Uddin', $pages[0]['text']);
        }

        // A duplicate callback sends nothing more.
        $this->payCallback($order)->assertJson(['outcome' => 'duplicate']);
        Mail::assertSentCount(1);

        // Lookup: tickets listed by public code with a PDF link each; never a QR credential.
        $found = $this->lookup($order->public_code, '  RAHIM.UDDIN@example.TEST ')->assertOk()
            ->assertJsonPath('data.public_code', $order->public_code)->assertJsonPath('data.status', Order::STATUS_PAID)
            ->assertJsonPath('data.event.title', 'Dhaka Live')->assertJsonCount(2, 'data.tickets')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame($tickets->pluck('public_code')->all(), array_column($found->json('data.tickets'), 'public_code'));
        $this->assertSame(['public_code', 'ticket_type', 'status', 'pdf_url'], array_keys($found->json('data.tickets.0')));
        $this->assertNotNull($found->json('data.pdf_links_expire_at'));
        foreach ($tickets as $t) {
            $credential = app(CredentialService::class)->reveal($t);
            $this->assertNotEmpty($credential);
            $this->assertStringNotContainsString($credential, $found->getContent(), 'the lookup never reveals a QR credential');
        }
        $this->assertStringNotContainsStringIgnoringCase('rahim', $found->getContent(), 'the lookup does not echo the buyer back');

        // After order + payment + email + lookup there is still no account, and so no password anywhere.
        $this->assertSame(0, User::query()->count());
        $this->assertDatabaseMissing('users', ['email' => self::EMAIL]);
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        $this->assertNoBuyerDataInLogsOrAudit();
    }

    public function test_zero_total_guest_order_touches_no_payment_driver_and_is_issued_and_emailed_at_once(): void
    {
        Mail::fake();
        [$event] = $this->publishedEvent();
        $free = $this->freeType($event);
        // A driver that cannot work: a free order must never reach it.
        config(['tickabo.payments.driver' => 'does-not-exist']);
        $this->app->forgetInstance(\App\Modules\Orders\Payments\PaymentGatewayManager::class);

        $res = $this->guestOrder($free, 2)->assertCreated()
            ->assertJsonPath('data.status', Order::STATUS_PAID)->assertJsonPath('data.total_minor', 0)->assertJsonPath('data.payment', null);
        $order = $this->orderOf($res);
        $this->assertSame(0, Payment::query()->count());
        $this->assertSame(2, Ticket::query()->where('order_id', $order->id)->whereNull('holder_user_id')->count());
        $this->assertSame([0, 2], [$free->fresh()->reserved_quantity, $free->fresh()->sold_quantity]);
        Mail::assertSentCount(1);
        Mail::assertSent(TicketsIssuedMail::class, fn (TicketsIssuedMail $m) => $m->hasTo(self::EMAIL) && count($m->ticketCodes()) === 2 && $m->hasEntryPassPdf());
        $this->lookup($order->public_code, self::EMAIL)->assertOk()->assertJsonCount(2, 'data.tickets');
        $this->assertSame(0, User::query()->count());
    }

    // ---------------------------------------------------------------- idempotency (Task 18 mechanism, per buyer email per event)

    public function test_same_key_same_email_same_event_returns_the_original_order_and_issues_once(): void
    {
        Mail::fake();
        [$event] = $this->publishedEvent();
        $free = $this->freeType($event);
        $key = ['Idempotency-Key' => 'tap-0001'];

        $first = $this->guestOrder($free, 2, [], $key)->assertCreated();
        $this->assertNull($first->headers->get('Idempotent-Replayed'));
        // Same buyer, written differently (case, spacing, phone format): still the same buyer email.
        $again = $this->guestOrder($free, 2, ['email' => ' RAHIM.uddin@EXAMPLE.test', 'phone' => '01712345678'], $key)->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->json('data'), $again->json('data'));

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(2, Ticket::query()->count());
        $this->assertSame([0, 2], [$free->fresh()->reserved_quantity, $free->fresh()->sold_quantity]);
        Mail::assertSentCount(1);
        $this->assertSame(1, DB::table('order_idempotency_keys')->count());
        $row = DB::table('order_idempotency_keys')->first();
        $this->assertNull($row->user_id);
        $this->assertSame(64, strlen($row->guest_scope));
        $this->assertStringNotContainsStringIgnoringCase('rahim', json_encode($row), 'only hashes are stored');
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.replayed', 'actor_user_id' => null]);

        // Same key with different lines is refused, as for accounts.
        $this->guestOrder($free, 1, [], $key)->assertStatus(422)->assertJsonValidationErrors('idempotency_key');
        $this->assertSame(1, Order::query()->count());
        $this->assertNoBuyerDataInLogsOrAudit();
    }

    public function test_a_different_key_a_different_email_or_a_different_event_is_a_separate_order(): void
    {
        [$event, , $type] = $this->publishedEvent();
        [, , $otherType] = $this->publishedEvent();
        $key = ['Idempotency-Key' => 'shared-key'];

        $a = $this->guestOrder($type, 1, [], $key)->assertCreated()->json('data.public_code');
        $b = $this->guestOrder($type, 1, [], ['Idempotency-Key' => 'another-key'])->assertCreated()->json('data.public_code');
        $c = $this->guestOrder($type, 1, ['email' => 'karim@example.test'], $key)->assertCreated()->json('data.public_code');
        $d = $this->guestOrder($otherType, 1, [], $key)->assertCreated()->json('data.public_code');
        $e = $this->guestOrder($type, 1)->assertCreated()->json('data.public_code'); // no key: always a new order

        $this->assertCount(5, array_unique([$a, $b, $c, $d, $e]));
        $this->assertSame(5, Order::query()->count());
        $this->assertSame(4, $type->fresh()->reserved_quantity);
        $this->assertSame(1, $otherType->fresh()->reserved_quantity);
        $this->assertSame(4, DB::table('order_idempotency_keys')->count());

        // An account using the same key (and even the same email) never collides with the guest's key.
        $customer = User::factory()->create(['email' => self::EMAIL]);
        \App\Modules\Identity\Models\UserRoleAssignment::create(['user_id' => $customer->id, 'role_id' => Role::idFor(Role::CUSTOMER)]);
        $f = $this->actingAs($customer, 'sanctum')->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]]], $key)
            ->assertCreated()->json('data.public_code');
        $this->assertNotContains($f, [$a, $b, $c, $d, $e]);
        $this->assertSame($event->id, Order::query()->where('public_code', $f)->value('event_id'));
    }

    public function test_a_failed_attempt_leaves_its_key_free_and_an_expired_key_creates_a_new_order(): void
    {
        [$event] = $this->publishedEvent();
        $free = $this->freeType($event, maxPerOrder: 2, total: 2);
        $key = ['Idempotency-Key' => 'retry-me'];

        TicketType::query()->whereKey($free->id)->update(['status' => TicketType::STATUS_INACTIVE]);
        $this->guestOrder($free, 1, [], $key)->assertStatus(422);
        $this->assertSame(0, DB::table('order_idempotency_keys')->count());

        TicketType::query()->whereKey($free->id)->update(['status' => TicketType::STATUS_ON_SALE]);
        $first = $this->guestOrder($free, 1, [], $key)->assertCreated()->json('data.public_code');

        $this->travel((int) config('tickabo.orders.idempotency_key_ttl_hours') + 1)->hours();
        $second = $this->guestOrder($free, 1, [], $key)->assertCreated();
        $this->assertNull($second->headers->get('Idempotent-Replayed'));
        $this->assertNotSame($first, $second->json('data.public_code'));
        $this->assertSame(1, DB::table('order_idempotency_keys')->count());
    }

    public function test_invalid_idempotency_key_is_refused_before_anything_is_written(): void
    {
        [, , $type] = $this->publishedEvent();
        $this->guestOrder($type, 1, [], ['Idempotency-Key' => str_repeat('k', 256)])->assertStatus(422)->assertJsonValidationErrors('idempotency_key');
        $this->nothingWritten($type);
    }

    public function test_complimentary_cap_applies_per_buyer_email(): void
    {
        [$event] = $this->publishedEvent();
        $free = $this->freeType($event, maxPerOrder: 3);

        $this->guestOrder($free, 2)->assertCreated();
        $this->guestOrder($free, 2)->assertStatus(422)->assertJsonValidationErrors('items')->assertJsonPath('limit', 3)->assertJsonPath('held', 2);
        $this->guestOrder($free, 1, ['email' => 'RAHIM.UDDIN@example.test'])->assertCreated(); // same buyer: 3 of 3
        $this->guestOrder($free, 1)->assertStatus(422);
        $this->assertSame(3, $free->fresh()->sold_quantity);
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.complimentary_limit_reached', 'result' => 'denied', 'actor_user_id' => null]);

        // Another buyer email has its own allowance; an account with the same email has its own too.
        $this->guestOrder($free, 3, ['email' => 'karim@example.test'])->assertCreated();
        $customer = User::factory()->create(['email' => self::EMAIL]);
        \App\Modules\Identity\Models\UserRoleAssignment::create(['user_id' => $customer->id, 'role_id' => Role::idFor(Role::CUSTOMER)]);
        $this->actingAs($customer, 'sanctum')->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $free->id, 'quantity' => 3]]])->assertCreated();
        $this->assertSame(9, $free->fresh()->sold_quantity);
        $this->assertNoBuyerDataInLogsOrAudit();
    }

    // ---------------------------------------------------------------- validation

    public function test_missing_or_invalid_buyer_details_are_refused_and_nothing_moves(): void
    {
        [, , $type] = $this->publishedEvent();
        $cases = [
            'buyer.name' => [['name' => ''], ['name' => 'R'], ['name' => str_repeat('n', 101)], ['name' => ['x']]],
            'buyer.email' => [['email' => ''], ['email' => ['a@example.test']], ['email' => 'not-an-email'], ['email' => 'a@b@c'], ['email' => str_repeat('a', 250).'@example.test']],
            'buyer.phone' => [['phone' => ''], ['phone' => '12345'], ['phone' => '01212345678'], ['phone' => '+8801712345'], ['phone' => 'phone number']],
        ];
        foreach ($cases as $field => $values) {
            foreach ($values as $over) {
                $this->guestOrder($type, 1, $over)->assertStatus(422)->assertJsonValidationErrors($field);
            }
        }
        $this->postJson('/api/guest/orders', ['items' => [['ticket_type_id' => $type->id, 'quantity' => 1]]])
            ->assertStatus(422)->assertJsonValidationErrors('buyer');
        $this->postJson('/api/guest/orders', ['buyer' => self::BUYER])->assertStatus(422)->assertJsonValidationErrors('items');
        $this->nothingWritten($type);
        $this->assertSame(0, User::query()->count());
    }

    public function test_order_rules_are_the_same_as_for_accounts(): void
    {
        [$event, , $type] = $this->publishedEvent();
        [, , $elsewhere] = $this->publishedEvent();
        TicketType::query()->whereKey($type->id)->update(['max_per_order' => 4]);

        // More than max_per_order, and more than the per-request ceiling.
        $this->guestOrder($type, 5)->assertStatus(422)->assertJsonValidationErrors('items');
        $this->guestOrder($type, (int) config('tickabo.orders.max_items_per_order') + 1)->assertStatus(422);
        $this->guestOrder($type, 0)->assertStatus(422);
        // Lines from two events.
        $this->guestOrder([['ticket_type_id' => $type->id, 'quantity' => 1], ['ticket_type_id' => $elsewhere->id, 'quantity' => 1]])
            ->assertStatus(422)->assertJsonValidationErrors('items');
        // Unknown ticket type.
        $this->guestOrder([['ticket_type_id' => (string) \Illuminate\Support\Str::uuid(), 'quantity' => 1]])->assertStatus(422);

        // A ticket type that is not on sale: paused, not started yet, already closed.
        $paused = TicketType::create(['event_id' => $event->id, 'name' => 'Paused', 'price_minor' => 10000, 'total_quantity' => 5, 'status' => TicketType::STATUS_INACTIVE]);
        $later = TicketType::create(['event_id' => $event->id, 'name' => 'Later', 'price_minor' => 10000, 'total_quantity' => 5, 'sale_starts_at' => now()->addDay()]);
        $closed = TicketType::create(['event_id' => $event->id, 'name' => 'Closed', 'price_minor' => 10000, 'total_quantity' => 5, 'sale_ends_at' => now()->subMinute()]);
        foreach ([$paused, $later, $closed] as $off) {
            $this->guestOrder($off)->assertStatus(422)->assertJsonValidationErrors('items');
        }
        $this->nothingWritten($type, $elsewhere, $paused, $later, $closed);

        // Sold out: 409 with what is left, as for accounts.
        TicketType::query()->whereKey($type->id)->update(['total_quantity' => 1]);
        $this->guestOrder($type, 2)->assertStatus(409)->assertJsonPath('available', 1);
        $this->nothingWritten($type);
    }

    public function test_unpublished_cancelled_and_past_events_are_refused(): void
    {
        $org = $this->organizer();
        $make = function (string $status, $starts, $ends) use ($org): TicketType {
            $event = Event::create(['organizer_id' => $org->id, 'title' => 'E '.$status, 'venue' => 'V', 'timezone' => 'Asia/Dhaka', 'starts_at' => $starts, 'ends_at' => $ends, 'status' => $status]);

            return TicketType::create(['event_id' => $event->id, 'name' => 'General', 'price_minor' => 50000, 'total_quantity' => 10]);
        };
        $draft = $make(Event::STATUS_DRAFT, now()->addDays(3), now()->addDays(3)->addHours(2));
        $cancelled = $make(Event::STATUS_CANCELLED, now()->addDays(3), now()->addDays(3)->addHours(2));
        $ended = $make(Event::STATUS_PUBLISHED, now()->subDays(2), now()->subDays(2)->addHours(3));
        $startedNoEnd = $make(Event::STATUS_PUBLISHED, now()->subHour(), null);
        foreach ([$draft, $cancelled, $ended, $startedNoEnd] as $type) {
            $this->guestOrder($type)->assertStatus(422)->assertJsonValidationErrors('items');
        }
        $this->nothingWritten($draft, $cancelled, $ended, $startedNoEnd);

        // An event in progress still sells (door sales).
        $running = $make(Event::STATUS_PUBLISHED, now()->subHour(), now()->addHours(2));
        $this->guestOrder($running)->assertCreated();
    }

    // ---------------------------------------------------------------- lookup + signed PDF

    public function test_lookup_answers_the_same_404_for_a_wrong_email_an_unknown_code_and_an_account_order(): void
    {
        [, , $type] = $this->publishedEvent();
        $guest = $this->orderOf($this->guestOrder($type)->assertCreated());
        $owner = $this->user(Role::CUSTOMER);
        $accountOrder = $this->order($owner, $type);

        $wrongEmail = $this->lookup($guest->public_code, 'someone.else@example.test')->assertNotFound();
        $unknown = $this->lookup('OR-ZZZZZZZZZZ', self::EMAIL)->assertNotFound();
        $malformed = $this->lookup("' OR 1=1 --", self::EMAIL)->assertNotFound();
        $account = $this->lookup($accountOrder->public_code, $owner->email)->assertNotFound(); // accounts use their account
        foreach ([$unknown, $malformed, $account] as $res) {
            $this->assertSame($wrongEmail->getContent(), $res->getContent(), 'the 404 must not say which part was wrong');
        }
        $this->assertSame(['message'], array_keys($wrongEmail->json()));

        // Missing or malformed input is a plain validation error; the email only ever travels in the body.
        $this->postJson('/api/guest/orders/lookup', ['public_code' => $guest->public_code])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->postJson('/api/guest/orders/lookup', ['email' => self::EMAIL])->assertStatus(422)->assertJsonValidationErrors('public_code');
        $this->postJson('/api/guest/orders/lookup', ['public_code' => [$guest->public_code], 'email' => [self::EMAIL]])->assertStatus(422);
        $this->getJson('/api/guest/orders/lookup?public_code='.$guest->public_code.'&email='.self::EMAIL)->assertStatus(405);

        $this->assertSame(4, DB::table('audit_logs')->where('action', 'guest.order_lookup')->where('result', 'failure')->count());
        $this->assertNoBuyerDataInLogsOrAudit();
    }

    public function test_lookup_is_rate_limited_per_order_code(): void
    {
        config(['cache.default' => 'array']);
        [, , $type] = $this->publishedEvent();
        $order = $this->orderOf($this->guestOrder($type)->assertCreated());
        $limit = (int) config('tickabo.rate_limits.guest_lookup_per_minute');
        for ($i = 0; $i < $limit; $i++) {
            $this->lookup($order->public_code, "guess{$i}@example.test")->assertNotFound();
        }
        $this->lookup($order->public_code, self::EMAIL)->assertStatus(429)->assertJsonStructure(['message', 'retry_after']);
    }

    public function test_signed_pdf_link_downloads_the_guest_ticket_and_expires(): void
    {
        Mail::fake();
        [$event] = $this->publishedEvent();
        $free = $this->freeType($event);
        $order = $this->orderOf($this->guestOrder($free, 2)->assertCreated());
        $tickets = Ticket::query()->where('order_id', $order->id)->orderBy('sequence')->get();
        $links = array_column($this->lookup($order->public_code, self::EMAIL)->assertOk()->json('data.tickets'), 'pdf_url', 'public_code');
        $this->assertCount(2, $links);

        foreach ($tickets as $t) {
            $url = $links[$t->public_code];
            $this->assertStringContainsString('/api/guest/tickets/'.$t->public_code.'/pdf?', $url);
            $this->assertStringNotContainsStringIgnoringCase('rahim', $url);
            $res = $this->get($this->path($url))->assertOk()
                ->assertHeader('Content-Type', 'application/pdf')->assertHeader('Cache-Control', 'no-store, private');
            $this->assertStringContainsString('tickabo-ticket-'.$t->public_code.'.pdf', (string) $res->headers->get('Content-Disposition'));
            // The Task 19 pass: one page for this ticket, its code, the buyer as holder, and the real QR.
            $pages = (new PdfReader($res->getContent()))->pages();
            $this->assertCount(1, $pages);
            $this->assertStringContainsString($t->public_code, $pages[0]['text']);
            $this->assertStringContainsString('Rahim Uddin', $pages[0]['text']);
            $this->assertStringContainsString(self::PHONE, $pages[0]['text']);
            $this->assertSame(app(CredentialService::class)->reveal($t), QrImageReader::decode(PdfReader::imageAsPng($pages[0]['images'][0])));
        }

        // The signature covers the ticket and the expiry: neither can be changed.
        [$one, $two] = [$tickets[0]->public_code, $tickets[1]->public_code];
        $this->getJson(str_replace($one, $two, $this->path($links[$one])))->assertStatus(403);
        $this->getJson(preg_replace('/expires=\d+/', 'expires='.now()->addYear()->timestamp, $this->path($links[$one])))->assertStatus(403);
        $this->getJson('/api/guest/tickets/'.$one.'/pdf')->assertStatus(403);
        $this->getJson($this->path($links[$one]).'0')->assertStatus(403);

        // Each successful lookup hands out a fresh link; an old one stops working when it expires.
        $ttl = (int) config('tickabo.tickets.guest_pdf_link_ttl_hours');
        $this->assertSame(24, $ttl);
        $this->travel($ttl - 1)->hours();
        $this->get($this->path($links[$one]))->assertOk();
        $fresh = $this->lookup($order->public_code, self::EMAIL)->json('data.tickets.0.pdf_url');
        $this->assertNotSame($links[$one], $fresh);
        $this->travel(2)->hours();
        $this->getJson($this->path($links[$one]))->assertStatus(403)->assertJsonStructure(['message']);
        $this->get($this->path($fresh))->assertOk();
    }

    public function test_signed_pdf_never_serves_an_account_ticket_or_a_ticket_that_cannot_be_used(): void
    {
        Mail::fake();
        [$event, , $type] = $this->publishedEvent();
        $free = $this->freeType($event);
        $sign = fn (string $code) => \Illuminate\Support\Facades\URL::temporarySignedRoute('guest.tickets.pdf', now()->addHour(), ['code' => $code], absolute: false);

        // Even a correctly signed URL cannot open an account's ticket: Task 19's download stays owner-only.
        $owner = $this->user(Role::CUSTOMER);
        [$accountTicket] = $this->paidTicket($type, $owner);
        $this->getJson($sign($accountTicket->public_code))->assertNotFound();
        $this->getJson($sign('TK-ZZZZZZZZZZ'))->assertNotFound();
        $this->getJson($sign('not-a-code'))->assertNotFound();

        // A guest ticket that was consumed or refunded has no pass any more, and the lookup offers no link for it.
        $order = $this->orderOf($this->guestOrder($free, 2)->assertCreated());
        [$used, $kept] = Ticket::query()->where('order_id', $order->id)->orderBy('sequence')->get()->all();
        DB::table('tickets')->where('id', $used->id)->update(['status' => 'consumed', 'consumed_at' => now()]);
        $this->getJson($sign($used->public_code))->assertStatus(422);
        $this->get($sign($kept->public_code))->assertOk();
        $rows = array_column($this->lookup($order->public_code, self::EMAIL)->json('data.tickets'), null, 'public_code');
        $this->assertNull($rows[$used->public_code]['pdf_url']);
        $this->assertNotNull($rows[$kept->public_code]['pdf_url']);

        DB::table('orders')->where('id', $order->id)->update(['status' => Order::STATUS_REFUNDED]);
        $this->getJson($sign($kept->public_code))->assertStatus(422);
        $this->lookup($order->public_code, self::EMAIL)->assertOk()->assertJsonPath('data.pdf_links_expire_at', null);
    }

    // ---------------------------------------------------------------- email

    public function test_mail_failure_never_loses_a_guest_ticket_and_the_resend_command_delivers_it(): void
    {
        $this->useBrokenMailer();
        [, , $type] = $this->publishedEvent();
        $order = $this->orderOf($this->guestOrder($type, 2)->assertCreated());

        $this->payCallback($order)->assertOk()->assertJson(['outcome' => 'paid']); // must not fail
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $tickets = Ticket::query()->where('order_id', $order->id)->get();
        $this->assertCount(2, $tickets);
        foreach ($tickets as $t) {
            $this->assertSame([Ticket::STATUS_ISSUED, Ticket::EMAIL_FAILED, null], [$t->status, $t->email_status, $t->email_sent_at]);
        }
        $this->assertDatabaseHas('audit_logs', ['action' => 'tickets.email_failed', 'resource_id' => $order->id]);
        $this->assertCount(1, array_filter($this->logs, fn ($l) => str_contains($l, 'Ticket email could not be sent')));
        // The lookup is the fallback: the tickets are there although the email never left.
        $this->lookup($order->public_code, self::EMAIL)->assertOk()->assertJsonCount(2, 'data.tickets');
        $this->assertNoBuyerDataInLogsOrAudit();

        // Visible to the resend command, which sends to buyer_email, once.
        Mail::fake();
        $this->artisan('tickabo:resend-ticket-email', ['--all-failed' => true])->expectsOutput('Done. sent=1')->assertSuccessful();
        Mail::assertSentCount(1);
        Mail::assertSent(TicketsIssuedMail::class, fn (TicketsIssuedMail $m) => $m->hasTo(self::EMAIL) && count($m->ticketCodes()) === 2 && $m->hasEntryPassPdf());
        $this->assertSame(2, Ticket::query()->where('order_id', $order->id)->where('email_status', Ticket::EMAIL_SENT)->count());
        $this->artisan('tickabo:resend-ticket-email', ['order' => $order->public_code])->expectsOutput("{$order->public_code}: nothing_to_send")->assertSuccessful();
        Mail::assertSentCount(1);
        $this->assertSame(0, User::query()->count());
    }

    public function test_zero_total_guest_order_with_failing_mail_is_still_paid_and_issued(): void
    {
        $this->useBrokenMailer();
        [$event] = $this->publishedEvent();
        $order = $this->orderOf($this->guestOrder($this->freeType($event))->assertCreated()->assertJsonPath('data.status', Order::STATUS_PAID));
        $this->assertSame(Ticket::EMAIL_FAILED, Ticket::query()->where('order_id', $order->id)->sole()->email_status);
    }

    // ---------------------------------------------------------------- everyone else's view

    public function test_a_guest_order_is_invisible_to_every_account_but_listed_for_its_organizer(): void
    {
        Mail::fake();
        $org = $this->organizer();
        [$event, , $type] = $this->publishedEvent($org);
        $guest = $this->orderOf($this->guestOrder($type)->assertCreated());
        $this->payCallback($guest)->assertOk();
        $ticket = Ticket::query()->where('order_id', $guest->id)->sole();

        // Any signed-in customer: not in their lists, 404 on every owner-only route (Task 19's PDF included).
        $customer = $this->user(Role::CUSTOMER);
        $this->actingAs($customer, 'sanctum');
        $this->getJson('/api/orders')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/tickets')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/orders/'.$guest->public_code)->assertNotFound();
        $this->postJson('/api/orders/'.$guest->public_code.'/cancel')->assertNotFound();
        $this->get('/api/orders/'.$guest->public_code.'/tickets.pdf')->assertNotFound();
        $this->getJson('/api/tickets/'.$ticket->public_code)->assertNotFound();
        $this->getJson('/api/payments/return/'.$guest->public_code)->assertNotFound();

        // The organizer still sees the order and its ticket, with the buyer's name and email where an account's would be.
        $this->app['auth']->forgetGuards();
        $organizer = $this->user(Role::ORGANIZER, $org->id);
        $orders = $this->actingAs($organizer, 'sanctum')->getJson('/api/organizer/orders?event='.$event->id)->assertOk();
        $this->assertSame([['name' => 'Rahim Uddin', 'email' => self::EMAIL]], array_column($orders->json('data'), 'customer'));
        $this->assertStringNotContainsString(self::PHONE, $orders->getContent(), 'the phone is not exposed to the organizer');
        $this->getJson('/api/organizer/events/'.$event->id.'/tickets')->assertOk()
            ->assertJsonPath('data.0.code', $ticket->public_code)->assertJsonPath('data.0.holder.name', 'Rahim Uddin');
    }

    public function test_a_guest_ticket_scans_like_any_other_first_scan_wins(): void
    {
        Mail::fake();
        $org = $this->organizer();
        [$event, $gateA, $type, $gateB] = $this->publishedEvent($org);
        $order = $this->orderOf($this->guestOrder($type)->assertCreated());
        $this->payCallback($order)->assertOk();
        $ticket = Ticket::query()->where('order_id', $order->id)->sole();
        $credential = app(CredentialService::class)->reveal($ticket); // what the email and the PDF carry

        $staff = $this->user(Role::STAFF, $org->id);
        $deviceA = $this->device(organizerId: $org->id);
        $deviceB = $this->device(organizerId: $org->id);
        $this->assign($staff, $event, $gateA, $deviceA['device']);
        $this->assign($staff, $event, $gateB, $deviceB['device']);

        $this->scan($staff, $deviceA, $event, $gateA, $credential)->assertOk()->assertJson(['result' => 'valid', 'entry_allowed' => true]);
        $this->scan($staff, $deviceB, $event, $gateB, $credential)->assertOk()->assertJson(['result' => 'already_used', 'entry_allowed' => false]);
        $this->assertSame('consumed', $ticket->fresh()->status);

        // Gate staff can look the ticket up by code although it has no holder account.
        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/scanner/tickets/'.$ticket->public_code.'?event_id='.$event->id.'&gate_id='.$gateA->id, $this->deviceHeaders($deviceA))
            ->assertOk()->assertJsonPath('data.code', $ticket->public_code)->assertJsonPath('data.holder_name', 'Rahim Uddin');
    }
}
