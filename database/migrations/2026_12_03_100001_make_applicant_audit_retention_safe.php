<?php
// LOCATION: database/migrations/2026_12_03_100001_make_applicant_audit_retention_safe.php
//
// For databases that already ran revision 2, where applicant_audit_logs.application_id had ON DELETE CASCADE (deleting an application would erase its audit
// history). Idempotent and NON-DESTRUCTIVE: it adds a reference snapshot column, back-fills it from the applications that still exist, and removes ONLY the
// cascading foreign-key constraint. No audit row is deleted, rewritten or moved. On a fresh database (created by the revised 2026_12_02 migration) it does nothing.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('applicant_audit_logs')) return;

        if (!Schema::hasColumn('applicant_audit_logs', 'application_reference')) {
            Schema::table('applicant_audit_logs', fn (Blueprint $t) => $t->string('application_reference', 40)->nullable()->after('application_id')->index());
        }
        // back-fill snapshots (rows whose application still exists)
        DB::table('applicant_audit_logs')->whereNull('application_reference')->orderBy('id')->chunkById(500, function ($rows) {
            foreach ($rows as $r) {
                $ref = DB::table('applicant_applications')->where('id', $r->application_id)->value('reference');
                if ($ref) DB::table('applicant_audit_logs')->where('id', $r->id)->update(['application_reference' => $ref]);
            }
        });

        $hasCascade = collect(Schema::getForeignKeys('applicant_audit_logs'))->contains(fn ($fk) => in_array('application_id', $fk['columns'] ?? [], true));
        if ($hasCascade) {
            // by COLUMN (not by name): SQLite foreign keys are unnamed, MySQL uses the conventional name for this column.
            Schema::table('applicant_audit_logs', fn (Blueprint $t) => $t->dropForeign(['application_id']));
        }
    }

    public function down(): void
    {
        // Deliberately empty: re-adding a cascading foreign key would re-create the data-loss risk this migration removes.
    }
};
