<?php
// LOCATION: database/migrations/2026_11_25_100001_create_registration_form_tables.php   (NEW — Central Form Management System, part 1)
//
// Form definitions. ADDITIVE ONLY: creates new tables, alters no existing table, touches no user / financial / KYC data.
// (This supersedes the unapplied "Stage 6" package migration 2026_11_21_100001_create_registration_form_tables — do NOT apply that one.)

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Flyer / banner library. Originals are never deleted: a replacement is a new row, archiving hides a row.
        Schema::create('registration_form_media', function (Blueprint $t) {
            $t->id();
            $t->string('name', 160);
            $t->string('original_name', 255);
            $t->string('mime', 100);
            $t->unsignedBigInteger('size_bytes');
            $t->char('sha256', 64)->index();
            $t->string('disk', 40);
            $t->string('path', 255);
            $t->unsignedSmallInteger('width')->nullable();
            $t->unsignedSmallInteger('height')->nullable();
            $t->string('alt_text', 255)->nullable();
            $t->string('kind', 20)->default('flyer');            // flyer | banner | image
            $t->boolean('is_original')->default(false);          // supplied by Management and imported as-is
            $t->text('source_note')->nullable();
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
        });

        Schema::create('registration_forms', function (Blueprint $t) {
            $t->id();
            $t->string('slug', 120)->unique();                   // stable public URL: /apply/{slug}
            $t->string('title', 160);
            $t->text('description')->nullable();
            $t->string('category', 40);                          // config('forms.categories')
            $t->string('programme_name', 160)->nullable();       // programme / opportunity association
            // Requirements-review pack: written by staff, shown to the approver. Never invented by the system.
            $t->text('purpose')->nullable();
            $t->text('target_audience')->nullable();
            $t->text('eligibility_notes')->nullable();
            $t->string('responsible_department', 160)->nullable();
            $t->text('review_criteria')->nullable();
            $t->text('instructions')->nullable();                // shown on the public form
            $t->text('confirmation_message')->nullable();        // shown after a successful submission
            $t->foreignId('flyer_media_id')->nullable()->constrained('registration_form_media')->nullOnDelete();
            $t->foreignId('banner_media_id')->nullable()->constrained('registration_form_media')->nullOnDelete();
            $t->timestamp('opens_at')->nullable();
            $t->timestamp('closes_at')->nullable();
            // Registration window AS PRINTED on Management's flyer (dates only). Informational: it never opens or closes a form. The enforced window is
            // opens_at / closes_at, which need Management's approved time and timezone (see FormDefinitionService::readiness).
            // IANA timezone in which opens_at / closes_at are entered and shown (Management default: Africa/Lagos). The instants themselves are stored in UTC.
            $t->string('timezone', 64)->default('Africa/Lagos');
            // Archiving never deletes anything: submissions, versions, documents and audit records stay. Archived forms take no applications.
            $t->timestamp('archived_at')->nullable();
            $t->foreignId('archived_by')->nullable()->constrained('users')->nullOnDelete();
            $t->text('archive_reason')->nullable();
            $t->string('status_before_archive', 24)->nullable();
            $t->date('window_start_date')->nullable();
            $t->date('window_end_date')->nullable();
            $t->string('window_note', 255)->nullable();
            $t->string('status', 24)->default('draft');         // draft | pending_approval | published | unpublished | archived
            $t->boolean('enabled')->default(true);               // operational kill switch, independent of status
            $t->boolean('visibility_public')->default(true);
            $t->boolean('visibility_investor')->default(false);
            $t->unsignedInteger('version')->default(0);          // 0 = never published; +1 on every publication
            $t->timestamp('submitted_for_approval_at')->nullable();
            $t->foreignId('submitted_for_approval_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->text('approval_note')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamp('unpublished_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['status', 'enabled']);
            $t->index('category');
        });

        Schema::create('registration_form_fields', function (Blueprint $t) {
            $t->id();
            $t->foreignId('form_id')->constrained('registration_forms')->cascadeOnDelete();
            $t->string('key', 60);
            $t->string('label', 200);
            $t->string('type', 24);
            $t->text('help_text')->nullable();
            $t->string('placeholder', 160)->nullable();
            $t->boolean('required')->default(false);
            $t->json('options')->nullable();                     // select / radio / multiselect: list of strings
            $t->json('validation')->nullable();                  // per-type limits (min_length, max_length, min, max, integer, min_date, max_date, allowed_ext, max_kb, max_files, min_items, max_items)
            $t->json('show_if')->nullable();                     // conditional question: {field, op, value}
            $t->string('maps_to', 24)->nullable();               // applicant_name | applicant_email | applicant_phone
            $t->string('section', 160)->nullable();
            $t->unsignedInteger('sort_order')->default(0);
            $t->timestamps();
            $t->unique(['form_id', 'key']);
        });

        // Immutable copy of the form as published, one row per publication.
        Schema::create('registration_form_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('form_id')->constrained('registration_forms')->restrictOnDelete();   // history is retained: a form that has versions/events cannot be deleted
            $t->unsignedInteger('version');
            $t->json('snapshot');
            $t->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('published_at');
            $t->timestamp('created_at')->nullable();
            $t->unique(['form_id', 'version']);
        });

        // Audit trail of form lifecycle actions (append-only by convention and by model guard).
        Schema::create('registration_form_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('form_id')->constrained('registration_forms')->restrictOnDelete();   // history is retained: a form that has versions/events cannot be deleted
            $t->string('type', 40);
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('actor_name', 160)->nullable();
            $t->string('actor_role', 32)->nullable();
            $t->text('reason')->nullable();
            $t->json('meta')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['form_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registration_form_events');
        Schema::dropIfExists('registration_form_versions');
        Schema::dropIfExists('registration_form_fields');
        Schema::dropIfExists('registration_forms');
        Schema::dropIfExists('registration_form_media');
    }
};
