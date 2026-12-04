<?php
// LOCATION: tests/Feature/Programme/ProgrammeStaffPermissionsTest.php
// Staff permissions, Management oversight, audit trail, sensitive-data protection. STATUS: written, NOT EXECUTED.

namespace Tests\Feature\Programme;

use App\Models\Programme\{ProgrammeAuditLog, ProgrammeTask};

class ProgrammeStaffPermissionsTest extends ProgrammeTestCase
{
    public function test_financial_and_investor_users_have_no_programme_administration(): void
    {
        foreach ([$this->financial, $this->investor] as $u) {
            $this->asStaff($u)->getJson('/api/programmes/staff/summary')->assertForbidden();
            $this->postJson('/api/programmes/staff/tasks', ['programme_key' => 'kids_future', 'title' => 'x'])->assertForbidden();
        }
    }

    /** Management decision (4 Dec 2026): Registration Officers have the same programme permissions as Leads; Management-only actions stay Management's. */
    public function test_officers_manage_programmes_like_leads_but_management_only_actions_stay_with_management(): void
    {
        $this->asStaff($this->member)->getJson('/api/programmes/staff/summary')->assertOk();
        $this->postJson('/api/programmes/staff/tasks', ['programme_key' => 'kids_future', 'title' => 'x'])->assertCreated();
        $this->postJson('/api/programmes/staff/announcements', ['programme_key' => 'kids_future', 'title' => 'x', 'body' => 'y'])->assertCreated();
        $this->putJson('/api/programmes/staff/settings/kids_future', ['features' => ['daily_tasks' => ['enabled' => true]]])->assertOk();

        $benefit = \App\Models\Programme\ProgrammeBenefit::where('programme_key', 'kids_future')->firstOrFail();
        foreach ([$this->member, $this->lead] as $u) {
            $this->app['auth']->forgetGuards();
            $this->asStaff($u)->postJson("/api/programmes/staff/benefits/{$benefit->id}/rules", ['active' => true])->assertForbidden();   // Management only
        }
        $this->app['auth']->forgetGuards();
        $this->asStaff($this->admin)->postJson("/api/programmes/staff/benefits/{$benefit->id}/rules", ['active' => true])->assertOk();
    }

    public function test_application_decisions_are_not_made_through_this_project_http_api(): void
    {
        $e = $this->enrol('p@example.test', 'kids_future', 'submitted');
        foreach ([$this->member, $this->lead, $this->admin] as $u) {
            $this->assertContains($this->asStaff($u)->postJson("/api/programmes/staff/enrolments/{$e->id}/status", ['status' => 'approved'])->getStatusCode(), [404, 405]);
        }
        $this->assertSame('submitted', $e->fresh()->status);
    }

    public function test_the_service_enforces_the_workflow_and_records_the_decider(): void
    {
        $e = $this->enrol('p@example.test', 'kids_future', 'submitted');
        try { $this->svc->transition($e, 'approved', $this->lead); $this->fail('cannot skip review'); } catch (\InvalidArgumentException) {}
        $e = $this->svc->transition($e, 'under_review', $this->member); $e = $this->svc->transition($e, 'approved', $this->lead);
        $this->assertSame('approved', $e->status); $this->assertSame($this->lead->id, $e->decided_by);
        $this->assertSame(0, \App\Models\Programme\ProgrammeBenefitDecision::count());          // approval activates no benefit
    }

    public function test_admin_retains_oversight_of_everything(): void
    {
        $this->asStaff($this->admin)->postJson('/api/programmes/staff/tasks', ['programme_key' => 'healthcare_support', 'title' => 'x'])->assertCreated();
        $this->getJson('/api/programmes/staff/audit')->assertOk();
        $this->getJson('/api/programmes/staff/enrolments?programme_key=kids_future')->assertOk();
    }

    public function test_staff_actions_are_audited(): void
    {
        $this->asStaff($this->lead)->postJson('/api/programmes/staff/tasks', ['programme_key' => 'kids_future', 'title' => 'x'])->assertCreated();
        $this->postJson('/api/programmes/staff/announcements', ['programme_key' => 'kids_future', 'title' => 'a', 'body' => 'b'])->assertCreated();
        $actions = ProgrammeAuditLog::pluck('action')->all();
        $this->assertContains('task.create', $actions); $this->assertContains('announcement.create', $actions);
        $this->assertSame($this->lead->id, ProgrammeAuditLog::first()->actor_id);
    }

    public function test_a_task_cannot_be_moved_to_another_programme_by_an_update(): void
    {
        $t = ProgrammeTask::create(['programme_key' => 'kids_future', 'title' => 'x', 'status' => 'draft']);
        $this->asStaff($this->lead)->putJson("/api/programmes/staff/tasks/{$t->id}", ['programme_key' => 'business_benefits', 'title' => 'y'])->assertOk();
        $this->assertSame('kids_future', $t->fresh()->programme_key);
    }

    public function test_staff_only_fields_are_never_serialised_to_participants(): void
    {
        $e = $this->enrol('p@example.test', 'healthcare_support', 'under_review');
        $this->svc->transition($e, 'approved', $this->lead, 'INTERNAL-REASON');
        $this->asParticipant($e);
        foreach (['overview', 'profile', 'tasks', 'benefits', 'activity', 'support', 'notifications', 'announcements', 'resources'] as $p) {
            $this->assertStringNotContainsString('INTERNAL-REASON', $this->getJson($this->url($e, $p))->assertOk()->getContent(), $p);
            $this->assertStringNotContainsString('decided_by', $this->getJson($this->url($e, $p))->getContent(), $p);
            $this->assertStringNotContainsString('password', $this->getJson($this->url($e, $p))->getContent(), $p);
        }
    }

    public function test_no_medical_or_child_data_fields_are_collected_by_the_dashboards(): void
    {
        $e = $this->enrol('p@example.test', 'healthcare_support');
        $this->asParticipant($e)->putJson($this->url($e, 'profile'), ['phone' => '+234', 'diagnosis' => 'x', 'medical_record' => 'y', 'child_name' => 'z'])->assertOk();
        $json = json_encode($e->participant->fresh()->toArray()) . json_encode($e->fresh()->profile);
        foreach (['diagnosis', 'medical_record', 'child_name'] as $k) $this->assertStringNotContainsString($k, $json);
    }

    public function test_participant_cannot_change_programme_or_status_through_profile_update(): void
    {
        $e = $this->enrol('p@example.test', 'kids_future', 'under_review');
        $this->asParticipant($e)->putJson($this->url($e, 'profile'), [])->assertForbidden();   // not approved yet: no profile management at all
        $e->forceFill(['status' => 'approved'])->save();
        $this->putJson($this->url($e, 'profile'), ['full_name' => 'New Name', 'status' => 'approved', 'programme_key' => 'business_benefits', 'email' => 'evil@example.test'])->assertOk();
        $this->assertSame('kids_future', $e->fresh()->programme_key);
        $this->assertSame('p@example.test', $e->participant->fresh()->email);
        $this->assertSame('New Name', $e->participant->fresh()->full_name);
    }
}
