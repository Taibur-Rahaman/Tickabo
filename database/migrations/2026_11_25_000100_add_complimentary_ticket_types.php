<?php

use App\Support\Database\Constraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OD-019 (Task 11): complimentary tickets are a zero-price ticket type, marked as such.
 *
 * Replaces chk_ticket_types_price_positive (price_minor > 0) with a rule that ties price 0 to the flag:
 * a complimentary type is always price 0, and every other type is always priced above 0.
 * A negative price stays impossible (price_minor is unsigned).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_types', function (Blueprint $table) {
            $table->boolean('is_complimentary')->default(false)->after('price_minor');
        });

        Constraints::drop('ticket_types', 'chk_ticket_types_price_positive');
        Constraints::check('ticket_types', 'chk_ticket_types_price_kind',
            '(is_complimentary = 1 AND price_minor = 0) OR (is_complimentary = 0 AND price_minor > 0)');
    }

    public function down(): void
    {
        // Fails while complimentary types exist, on purpose: they would violate the old rule.
        Constraints::drop('ticket_types', 'chk_ticket_types_price_kind');
        Constraints::check('ticket_types', 'chk_ticket_types_price_positive', 'price_minor > 0');
        Schema::table('ticket_types', function (Blueprint $table) {
            $table->dropColumn('is_complimentary');
        });
    }
};
