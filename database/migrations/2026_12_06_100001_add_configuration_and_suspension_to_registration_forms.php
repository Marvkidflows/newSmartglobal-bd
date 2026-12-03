<?php
// Registration refinement (Dec 2026). Additive only: three nullable columns + one JSON column on registration_forms. Existing rows are untouched
// (configuration NULL = the defaults in config/forms.php; not suspended). Rollback drops only these columns.
//   configuration      per-form requirements set by the Registration Team (not eligible, documents, scoring, assignment rule, notifications ...)
//   suspended_*        Management suspension: a suspended form is offline and the Registration Team cannot republish it until Management lifts it.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registration_forms', function (Blueprint $t) {
            if (! Schema::hasColumn('registration_forms', 'configuration')) {
                $t->json('configuration')->nullable();
            }
            if (! Schema::hasColumn('registration_forms', 'suspended_at')) {
                $t->timestamp('suspended_at')->nullable();
                $t->unsignedBigInteger('suspended_by')->nullable();
                $t->string('suspension_reason', 500)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('registration_forms', function (Blueprint $t) {
            foreach (['configuration', 'suspended_at', 'suspended_by', 'suspension_reason'] as $c) {
                if (Schema::hasColumn('registration_forms', $c)) {
                    $t->dropColumn($c);
                }
            }
        });
    }
};
