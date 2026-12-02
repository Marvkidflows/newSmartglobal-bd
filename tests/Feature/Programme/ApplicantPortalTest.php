<?php
// LOCATION: tests/Feature/Programme/ApplicantPortalTest.php
// SSI Applicant Portal: access separation, honest timeline, append-only profile history, requests, messaging, notifications, post-approval distinctions, no
// investor/staff account creation. Staff-side effects are driven through the services the Central Registration system will call.

namespace Tests\Feature\Programme;

use App\Models\Applicant\{ApplicantApplication, ApplicantChangeRequest, ApplicantDocument, ApplicantNotification, ApplicantProfileRevision};
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class ApplicantPortalTest extends ApplicantTestCase
{
    public function test_applicant_sees_own_reference_date_opportunity_status_and_officer(): void
    {
        $a = $this->apply(); $this->svc->assignOfficer($a, $this->member, $this->lead);
        $this->as($a)->getJson($this->u($a))->assertOk()->assertJsonPath('application.reference', $a->reference)->assertJsonPath('application.opportunity', 'Customer Support')
            ->assertJsonPath('application.status', 'application_submitted')->assertJsonPath('application.registration_officer', 'Rhea Officer')->assertJsonStructure(['application' => ['submitted_at']]);
    }

    public function test_timeline_never_shows_unreached_stages_as_done(): void
    {
        $a = $this->apply();
        $t = collect($this->as($a)->getJson($this->u($a))->json('timeline'))->keyBy('status');
        $this->assertSame('current', $t['application_submitted']['state']);
        foreach (['under_review', 'pending_information', 'profile_verification', 'department_assignment', 'approved', 'rejected', 'closed'] as $s) $this->assertSame('not_reached', $t[$s]['state'], $s);
        $this->svc->transition($a, 'under_review', $this->member);
        $t = collect($this->as($a->fresh())->getJson($this->u($a))->json('timeline'))->keyBy('status');
        $this->assertSame('done', $t['application_submitted']['state']); $this->assertSame('current', $t['under_review']['state']); $this->assertSame('not_reached', $t['approved']['state']);
    }

    public function test_only_supported_transitions_are_allowed(): void
    {
        $a = $this->apply();
        $this->expectException(InvalidArgumentException::class);
        $this->svc->transition($a, 'approved', $this->lead);          // cannot skip the workflow
    }

    public function test_the_full_supported_workflow_runs_and_a_finished_application_cannot_go_back(): void
    {
        $a = $this->apply();
        foreach (['under_review', 'profile_verification', 'department_assignment', 'approved'] as $s) $a = $this->svc->transition($a, $s, $this->lead);
        $this->assertSame('approved', $a->status);
        $this->expectException(InvalidArgumentException::class);
        $this->svc->transition($a, 'under_review', $this->lead);
    }

    public function test_an_applicant_only_sees_their_own_records(): void
    {
        $a = $this->apply('a@example.test'); $b = $this->apply('b@example.test');
        $this->as($a)->getJson($this->u($b))->assertNotFound();
        $this->getJson($this->u($b, 'messages'))->assertNotFound();
        $this->getJson($this->u($b, 'documents'))->assertNotFound();
        $this->getJson('/api/applicant-portal/applications')->assertOk()->assertJsonCount(1, 'applications');
    }

    public function test_contact_edits_are_recorded_and_never_silently_overwrite(): void
    {
        $a = $this->apply();
        $this->as($a)->putJson($this->u($a, 'profile'), ['section' => 'contact', 'values' => ['phone' => '222']])->assertOk()->assertJsonPath('profile.contact.phone', '222');
        $rev = ApplicantProfileRevision::first();
        $this->assertSame('111', $rev->previous['phone']); $this->assertSame('222', $rev->current['phone']); $this->assertSame('applicant', $rev->changed_by_type);
        $this->getJson($this->u($a, 'history'))->assertOk()->assertJsonCount(1, 'revisions');
    }

    public function test_education_and_professional_need_an_open_correction_request(): void
    {
        $a = $this->apply();
        $this->as($a)->putJson($this->u($a, 'profile'), ['section' => 'education', 'values' => ['highest_qualification' => 'MSc']])->assertForbidden();
        $this->svc->requestChange($a, 'correction', ['education'], 'Check qualification', $this->member);
        $this->as($a)->getJson($this->u($a))->assertJsonPath('application.editable_sections', ['contact', 'education'])->assertJsonCount(1, 'attention');
        $this->putJson($this->u($a, 'profile'), ['section' => 'education', 'values' => ['highest_qualification' => 'MSc']])->assertOk();
        $this->putJson($this->u($a, 'profile'), ['section' => 'professional', 'values' => ['current_role' => 'Lead']])->assertForbidden();
    }

    public function test_applicant_can_respond_to_a_request_once(): void
    {
        $a = $this->apply(); $c = $this->svc->requestChange($a, 'correction', ['education'], 'm', $this->member);
        $this->as($a)->postJson($this->u($a, "requests/{$c->id}/respond"), ['response' => 'Corrected'])->assertOk();
        $this->postJson($this->u($a, "requests/{$c->id}/respond"), ['response' => 'again'])->assertStatus(422);
        $this->assertSame('Corrected', $c->fresh()->response);
    }

    public function test_messaging_in_both_directions_notification_and_closed_applications(): void
    {
        $a = $this->apply();
        $this->svc->message($a, 'staff', $this->member, 'Welcome', 'Hello');
        $this->as($a)->getJson($this->u($a, 'messages'))->assertOk()->assertJsonCount(1, 'messages');
        $this->postJson($this->u($a, 'messages'), ['body' => 'Thanks, one question'])->assertCreated();
        $this->assertTrue(ApplicantNotification::where('type', 'message')->exists());
        $a = $this->svc->transition($a, 'under_review', $this->member); $a = $this->svc->transition($a, 'rejected', $this->lead); $a = $this->svc->transition($a, 'closed', $this->lead);
        $this->as($a)->postJson($this->u($a, 'messages'), ['body' => 'late'])->assertStatus(422);
    }

    public function test_documents_over_the_portal_are_private_request_driven_preserved_and_validated(): void
    {
        $a = $this->apply();
        $this->as($a)->post($this->u($a, 'documents'), ['file' => $this->pdf(), 'kind' => 'cv', 'request_id' => 999], ['Accept' => 'application/json'])->assertForbidden();   // nothing requested yet
        $req = $this->svc->requestChange($a, 'document', ['cv'], 'Upload CV', $this->member);
        $first = $this->post($this->u($a, 'documents'), ['file' => $this->pdf('one.pdf'), 'kind' => 'cv', 'request_id' => $req->id], ['Accept' => 'application/json'])->assertCreated()->json('document');
        Storage::disk('applicant_documents')->assertExists(ApplicantDocument::first()->path);
        $this->assertStringNotContainsString('http', json_encode($first));
        $this->getJson($this->u($a, "documents/{$first['id']}/download"))->assertOk();
        $second = $this->post($this->u($a, 'documents'), ['file' => $this->pdf('two.pdf', 'x'), 'kind' => 'cv', 'request_id' => $req->id, 'replaces_id' => $first['id']], ['Accept' => 'application/json'])->assertCreated()->json('document');
        $this->assertFalse((bool) ApplicantDocument::find($first['id'])->is_current); Storage::disk('applicant_documents')->assertExists(ApplicantDocument::find($first['id'])->path);
        $this->post($this->u($a, 'documents'), ['file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('x.exe', 'MZ'), 'kind' => 'supporting', 'request_id' => $req->id], ['Accept' => 'application/json'])->assertStatus(422);
        $b = $this->apply('b@example.test');
        $this->as($b)->getJson($this->u($b, "documents/{$first['id']}/download"))->assertNotFound();
        $this->getJson($this->u($a, "documents/{$first['id']}/download"))->assertNotFound();
        $doc = ApplicantDocument::find($second['id']);
        $this->svc->reviewDocument($doc, 'accepted', $this->member);
        $this->assertSame('accepted', $doc->fresh()->review_status);
        $this->assertSame(1, \App\Models\Applicant\ApplicantAuditLog::where('action', 'document.reviewed')->count());
    }

    public function test_status_change_and_department_assignment_notify_the_applicant(): void
    {
        $a = $this->apply();
        foreach (['under_review', 'profile_verification', 'department_assignment'] as $s) $a = $this->svc->transition($a, $s, $this->lead);
        $this->svc->setPlacement($a, 'Customer Success', 'Await onboarding contact.', $this->lead);
        $types = ApplicantNotification::pluck('type')->all();
        foreach (['application_submitted', 'status_changed', 'department_assignment'] as $t) $this->assertContains($t, $types);
        $this->as($a->fresh())->getJson($this->u($a))->assertJsonPath('department.placement', 'Customer Success')->assertJsonPath('department.instructions', 'Await onboarding contact.');
    }

    public function test_placement_is_refused_before_the_assignment_stage(): void
    {
        $a = $this->apply();
        $this->expectException(InvalidArgumentException::class);
        $this->svc->setPlacement($a, 'X', null, $this->lead);
    }

    public function test_officer_assignment_rules(): void
    {
        $a = $this->apply(); $sus = User::factory()->create(['role' => 'registration_member', 'status' => 'suspended']);
        foreach ([$this->investor, $this->financial, $sus] as $bad) {
            try { $this->svc->assignOfficer($a, $bad, $this->lead); $this->fail('expected refusal'); } catch (InvalidArgumentException) {}
        }
        $this->svc->assignOfficer($a, $this->member, $this->lead);
        $this->as($a)->getJson($this->u($a))->assertJsonPath('application.registration_officer', 'Rhea Officer');
    }

    public function test_approval_is_not_employment_and_creates_no_account_of_any_kind(): void
    {
        $users = User::count(); $money = \App\Models\WalletLedgerEntry::count() + \App\Models\Transaction::count() + \App\Models\InvestmentAccount::count();
        $a = $this->apply();
        foreach (['under_review', 'profile_verification', 'department_assignment', 'approved'] as $s) $a = $this->svc->transition($a, $s, $this->lead);
        $this->assertSame($users, User::count()); $this->assertSame($money, \App\Models\WalletLedgerEntry::count() + \App\Models\Transaction::count() + \App\Models\InvestmentAccount::count());
        $o = $this->as($a)->getJson($this->u($a))->json('onboarding');
        $this->assertTrue($o['application_approved']);
        foreach (['staff_onboarding_initiated', 'staff_onboarding_approved', 'staff_account_activated'] as $k) $this->assertFalse($o[$k], $k);
        $this->assertSame('none', $a->fresh()->onboarding_stage);
    }

    public function test_token_separation_both_ways_and_unauthenticated_access(): void
    {
        $a = $this->apply();
        $this->getJson($this->u($a))->assertUnauthorized();
        $this->as($a);
        foreach (['/api/registration/dashboard', '/api/investor-investment/dashboard', '/api/programmes/staff/summary', '/api/programme-portal/enrolments'] as $p) $this->assertContains($this->getJson($p)->getStatusCode(), [401, 403], $p);
        foreach ([$this->member, $this->lead, $this->admin, $this->financial, $this->investor] as $u) $this->staff($u)->getJson('/api/applicant-portal/applications')->assertForbidden();
    }

    public function test_nothing_internal_reaches_the_applicant(): void
    {
        $a = $this->apply(); $this->svc->transition($a, 'under_review', $this->member, 'Visible note'); $this->svc->message($a, 'staff', $this->member, 'Hi', 'Subj');
        $json = $this->as($a)->getJson($this->u($a))->getContent() . $this->getJson($this->u($a, 'messages'))->getContent() . $this->getJson('/api/applicant-portal/notifications')->getContent();
        $this->assertStringContainsString('Visible note', $json);
        foreach (['password', 'assigned_officer_id', 'sender_user_id', 'requested_by', 'actor_', 'audit', 'registration_member', 'storage_driver', 'sha256'] as $leak) $this->assertStringNotContainsString($leak, $json, $leak);
    }

    public function test_applicant_login_is_separate_from_investor_and_programme_login(): void
    {
        $this->apply();
        $this->postJson('/api/applicant-portal/login', ['email' => 'ada@example.test', 'password' => 'Passw0rd!x'])->assertOk()->assertJsonStructure(['token', 'applicant']);
        $this->postJson('/api/login', ['email' => 'ada@example.test', 'password' => 'Passw0rd!x'])->assertStatus(401);
        $this->postJson('/api/programme-portal/login', ['email' => 'ada@example.test', 'password' => 'Passw0rd!x'])->assertStatus(401);
    }
}
