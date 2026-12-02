<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Forward-only, additive. One row per Registration document moved by `registration:migrate-files`. It remembers WHERE THE ORIGINAL WAS after the
// document row has been repointed to its verified private copy, so the old (public) object can be deleted later in a SEPARATE, controlled step
// (`--purge-originals`) — and so the migration report can list copied / failed / preserved / deleted records. No existing table is changed.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('registration_document_migrations')) return;
        Schema::create('registration_document_migrations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('file_id')->constrained('registration_form_files')->restrictOnDelete();
            $t->string('from_disk', 60);
            $t->string('from_path', 255);
            $t->string('to_disk', 60)->nullable();
            $t->string('to_path', 255)->nullable();
            $t->char('sha256', 64);
            // failed | copied (row points at the verified copy; original PRESERVED) | original_deleted | purge_failed
            $t->string('status', 20);
            $t->string('detail', 255)->nullable();            // failure reason / public-URL check result (never a URL, secret or content)
            $t->unsignedInteger('attempts')->default(1);
            $t->timestamp('copied_at')->nullable();
            $t->timestamp('original_deleted_at')->nullable();
            $t->timestamps();
            $t->unique(['file_id', 'from_disk', 'from_path'], 'rdm_file_origin_unique');   // explicit: the default name exceeds MySQL's 64 characters
            $t->index('status');
        });
    }

    public function down(): void
    {
        // Intentionally empty: this is the only record of where migrated originals were. Never drop it.
    }
};
