<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Forward-only, additive:
//  1. users.status gains 'restricted'. The set only WIDENS (active, suspended, inactive, frozen, deactivated, restricted), so every existing row
//     stays valid — including legacy 'inactive' rows. No data is changed.
//  2. account_status_changes: one row per investor/staff status change (actor, previous, new, reason, timestamp). No existing table is touched.
// Safe on databases where earlier status migrations already ran. down() never narrows the enum (that could truncate rows).
return new class extends Migration
{
    private array $statuses = ['active', 'suspended', 'inactive', 'frozen', 'deactivated', 'restricted'];

    public function up(): void
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'mysql' || $driver === 'mariadb') {
            DB::statement("ALTER TABLE users MODIFY COLUMN status ENUM('" . implode("', '", $this->statuses) . "') NOT NULL DEFAULT 'active'");
        } else {
            Schema::table('users', function (Blueprint $table) {
                $table->enum('status', $this->statuses)->default('active')->change();
            });
        }

        if (!Schema::hasTable('account_status_changes')) {
            Schema::create('account_status_changes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('actor_role', 40)->nullable();
                $table->string('previous_status', 20)->nullable();
                $table->string('new_status', 20);
                $table->string('action', 40);                 // suspend | activate | freeze | unfreeze | restrict | unrestrict | deactivate | update
                $table->text('reason')->nullable();
                $table->string('source', 60)->nullable();     // admin.users | balance_adjustment | ...
                $table->string('ip', 45)->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->index(['user_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        // Intentionally does not narrow users.status and does not drop the audit history.
    }
};
