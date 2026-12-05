<?php
// LOCATION: tests/Feature/Programme/ProgrammeTasksAndContentTest.php
// Task assignment/completion, announcements, notifications, benefit states (advertised vs eligible vs approved vs issued), configurable dates.
// STATUS: written, NOT EXECUTED.

namespace Tests\Feature\Programme;

use App\Models\Programme\{ProgrammeAnnouncement, ProgrammeBenefit, ProgrammeNotification, ProgrammeTask, ProgrammeTaskAssignment};

class ProgrammeTasksAndContentTest extends ProgrammeTestCase
{
    private function publishedTask(string $key, bool $review = true): ProgrammeTask
    {
        return ProgrammeTask::create(['programme_key' => $key, 'title' => 'T-' . $key, 'status' => 'published', 'requires_review' => $review, 'created_by' => $this->lead->id]);
    }

    public function test_task_is_assigned_only_to_approved_participants_of_the_same_programme(): void
    {
        $k = $this->enrol('k@example.test', 'kids_future'); $kp = $this->enrol('kp@example.test', 'kids_future', 'under_review'); $b = $this->enrol('b@example.test', 'business_benefits');
        $t = $this->publishedTask('kids_future');
        $this->asStaff($this->lead)->postJson("/api/programmes/staff/tasks/{$t->id}/assign", ['enrolment_ids' => [$k->id, $kp->id, $b->id]])->assertOk()->assertJsonPath('assigned', 1);
        $this->assertSame([$k->id], ProgrammeTaskAssignment::pluck('enrolment_id')->all());
    }

    public function test_draft_task_cannot_be_assigned(): void
    {
        $e = $this->enrol('k@example.test', 'kids_future');
        $t = ProgrammeTask::create(['programme_key' => 'kids_future', 'title' => 'D', 'status' => 'draft']);
        $this->asStaff($this->lead)->postJson("/api/programmes/staff/tasks/{$t->id}/assign", ['enrolment_ids' => [$e->id]])->assertStatus(422);
    }

    public function test_participant_completes_a_task_that_needs_no_review_directly(): void
    {
        $e = $this->enrol('k@example.test', 'kids_future'); $t = $this->publishedTask('kids_future', false);
        $this->svc->assignTask($t, [$e->id], $this->lead);
        $a = ProgrammeTaskAssignment::first();
        $this->asParticipant($e)->postJson($this->url($e, "tasks/{$a->id}/submit"), ['response' => 'done'])->assertOk()->assertJsonPath('status', 'completed');
        $this->getJson($this->url($e))->assertJsonPath('counts.tasks_completed', 1);
    }

    public function test_reviewed_task_waits_for_staff_then_completes_or_is_returned(): void
    {
        $e = $this->enrol('k@example.test', 'kids_future'); $t = $this->publishedTask('kids_future', true);
        $this->svc->assignTask($t, [$e->id], $this->lead); $a = ProgrammeTaskAssignment::first();
        $this->asParticipant($e)->postJson($this->url($e, "tasks/{$a->id}/submit"), ['response' => 'work'])->assertOk()->assertJsonPath('status', 'submitted');
        $this->postJson($this->url($e, "tasks/{$a->id}/submit"))->assertStatus(422);                        // cannot resubmit while under review
        $this->asStaff($this->member)->postJson("/api/programmes/staff/assignments/{$a->id}/review", ['accept' => false, 'note' => 'Add detail'])->assertOk();
        $this->assertSame('returned', $a->fresh()->status);
        $this->asParticipant($e)->postJson($this->url($e, "tasks/{$a->id}/submit"), ['response' => 'more'])->assertOk();
        $this->asStaff($this->member)->postJson("/api/programmes/staff/assignments/{$a->id}/review", ['accept' => true])->assertOk();
        $this->assertSame('completed', $a->fresh()->status);
    }

    public function test_completing_tasks_creates_no_financial_record_or_benefit(): void
    {
        $e = $this->enrol('k@example.test', 'kids_future'); $t = $this->publishedTask('kids_future', false);
        $this->svc->assignTask($t, [$e->id], $this->lead); $a = ProgrammeTaskAssignment::first();
        $this->asParticipant($e)->postJson($this->url($e, "tasks/{$a->id}/submit"))->assertOk();
        $this->assertSame(0, \App\Models\WalletLedgerEntry::count() + \App\Models\Transaction::count());
        $this->assertSame(0, \App\Models\Programme\ProgrammeBenefitDecision::count());                        // completion never awards or marks eligibility
    }

    public function test_a_participant_cannot_touch_another_participants_assignment(): void
    {
        $a1 = $this->enrol('a@example.test', 'kids_future'); $a2 = $this->enrol('b@example.test', 'kids_future'); $t = $this->publishedTask('kids_future');
        $this->svc->assignTask($t, [$a1->id, $a2->id], $this->lead);
        $theirs = ProgrammeTaskAssignment::where('enrolment_id', $a2->id)->first();
        $this->asParticipant($a1)->postJson($this->url($a1, "tasks/{$theirs->id}/submit"))->assertNotFound();
        $this->getJson($this->url($a1, 'tasks'))->assertOk()->assertJsonCount(1, 'tasks');
    }

    public function test_announcements_are_programme_scoped_published_only_and_notify(): void
    {
        $k = $this->enrol('k@example.test', 'kids_future'); $b = $this->enrol('b@example.test', 'business_benefits');
        $this->asStaff($this->lead)->postJson('/api/programmes/staff/announcements', ['programme_key' => 'kids_future', 'title' => 'Hello kids', 'body' => 'x', 'publish' => true])->assertCreated();
        $this->postJson('/api/programmes/staff/announcements', ['programme_key' => 'kids_future', 'title' => 'Draft', 'body' => 'x'])->assertCreated();
        ProgrammeAnnouncement::create(['programme_key' => 'kids_future', 'title' => 'Old', 'body' => 'x', 'is_published' => true, 'published_at' => now()->subDay(), 'expires_at' => now()->subHour()]);
        $titles = $this->asParticipant($k)->getJson($this->url($k, 'announcements'))->assertOk()->json('announcements.*.title');
        $this->assertSame(['Hello kids'], $titles);
        $this->assertSame([], $this->asParticipant($b)->getJson($this->url($b, 'announcements'))->json('announcements'));
        $this->assertSame(1, ProgrammeNotification::where('enrolment_id', $k->id)->where('type', 'announcement')->count());
        $this->assertSame(0, ProgrammeNotification::where('enrolment_id', $b->id)->where('type', 'announcement')->count());
    }

    public function test_status_change_notifies_the_participant_and_is_visible_before_approval(): void
    {
        $e = $this->enrol('p@example.test', 'family_benefits', 'submitted');
        $this->svc->transition($e, 'under_review', $this->member);
        $n = $this->asParticipant($e)->getJson($this->url($e, 'notifications'))->assertOk()->json('notifications.*.type');
        $this->assertContains('status_changed', $n);
    }

    public function test_benefits_are_information_until_management_activates_rules(): void
    {
        $e = $this->enrol('k@example.test', 'kids_future'); $b = ProgrammeBenefit::where('programme_key', 'kids_future')->first();
        $this->assertFalse((bool) $b->rules_active);
        $this->asStaff($this->lead)->postJson("/api/programmes/staff/benefits/{$b->id}/decisions", ['enrolment_id' => $e->id, 'state' => 'eligible'])->assertStatus(422);   // rules inactive
        $this->postJson("/api/programmes/staff/benefits/{$b->id}/rules", ['active' => true])->assertForbidden();                                                         // lead may not activate rules
        $this->asStaff($this->admin)->postJson("/api/programmes/staff/benefits/{$b->id}/rules", ['active' => true])->assertOk();
        $this->asParticipant($e)->getJson($this->url($e, 'benefits'))->assertOk()->assertJsonPath('benefits.0.state', 'advertised');
    }

    public function test_benefit_states_advertised_eligible_approved_issued_are_distinct_and_ordered(): void
    {
        $e = $this->enrol('k@example.test', 'kids_future'); $b = ProgrammeBenefit::where('programme_key', 'kids_future')->first(); $b->forceFill(['rules_active' => true])->save();
        $d = fn (string $s, $who) => $this->asStaff($who)->postJson("/api/programmes/staff/benefits/{$b->id}/decisions", ['enrolment_id' => $e->id, 'state' => $s, 'note' => 'internal only']);
        $d('approved', $this->lead)->assertStatus(422);                       // cannot skip "eligible"
        $d('eligible', $this->lead)->assertOk();
        $d('approved', $this->lead)->assertOk();
        $d('issued', $this->lead)->assertForbidden();                         // issuing is Management only
        $d('issued', $this->admin)->assertOk();
        $res = $this->asParticipant($e)->getJson($this->url($e, 'benefits'))->assertOk();
        $this->assertSame('issued', collect($res->json('benefits'))->firstWhere('id', $b->id)['state']);
        $this->assertStringNotContainsString('internal only', $res->getContent());                          // staff note never reaches the participant
        $this->assertSame(0, \App\Models\WalletLedgerEntry::count() + \App\Models\Transaction::count());   // a record, never a payment
    }

    public function test_a_benefit_of_another_programme_cannot_be_decided_for_a_participant(): void
    {
        $e = $this->enrol('k@example.test', 'kids_future'); $b = ProgrammeBenefit::where('programme_key', 'business_benefits')->first(); $b->forceFill(['rules_active' => true])->save();
        $this->asStaff($this->lead)->postJson("/api/programmes/staff/benefits/{$b->id}/decisions", ['enrolment_id' => $e->id, 'state' => 'eligible'])->assertStatus(422);
    }

    public function test_registration_window_is_configurable_data_not_code(): void
    {
        $e = $this->enrol('k@example.test', 'kids_future');
        $opens = \Carbon\Carbon::parse($this->asParticipant($e)->getJson($this->url($e))->json('programme.registration_opens_at'));
        $this->assertSame('2026-12-01 00:00', $opens->setTimezone('Africa/Lagos')->format('Y-m-d H:i'));   // seeded data, Lagos time
        $this->asStaff($this->lead)->putJson('/api/programmes/staff/settings/kids_future', ['registration_opens_at' => '2027-12-01 00:00:00', 'registration_closes_at' => '2027-12-15 00:00:00'])->assertOk();
        $saved = \Carbon\Carbon::parse($this->asParticipant($e)->getJson($this->url($e))->json('programme.registration_opens_at'));
        $this->assertSame('2027-12-01 00:00', $saved->setTimezone('Africa/Lagos')->format('Y-m-d H:i'), 'typed dates are Lagos time');

        // The dashboard's date fields show the saved values in Lagos time; a value with an explicit offset keeps it.
        $this->asStaff($this->member)->getJson('/api/programmes/staff/settings/kids_future')->assertOk()
            ->assertJsonPath('setting.registration_opens_at', '2027-12-01T00:00')->assertJsonPath('setting.registration_closes_at', '2027-12-15T00:00')
            ->assertJsonPath('setting.timezone', 'Africa/Lagos');
        $this->asStaff($this->lead)->putJson('/api/programmes/staff/settings/kids_future', ['registration_closes_at' => '2027-12-10T23:59:00+01:00'])->assertOk();
        $this->assertSame('2027-12-10T23:59', $this->asStaff($this->lead)->getJson('/api/programmes/staff/settings/kids_future')->json('setting.registration_closes_at'));
        $this->asStaff($this->lead)->getJson('/api/programmes/staff/settings/not_a_programme')->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->asStaff($this->financial)->getJson('/api/programmes/staff/settings/kids_future')->assertForbidden();
        $this->asStaff($this->member)->putJson('/api/programmes/staff/settings/kids_future', ['overview' => 'x'])->assertOk();   // Officers manage programmes too (4 Dec 2026)
        $this->asStaff($this->financial)->putJson('/api/programmes/staff/settings/kids_future', ['overview' => 'x'])->assertForbidden();
        $this->asStaff($this->lead)->putJson('/api/programmes/staff/settings/kids_future', ['registration_opens_at' => '2027-12-10', 'registration_closes_at' => '2027-12-01'])->assertStatus(422);
        // Changing only one date is checked against the saved other date.
        $this->asStaff($this->lead)->putJson('/api/programmes/staff/settings/kids_future', ['registration_closes_at' => '2027-11-01T00:00'])->assertStatus(422);
        $this->asStaff($this->lead)->putJson('/api/programmes/staff/settings/kids_future', ['registration_closes_at' => '2027-12-20T00:00'])->assertOk();
    }

    public function test_support_requests_are_private_to_their_participant(): void
    {
        $a = $this->enrol('a@example.test', 'kids_future'); $b = $this->enrol('b@example.test', 'kids_future');
        $this->asParticipant($a)->postJson($this->url($a, 'support'), ['subject' => 'Help', 'body' => 'secret question'])->assertCreated();
        $this->asParticipant($b)->getJson($this->url($b, 'support'))->assertOk()->assertJsonCount(0, 'requests');
        $this->asStaff($this->member)->getJson('/api/programmes/staff/support')->assertOk()->assertJsonCount(1, 'requests');
    }
}
