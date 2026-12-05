<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 language workstream (owner decision 2026-11-30 ~14:28 — default English, Bengali
 * switchable from settings): the per-user stored language.
 *
 * users.locale is the source of truth for a signed-in user's choice: PUT /api/auth/me/locale
 * writes it, GET /api/auth/me reads it back, and the page scripts copy it into the
 * tickabo_locale cookie on sign-in so server-rendered pages render in the stored language.
 * A fresh account is English (the DB default, mirrored on the model).
 *
 * No database CHECK constraint on purpose: the codebase's Constraints::check() rewrites every
 * word in the expression, including words inside string literals, so a rule like
 * locale IN ('en', 'bn') would be mangled into NEW.en / NEW.bn on SQLite and reject every
 * write. The allowed values are enforced where they are written instead
 * (LocaleController::update validates Rule::in, UserLocale::normalize() everywhere else).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('locale', 5)->default('en')->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('locale');
        });
    }
};
