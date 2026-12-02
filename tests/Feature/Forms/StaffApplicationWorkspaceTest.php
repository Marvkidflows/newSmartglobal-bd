<?php
// LOCATION: tests/Feature/Forms/StaffApplicationWorkspaceTest.php   (NEW)   WRITTEN, NOT EXECUTED (no PHP runtime in the build environment).
// Registration Team application workspace: scope, filters, review, decisions, assignment, notes, staff documents, history, permissions.

namespace Tests\Feature\Forms;

use App\Mail\RegistrationApplicantMail;
use App\Models\RegistrationForm;
use App\Models\RegistrationFormFile;
use App\Models\RegistrationFormSubmission;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class StaffApplicationWorkspaceTest extends FormsTestCase
{
    private RegistrationForm $form;

    protected function setUp(): void
    {
        parent::setUp();
        $this->form = $this->publishedForm(['title' => 'Recruitment', 'category' => 'recruitment']);
    }

    private function apply1(array $over = [], ?RegistrationForm $form = null): RegistrationFormSubmission
    {
        $r = $this->submitApplication($form ?? $this->form, $this->validAnswers($over));

        return RegistrationFormSubmission::where('reference', $r['reference'])->firstOrFail();
    }

    private function url(RegistrationFormSubmission $s, string $suffix = ''): string
    {
        return "/api/registration/form-applications/{$s->id}{$suffix}";
    }

    // ── access & scope ──────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function test_only_registration_staff_and_admin_can_open_the_application_workspace(): void
    {
        $s = $this->apply1();

        $this->getJson('/api/registration/form-applications')->assertStatus(401);
        foreach (['financial', 'investor', 'marvflow'] as $who) {
            $this->asUser($this->{$who})->getJson('/api/registration/form-applications')->assertStatus(403);
            $this->asUser($this->{$who})->getJson($this->url($s))->assertStatus(403);
            $this->asUser($this->{$who})->postJson($this->url($s, '/notes'), ['note' => 'x'])->assertStatus(403);
        }
    }

    public function test_a_member_sees_the_unassigned_pool_and_their_own_but_not_a_colleagues_applications(): void
    {
        $pool  = $this->apply1(['full_name' => 'Pool Person']);
        $mine  = $this->apply1(['full_name' => 'Mine Person']);
        $other = $this->apply1(['full_name' => 'Other Person']);
        $otherMember = User::factory()->create(['role' => 'registration_member', 'status' => 'active', 'name' => 'Other Member']);
        $mine->update(['assigned_to' => $this->member->id]);
        $other->update(['assigned_to' => $otherMember->id]);

        $names = array_column($this->asUser($this->member)->getJson('/api/registration/form-applications')->json('data'), 'applicant_name');
        $this->assertEqualsCanonicalizing(['Pool Person', 'Mine Person'], $names);

        $this->asUser($this->member)->getJson($this->url($other))->assertStatus(403);
        $this->asUser($this->member)->postJson($this->url($other, '/notes'), ['note' => 'peek'])->assertStatus(403);
        $this->asUser($this->member)->getJson($this->url($pool))->assertOk();
    }

    public function test_leads_and_management_see_every_application(): void
    {
        $a = $this->apply1();
        $b = $this->apply1();
        $b->update(['assigned_to' => $this->member->id]);

        foreach (['lead', 'admin'] as $who) {
            $this->asUser($this->{$who})->getJson('/api/registration/form-applications')->assertJsonPath('meta.total', 2);
            $this->asUser($this->{$who})->getJson($this->url($b))->assertOk();
        }
    }

    public function test_applications_can_be_filtered_by_form_category_programme_status_department_officer_date_and_text(): void
    {
        $prog = $this->publishedForm(['title' => 'Kids', 'category' => 'programme', 'programme_name' => 'Alpha', 'responsible_department' => 'Programmes']);
        $a = $this->apply1(['full_name' => 'Alice Alpha', 'email' => 'alice@example.test']);
        $b = $this->apply1(['full_name' => 'Bob Beta', 'email' => 'bob@example.test'], $prog);
        $b->update(['status' => 'under_review', 'assigned_to' => $this->lead->id]);
        $a->update(['submitted_at' => now()->subDays(30)]);
        $list = fn (string $qs) => array_column($this->asUser($this->admin)->getJson('/api/registration/form-applications?' . $qs)->json('data'), 'applicant_name');

        $this->assertSame(['Bob Beta'], $list('form_id=' . $prog->id));
        $this->assertSame(['Bob Beta'], $list('category=programme'));
        $this->assertSame(['Bob Beta'], $list('programme=Alpha'));
        $this->assertSame(['Bob Beta'], $list('status=under_review'));
        $this->assertSame(['Bob Beta'], $list('department=Programmes'));
        $this->assertSame(['Bob Beta'], $list('assigned=' . $this->lead->id));
        $this->assertSame(['Alice Alpha'], $list('assigned=none'));
        $this->assertSame(['Bob Beta'], $list('from=' . now()->subDays(5)->format('Y-m-d')));
        $this->assertSame(['Alice Alpha'], $list('q=alice@example'));
        $this->assertSame(['Alice Alpha'], $list('q=' . $a->reference));
    }

    public function test_the_workspace_meta_lists_forms_statuses_officers_and_the_users_abilities(): void
    {
        $this->asUser($this->lead)->getJson('/api/registration/form-applications-meta')->assertOk()
            ->assertJsonCount(6, 'statuses')->assertJsonPath('permissions.decide_applications', true)->assertJsonPath('forms.0.title', 'Recruitment');
        $this->asUser($this->member)->getJson('/api/registration/form-applications-meta')->assertJsonPath('permissions.decide_applications', false);
    }

    // ── detail, notes, history ──────────────────────────────────────────────────────────────────────────────────────────────────
    public function test_staff_see_answers_documents_contact_details_and_the_full_history(): void
    {
        $r = $this->submitApplication($this->form, null, ['cv' => [$this->pdf('cv.pdf')]]);
        $s = RegistrationFormSubmission::where('reference', $r['reference'])->first();

        $d = $this->asUser($this->member)->getJson($this->url($s))->assertOk()->json('data');

        $this->assertSame('+234 801 234 5678', $d['applicant_phone']);
        $this->assertSame('cv.pdf', $d['files'][0]['name']);
        $this->assertSame('submitted', $d['events'][0]['type']);
        $this->assertContains('under_review', $d['allowed_transitions']);
        $this->assertNotContains('approved', $d['allowed_transitions'], 'a member is not offered decisions');
        $lead = $this->asUser($this->lead)->getJson($this->url($s))->json('data.allowed_transitions');
        $this->assertContains('rejected', $lead, 'a Registration Lead still decides rejections');
        $this->assertNotContains('approved', $lead, 'final approval is Management-only; the Lead records a recommendation');
        $this->app['auth']->forgetGuards();
        $this->assertContains('approved', $this->asUser($this->admin)->getJson($this->url($s))->json('data.allowed_transitions'));
    }

    public function test_internal_notes_are_private_staff_events_with_the_author(): void
    {
        $s = $this->apply1();

        $this->asUser($this->member)->postJson($this->url($s, '/notes'), ['note' => 'Phone number checked'])->assertStatus(201);
        $this->asUser($this->member)->postJson($this->url($s, '/notes'), ['note' => '   '])->assertStatus(422);

        $e = $s->events()->where('type', 'note_added')->firstOrFail();
        $this->assertSame(['staff', 'Rhea Member', 'Phone number checked'], [$e->visibility, $e->actor_name, $e->note]);
    }

    // ── status workflow & decisions ─────────────────────────────────────────────────────────────────────────────────────────────
    public function test_a_member_may_start_a_review_but_not_decide(): void
    {
        $s = $this->apply1();

        $this->asUser($this->member)->postJson($this->url($s, '/status'), ['status' => 'under_review'])->assertOk()->assertJsonPath('data.status', 'under_review');
        foreach (['approved', 'rejected', 'closed'] as $to) {
            $this->asUser($this->member)->postJson($this->url($s, '/status'), ['status' => $to, 'reason' => 'Because reasons'])->assertStatus(403);
        }
        $this->assertSame('under_review', $s->fresh()->status);
    }

    public function test_management_gives_final_approval_and_the_decision_is_recorded_with_who_when_and_why(): void
    {
        $s = $this->apply1();

        // Final approval is Management's (SSI instruction §3): a Registration Lead is refused and only recommends.
        $this->asUser($this->lead)->postJson($this->url($s, '/status'), ['status' => 'approved', 'public_note' => 'Welcome'])->assertStatus(403);
        $this->assertSame('submitted', $s->fresh()->status);

        $this->asUser($this->admin)->postJson($this->url($s, '/status'), ['status' => 'approved', 'public_note' => 'Welcome'])->assertOk();

        $s = $s->fresh();
        $this->assertSame([$this->admin->id, 'Welcome', 'approved'], [$s->decided_by, $s->decision_note, $s->status]);
        $this->assertNotNull($s->decided_at);
        $e = $s->events()->where('type', 'status_changed')->firstOrFail();
        $this->assertSame(['submitted', 'approved', 'Ada Admin'], [$e->from_status, $e->to_status, $e->actor_name]);
    }

    public function test_rejecting_and_closing_need_a_reason_approval_does_not(): void
    {
        $s = $this->apply1();

        $this->asUser($this->lead)->postJson($this->url($s, '/status'), ['status' => 'rejected'])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->asUser($this->lead)->postJson($this->url($s, '/status'), ['status' => 'rejected', 'reason' => 'Not eligible'])->assertOk();
        $this->assertSame('Not eligible', $s->events()->where('type', 'status_changed')->first()->meta['reason']);
    }

    public function test_invalid_transitions_are_refused_and_reopening_needs_a_lead_and_a_reason(): void
    {
        $s = $this->apply1();
        $this->asUser($this->admin)->postJson($this->url($s, '/status'), ['status' => 'approved'])->assertOk();   // final approval: Management

        $this->asUser($this->lead)->postJson($this->url($s, '/status'), ['status' => 'rejected', 'reason' => 'Changed mind'])->assertStatus(409);
        $this->asUser($this->lead)->postJson($this->url($s, '/status'), ['status' => 'nonsense'])->assertStatus(422);
        $this->asUser($this->member)->postJson($this->url($s, '/status'), ['status' => 'under_review'])->assertStatus(403);
        $this->asUser($this->lead)->postJson($this->url($s, '/status'), ['status' => 'under_review'])->assertStatus(422);
        $this->asUser($this->lead)->postJson($this->url($s, '/status'), ['status' => 'under_review', 'reason' => 'New evidence arrived'])->assertOk();

        $s = $s->fresh();
        $this->assertSame('under_review', $s->status);
        $this->assertNull($s->decided_at);
    }

    public function test_pending_information_is_only_set_through_the_request_information_action(): void
    {
        $s = $this->apply1();

        $this->asUser($this->member)->postJson($this->url($s, '/status'), ['status' => 'pending_information'])->assertStatus(422);
    }

    public function test_application_statuses_never_touch_account_statuses(): void
    {
        $s = $this->apply1(['email' => $this->investor->email]);

        $this->asUser($this->lead)->postJson($this->url($s, '/status'), ['status' => 'rejected', 'reason' => 'Not suitable'])->assertOk();

        $this->assertSame('active', $this->investor->fresh()->status);
    }

    // ── requesting information ──────────────────────────────────────────────────────────────────────────────────────────────────
    public function test_requesting_information_moves_the_application_tells_the_applicant_and_emails_them(): void
    {
        $s = $this->apply1(['email' => 'ada@example.test']);

        $this->asUser($this->member)->postJson($this->url($s, '/request-info'), ['message' => 'Please upload a passport photo'])->assertOk()->assertJsonPath('data.status', 'pending_information');

        Mail::assertSent(RegistrationApplicantMail::class, fn ($m) => $m->hasTo('ada@example.test') && str_contains($m->messageBody, 'Please upload a passport photo') && str_contains($m->messageBody, $s->reference));
        $this->assertDatabaseHas('registration_form_submission_events', ['submission_id' => $s->id, 'type' => 'information_requested', 'visibility' => 'applicant']);
    }

    public function test_information_cannot_be_requested_on_a_decided_application_or_with_an_empty_message(): void
    {
        $s = $this->apply1();
        $this->asUser($this->member)->postJson($this->url($s, '/request-info'), ['message' => ''])->assertStatus(422);

        $this->asUser($this->lead)->postJson($this->url($s, '/status'), ['status' => 'closed', 'reason' => 'Duplicate application'])->assertOk();
        $this->asUser($this->member)->postJson($this->url($s, '/request-info'), ['message' => 'More?'])->assertStatus(409);
    }

    // ── assignment ──────────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function test_a_member_can_take_an_unassigned_application_and_release_it_but_not_assign_others(): void
    {
        $s = $this->apply1();

        $this->asUser($this->member)->postJson($this->url($s, '/assign'), ['assigned_to' => $this->member->id])->assertOk()->assertJsonPath('data.assigned_to', $this->member->id);
        $this->asUser($this->member)->postJson($this->url($s, '/assign'), ['assigned_to' => $this->lead->id])->assertStatus(403);
        $this->asUser($this->member)->postJson($this->url($s, '/assign'), ['assigned_to' => $this->member->id, 'department' => 'Elsewhere'])->assertStatus(403);
        $this->asUser($this->member)->postJson($this->url($s, '/assign'), ['assigned_to' => null])->assertOk()->assertJsonPath('data.assigned_to', null);
    }

    public function test_a_lead_assigns_reassigns_and_sets_the_department_and_the_officer_is_told(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $s = $this->apply1();

        $this->asUser($this->lead)->postJson($this->url($s, '/assign'), ['assigned_to' => $this->member->id, 'department' => 'Support'])->assertOk()
            ->assertJsonPath('data.assigned_to', $this->member->id)->assertJsonPath('data.department', 'Support');
        \Illuminate\Support\Facades\Notification::assertSentTo($this->member, \App\Notifications\RegistrationAlertNotification::class);

        $this->asUser($this->admin)->postJson($this->url($s, '/assign'), ['assigned_to' => $this->lead->id])->assertOk();
        $e = $s->events()->where('type', 'assigned')->get();
        $this->assertCount(2, $e);
        $this->assertSame([$this->member->id, $this->lead->id], [$e[0]->meta['to_user'], $e[1]->meta['to_user']]);
    }

    public function test_the_assignee_must_be_active_registration_staff(): void
    {
        $s = $this->apply1();
        $inactive = User::factory()->create(['role' => 'registration_member', 'status' => 'suspended']);

        foreach ([$this->investor->id, $this->financial->id, $inactive->id, 999999] as $bad) {
            $this->asUser($this->lead)->postJson($this->url($s, '/assign'), ['assigned_to' => $bad])->assertStatus(422)->assertJsonValidationErrors('assigned_to');
        }
        $this->assertNull($s->fresh()->assigned_to);
    }

    // ── staff documents ─────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function test_staff_can_attach_internal_documents_and_every_download_is_audited(): void
    {
        $r = $this->submitApplication($this->form, null, ['cv' => [$this->pdf('cv.pdf')]]);
        $s = RegistrationFormSubmission::where('reference', $r['reference'])->first();

        $this->asUser($this->member)->post($this->url($s, '/files'), ['file' => $this->pdf('verification.pdf')], ['Accept' => 'application/json'])->assertStatus(201);
        $internal = RegistrationFormFile::where('submission_id', $s->id)->where('staff_only', true)->firstOrFail();
        $cv = RegistrationFormFile::where('submission_id', $s->id)->where('staff_only', false)->firstOrFail();

        foreach ([$internal, $cv] as $file) {
            $res = $this->asUser($this->member)->get($this->url($s, "/files/{$file->id}"))->assertOk();
            $this->assertStringContainsString('attachment', (string) $res->headers->get('Content-Disposition'));
            $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        }
        $this->assertSame(2, $s->events()->where('type', 'document_viewed')->count());
        $this->assertSame(1, $s->events()->where('type', 'staff_file_added')->count());
    }

    public function test_documents_are_not_reachable_outside_a_staff_members_scope_or_through_another_application(): void
    {
        $r = $this->submitApplication($this->form, null, ['cv' => [$this->pdf('cv.pdf')]]);
        $s = RegistrationFormSubmission::where('reference', $r['reference'])->first();
        $other = $this->apply1();
        $file = RegistrationFormFile::where('submission_id', $s->id)->firstOrFail();
        $s->update(['assigned_to' => $this->lead->id]);

        $this->asUser($this->member)->get($this->url($s, "/files/{$file->id}"))->assertStatus(403);
        $this->asUser($this->lead)->get($this->url($other, "/files/{$file->id}"))->assertStatus(404);
        $this->asUser($this->financial)->get($this->url($s, "/files/{$file->id}"))->assertStatus(403);
        $this->asGuest()->getJson($this->url($s, "/files/{$file->id}"))->assertStatus(401);
    }

    public function test_staff_cannot_attach_executables_as_documents(): void
    {
        $s = $this->apply1();

        $this->asUser($this->member)->post($this->url($s, '/files'), ['file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('run.exe', 'MZ')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame(0, RegistrationFormFile::count());
    }

    // ── history ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function test_the_complete_activity_and_decision_history_is_kept_in_order(): void
    {
        $s = $this->apply1();
        $this->asUser($this->member)->postJson($this->url($s, '/assign'), ['assigned_to' => $this->member->id])->assertOk();
        $this->asUser($this->member)->postJson($this->url($s, '/notes'), ['note' => 'Checked'])->assertStatus(201);
        $this->asUser($this->member)->postJson($this->url($s, '/request-info'), ['message' => 'Need more'])->assertOk();
        $this->asUser($this->admin)->postJson($this->url($s, '/status'), ['status' => 'approved', 'public_note' => 'Done'])->assertOk();   // final approval: Management

        $events = $this->asUser($this->lead)->getJson($this->url($s))->json('data.events');

        // each email the system sends is itself recorded (staff-only) right after the action that caused it
        $this->assertSame(
            ['submitted', 'email_sent', 'assigned', 'note_added', 'information_requested', 'email_sent', 'status_changed', 'email_sent'],
            array_column($events, 'type')
        );
        $this->assertSame(['applicant', 'staff', 'staff', 'staff', 'applicant', 'staff', 'applicant', 'staff'], array_column($events, 'visibility'));
        $this->assertSame([null, null, null, null, 'submitted', null, 'pending_information', null], array_column($events, 'from_status'));
    }

    public function test_events_cannot_be_edited_or_removed_through_the_application(): void
    {
        $s = $this->apply1();
        $event = $s->events()->first();

        $this->expectException(\LogicException::class);
        $event->update(['note' => 'tampered']);
    }
}
