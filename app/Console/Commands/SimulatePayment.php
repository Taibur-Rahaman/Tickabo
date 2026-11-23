<?php

namespace App\Console\Commands;

use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Payments\InvalidPaymentCallback;
use App\Modules\Orders\Payments\PaymentGateway;
use App\Modules\Orders\Payments\SimulatedPaymentGateway;
use App\Modules\Orders\Services\PaymentService;
use Illuminate\Console\Command;
use Illuminate\Http\Request;

/**
 * Plays the role of the payment provider in v1: builds a signed callback and runs it through the
 * exact same verification path as the public webhook. Operator/CLI only — not reachable from a browser.
 */
final class SimulatePayment extends Command
{
    protected $signature = 'tickabo:simulate-payment {order : Public order code, e.g. OR-XXXXXXXXXX} {outcome : success|failed}';

    protected $description = 'Send a signed simulated payment callback for an order (v1 simulated payments only)';

    public function handle(PaymentGateway $gateway, PaymentService $payments): int
    {
        if (! $gateway instanceof SimulatedPaymentGateway) {
            $this->error('The active payment driver is not the simulated driver.');

            return self::FAILURE;
        }
        $outcome = $this->argument('outcome') === 'success' ? 'succeeded' : ($this->argument('outcome') === 'failed' ? 'failed' : null);
        if (! $outcome) {
            $this->error('Outcome must be success or failed.');

            return self::INVALID;
        }
        $order = Order::query()->where('public_code', $this->argument('order'))->first();
        $payment = $order ? Payment::query()->where('order_id', $order->id)->latest()->first() : null;
        if (! $payment) {
            $this->error('Order or payment not found.');

            return self::FAILURE;
        }

        [$payload, $signature] = $gateway->buildCallback($payment->provider_payment_ref, $outcome, $payment->amount_minor, $payment->currency);
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_'.str_replace('-', '_', strtoupper(SimulatedPaymentGateway::SIGNATURE_HEADER)) => $signature], content: json_encode($payload));

        try {
            $this->info('Outcome: '.$payments->apply($gateway->verifyCallback($request)));
        } catch (InvalidPaymentCallback $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
