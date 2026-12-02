<?php
// LOCATION: tests/Feature/Programme/ApplicantAuditRetentionMigrationTest.php
// The corrective migration for databases that already ran revision 2 (audit table with ON DELETE CASCADE): it must keep every audit row, back-fill the
// reference snapshot and remove ONLY the cascading foreign key. Runs on the isolated test database.

namespace Tests\Feature\Programme;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Schema};
use Tests\TestCase;

class ApplicantAuditRetentionMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function revisionTwoSchema(): void
    {
        Schema::dropIfExists('applicant_audit_logs');
        Schema::create('applicant_audit_logs', function (Blueprint $t) {            // exactly the revision-2 shape: cascading FK, no reference column
            $t->id();
            $t->foreignId('application_id')->constrained('applicant_applications')->cascadeOnDelete();
            $t->string('actor_type', 20); $t->unsignedBigInteger('actor_id')->nullable(); $t->string('actor_role', 40)->nullable(); $t->string('actor_name')->nullable();
            $t->string('action', 80)->index(); $t->json('details')->nullable(); $t->timestamp('created_at')->useCurrent();
        });
    }

    private function seedApplicationWithAudit(): int
    {
        $accountId = DB::table('applicant_accounts')->insertGetId(['full_name' => 'A', 'email' => 'a@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $appId = DB::table('applicant_applications')->insertGetId(['reference' => 'APP-2026-OLD001', 'account_id' => $accountId, 'opportunity' => 'X', 'status' => 'under_review', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['application.created', 'status.changed', 'message.sent'] as $a) DB::table('applicant_audit_logs')->insert(['application_id' => $appId, 'actor_type' => 'staff', 'action' => $a, 'details' => '{}', 'created_at' => now()]);
        return $appId;
    }

    private function migrate(): void { (require base_path('database/migrations/2026_12_03_100001_make_applicant_audit_retention_safe.php'))->up(); }

    public function test_it_keeps_every_row_backfills_the_reference_and_removes_the_cascade(): void
    {
        $this->revisionTwoSchema(); $appId = $this->seedApplicationWithAudit();
        $hasCascade = fn () => collect(Schema::getForeignKeys('applicant_audit_logs'))->contains(fn ($fk) => in_array('application_id', $fk['columns'], true));
        $this->assertTrue($hasCascade());
        $this->migrate();
        $this->assertFalse($hasCascade());
        $this->assertSame(3, DB::table('applicant_audit_logs')->count());
        $this->assertSame(3, DB::table('applicant_audit_logs')->where('application_reference', 'APP-2026-OLD001')->count());
        DB::table('applicant_applications')->where('id', $appId)->delete();                      // the deletion that used to erase the history
        $this->assertSame(3, DB::table('applicant_audit_logs')->where('application_id', $appId)->count());
    }

    public function test_it_is_idempotent_and_a_no_op_on_a_fresh_schema(): void
    {
        $appId = $this->seedApplicationWithAudit();                                              // fresh (revised revision-2) schema from RefreshDatabase
        $before = DB::table('applicant_audit_logs')->count();
        $this->migrate(); $this->migrate();
        $this->assertSame($before, DB::table('applicant_audit_logs')->count());
        $this->assertSame(0, DB::table('applicant_audit_logs')->whereNull('application_id')->count());
    }

    public function test_the_down_migration_does_not_reintroduce_the_cascade(): void
    {
        $m = require base_path('database/migrations/2026_12_03_100001_make_applicant_audit_retention_safe.php');
        $m->down();
        foreach (Schema::getForeignKeys('applicant_audit_logs') as $fk) $this->assertNotContains('application_id', $fk['columns']);
    }
}
