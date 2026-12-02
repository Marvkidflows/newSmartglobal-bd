<?php
// LOCATION: tests/Feature/Forms/ApplicantTrackingTest.php   (NEW)   WRITTEN, NOT EXECUTED (no PHP runtime in the build environment).
// Applicant side: progress check, replies, own documents — and everything an applicant must NEVER see.

namespace Tests\Feature\Forms;

use App\Models\RegistrationFormFile;
use App\Models\RegistrationFormSubmission;

class ApplicantTrackingTest extends FormsTestCase
{
    private function applied(array $files = []): array
    {
        $f = $this->publishedForm();
        $r = $this->submitApplication($f, null, $files);

        return [$r['reference'], $r['access_token'], RegistrationFormSubmission::where('reference', $r['reference'])->firstOrFail()];
    }

    public function test_the_applicant_sees_their_progress_with_reference_and_access_code_and_needs_no_account(): void
    {
        [$ref, $token] = $this->applied();

        $this->statusCall($ref, $token)->assertOk()->assertJsonPath('data.reference', $ref)->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.status_label', 'Submitted')->assertJsonPath('data.can_reply', false)->assertJsonPath('data.timeline.0.label', 'Application submitted');
        $this->statusCall(strtolower($ref), $token)->assertOk();
    }

    public function test_a_wrong_code_a_wrong_reference_and_another_applicants_code_are_indistinguishable(): void
    {
        [$refA, $tokenA] = $this->applied();
        [$refB, $tokenB] = $this->applied();

        $a = $this->statusCall($refA, str_repeat('0', 32))->assertStatus(404);
        $b = $this->statusCall('SSI-APP-ZZZZZZZZ', $tokenA)->assertStatus(404);
        $c = $this->statusCall($refB, $tokenA)->assertStatus(404);
        $this->assertSame($a->getContent(), $b->getContent());
        $this->assertSame($a->getContent(), $c->getContent());
        $this->statusCall($refB, $tokenB)->assertOk();
    }

    public function test_guessing_codes_is_rate_limited_per_reference(): void
    {
        [$ref, $token] = $this->applied();
        $codes = [];
        for ($i = 0; $i < 10; $i++) {
            $codes[] = $this->statusCall($ref, str_repeat('a', 31) . $i)->getStatusCode();
        }

        $this->assertContains(429, $codes);
        $this->statusCall($ref, $token)->assertStatus(429);   // even the right code waits out the lockout
    }

    public function test_the_applicant_never_receives_internal_information(): void
    {
        [$ref, $token, $s] = $this->applied([]);
        $this->asUser($this->lead)->postJson("/api/registration/form-applications/{$s->id}/notes", ['note' => 'SECRETNOTE-xyz suspicious'])->assertStatus(201);
        $this->asUser($this->lead)->postJson("/api/registration/form-applications/{$s->id}/assign", ['assigned_to' => $this->member->id, 'department' => 'SECRETDEPT'])->assertOk();
        $this->asUser($this->member)->post("/api/registration/form-applications/{$s->id}/files", ['file' => $this->pdf('internal.pdf')], ['Accept' => 'application/json'])->assertStatus(201);
        $this->asUser($this->lead)->postJson("/api/registration/form-applications/{$s->id}/status", ['status' => 'rejected', 'reason' => 'SECRETREASON not suitable', 'public_note' => 'Unfortunately not this time'])->assertOk();

        $json = $this->statusCall($ref, $token)->assertOk()->getContent();

        foreach (['SECRETNOTE', 'SECRETDEPT', 'SECRETREASON', 'internal.pdf', 'Rhea Member', 'Leo Lead', 'assigned', 'meta', 'staff_only', 'actor', 'note_added', 'document_viewed', 'email_sent', 'access_token', 'ip_hash'] as $leak) {
            $this->assertStringNotContainsString($leak, $json, "leaked: $leak");
        }
        $this->assertStringContainsString('Unfortunately not this time', $json, 'the public decision message IS shown');
    }

    public function test_the_applicant_sees_the_decision_message_only_once_decided(): void
    {
        [$ref, $token, $s] = $this->applied();
        $this->asUser($this->lead)->postJson("/api/registration/form-applications/{$s->id}/status", ['status' => 'under_review'])->assertOk();

        $this->statusCall($ref, $token)->assertJsonPath('data.status_label', 'Under review')->assertJsonPath('data.decision_note', null);

        $this->asUser($this->admin)->postJson("/api/registration/form-applications/{$s->id}/status", ['status' => 'approved', 'public_note' => 'Welcome aboard'])->assertOk();   // final approval: Management
        $this->statusCall($ref, $token)->assertJsonPath('data.status', 'approved')->assertJsonPath('data.decision_note', 'Welcome aboard');
    }

    public function test_an_information_request_is_shown_and_the_applicant_can_answer_it_with_files(): void
    {
        [$ref, $token, $s] = $this->applied();
        $this->asUser($this->member)->postJson("/api/registration/form-applications/{$s->id}/request-info", ['message' => 'Please upload your certificate'])->assertOk();

        $this->statusCall($ref, $token)->assertJsonPath('data.status', 'pending_information')->assertJsonPath('data.can_reply', true)->assertJsonPath('data.pending_request', 'Please upload your certificate');

        $this->post('/api/public/registration-form-applications/reply', ['reference' => $ref, 'token' => $token, 'message' => 'Attached', 'files' => [$this->pdf('certificate.pdf')]], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.status', 'under_review')->assertJsonPath('data.can_reply', false);

        $s = $s->fresh();
        $this->assertSame('under_review', $s->status);
        $this->assertDatabaseHas('registration_form_submission_events', ['submission_id' => $s->id, 'type' => 'applicant_replied', 'visibility' => 'applicant', 'note' => 'Attached', 'from_status' => 'pending_information', 'to_status' => 'under_review']);
        $this->assertSame(1, RegistrationFormFile::where('submission_id', $s->id)->where('uploaded_by_type', 'applicant')->whereNull('field_key')->count());
    }

    public function test_a_reply_is_refused_unless_information_was_requested_and_goes_to_the_right_application(): void
    {
        [$refA, $tokenA, $a] = $this->applied();
        [$refB, , $b] = $this->applied();

        $this->postJson('/api/public/registration-form-applications/reply', ['reference' => $refA, 'token' => $tokenA, 'message' => 'Hello'])->assertStatus(409);

        $this->asUser($this->lead)->postJson("/api/registration/form-applications/{$a->id}/request-info", ['message' => 'More please'])->assertOk();
        $this->postJson('/api/public/registration-form-applications/reply', ['reference' => $refA, 'token' => $tokenA, 'message' => ''])->assertStatus(422)->assertJsonValidationErrors('message');
        $this->postJson('/api/public/registration-form-applications/reply', ['reference' => $refA, 'token' => $tokenA, 'message' => 'Here you go'])->assertOk();

        $this->assertSame(1, $a->events()->where('type', 'applicant_replied')->count());
        $this->assertSame(0, $b->events()->where('type', 'applicant_replied')->count());
    }

    public function test_replies_strip_markup_and_reject_bad_files(): void
    {
        [$ref, $token, $s] = $this->applied();
        $this->asUser($this->lead)->postJson("/api/registration/form-applications/{$s->id}/request-info", ['message' => 'More please'])->assertOk();

        $bad = \Illuminate\Http\UploadedFile::fake()->createWithContent('x.exe', 'MZ');
        $this->post('/api/public/registration-form-applications/reply', ['reference' => $ref, 'token' => $token, 'message' => 'Hi', 'files' => [$bad]], ['Accept' => 'application/json'])->assertStatus(422);

        $this->postJson('/api/public/registration-form-applications/reply', ['reference' => $ref, 'token' => $token, 'message' => '<b>Hello</b><script>x</script>'])->assertOk();
        $this->assertStringNotContainsString('<', (string) $s->events()->where('type', 'applicant_replied')->value('note'));
    }

    public function test_an_applicant_can_download_their_own_documents_only(): void
    {
        [$refA, $tokenA, $a] = $this->applied(['cv' => [$this->pdf('mine.pdf')]]);
        [$refB, $tokenB, $b] = $this->applied(['cv' => [$this->pdf('theirs.pdf')]]);
        $mine = RegistrationFormFile::where('submission_id', $a->id)->firstOrFail();
        $theirs = RegistrationFormFile::where('submission_id', $b->id)->firstOrFail();

        $r = $this->postJson("/api/public/registration-form-applications/files/{$mine->id}", ['reference' => $refA, 'token' => $tokenA])->assertOk();
        $this->assertSame('application/pdf', $r->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', (string) $r->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $r->headers->get('X-Content-Type-Options'));

        $this->postJson("/api/public/registration-form-applications/files/{$theirs->id}", ['reference' => $refA, 'token' => $tokenA])->assertStatus(404);
        $this->postJson("/api/public/registration-form-applications/files/{$mine->id}", ['reference' => $refA, 'token' => 'wrong'])->assertStatus(404);
        $this->getJson("/api/public/registration-form-applications/files/{$mine->id}")->assertStatus(405);
    }

    public function test_staff_only_documents_are_not_downloadable_by_the_applicant(): void
    {
        [$ref, $token, $s] = $this->applied();
        $this->asUser($this->member)->post("/api/registration/form-applications/{$s->id}/files", ['file' => $this->pdf('internal.pdf')], ['Accept' => 'application/json'])->assertStatus(201);
        $internal = RegistrationFormFile::where('submission_id', $s->id)->firstOrFail();

        $this->assertTrue($internal->staff_only);
        $this->postJson("/api/public/registration-form-applications/files/{$internal->id}", ['reference' => $ref, 'token' => $token])->assertStatus(404);
    }

    public function test_the_applicant_endpoints_need_no_login_and_ignore_any_session(): void
    {
        [$ref, $token] = $this->applied();

        $this->asUser($this->investor)->postJson('/api/public/registration-form-applications/status', ['reference' => $ref, 'token' => 'x'])->assertStatus(404);
        $this->postJson('/api/public/registration-form-applications/status', [])->assertStatus(422);
    }
}
