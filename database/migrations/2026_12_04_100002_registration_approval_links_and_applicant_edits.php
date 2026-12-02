<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Forward-only, additive. Nothing existing is renamed, narrowed or dropped; no investor / wallet / ledger / KYC / financial table is touched.
//  1. registration_form_submissions: Registration Team recommendation columns + `original_answers` (the as-submitted answers, kept the first
//     time staff correct anything so the original submission is never lost).
//  2. registration_form_submission_revisions: one row per staff correction (field, old, new, reason, actor, time). Append-only.
//  3. registration_portal_links: the Management-controlled link from a Registration application to a programme enrolment OR an Applicant
//     Portal application. UNIQUE(submission_id, target) makes a repeated "approve and enrol" / "grant portal access" impossible to duplicate.
//  4. portal_invitations: one-time, expiring, hashed set-password links for programme participants and Applicant Portal accounts.
// Each create is guarded by hasTable / hasColumn so the migration is safe on a database where part of it already ran.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registration_form_submissions', function (Blueprint $t) {
            if (!Schema::hasColumn('registration_form_submissions', 'recommendation')) {
                $t->string('recommendation', 20)->nullable();             // approve | reject | further_review
                $t->foreignId('recommended_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('recommended_at')->nullable();
                $t->text('recommendation_note')->nullable();
            }
            if (!Schema::hasColumn('registration_form_submissions', 'original_answers')) {
                $t->json('original_answers')->nullable();
            }
        });

        if (!Schema::hasTable('registration_form_submission_revisions')) {
            Schema::create('registration_form_submission_revisions', function (Blueprint $t) {
                $t->id();
                $t->foreignId('submission_id')->constrained('registration_form_submissions')->restrictOnDelete();
                $t->string('field_key', 80);
                $t->string('field_label', 200)->nullable();
                $t->json('old_value')->nullable();
                $t->json('new_value')->nullable();
                $t->text('reason');
                $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $t->string('actor_name', 160)->nullable();
                $t->timestamp('created_at')->useCurrent();
                $t->index(['submission_id', 'created_at'], 'rfs_revisions_submission_created_idx');   // explicit: the default name exceeds MySQL's 64-character limit
            });
        }

        if (!Schema::hasTable('registration_portal_links')) {
            Schema::create('registration_portal_links', function (Blueprint $t) {
                $t->id();
                $t->foreignId('submission_id')->constrained('registration_form_submissions')->restrictOnDelete();
                $t->string('target', 20);                                  // programme | applicant_portal
                $t->string('programme_key', 40)->nullable();
                $t->unsignedBigInteger('target_id')->nullable();           // programme_enrolments.id | applicant_applications.id
                $t->string('target_reference', 40)->nullable();
                $t->string('account_type', 30)->nullable();                // programme_participant | applicant_account
                $t->unsignedBigInteger('account_id')->nullable();
                $t->string('status', 20)->default('pending');              // pending | linked | failed
                $t->string('outcome', 40)->nullable();                     // created | linked_existing | failed:<code>
                $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('linked_at')->nullable();
                $t->timestamps();
                $t->unique(['submission_id', 'target']);
                $t->index(['target', 'target_id']);
            });
        }

        if (!Schema::hasTable('portal_invitations')) {
            Schema::create('portal_invitations', function (Blueprint $t) {
                $t->id();
                $t->string('portal', 20);                                  // programme | applicant
                $t->unsignedBigInteger('account_id');
                $t->string('email', 190);
                $t->char('token_hash', 64)->unique();
                $t->timestamp('expires_at');
                $t->timestamp('accepted_at')->nullable();
                $t->timestamp('revoked_at')->nullable();
                $t->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
                $t->foreignId('submission_id')->nullable()->constrained('registration_form_submissions')->nullOnDelete();
                $t->timestamps();
                $t->index(['portal', 'account_id']);
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: these tables hold audit history and Management decisions. Do not roll back in production.
    }
};
