<?php
// LOCATION: database/migrations/2026_12_02_100001_applicant_audit_and_document_storage.php
//
// Revision 3: the audit table is created WITHOUT a cascading foreign key (see 2026_12_03_100001 for environments that already ran revision 2).
// Additive only (new table + new nullable/defaulted columns on applicant_documents). Nothing is dropped or rewritten, so documents uploaded by the
// first release keep working: their rows default to storage_driver = 'legacy_local' (the old `local` disk path).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Append-only staff/system audit trail for applicant applications. STAFF-ONLY: no applicant route reads this table.
        Schema::create('applicant_audit_logs', function (Blueprint $t) {
            $t->id();
            // NO foreign key on purpose: deleting/archiving an application (or its account) must never delete its audit history.
            $t->unsignedBigInteger('application_id')->index();
            $t->string('application_reference', 40)->nullable()->index();      // snapshot, so the trail stays attributable after the application is gone
            $t->string('actor_type', 20);                              // staff | applicant | system
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('actor_role', 40)->nullable();
            $t->string('actor_name')->nullable();                      // snapshot, so the trail stays readable if the user is later removed
            $t->string('action', 80)->index();
            $t->json('details')->nullable();
            $t->timestamp('created_at')->useCurrent()->index();
        });

        Schema::table('applicant_documents', function (Blueprint $t) {
            $t->string('storage_driver', 30)->default('legacy_local')->after('path');   // legacy_local | private | cloudinary
            $t->string('sha256', 64)->nullable()->after('size');
            $t->string('uploaded_by', 20)->default('applicant')->after('is_current');  // applicant | integration
            $t->unsignedBigInteger('reviewed_by')->nullable()->after('review_status');   // plain column (no FK): adding a foreign key to an existing table is not portable to SQLite test databases
            $t->timestamp('reviewed_at')->nullable()->after('reviewed_by');
        });
    }

    public function down(): void
    {
        Schema::table('applicant_documents', function (Blueprint $t) {
            $t->dropColumn(['storage_driver', 'sha256', 'uploaded_by', 'reviewed_by', 'reviewed_at']);
        });
        Schema::dropIfExists('applicant_audit_logs');
    }
};
