<?php
// Admin <-> Registration Team messaging (Dec 2026) REUSES the existing staff_messages table (the Admin <-> Financial channel) instead of a new
// messaging system. Additive only:
//   channel          'financial' (DEFAULT — every existing row stays in the Admin <-> Financial channel, unchanged) | 'registration'
//   conversation_id  root message id of a registration conversation (the root points at itself). NULL for the financial channel.
//   recipient_scope  registration channel: 'management' | 'registration_team' | 'member'   recipient_id = the member when scope = member
//   kind             message | instruction | correction | announcement
//   context_type/id  optional link to a form ('form') or a form application ('application')
//   attachment_*     one optional private attachment (stored on the private team_documents disk, never a public URL)
// New table staff_message_reads: per user, the last message read in each registration conversation (unread counts). Rollback drops only these.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_messages', function (Blueprint $t) {
            if (! Schema::hasColumn('staff_messages', 'channel')) {
                $t->string('channel', 20)->default('financial')->index();
                $t->unsignedBigInteger('conversation_id')->nullable()->index();
                $t->string('recipient_scope', 20)->nullable();
                $t->unsignedBigInteger('recipient_id')->nullable()->index();
                $t->string('kind', 20)->nullable();
                $t->string('context_type', 20)->nullable();
                $t->unsignedBigInteger('context_id')->nullable();
                $t->string('attachment_path', 255)->nullable();
                $t->string('attachment_name', 190)->nullable();
                $t->string('attachment_mime', 120)->nullable();
                $t->unsignedInteger('attachment_size')->nullable();
            }
        });

        if (! Schema::hasTable('staff_message_reads')) {
            Schema::create('staff_message_reads', function (Blueprint $t) {
                $t->id();
                $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $t->unsignedBigInteger('conversation_id');
                $t->unsignedBigInteger('last_read_message_id')->default(0);
                $t->timestamps();
                $t->unique(['user_id', 'conversation_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_message_reads');
        Schema::table('staff_messages', function (Blueprint $t) {
            foreach (['channel', 'conversation_id', 'recipient_scope', 'recipient_id', 'kind', 'context_type', 'context_id', 'attachment_path', 'attachment_name', 'attachment_mime', 'attachment_size'] as $c) {
                if (Schema::hasColumn('staff_messages', $c)) {
                    if (in_array($c, ['channel', 'conversation_id', 'recipient_id'], true)) {
                        $t->dropIndex([$c]);
                    }
                    $t->dropColumn($c);
                }
            }
        });
    }
};
