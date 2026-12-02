<?php
// LOCATION: database/migrations/2026_12_01_100001_create_programme_dashboard_tables.php
//
// Five SSI programme participant dashboards. Entirely NEW tables with the prefix `programme_`; no existing table is altered, so investor
// registration, KYC, wallets and ledgers are untouched. Participants are a SEPARATE identity (programme_participants), never a `users` row.
//
// STATUS: written, NOT EXECUTED (no PHP in the authoring sandbox). Run: php artisan migrate

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Per-programme configurable information. Dates live HERE (not in code) so Registration Team / Management can change them.
        Schema::create('programme_settings', function (Blueprint $t) {
            $t->id();
            $t->string('programme_key', 40)->unique();
            $t->string('title');
            $t->string('programme_label')->nullable();             // e.g. "2027 Programme — Special Benefits Initiative"
            $t->timestamp('registration_opens_at')->nullable();
            $t->timestamp('registration_closes_at')->nullable();
            $t->text('overview')->nullable();
            $t->text('support_contact')->nullable();
            $t->json('progress_rule')->nullable();                 // NULL = no eligibility rule approved by Management -> no thresholds are shown
            $t->json('features')->nullable();                      // switches, e.g. {"quizzes": false, "surveys": false}
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        // Identity of a programme participant. NOT an investor. No wallet, ledger, KYC or investor permission can hang off this table.
        Schema::create('programme_participants', function (Blueprint $t) {
            $t->id();
            $t->string('full_name');
            $t->string('email')->unique();                         // one identity per e-mail; many enrolments (one per programme)
            $t->string('phone')->nullable();
            $t->string('password');
            $t->string('status', 20)->default('active');           // active | suspended
            $t->timestamp('last_login_at')->nullable();
            $t->rememberToken();
            $t->timestamps();
        });

        // The application <-> programme association. programme_key is fixed at creation by the server and is what every dashboard
        // authorisation decision reads. A request URL / query string can never change it.
        Schema::create('programme_enrolments', function (Blueprint $t) {
            $t->id();
            $t->string('reference', 40)->unique();                 // application reference, e.g. KFP-2026-0001
            $t->foreignId('participant_id')->constrained('programme_participants')->cascadeOnDelete();
            $t->string('programme_key', 40)->index();
            $t->string('status', 30)->default('submitted');       // submitted | under_review | pending_information | approved | rejected | closed
            $t->string('external_application_ref')->nullable();    // INTEGRATION SEAM: the registration system's own application id (not assumed)
            $t->json('profile')->nullable();                       // approved-form fields supplied at integration time (kept minimal)
            $t->timestamp('submitted_at')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->text('decision_note')->nullable();
            $t->timestamps();
            $t->unique(['participant_id', 'programme_key']);       // one application per programme per participant; different programmes are independent rows
        });

        Schema::create('programme_tasks', function (Blueprint $t) {
            $t->id();
            $t->string('programme_key', 40)->index();
            $t->string('title');
            $t->text('description')->nullable();
            $t->string('category', 40)->nullable();                // programme-specific (learning, activity, quiz, survey, research, wellness ...)
            $t->string('status', 20)->default('draft');            // draft | published | closed
            $t->boolean('requires_review')->default(true);         // true: staff confirm completion. false: participant's submission completes it
            $t->timestamp('due_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('programme_task_assignments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('task_id')->constrained('programme_tasks')->cascadeOnDelete();
            $t->foreignId('enrolment_id')->constrained('programme_enrolments')->cascadeOnDelete();
            $t->string('status', 20)->default('assigned');         // assigned | in_progress | submitted | completed | returned
            $t->text('response')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->text('review_note')->nullable();
            $t->timestamps();
            $t->unique(['task_id', 'enrolment_id']);
        });

        Schema::create('programme_announcements', function (Blueprint $t) {
            $t->id();
            $t->string('programme_key', 40)->index();
            $t->string('title');
            $t->text('body');
            $t->boolean('is_published')->default(false);
            $t->timestamp('published_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('programme_resources', function (Blueprint $t) {
            $t->id();
            $t->string('programme_key', 40)->index();
            $t->string('title');
            $t->text('description')->nullable();
            $t->string('kind', 20)->default('link');               // link | document | video
            $t->string('url', 1000)->nullable();
            $t->string('file_path', 500)->nullable();
            $t->boolean('is_published')->default(false);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        // A benefit ADVERTISED on a flyer. Amounts/values are deliberately absent: nothing here is a promise.
        Schema::create('programme_benefits', function (Blueprint $t) {
            $t->id();
            $t->string('programme_key', 40)->index();
            $t->string('benefit_key', 60);
            $t->string('title');
            $t->text('information')->nullable();                   // staff-written programme information
            $t->boolean('advertised_on_flyer')->default(true);
            $t->boolean('rules_active')->default(false);           // stays false until Management defines + activates the rules; no decisions can be recorded while false
            $t->timestamps();
            $t->unique(['programme_key', 'benefit_key']);
        });

        // Per participant: advertised -> (eligible) -> approved -> issued. Recording a state NEVER creates a wallet / ledger / transaction.
        Schema::create('programme_benefit_decisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('benefit_id')->constrained('programme_benefits')->cascadeOnDelete();
            $t->foreignId('enrolment_id')->constrained('programme_enrolments')->cascadeOnDelete();
            $t->string('state', 20);                               // eligible | approved | issued | declined
            $t->text('note')->nullable();                          // staff-only; never returned to the participant
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['benefit_id', 'enrolment_id']);
        });

        Schema::create('programme_notifications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('participant_id')->constrained('programme_participants')->cascadeOnDelete();
            $t->foreignId('enrolment_id')->nullable()->constrained('programme_enrolments')->cascadeOnDelete();
            $t->string('type', 40);
            $t->string('title');
            $t->text('message')->nullable();
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
        });

        // Participant-visible history of what happened on their enrolment.
        Schema::create('programme_activity_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('enrolment_id')->constrained('programme_enrolments')->cascadeOnDelete();
            $t->string('action', 60);
            $t->string('summary')->nullable();
            $t->string('actor_type', 20)->default('participant');   // participant | staff | system
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('programme_support_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('enrolment_id')->constrained('programme_enrolments')->cascadeOnDelete();
            $t->string('subject');
            $t->text('body');
            $t->string('status', 20)->default('open');             // open | answered | closed
            $t->text('reply')->nullable();
            $t->foreignId('replied_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('replied_at')->nullable();
            $t->timestamps();
        });

        // Staff audit trail for programme administration (separate from the investor FinancialAuditLog on purpose).
        Schema::create('programme_audit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('actor_role', 40)->nullable();
            $t->string('action', 80);
            $t->string('programme_key', 40)->nullable()->index();
            $t->string('entity_type', 60)->nullable();
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->json('details')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        foreach (['programme_audit_logs', 'programme_support_requests', 'programme_activity_logs', 'programme_notifications', 'programme_benefit_decisions',
                  'programme_benefits', 'programme_resources', 'programme_announcements', 'programme_task_assignments', 'programme_tasks',
                  'programme_enrolments', 'programme_participants', 'programme_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
