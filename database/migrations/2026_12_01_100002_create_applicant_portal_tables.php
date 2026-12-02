<?php
// LOCATION: database/migrations/2026_12_01_100002_create_applicant_portal_tables.php
//
// SSI Applicant Portal (public recruitment / collaboration applicants). NEW tables only, prefix `applicant_`. Applicants are a SEPARATE identity
// (applicant_accounts): never a `users` row, never an investor, no wallet / ledger / KYC. The public profile registration form is built elsewhere;
// `external_application_ref` and the application `profile` JSON are the integration seams. Nothing here assumes that form's tables or routes.
//
// STATUS: written, NOT EXECUTED (no PHP in the authoring sandbox). Run: php artisan migrate

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('applicant_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('full_name');
            $t->string('email')->unique();
            $t->string('phone')->nullable();
            $t->string('password');
            $t->string('status', 20)->default('active');
            $t->timestamp('last_login_at')->nullable();
            $t->rememberToken();
            $t->timestamps();
        });

        Schema::create('applicant_applications', function (Blueprint $t) {
            $t->id();
            $t->string('reference', 40)->unique();
            $t->foreignId('account_id')->constrained('applicant_accounts')->cascadeOnDelete();
            $t->string('opportunity');                                  // selected department / opportunity (as submitted)
            $t->string('status', 30)->default('application_submitted');
            $t->string('placement_department')->nullable();             // set ONLY by staff at department assignment
            $t->string('placement_instructions', 2000)->nullable();     // participant-visible instructions
            $t->string('onboarding_stage', 30)->default('none');        // none | initiated | approved | account_activated  (set by the Management staff-onboarding process, never here)
            $t->foreignId('assigned_officer_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('external_application_ref')->nullable();         // INTEGRATION SEAM
            $t->json('profile')->nullable();                            // {personal:{}, contact:{}, education:{}, professional:{}}  — current values
            $t->timestamp('submitted_at')->nullable();
            $t->timestamps();
        });

        // Every status change, in order. The portal timeline is built ONLY from these rows, so a stage that never occurred is never shown as done.
        Schema::create('applicant_status_history', function (Blueprint $t) {
            $t->id();
            $t->foreignId('application_id')->constrained('applicant_applications')->cascadeOnDelete();
            $t->string('from_status', 30)->nullable();
            $t->string('to_status', 30);
            $t->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('note', 1000)->nullable();                       // participant-visible note only
            $t->timestamp('created_at')->useCurrent();
        });

        // Append-only. A correction never overwrites the submitted record: it adds a revision and updates the "current" profile.
        Schema::create('applicant_profile_revisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('application_id')->constrained('applicant_applications')->cascadeOnDelete();
            $t->string('section', 30);                                  // contact | education | professional
            $t->json('previous');
            $t->json('current');
            $t->string('changed_by_type', 20);                          // applicant | staff
            $t->foreignId('change_request_id')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });

        // Staff request for corrections or additional documents; the applicant answers it in the portal.
        Schema::create('applicant_change_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('application_id')->constrained('applicant_applications')->cascadeOnDelete();
            $t->string('kind', 20);                                     // correction | document
            $t->json('fields')->nullable();                             // sections / document types needing attention
            $t->text('message');
            $t->string('status', 20)->default('open');                  // open | responded | closed
            $t->text('response')->nullable();
            $t->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('responded_at')->nullable();
            $t->timestamps();
        });

        // Messaging with the Registration Team. Staff-only notes are a different table-free concept: they are never stored here.
        Schema::create('applicant_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('application_id')->constrained('applicant_applications')->cascadeOnDelete();
            $t->string('sender_type', 20);                              // applicant | staff
            $t->foreignId('sender_user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('subject')->nullable();
            $t->text('body');
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
        });

        Schema::create('applicant_documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('application_id')->constrained('applicant_applications')->cascadeOnDelete();
            $t->string('kind', 40);                                     // cv | supporting
            $t->string('original_name');
            $t->string('path', 500);                                    // PRIVATE disk path; never a public URL
            $t->string('mime', 100)->nullable();
            $t->unsignedBigInteger('size')->default(0);
            $t->string('review_status', 20)->default('pending');       // pending | accepted | rejected  (set by staff)
            $t->foreignId('replaces_id')->nullable();                   // the previous document this one replaced (the old row is kept)
            $t->foreignId('change_request_id')->nullable();
            $t->boolean('is_current')->default(true);
            $t->timestamps();
        });

        Schema::create('applicant_notifications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('applicant_accounts')->cascadeOnDelete();
            $t->foreignId('application_id')->nullable()->constrained('applicant_applications')->cascadeOnDelete();
            $t->string('type', 40);
            $t->string('title');
            $t->text('message')->nullable();
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['applicant_notifications', 'applicant_documents', 'applicant_messages', 'applicant_change_requests', 'applicant_profile_revisions',
                  'applicant_status_history', 'applicant_applications', 'applicant_accounts'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
