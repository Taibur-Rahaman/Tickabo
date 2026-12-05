<?php

namespace Tests\Support;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventApprovalRequest;
use App\Modules\Events\Models\Gate;
use App\Modules\Events\Models\StaffAssignment;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use App\Modules\Identity\Services\DeviceService;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Payments\PaymentGateway;
use App\Modules\Orders\Payments\SimulatedPaymentGateway;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Services\PaymentService;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Services\CredentialService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Test-world builders. Everything goes through the real services where it matters (orders, payments, devices). */
trait BuildsTickabo
{
    protected function user(string $role, ?string $organizerId = null, array $permissions = []): User
    {
        $user = User::factory()->create();
        UserRoleAssignment::create([
            'user_id' => $user->id,
            'role_id' => Role::idFor($role),
            'scope_type' => $organizerId ? UserRoleAssignment::SCOPE_ORGANIZER : null,
            'scope_id' => $organizerId,
            'permissions' => $permissions ?: null,
        ]);

        return $user;
    }

    /**
     * PATCH-13: the signed-in answer of a panel page — the same URL requested with a real bearer token, exactly as
     * /panel-assets/session.js mounts it. (A plain GET is the anonymous login shell and holds no panel markup.)
     */
    protected function panelPage(string $url, User $user): \Illuminate\Testing\TestResponse
    {
        $token = $user->createToken('panel-test')->plainTextToken;
        $res = $this->withToken($token)->get($url, ['X-Tickabo-Panel' => 'mount']);
        $this->withoutToken();
        $this->app['auth']->forgetGuards();

        return $res;
    }

    protected function organizer(string $name = 'Org'): Organizer
    {
        return Organizer::create(['name' => $name, 'status' => 'active']);
    }

    /** @return array{0: Event, 1: Gate, 2: TicketType, 3: Gate} */
    protected function publishedEvent(?Organizer $org = null, int $capacity = 100, int $priceMinor = 50000): array
    {
        $org ??= $this->organizer();
        $event = Event::create([
            'organizer_id' => $org->id, 'title' => 'Dhaka Live', 'venue' => 'ICCB', 'timezone' => 'Asia/Dhaka',
            'starts_at' => now()->addDays(10), 'ends_at' => now()->addDays(10)->addHours(5), 'status' => Event::STATUS_PUBLISHED,
        ]);
        $gateA = Gate::create(['event_id' => $event->id, 'name' => 'Gate A', 'status' => 'active']);
        $gateB = Gate::create(['event_id' => $event->id, 'name' => 'Gate B', 'status' => 'active']);
        $type = TicketType::create([
            'event_id' => $event->id, 'name' => 'General', 'price_minor' => $priceMinor, 'currency' => 'BDT',
            'total_quantity' => $capacity, 'max_per_order' => 10, 'status' => 'on_sale',
        ]);

        return [$event, $gateA, $type, $gateB];
    }

    /**
     * Phase 3.1 (OD-037): approve an event through the real APIs so it can
     * publish (fee 0 by default, so no record-payment step is needed). One helper instead
     * of duplicating the request/approve flow in every publish test.
     *
     * MISMATCH-047: an event created through the API already has its approval request
     * auto-filed, so the open one is read back here. An event created directly
     * (factory/seed — no controller, so no auto-file) has none, so one is filed
     * (a second POST while one is open is 409, so the read comes first).
     */
    protected function requestAndApprove(User $owner, Event $event, ?User $admin = null): void
    {
        $latest = $this->actingAs($owner, 'sanctum')
            ->getJson("/api/organizer/events/{$event->id}/approval-request")->assertOk()->json('data');
        if (($latest['status'] ?? null) === EventApprovalRequest::STATUS_PENDING) {
            $id = $latest['id'];
        } else {
            $id = $this->actingAs($owner, 'sanctum')
                ->postJson("/api/organizer/events/{$event->id}/approval-request")->assertCreated()->json('data.id');
        }
        $admin ??= $this->user(Role::SUPER_ADMIN);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/event-approval-requests/{$id}/approve")->assertOk();
    }

    /** Task 27 (OD-034): the event offers these gateways at checkout (direct write; the API path is tested separately). */    protected function offerGateways(Event $event, string ...$keys): void
    {
        foreach ($keys as $key) {
            \App\Modules\Orders\Models\EventPaymentGateway::query()->firstOrCreate(['event_id' => $event->id, 'gateway' => $key]);
        }
    }

    /** OD-049: create one gate via the API and bind every ticket type of the event to it. */
    protected function bindGates(User $owner, Event $event, string $name = 'Gate A'): Gate
    {
        $gateId = $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/gates", ['name' => $name])->assertCreated()->json('data.id');
        $bindings = TicketType::query()->where('event_id', $event->id)->get()
            ->map(fn (TicketType $t) => ['ticket_type_id' => $t->id, 'gate_ids' => [$gateId]])->all();
        $this->actingAs($owner, 'sanctum')->putJson("/api/organizer/events/{$event->id}/ticket-type-gates", ['bindings' => $bindings])->assertOk();

        return Gate::findOrFail($gateId);
    }

    /** @return array{device: Device, token: string, sk: string} */
    protected function device(string $status = Device::STATUS_APPROVED, ?string $organizerId = null): array
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        $kp = sodium_crypto_sign_keypair();
        [$device, $token] = app(DeviceService::class)->register('Scanner '.Str::random(4), $organizerId, base64_encode(sodium_crypto_sign_publickey($kp)), $admin);
        if ($status === Device::STATUS_APPROVED || $status === Device::STATUS_REVOKED) {
            app(DeviceService::class)->approve($device, $admin);
        }
        if ($status === Device::STATUS_REVOKED) {
            app(DeviceService::class)->revoke($device, $admin, 'test');
        }

        return ['device' => $device->fresh(), 'token' => $token, 'sk' => sodium_crypto_sign_secretkey($kp)];
    }

    protected function assign(User $staff, Event $event, Gate $gate, Device $device): StaffAssignment
    {
        return StaffAssignment::create([
            'user_id' => $staff->id, 'event_id' => $event->id, 'gate_id' => $gate->id, 'device_id' => $device->id, 'status' => 'active',
        ]);
    }

    protected function order(User $customer, TicketType $type, int $qty = 1): Order
    {
        return app(OrderService::class)->create($customer, [$type->id => $qty]);
    }

    /** Sends a correctly signed simulated provider callback through the real verification path. */
    protected function payCallback(Order $order, string $status = 'succeeded', ?int $amount = null): \Illuminate\Testing\TestResponse
    {
        $payment = Payment::query()->where('order_id', $order->id)->firstOrFail();
        /** @var SimulatedPaymentGateway $gw */
        $gw = app(PaymentGateway::class);
        [$payload, $sig] = $gw->buildCallback($payment->provider_payment_ref, $status, $amount ?? $payment->amount_minor, $payment->currency);

        return $this->postJson('/api/payments/simulated/callback', $payload, [SimulatedPaymentGateway::SIGNATURE_HEADER => $sig]);
    }

    /**
     * Buys and pays a ticket, then obtains a raw QR credential for it (via rotation, since only hashes are stored).
     *
     * @return array{0: Ticket, 1: string}
     */
    protected function paidTicket(TicketType $type, ?User $customer = null): array
    {
        $customer ??= $this->user(Role::CUSTOMER);
        $order = $this->order($customer, $type, 1);
        /** @var SimulatedPaymentGateway $gw */
        $gw = app(PaymentGateway::class);
        $payment = Payment::query()->where('order_id', $order->id)->firstOrFail();
        [$payload, $sig] = $gw->buildCallback($payment->provider_payment_ref, 'succeeded', $payment->amount_minor, $payment->currency);
        $req = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SIMULATED_SIGNATURE' => $sig], content: json_encode($payload));
        app(PaymentService::class)->apply($gw->verifyCallback($req));

        $ticket = Ticket::query()->where('order_id', $order->id)->firstOrFail();

        return [$ticket, app(CredentialService::class)->rotate($ticket)];
    }

    protected function deviceHeaders(array $device): array
    {
        return ['X-Device-Id' => $device['device']->id, 'X-Device-Token' => $device['token']];
    }

    protected function scan(User $staff, array $device, Event $event, Gate $gate, string $credential, ?string $clientEventId = null): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($staff, 'sanctum')->postJson('/api/scanner/scan', [
            'event_id' => $event->id, 'gate_id' => $gate->id, 'credential' => $credential,
            'client_event_id' => $clientEventId ?? (string) Str::uuid(),
        ], $this->deviceHeaders($device));
    }
}
