<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Organizer signup (GET /organizers) files a pending organizer application with no ID proof
 * attached yet: the visitor only gives name/email/password, and the admin asks for ID proof
 * afterwards (or the applicant attaches it on /organizer-application). The application row
 * therefore needs a nullable document_path; document_type carries the 'not_submitted' marker
 * until proof is attached.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizer_applications', function (Blueprint $table) {
            $table->string('document_path', 255)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('organizer_applications', function (Blueprint $table) {
            $table->string('document_path', 255)->nullable(false)->change();
        });
    }
};
