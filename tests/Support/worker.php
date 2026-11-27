<?php

/*
 * Child process for concurrency tests. Boots the real application against the shared test database,
 * waits for a common start instant, performs one operation, and prints a JSON result.
 * Usage: php tests/Support/worker.php <reserve|scan> <base64 json args> <start_at microtime>
 */

use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Exceptions\InsufficientInventory;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Validation\Services\ScanService;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

[$_, $op, $argsB64, $startAt] = $argv;
$args = json_decode(base64_decode($argsB64), true);

while (microtime(true) < (float) $startAt) {
    usleep(200);
}

try {
    if ($op === 'reserve') {
        $user = User::query()->findOrFail($args['user_id']);
        // Task 18: optional Idempotency-Key.
        $order = app(OrderService::class)->create($user, [$args['ticket_type_id'] => (int) $args['qty']], $args['idempotency_key'] ?? null);
        echo json_encode(['ok' => true, 'order' => $order->public_code, 'replayed' => $order->idempotentReplay]);
    } elseif ($op === 'reserve_guest') {
        // Task 28: the same order path without an account (buyer email instead of a user).
        $order = app(OrderService::class)->createGuest(
            ['name' => 'Race Buyer', 'email' => $args['email'], 'phone' => '01712345678'],
            [$args['ticket_type_id'] => (int) $args['qty']], $args['idempotency_key'] ?? null);
        echo json_encode(['ok' => true, 'order' => $order->public_code, 'replayed' => $order->idempotentReplay]);
    } elseif ($op === 'cancel') {
        $event = App\Modules\Events\Models\Event::query()->findOrFail($args['event_id']);
        app(App\Modules\Events\Services\EventLifecycleService::class)->cancel($event, User::query()->findOrFail($args['user_id']), 'race test');
        echo json_encode(['ok' => true, 'result' => 'cancelled']);
    } elseif ($op === 'scan') {
        $res = app(ScanService::class)->scan(
            User::query()->findOrFail($args['staff_id']),
            Device::query()->findOrFail($args['device_id']),
            $args['event_id'], $args['gate_id'], $args['credential'], (string) Str::uuid(),
        );
        echo json_encode(['ok' => true, 'result' => $res['result']]);
    }
} catch (App\Modules\Orders\Services\ComplimentaryLimitReached) {
    echo json_encode(['ok' => false, 'error' => 'capped']);
} catch (InsufficientInventory) {
    echo json_encode(['ok' => false, 'error' => 'sold_out']);
} catch (App\Modules\Inventory\Exceptions\SaleConditionsChanged|Illuminate\Validation\ValidationException) {
    echo json_encode(['ok' => false, 'error' => 'refused']);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => get_class($e).': '.$e->getMessage()]);
}
