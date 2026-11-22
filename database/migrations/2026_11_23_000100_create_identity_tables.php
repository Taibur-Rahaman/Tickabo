<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Identity module: roles, scoped role assignments, organizers, devices, staff assignments.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('key', 40)->unique(); // super_admin, admin, organizer, staff, customer
            $table->string('name', 100);
            $table->timestamps();
        });

        // The role catalog is reference data the authorization code depends on, so it ships with the schema.
        $now = now();
        foreach (['super_admin' => 'Super Admin', 'admin' => 'Admin', 'organizer' => 'Organizer', 'staff' => 'Staff', 'customer' => 'Customer'] as $key => $name) {
            DB::table('roles')->insert(['id' => (string) Str::uuid7(), 'key' => $key, 'name' => $name, 'created_at' => $now, 'updated_at' => $now]);
        }

        Schema::create('organizers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('status', 20)->default('active')->index(); // active | suspended
            $table->timestamps();
        });

        Schema::create('user_role_assignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('role_id')->constrained('roles')->restrictOnDelete();
            // NULL scope = platform-wide. 'organizer' scope = membership of one organizer.
            $table->string('scope_type', 30)->nullable();
            $table->uuid('scope_id')->nullable();
            // Explicit permission grants (used for the Admin role; Admin has no implicit powers).
            $table->json('permissions')->nullable();
            $table->foreignUuid('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'revoked_at']);
            $table->index(['scope_type', 'scope_id']);
        });

        Schema::create('devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organizer_id')->nullable()->constrained('organizers')->restrictOnDelete();
            $table->string('name');
            // pending | approved | revoked. Only 'approved' can validate.
            $table->string('status', 20)->default('pending')->index();
            // SHA-256 of the device's bearer token. Raw token is shown once at registration only.
            $table->char('token_hash', 64)->unique();
            // Ed25519 public key (base64) used to verify signed offline validation events.
            $table->string('public_key', 64)->nullable();
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignUuid('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('devices');
        Schema::dropIfExists('user_role_assignments');
        Schema::dropIfExists('organizers');
        Schema::dropIfExists('roles');
    }
};
