<?php
// LOCATION: tests/Feature/Programme/ApplicantAuditTest.php — applicant audit trail: completeness, append-only, RETENTION, no leakage to applicants.

namespace Tests\Feature\Programme;

use App\Models\Applicant\{ApplicantAccount, ApplicantApplication, ApplicantAuditLog, ApplicantChangeRequest, ApplicantDocument};
use Illuminate\Support\Facades\Route;

class ApplicantAuditTest extends ApplicantTestCase
{
    private function act(ApplicantApplication $a): ApplicantApplication
    {
        $a = $this->svc->transition($a, 'under_review', $this->member, 'Reviewing now');
        $this->svc->assignOfficer($a, $this->member, $this->lead);
        $this->svc->requestChange($a, 'correction', ['education'], 'Check your degree', $this->member);
        $this->svc->requestChange($a, 'document', ['cv'], 'Upload CV', $this->member);
        $this->svc->message($a, 'staff', $this->member, 'SECRET-BODY-TEXT', 'Hello');
        $a = $this->svc->transition($a, 'profile_verification', $this->member);
        $a = $this->svc->transition($a, 'department_assignment', $this->lead);
        $this->svc->setPlacement($a, 'Customer Success', 'Await contact', $this->lead);
        return $a->fresh();
    }

    public function test_every_important_staff_action_is_recorded_with_actor_application_time_and_details(): void
    {
        $a = $this->apply('doc@example.test', 'X', 'D', [['kind' => 'cv', 'file' => $this->pdf()]]); $this->act($a);
        $doc = ApplicantDocument::first();
        $this->svc->reviewDocument($doc, 'accepted', $this->member);
        $this->svc->readDocumentForStaff($doc->fresh(), $this->member);
        $actions = ApplicantAuditLog::where('application_id', $a->id)->pluck('action')->all();
        foreach (['application.created', 'document.initial_uploaded', 'status.changed', 'officer.assigned', 'request.correction', 'request.document', 'message.sent', 'placement.recorded', 'document.reviewed', 'document.downloaded'] as $x) $this->assertContains($x, $actions, $x);
        $st = ApplicantAuditLog::where('action', 'status.changed')->orderBy('id')->first();
        $this->assertSame([$this->member->id, 'registration_member', 'Rhea Officer', 'staff'], [$st->actor_id, $st->actor_role, $st->actor_name, $st->actor_type]);
        $this->assertSame(['application_submitted', 'under_review'], [$st->details['from'], $st->details['to']]);
        $this->assertNotNull($st->created_at); $this->assertSame($a->id, $st->application_id); $this->assertSame($a->reference, $st->application_reference);
        $this->assertSame($this->lead->id, ApplicantAuditLog::where('action', 'officer.assigned')->first()->actor_id);
        $this->assertSame('Customer Success', ApplicantAuditLog::where('action', 'placement.recorded')->first()->details['department']);
        $rv = ApplicantAuditLog::where('action', 'document.reviewed')->first(); $this->assertSame(['pending', 'accepted'], [$rv->details['from'], $rv->details['to']]);
        $this->assertSame('system', ApplicantAuditLog::where('action', 'application.created')->first()->actor_type);
        foreach (ApplicantAuditLog::all() as $row) $this->assertSame($a->reference, $row->application_reference);
    }

    public function test_message_bodies_and_document_contents_are_not_copied_into_the_audit_trail(): void
    {
        $a = $this->apply(); $this->act($a);
        $this->assertStringNotContainsString('SECRET-BODY-TEXT', json_encode(ApplicantAuditLog::all()->toArray()));
        $this->assertSame(16, ApplicantAuditLog::where('action', 'message.sent')->first()->details['length']);
    }

    public function test_failed_actions_leave_no_audit_row(): void
    {
        $a = $this->apply(); $before = ApplicantAuditLog::count();
        foreach ([fn () => $this->svc->transition($a, 'approved', $this->lead), fn () => $this->svc->setPlacement($a, 'X', null, $this->lead), fn () => $this->svc->assignOfficer($a, $this->investor, $this->lead)] as $f) {
            try { $f(); $this->fail('expected refusal'); } catch (\InvalidArgumentException) {}
        }
        $this->assertSame($before, ApplicantAuditLog::count());
    }

    public function test_applicant_actions_are_recorded_as_applicant_not_staff(): void
    {
        $a = $this->apply(); $req = $this->svc->requestChange($a, 'document', ['cv'], 'CV please', $this->member);
        $this->as($a)->putJson($this->u($a, 'profile'), ['section' => 'contact', 'values' => ['phone' => '9']])->assertOk();
        $this->post($this->u($a, 'documents'), ['file' => $this->pdf(), 'kind' => 'cv', 'request_id' => $req->id], ['Accept' => 'application/json'])->assertCreated();
        $this->postJson($this->u($a, "requests/{$req->id}/respond"), ['response' => 'done'])->assertOk();
        foreach (['profile.updated', 'document.uploaded', 'request.responded'] as $x) { $r = ApplicantAuditLog::where('action', $x)->first(); $this->assertSame('applicant', $r->actor_type, $x); $this->assertNull($r->actor_id); }
    }

    public function test_audit_rows_cannot_be_updated_or_deleted_by_any_model_or_builder_path(): void
    {
        $this->apply(); $row = ApplicantAuditLog::first();
        foreach ([fn () => $row->update(['action' => 'x']), fn () => $row->delete(), fn () => ApplicantAuditLog::query()->update(['action' => 'x']), fn () => ApplicantAuditLog::query()->delete(),
                  fn () => ApplicantAuditLog::where('id', $row->id)->delete(), fn () => ApplicantAuditLog::query()->truncate()] as $i => $try) {
            try { $try(); $this->fail("mutation path #$i was allowed"); } catch (\LogicException) {}
        }
        $this->assertSame(1, ApplicantAuditLog::where('id', $row->id)->where('action', 'application.created')->count());
    }

    public function test_deleting_an_application_never_deletes_its_audit_history(): void
    {
        $a = $this->apply(); $this->act($a); $ref = $a->reference; $id = $a->id;
        $before = ApplicantAuditLog::where('application_id', $id)->count();
        $this->assertGreaterThan(5, $before);
        $a->fresh()->delete();
        $this->assertSame(0, ApplicantApplication::where('id', $id)->count());
        $this->assertSame($before + 1, ApplicantAuditLog::where('application_id', $id)->count());               // + the 'application.deleted' event
        $this->assertTrue(ApplicantAuditLog::where('application_id', $id)->where('action', 'application.deleted')->where('application_reference', $ref)->exists());
        $this->assertSame($before + 1, $this->svc->auditTrail($id)->count());                                    // still readable after the application is gone
    }

    public function test_deleting_the_applicant_account_cascade_does_not_delete_audit_history(): void
    {
        $a = $this->apply(); $this->act($a); $id = $a->id; $before = ApplicantAuditLog::where('application_id', $id)->count();
        ApplicantAccount::whereKey($a->account_id)->delete();                                                   // DB-level cascade removes the application and its children
        $this->assertSame(0, ApplicantApplication::where('id', $id)->count());
        $this->assertSame($before, ApplicantAuditLog::where('application_id', $id)->count());
    }

    public function test_the_audit_table_has_no_foreign_key_to_applications(): void
    {
        foreach (\Illuminate\Support\Facades\Schema::getForeignKeys('applicant_audit_logs') as $fk) $this->assertNotContains('application_id', $fk['columns'], 'application_id must not be a (cascading) foreign key');
    }

    public function test_there_is_no_http_route_that_reads_or_changes_the_audit_trail(): void
    {
        foreach (Route::getRoutes() as $route) { $u = $route->uri(); $this->assertFalse(str_starts_with($u, 'api/applicant-admin'), $u); $this->assertFalse(str_contains($u, 'applicant') && str_contains($u, 'audit'), $u); }
        $a = $this->apply(); $this->act($a); $this->as($a);
        foreach (["/api/applicant-portal/applications/{$a->reference}/audit", '/api/applicant-admin/audit', "/api/applicant-admin/applications/{$a->id}/audit"] as $p) $this->assertContains($this->getJson($p)->getStatusCode(), [401, 403, 404, 405], $p);
    }

    public function test_nothing_internal_reaches_the_applicant(): void
    {
        $a = $this->act($this->apply()); $this->as($a); $json = '';
        foreach (['', 'history', 'messages', 'documents'] as $p) $json .= $this->getJson($this->u($a, $p))->getContent();
        $json .= $this->getJson('/api/applicant-portal/notifications')->getContent() . $this->getJson('/api/applicant-portal/applications')->getContent();
        foreach (['audit', 'actor_', 'details', 'officer_id', 'previous_officer_id', 'note_shown_to_applicant', 'registration_member', 'sender_user_id', 'requested_by', '"changed_by"', 'reviewed_by', 'application_reference'] as $leak) $this->assertStringNotContainsString($leak, $json, $leak);
    }

    public function test_staff_document_downloads_are_audited(): void
    {
        $a = $this->apply('d@example.test', 'X', 'D', [['kind' => 'cv', 'file' => $this->pdf()]]); $doc = ApplicantDocument::first();
        foreach ([$this->member, $this->lead, $this->admin] as $u) $this->svc->readDocumentForStaff($doc, $u);
        $this->assertSame(3, ApplicantAuditLog::where('action', 'document.downloaded')->count());
        $this->assertSame([$this->member->id, $this->lead->id, $this->admin->id], ApplicantAuditLog::where('action', 'document.downloaded')->orderBy('id')->pluck('actor_id')->all());
    }
}
