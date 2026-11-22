<?php

namespace Tests\Feature\Tickets;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Services\CredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class CustomerTicketTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: Ticket, 2: \App\Modules\Events\Models\Event, 3: \App\Modules\Events\Models\Gate, 4: User, 5: array} */
    private function world(): array
    {
        [$event, $gate, $type] = $this->publishedEvent();
        $owner = $this->user(Role::CUSTOMER);
        $order = $this->order($owner, $type, 1);
        $this->payCallback($order)->assertJson(['outcome' => 'paid']);
        $ticket = Ticket::query()->where('order_id', $order->id)->firstOrFail();
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gate, $dev['device']);

        return [$owner, $ticket, $event, $gate, $staff, $dev];
    }

    public function test_owner_sees_the_identical_qr_payload_every_time_and_only_its_hash_is_stored(): void
    {
        [$owner, $ticket, $event, $gate, $staff, $dev] = $this->world();

        $first = $this->actingAs($owner, 'sanctum')->getJson("/api/tickets/{$ticket->public_code}")->assertOk()->json('data.qr');
        $second = $this->actingAs($owner, 'sanctum')->getJson("/api/tickets/{$ticket->public_code}")->assertOk()->json('data.qr');
        $this->assertSame($first, $second);
        $this->assertMatchesRegularExpression(CredentialService::PATTERN, $first['value']);
        $this->assertSame($ticket->public_code, $first['ticket_code']);
        $this->assertSame(1, $first['version']);

        // Construction is exactly the PM's: base64url(first 32 bytes of HMAC-SHA256(secret, ticket_id:version)).
        $expected = rtrim(strtr(base64_encode(substr(hash_hmac('sha256', $ticket->id.':1', config('tickabo.tickets.qr_secret'), true), 0, 32)), '+/', '-_'), '=');
        $this->assertSame($expected, $first['value']);

        // DB holds SHA-256(raw) only; the raw value appears nowhere in the database.
        $this->assertSame(hash('sha256', $first['value']), DB::table('ticket_credentials')->where('ticket_id', $ticket->id)->where('status', 'active')->value('credential_hash'));
        foreach (['ticket_credentials', 'tickets', 'audit_logs', 'validation_events', 'orders'] as $table) {
            $this->assertStringNotContainsString($first['value'], json_encode(DB::table($table)->get()), "raw credential found in {$table}");
        }

        // The revealed QR is what the scanner accepts.
        $this->scan($staff, $dev, $event, $gate, $first['value'])->assertJson(['result' => 'valid']);
        // Once used, the QR is no longer shown.
        $this->actingAs($owner, 'sanctum')->getJson("/api/tickets/{$ticket->public_code}")->assertJsonPath('data.status', 'consumed')->assertJsonPath('data.qr', null);
    }

    public function test_rotate_returns_a_new_qr_and_the_old_one_stops_validating(): void
    {
        [$owner, $ticket, $event, $gate, $staff, $dev] = $this->world();
        $old = $this->actingAs($owner, 'sanctum')->getJson("/api/tickets/{$ticket->public_code}")->json('data.qr.value');

        $new = $this->actingAs($owner, 'sanctum')->postJson("/api/tickets/{$ticket->public_code}/rotate")->assertOk()
            ->assertJsonPath('data.qr.version', 2)->json('data.qr.value');
        $this->assertNotSame($old, $new);
        $this->assertSame($new, $this->actingAs($owner, 'sanctum')->getJson("/api/tickets/{$ticket->public_code}")->json('data.qr.value'));

        $this->scan($staff, $dev, $event, $gate, $old)->assertJson(['result' => 'invalid', 'entry_allowed' => false]);
        $this->scan($staff, $dev, $event, $gate, $new)->assertJson(['result' => 'valid']);

        $audit = DB::table('audit_logs')->where('action', 'ticket.rotated')->first();
        $this->assertNotNull($audit);
        $this->assertSame(['ticket_code' => $ticket->public_code, 'version' => 2], json_decode($audit->metadata, true));
        $this->assertStringNotContainsString($new, json_encode($audit));
        $this->assertStringNotContainsString($old, json_encode($audit));
    }

    public function test_rotate_fails_on_consumed_and_refunded_tickets(): void
    {
        [$owner, $ticket, $event, $gate, $staff, $dev] = $this->world();
        $qr = $this->actingAs($owner, 'sanctum')->getJson("/api/tickets/{$ticket->public_code}")->json('data.qr.value');
        $this->scan($staff, $dev, $event, $gate, $qr)->assertJson(['result' => 'valid']);
        $this->actingAs($owner, 'sanctum')->postJson("/api/tickets/{$ticket->public_code}/rotate")->assertStatus(422);

        [$o2, $t2] = $this->world();
        $t2->forceFill(['status' => Ticket::STATUS_REFUNDED])->save();
        $this->actingAs($o2, 'sanctum')->postJson("/api/tickets/{$t2->public_code}/rotate")->assertStatus(422);
        $this->actingAs($o2, 'sanctum')->getJson("/api/tickets/{$t2->public_code}")->assertJsonPath('data.qr', null);
    }

    public function test_customer_a_cannot_view_list_or_rotate_customer_b_ticket(): void
    {
        [$ownerB, $ticketB] = $this->world();
        $a = $this->user(Role::CUSTOMER);
        $versionBefore = DB::table('ticket_credentials')->where('ticket_id', $ticketB->id)->max('version');

        $show = $this->actingAs($a, 'sanctum')->getJson("/api/tickets/{$ticketB->public_code}")->assertNotFound();
        $rotate = $this->actingAs($a, 'sanctum')->postJson("/api/tickets/{$ticketB->public_code}/rotate")->assertNotFound();
        $missing = $this->actingAs($a, 'sanctum')->getJson('/api/tickets/TK-ABCDEFGHJK')->assertNotFound();
        $this->assertSame($missing->json('message'), $show->json('message'), 'a non-owner must not learn the ticket exists');
        $this->assertSame([], $this->actingAs($a, 'sanctum')->getJson('/api/tickets')->json('data'));
        $this->assertSame($versionBefore, DB::table('ticket_credentials')->where('ticket_id', $ticketB->id)->max('version'));

        // Organizers and admins have no QR access through this endpoint either.
        $this->actingAs($this->user(Role::SUPER_ADMIN), 'sanctum')->getJson("/api/tickets/{$ticketB->public_code}")->assertNotFound();
    }

    public function test_list_is_own_tickets_only_with_event_and_status_filters_and_no_qr(): void
    {
        [$event, , $type] = $this->publishedEvent();
        [$event2, , $type2] = $this->publishedEvent();
        $me = $this->user(Role::CUSTOMER);
        [$t1] = $this->paidTicket($type, $me);
        [$t2] = $this->paidTicket($type2, $me);
        $t2->forceFill(['status' => Ticket::STATUS_REFUNDED])->save();
        $this->paidTicket($type); // someone else's

        $all = $this->actingAs($me, 'sanctum')->getJson('/api/tickets')->assertOk()->assertJsonPath('meta.total', 2);
        $this->assertStringNotContainsString('"qr"', $all->getContent());
        $this->assertSame([$t1->public_code], array_column($this->actingAs($me, 'sanctum')->getJson("/api/tickets?event={$event->public_code}")->json('data'), 'code'));
        $this->assertSame([$t2->public_code], array_column($this->actingAs($me, 'sanctum')->getJson('/api/tickets?status=refunded')->json('data'), 'code'));
    }

    public function test_reveal_refuses_rather_than_show_a_qr_that_will_not_scan(): void
    {
        [, $ticket] = $this->world();
        config(['tickabo.tickets.qr_secret' => bin2hex(random_bytes(32))]); // secret changed after issuance

        $this->expectException(RuntimeException::class);
        app(CredentialService::class)->reveal($ticket);
    }
}
