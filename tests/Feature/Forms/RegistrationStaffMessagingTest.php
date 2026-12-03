<?php
// LOCATION: tests/Feature/Forms/RegistrationStaffMessagingTest.php   (Dec 2026 — Management <-> Registration Team messaging)
// Two-way internal messages on the existing staff_messages table (channel 'registration'), unread counts, permissions, form/application context,
// private attachments, and that the Admin <-> Financial channel and the MarvFlow channel are unaffected. Registration staff can also reach the
// MarvFlow Team Dashboard through the existing "Contact Development Team" requests.

namespace Tests\Feature\Forms;

use App\Models\StaffMessage;
use App\Models\TeamRequest;
use App\Models\User;
use App\Notifications\RegistrationAlertNotification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

class RegistrationStaffMessagingTest extends FormsTestCase
{
    private const BASE = '/api/registration/staff-messages';

    public function test_management_and_the_registration_team_message_each_other_in_both_directions(): void
    {
        Notification::fake();

        // Management -> whole team, as an instruction linked to a form.
        $form = $this->makeForm(['slug' => 'kids-2027']);
        $c = $this->asUser($this->admin)->postJson(self::BASE, [
            'subject' => 'Kids Future questions', 'body' => 'Please add the guardian relationship question.', 'kind' => 'instruction',
            'recipient' => 'registration_team', 'context_type' => 'form', 'context_id' => $form->id,
        ])->assertCreated()->json('data');
        $this->assertSame('Whole Registration Team', $c['to']['label']);
        $this->assertSame('Management', $c['from']['role_label']);
        $this->assertSame('Form: ' . $form->title, $c['context']['label']);
        Notification::assertSentTo([$this->member, $this->lead], RegistrationAlertNotification::class);
        Notification::assertNotSentTo($this->financial, RegistrationAlertNotification::class);

        // The member sees it as unread, opens it (now read) and replies; Management is alerted.
        $this->app['auth']->forgetGuards();
        $this->asUser($this->member)->getJson(self::BASE . '/unread-count')->assertOk()->assertJsonPath('unread', 1);
        $thread = $this->asUser($this->member)->getJson(self::BASE . '/' . $c['id'])->assertOk()->json('data');
        $this->assertSame('Please add the guardian relationship question.', $thread['messages'][0]['body']);
        $this->assertSame('Whole Registration Team', $thread['messages'][0]['to_label']);
        $this->asUser($this->member)->getJson(self::BASE . '/unread-count')->assertJsonPath('unread', 0);
        $this->asUser($this->member)->postJson(self::BASE . '/' . $c['id'] . '/reply', ['body' => 'Done — added and saved.'])->assertCreated()
            ->assertJsonPath('data.to_label', 'Management')->assertJsonPath('data.sender.role_label', 'Registration Officer');
        Notification::assertSentTo($this->admin, RegistrationAlertNotification::class);

        // Management sees the reply as unread; the lead (who has not opened it) sees 2.
        $this->app['auth']->forgetGuards();
        $this->asUser($this->admin)->getJson(self::BASE . '/unread-count')->assertJsonPath('unread', 1);
        $this->app['auth']->forgetGuards();
        $this->asUser($this->lead)->getJson(self::BASE . '/unread-count')->assertJsonPath('unread', 2);

        // A team member starts a conversation: it always goes to Management, whatever recipient the client sends.
        $this->app['auth']->forgetGuards();
        $up = $this->asUser($this->member)->postJson(self::BASE, ['subject' => 'Question about Family Benefits', 'body' => 'Can investors\' cousins apply?', 'recipient' => 'member:' . $this->lead->id])
            ->assertCreated()->json('data');
        $this->assertSame('management', $up['to']['scope']);
        $this->app['auth']->forgetGuards();
        $this->asUser($this->admin)->postJson(self::BASE . '/' . $up['id'] . '/reply', ['body' => 'Yes, list them as family.'])->assertCreated()
            ->assertJsonPath('data.to_label', $this->member->name);

        // The context filter finds the form's conversation.
        $this->assertCount(1, $this->asUser($this->admin)->getJson(self::BASE . '?context_type=form&context_id=' . $form->id)->json('data'));
    }

    public function test_conversations_are_private_to_the_right_people(): void
    {
        $other = User::factory()->create(['role' => 'registration_member', 'status' => 'active', 'name' => 'Other Officer']);
        $direct = $this->asUser($this->admin)->postJson(self::BASE, ['subject' => 'Your performance', 'body' => 'Private note.', 'recipient' => 'member:' . $this->member->id])->assertCreated()->json('data');
        $this->app['auth']->forgetGuards();
        $mine = $this->asUser($this->member)->postJson(self::BASE, ['subject' => 'Leave request', 'body' => 'Away on Friday.'])->assertCreated()->json('data');

        // Another officer sees neither; a lead (supervisor) and Management see both.
        $this->app['auth']->forgetGuards();
        $this->asUser($other)->getJson(self::BASE . '/' . $direct['id'])->assertNotFound();
        $this->asUser($other)->getJson(self::BASE . '/' . $mine['id'])->assertNotFound();
        $this->asUser($other)->postJson(self::BASE . '/' . $direct['id'] . '/reply', ['body' => 'x'])->assertNotFound();
        $this->assertSame([], $this->asUser($other)->getJson(self::BASE)->json('data'));
        $this->app['auth']->forgetGuards();
        $this->assertCount(2, $this->asUser($this->lead)->getJson(self::BASE)->json('data'));

        // Nobody outside Management / the Registration Team reaches the channel.
        foreach (['financial', 'marvflow', 'investor'] as $who) {
            $this->app['auth']->forgetGuards();
            $this->asUser($this->{$who})->getJson(self::BASE)->assertStatus(403);
            $this->asUser($this->{$who})->postJson(self::BASE, ['subject' => 'x', 'body' => 'y'])->assertStatus(403);
        }
        $this->app['auth']->forgetGuards();
        $this->asGuest()->getJson(self::BASE)->assertStatus(401);

        // A restricted account cannot use messaging.
        $this->member->forceFill(['status' => 'suspended'])->save();
        $this->app['auth']->forgetGuards();
        $this->asUser($this->member->fresh())->getJson(self::BASE)->assertStatus(403);
    }

    public function test_the_admin_financial_channel_is_unchanged_and_never_shows_registration_conversations(): void
    {
        $this->asUser($this->admin)->postJson(self::BASE, ['subject' => 'Team only', 'body' => 'Registration matter.'])->assertCreated();
        $this->app['auth']->forgetGuards();
        $this->asUser($this->financial)->postJson('/api/financial/staff-messages', ['body' => 'Finance matter.'])->assertCreated();

        $this->app['auth']->forgetGuards();
        $bodies = collect($this->asUser($this->admin)->getJson('/api/admin/staff-messages')->assertOk()->json('messages'))->pluck('body')->all();
        $this->assertSame(['Finance matter.'], $bodies);
        $this->assertSame('financial', StaffMessage::where('body', 'Finance matter.')->value('channel'));

        // The Financial Team's own view of its channel never contains Registration Team conversations either.
        $this->app['auth']->forgetGuards();
        $fin = collect($this->asUser($this->financial)->getJson('/api/financial/staff-messages')->assertOk()->json('messages'));
        $this->assertSame(['Finance matter.'], $fin->pluck('body')->all());
        $this->assertNull($fin->firstWhere('subject', 'Team only'));

        // And a Registration Team reply is never shown to the Financial Team.
        $this->app['auth']->forgetGuards();
        $conv = StaffMessage::where('channel', 'registration')->value('id');
        $this->asUser($this->member)->postJson(self::BASE . "/{$conv}/reply", ['body' => 'Registration reply.'])->assertCreated();
        $this->app['auth']->forgetGuards();
        $this->assertNotContains('Registration reply.', collect($this->asUser($this->financial)->getJson('/api/financial/staff-messages')->json('messages'))->pluck('body')->all());
    }

    public function test_messages_are_plain_text_and_validated(): void
    {
        $this->asUser($this->admin)->postJson(self::BASE, ['subject' => '', 'body' => 'x'])->assertStatus(422);
        $this->asUser($this->admin)->postJson(self::BASE, ['subject' => 'x', 'body' => 'y', 'recipient' => 'member:' . $this->financial->id])->assertStatus(422);
        $this->asUser($this->admin)->postJson(self::BASE, ['subject' => 'x', 'body' => 'y', 'context_type' => 'application', 'context_id' => 999999])->assertStatus(422);
        $c = $this->asUser($this->admin)->postJson(self::BASE, ['subject' => '<b>Hi</b>', 'body' => '<script>alert(1)</script>Hello'])->assertCreated()->json('data');
        $this->assertSame('Hi', $c['subject']);
        $this->assertSame('alert(1)Hello', StaffMessage::find($c['id'])->body);
    }

    public function test_attachments_are_private_and_only_reachable_by_people_who_can_see_the_conversation(): void
    {
        Storage::fake((string) config('team_documents.disk'));
        $pdf = UploadedFile::fake()->createWithContent('brief.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        $c = $this->asUser($this->admin)->post(self::BASE, ['subject' => 'Brief', 'body' => 'See attached.', 'recipient' => 'member:' . $this->member->id, 'attachment' => $pdf], ['Accept' => 'application/json'])
            ->assertCreated()->json('data');
        $thread = $this->asUser($this->admin)->getJson(self::BASE . '/' . $c['id'])->json('data');
        $att = $thread['messages'][0]['attachment'];
        $this->assertSame('brief.pdf', $att['name']);
        $stored = (string) StaffMessage::find($c['id'])->attachment_path;
        $this->assertStringStartsWith('staff-messages/', $stored);
        $this->assertStringNotContainsString($stored, json_encode($thread), 'the storage path is never exposed');
        $this->assertStringNotContainsString(basename($stored), json_encode($thread));

        $this->app['auth']->forgetGuards();
        $this->asUser($this->member)->get('/api' . $att['url'])->assertOk();
        $other = User::factory()->create(['role' => 'registration_member', 'status' => 'active']);
        $this->app['auth']->forgetGuards();
        $this->asUser($other)->get('/api' . $att['url'])->assertNotFound();
        foreach (['financial', 'marvflow', 'investor'] as $who) {
            $this->app['auth']->forgetGuards();
            $this->asUser($this->{$who})->get('/api' . $att['url'], ['Accept' => 'application/json'])->assertStatus(403);
        }
        $this->app['auth']->forgetGuards();
        $this->asGuest()->get('/api' . $att['url'], ['Accept' => 'application/json'])->assertStatus(401);

        $exe = UploadedFile::fake()->create('run.exe', 10, 'application/octet-stream');
        $this->app['auth']->forgetGuards();
        $this->asUser($this->admin)->post(self::BASE, ['subject' => 'Bad', 'body' => 'x', 'attachment' => $exe], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame(1, StaffMessage::where('channel', 'registration')->count(), 'a refused attachment sends nothing');
    }

    public function test_the_registration_team_can_contact_the_marvflow_team_dashboard(): void
    {
        Queue::fake();
        $r = $this->asUser($this->lead)->post('/api/registration/dev-requests', ['subject' => 'Form editor bug', 'message' => 'The reorder button does nothing on Safari.', 'priority' => 'normal'], ['Accept' => 'application/json'])
            ->assertCreated();
        $id = $r->json('request.id');
        $this->assertSame($this->lead->id, TeamRequest::find($id)->sender_id);

        // MarvFlow sees it on its dashboard, with the sender's role, and can reply; the lead sees the reply.
        $this->app['auth']->forgetGuards();
        $row = collect($this->asUser($this->marvflow)->getJson('/api/marvflow/requests')->assertOk()->json('requests'))->firstWhere('id', $id);
        $this->assertSame('registration_lead', $row['sender_role']);
        $this->asUser($this->marvflow)->postJson("/api/marvflow/requests/{$id}/reply", ['body' => 'Fixed in the next release.'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->asUser($this->lead)->getJson("/api/registration/dev-requests/{$id}")->assertOk()->assertJsonFragment(['body' => 'Fixed in the next release.']);

        // Own requests only.
        $this->app['auth']->forgetGuards();
        $this->asUser($this->member)->getJson("/api/registration/dev-requests/{$id}")->assertNotFound();
    }
}
