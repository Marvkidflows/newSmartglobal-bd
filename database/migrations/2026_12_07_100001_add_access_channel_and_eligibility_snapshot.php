<?php
// LOCATION: database/migrations/2026_12_07_100001_add_access_channel_and_eligibility_snapshot.php
//
// ADDITIVE ONLY (Dec 2026 access correction). Nothing is dropped, renamed or rewritten.
//   programme_participants.investor_user_id  The investor whose Investor Portal session opens this participant's programme dashboards. Set ONLY when
//                                            the application was submitted while signed in to the Investor Portal (submission channel 'investor'),
//                                            never by matching an e-mail address. NULL for public applicants (their own password + login).
//   programme_participants.email             becomes NULLABLE: an investor-linked participant has no e-mail login of its own, so it can never collide
//                                            with (or be found by) a public applicant's e-mail. The unique index stays; MySQL/SQLite allow many NULLs.
//   programme_enrolments.access_channel      'public' | 'investor' — how this enrolment is opened. Existing rows default to 'public' (what they are today).
//   registration_form_submissions.eligibility_snapshot  The audience/eligibility rules in force when the application was submitted, so a later change
//                                            to a form's audience never re-judges or converts an existing application.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('programme_participants', function (Blueprint $t) {
            $t->foreignId('investor_user_id')->nullable()->after('id')->constrained('users')->nullOnDelete();
            $t->unique('investor_user_id');
        });
        Schema::table('programme_participants', function (Blueprint $t) {
            $t->string('email')->nullable()->change();
        });
        Schema::table('programme_enrolments', function (Blueprint $t) {
            $t->string('access_channel', 16)->default('public')->after('programme_key');
        });
        Schema::table('registration_form_submissions', function (Blueprint $t) {
            $t->json('eligibility_snapshot')->nullable()->after('fields_snapshot');
        });
    }

    public function down(): void
    {
        Schema::table('registration_form_submissions', fn (Blueprint $t) => $t->dropColumn('eligibility_snapshot'));
        Schema::table('programme_enrolments', fn (Blueprint $t) => $t->dropColumn('access_channel'));
        // email is left nullable on rollback: forcing NOT NULL back would fail if investor-linked rows exist.
        Schema::table('programme_participants', function (Blueprint $t) {
            $t->dropUnique(['investor_user_id']);
            $t->dropConstrainedForeignId('investor_user_id');
        });
    }
};
