<?php
// LOCATION: database/migrations/2026_12_05_100001_create_programme_needs_table.php   (NEW — 2027 programmes needs calendar)
// ADDITIVE ONLY: one new table. A participant lists what they need and when ("plan your needs & share on calendar"). It holds no money,
// projected gains or amounts — only a description and a date. Staff can read it to plan support.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('programme_needs')) {
            return;
        }
        Schema::create('programme_needs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enrolment_id')->constrained('programme_enrolments')->cascadeOnDelete();
            $table->string('title', 160);
            $table->date('needed_on');
            $table->text('note')->nullable();
            $table->timestamps();
            $table->index(['enrolment_id', 'needed_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('programme_needs');
    }
};
