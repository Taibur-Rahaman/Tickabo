<?php

namespace App\Console\Commands;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Payments\Drivers\FakePayStationGateway;
use App\Modules\Orders\Payments\InvalidPaymentDriver;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use App\Modules\Orders\Payments\UnknownPaymentDriver;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Task 20 (OD-033): walks one DEMO order through the fake PayStation flow, over real HTTP to this app:
 * create order -> hosted (demo) checkout -> pay/fail/cancel -> browser return to the callback ->
 * server-side status check -> paid/failed -> tickets. Demo data only (everything is labelled [DEMO]).
 *
 * Needs PAYMENT_DRIVER=fake and the app being served at APP_URL with at least 2 workers, because the
 * app calls its own fake provider while handling a request (php artisan serve: PHP_CLI_SERVER_WORKERS=4).
 */
final class DemoPayment extends Command
{
    protected $signature = 'tickabo:demo-payment
        {outcome=pay : pay | fail | cancel}
        {--quantity=2 : Tickets in the demo order}
        {--manual : Only create the order and print the checkout link to open in a browser}';

    protected $description = 'DEMO ONLY: take an order through the fake PayStation checkout (no real money)';

    public function handle(PaymentGatewayManager $gateways, OrderService $orders): int
    {
        $outcome = (string) $this->argument('outcome');
        if (! in_array($outcome, ['pay', 'fail', 'cancel'], true)) {
            $this->error('Outcome must be pay, fail or cancel.');

            return self::INVALID;
        }
        try {
            $gateways->driver(FakePayStationGateway::NAME);
        } catch (UnknownPaymentDriver|InvalidPaymentDriver $e) {
            $this->error('The fake payment driver is not available: '.$e->getMessage());

            return self::FAILURE;
        }
        if ($gateways->activeName() !== FakePayStationGateway::NAME) {
            $this->error('Set PAYMENT_DRIVER=fake first (current: '.$gateways->activeName().').');

            return self::FAILURE;
        }

        [$event, $type, $customer] = $this->demoData();
        // OD-043: the demo order is an account order, so it carries a per-order phone like any checkout.
        $order = $orders->create($customer, [$type->id => max(1, min(10, (int) $this->option('quantity')))], phone: '01700000000');
        $checkout = (string) $order->paymentRedirectUrl;
        $this->info("[DEMO] Order {$order->public_code} for {$event->title} ({$event->public_code}), total ৳".number_format(intdiv($order->total_minor, 100)).'.');
        $this->line("Demo checkout: {$checkout}");
        if ($this->option('manual')) {
            $this->line("Open the link, choose Pay / Fail / Cancel; the browser comes back to the callback. Then: GET /api/orders/{$order->public_code} as {$customer->email}.");

            return self::SUCCESS;
        }

        // Act like the customer's browser.
        $page = Http::timeout(15)->get($checkout);
        if (! $page->successful() || ! str_contains($page->body(), 'DEMO CHECKOUT')) {
            $this->error('The demo checkout page did not load ('.$page->status().'). Is the app served at APP_URL with 2+ workers?');

            return self::FAILURE;
        }
        parse_str((string) parse_url($checkout, PHP_URL_QUERY), $q);
        $choice = Http::asForm()->withoutRedirecting()->timeout(15)
            ->post(strtok($checkout, '?'), ['t' => $q['t'] ?? '', 'outcome' => $outcome, 'method' => 'bkash']);
        $back = (string) $choice->header('Location');
        $this->line("Checkout sent the browser back to: {$back}");
        // §P: the browser return redirects (ticket page on success, checkout on failure), so
        // report the redirect target instead of following it and printing the page.
        $callback = Http::acceptJson()->withoutRedirecting()->timeout(30)->get($back);
        $this->line('Callback answered '.$callback->status().($callback->redirect() ? ': redirect to '.$callback->header('Location') : ': '.$callback->body()));

        $order = Order::query()->findOrFail($order->id);
        $tickets = Ticket::query()->where('order_id', $order->id)->count();
        $this->info("[DEMO] Order {$order->public_code} is now {$order->status}; tickets issued: {$tickets}.");
        $this->line("Customer login for the demo: {$customer->email} (password printed when the account was created).");

        return self::SUCCESS;
    }

    /** @return array{0: Event, 1: TicketType, 2: User} */
    private function demoData(): array
    {
        $org = Organizer::query()->firstOrCreate(['name' => '[DEMO] Tickabo Demo Organizer'], ['status' => 'active']);
        $event = Event::query()->where('organizer_id', $org->id)->where('status', Event::STATUS_PUBLISHED)
            ->where('ends_at', '>', now()->addDay())->orderByDesc('created_at')->first();
        if (! $event) {
            $event = Event::create([
                'organizer_id' => $org->id, 'title' => '[DEMO] Fake payment walkthrough', 'venue' => 'Demo Hall, Dhaka',
                'timezone' => 'Asia/Dhaka', 'starts_at' => now()->addDays(14), 'ends_at' => now()->addDays(14)->addHours(4),
                'status' => Event::STATUS_PUBLISHED,
            ]);
            Gate::create(['event_id' => $event->id, 'name' => 'Demo Gate', 'status' => 'active']);
            TicketType::create([
                'event_id' => $event->id, 'name' => 'Demo General', 'price_minor' => 50000, 'currency' => 'BDT',
                'total_quantity' => 500, 'max_per_order' => 10, 'status' => 'on_sale',
                'sale_starts_at' => now()->subHour(), 'sale_ends_at' => now()->addDays(13),
            ]);
            $this->line("[DEMO] Created event {$event->public_code}.");
        }
        $type = TicketType::query()->where('event_id', $event->id)->firstOrFail();

        $email = 'demo-customer@tickabo.test';
        $customer = User::query()->where('email', $email)->first();
        if (! $customer) {
            $password = Str::password(16);
            $customer = User::create(['name' => '[DEMO] Customer', 'email' => $email, 'password' => Hash::make($password)]);
            UserRoleAssignment::create(['user_id' => $customer->id, 'role_id' => Role::idFor(Role::CUSTOMER)]);
            $this->warn("[DEMO] Created customer {$email} with password {$password} (demo account; shown once).");
        }

        return [$event, $type, $customer];
    }
}
