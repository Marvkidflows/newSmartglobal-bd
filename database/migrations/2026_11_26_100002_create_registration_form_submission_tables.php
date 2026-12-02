<?php
// LOCATION: database/migrations/2026_11_25_100002_create_registration_form_submission_tables.php   (NEW — Central Form Management System, part 2)
//
// Public / programme APPLICATION records. Completely separate from users, KYC, wallets and ledgers: there is no foreign key to any financial table,
// and the only link to users is the OPTIONAL `user_id` of an existing investor who applied from their dashboard (informational; changes nothing).
// ADDITIVE ONLY.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registration_form_submissions', function (Blueprint $t) {
            $t->id();
            $t->string('reference', 24)->unique();               // e.g. SSI-APP-7K3Q9X2M
            $t->foreignId('form_id')->constrained('registration_forms')->restrictOnDelete();
            $t->unsignedInteger('form_version');
            $t->string('form_title', 200);                       // snapshots: survive later edits of the form
            $t->string('category', 40);
            $t->string('programme_name', 160)->nullable();
            $t->string('applicant_name', 200);
            $t->string('applicant_email', 190)->index();         // NOT unique: the same email may apply to many forms (and the same form again)
            $t->string('applicant_phone', 60)->nullable();
            $t->json('answers');
            $t->json('fields_snapshot');                         // field definitions as they were when this application was submitted
            $t->string('channel', 16)->default('public');        // public | investor
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('status', 24)->default('submitted');      // application status — NOT an account status
            $t->string('department', 160)->nullable();
            $t->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $t->char('access_token_hash', 64);
            $t->char('ip_hash', 64)->nullable();
            $t->char('idempotency_key', 36)->nullable();         // client-generated per form-fill: a retry of the SAME submission can never create a second application
            $t->timestamp('submitted_at');
            $t->timestamp('last_applicant_activity_at')->nullable();
            $t->timestamp('last_staff_activity_at')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->text('decision_note')->nullable();               // message the applicant is shown
            $t->timestamps();
            $t->index(['form_id', 'status']);
            $t->unique(['form_id', 'idempotency_key']);
            $t->index('status');
            $t->index('assigned_to');
        });

        Schema::create('registration_form_submission_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('submission_id')->constrained('registration_form_submissions')->restrictOnDelete();   // audit history and document records are retained
            $t->string('type', 40);
            $t->string('visibility', 12)->default('staff');      // staff (internal) | applicant (also shown to the applicant)
            $t->string('actor_type', 12);                        // applicant | staff | system
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->string('actor_name', 160)->nullable();
            $t->string('from_status', 24)->nullable();
            $t->string('to_status', 24)->nullable();
            $t->text('note')->nullable();
            $t->json('meta')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['submission_id', 'created_at'], 'rfs_events_submission_created_idx');   // explicit: the default name exceeds MySQL's 64-character limit
        });

        Schema::create('registration_form_files', function (Blueprint $t) {
            $t->id();
            $t->foreignId('submission_id')->constrained('registration_form_submissions')->restrictOnDelete();   // audit history and document records are retained
            $t->foreignId('event_id')->nullable()->constrained('registration_form_submission_events')->nullOnDelete();
            $t->string('field_key', 60)->nullable();             // null for replies / staff attachments
            $t->string('original_name', 200);
            $t->string('mime', 100);
            $t->unsignedBigInteger('size_bytes');
            $t->char('sha256', 64);
            $t->string('disk', 40);
            $t->string('path', 255);                             // random name on a PRIVATE disk; never exposed as a URL
            $t->boolean('encrypted')->default(false);            // true = the stored object is AES ciphertext (see FormFileStore); sha256/size_bytes always describe the PLAINTEXT
            $t->boolean('staff_only')->default(false);
            $t->string('uploaded_by_type', 12);                  // applicant | staff
            $t->unsignedBigInteger('uploaded_by_id')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index('submission_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registration_form_files');
        Schema::dropIfExists('registration_form_submission_events');
        Schema::dropIfExists('registration_form_submissions');
    }
};
