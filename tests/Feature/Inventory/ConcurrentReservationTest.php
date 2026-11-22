<?php

namespace Tests\Feature\Inventory;

use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\Support\RunsConcurrently;
use Tests\TestCase;

/** Real race: 20 processes each try to buy 1 of the last 5 tickets at the same instant. */
class ConcurrentReservationTest extends TestCase
{
    use DatabaseMigrations, RunsConcurrently;

    public function test_concurrent_reservations_never_oversell(): void
    {
        $this->requireServerDatabase();
        [, , $type] = $this->publishedEvent(capacity: 5);
        $buyers = collect(range(1, 20))->map(fn () => ['user_id' => $this->user(Role::CUSTOMER)->id, 'ticket_type_id' => $type->id, 'qty' => 1])->all();

        $results = $this->runConcurrently('reserve', $buyers);

        $ok = collect($results)->where('ok', true)->count();
        $soldOut = collect($results)->where('error', 'sold_out')->count();
        $this->assertSame(5, $ok, json_encode($results));
        $this->assertSame(15, $soldOut, json_encode($results));

        $type->refresh();
        $this->assertSame(5, $type->reserved_quantity);
        $this->assertLessThanOrEqual($type->total_quantity, $type->reserved_quantity + $type->sold_quantity);
    }
}
