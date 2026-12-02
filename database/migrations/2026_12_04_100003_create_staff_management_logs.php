<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Forward-only, additive: Management audit history for Registration Team staff management (create/invite, role change, status change,
// bulk reassignment). Append-only; never dropped by down().
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('staff_management_logs')) return;
        Schema::create('staff_management_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('target_user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('team', 30)->default('registration');
            $t->string('action', 40);               // created | invited | role_changed | status_changed | applications_reassigned
            $t->json('details')->nullable();
            $t->text('reason')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['target_user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        // Intentionally empty: audit history is retained.
    }
};
