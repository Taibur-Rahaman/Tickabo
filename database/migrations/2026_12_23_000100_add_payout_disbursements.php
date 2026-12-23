<?php

use App\Support\Database\Constraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Brief N item 10: partial/full manual disbursements against a payout
 * request, plus the admin note / rejection stamp on the request itself.
 * Records only — no gateway payout is ever called.
 * Status flow: pending -> processing -> partial -> sent, or -> rejected
 * (a rejected remainder releases its reservation; disbursements stay).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payout_requests', function (Blueprint $table) {
            $table->text('admin_note')->nullable();
            $table->timestamp('rejected_at')->nullable();
        });

        Schema::create('payout_disbursements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('payout_request_id')->constrained('payout_requests')->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->text('note')->nullable();
            $table->timestamp('disbursed_at')->useCurrent();
            $table->foreignUuid('disbursed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['payout_request_id', 'disbursed_at']);
        });

        Constraints::check('payout_disbursements', 'chk_payout_disbursements_amount_positive', 'amount_minor > 0');
    }

    public function down(): void
    {
        Schema::dropIfExists('payout_disbursements');
        Schema::table('payout_requests', function (Blueprint $table) {
            $table->dropColumn(['admin_note', 'rejected_at']);
        });
    }
};
