<?php
// LOCATION: tests/Feature/Forms/FormNotificationsTest.php   (NEW)   WRITTEN, NOT EXECUTED (no PHP runtime in the build environment).

namespace Tests\Feature\Forms;

use App\Mail\RegistrationApplicantMail;
use App\Models\RegistrationFormSubmission;
use App\Notifications\RegistrationAlertNotification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

class FormNotificationsTest extends FormsTestCase
{
    public function test_the_applicant_gets_a_confirmation_with_reference_and_access_code(): void
    {
        $f = $this->publishedForm();
        $r = $this->submitApplication($f, $this->validAnswers(['email' => 'ada@example.test']));

        Mail::assertSent(RegistrationApplicantMail::class, fn ($m) => $m->hasTo('ada@example.test')
            && str_contains($m->messageBody, $r['reference']) && str_contains($m->messageBody, $r['access_token']) && str_contains($m->emailSubject, $r['reference']));
    }

    public function test_the_confirmation_contains_a_progress_link_with_the_code_in_the_fragment_only_when_the_frontend_url_is_configured(): void
    {
        $f = $this->publishedForm();
        $r = $this->submitApplication($f);

        Mail::assertSent(RegistrationApplicantMail::class, fn ($m) => str_contains($m->messageBody, 'https://staging-site.example.test/application-status#ref=' . $r['reference'] . '&token=' . $r['access_token']));
        $this->assertStringNotContainsString('?token=', json_encode($r));

        // staging guard: without an explicit FRONTEND_URL no link is produced, the reference and code are still in the email
        Mail::fake();
        config(['app.frontend_url_explicit' => false]);
        $r2 = $this->submitApplication($f);
        Mail::assertSent(RegistrationApplicantMail::class, fn ($m) => str_contains($m->messageBody, $r2['reference']) && ! str_contains($m->messageBody, 'application-status'));
    }

    public function test_the_registration_team_is_alerted_about_a_new_application_without_the_applicants_details(): void
    {
        Notification::fake();
        $f = $this->publishedForm();
        $this->submitApplication($f, $this->validAnswers(['full_name' => 'Secret Personname']));

        Notification::assertSentTo([$this->member, $this->lead], RegistrationAlertNotification::class, function ($n, $channels) {
            return ! str_contains(json_encode($n->toArray($this->member)), 'Secret Personname');
        });
        Notification::assertNotSentTo([$this->financial, $this->investor, $this->marvflow], RegistrationAlertNotification::class);
    }

    public function test_a_decision_email_goes_to_the_applicant_with_the_public_message_but_not_the_internal_reason(): void
    {
        $f = $this->publishedForm();
        $r = $this->submitApplication($f, $this->validAnswers(['email' => 'ada@example.test']));
        $s = RegistrationFormSubmission::where('reference', $r['reference'])->first();

        $this->asUser($this->lead)->postJson("/api/registration/form-applications/{$s->id}/status", ['status' => 'rejected', 'reason' => 'INTERNAL-ONLY reason', 'public_note' => 'Not this round'])->assertOk();

        Mail::assertSent(RegistrationApplicantMail::class, fn ($m) => str_contains($m->messageBody, 'Not this round') && ! str_contains($m->messageBody, 'INTERNAL-ONLY') && str_contains($m->messageBody, 'not approved'));
    }

    public function test_no_email_is_sent_for_an_ordinary_review_step_or_an_internal_note(): void
    {
        $f = $this->publishedForm();
        $s = RegistrationFormSubmission::where('reference', $this->submitApplication($f)['reference'])->first();
        Mail::fake();

        $this->asUser($this->member)->postJson("/api/registration/form-applications/{$s->id}/status", ['status' => 'under_review'])->assertOk();
        $this->asUser($this->member)->postJson("/api/registration/form-applications/{$s->id}/notes", ['note' => 'internal'])->assertStatus(201);

        Mail::assertNothingSent();
    }

    public function test_the_assigned_officer_is_alerted_when_the_applicant_replies_otherwise_the_team(): void
    {
        $f = $this->publishedForm();
        $r = $this->submitApplication($f);
        $s = RegistrationFormSubmission::where('reference', $r['reference'])->first();
        $this->asUser($this->lead)->postJson("/api/registration/form-applications/{$s->id}/assign", ['assigned_to' => $this->member->id])->assertOk();
        $this->asUser($this->member)->postJson("/api/registration/form-applications/{$s->id}/request-info", ['message' => 'More'])->assertOk();

        Notification::fake();
        $this->postJson('/api/public/registration-form-applications/reply', ['reference' => $r['reference'], 'token' => $r['access_token'], 'message' => 'Here'])->assertOk();
        Notification::assertSentTo($this->member, RegistrationAlertNotification::class);
        Notification::assertNotSentTo($this->lead, RegistrationAlertNotification::class);

        // unassigned -> the team
        $r2 = $this->submitApplication($f);
        $s2 = RegistrationFormSubmission::where('reference', $r2['reference'])->first();
        $this->asUser($this->lead)->postJson("/api/registration/form-applications/{$s2->id}/request-info", ['message' => 'More'])->assertOk();
        Notification::fake();
        $this->postJson('/api/public/registration-form-applications/reply', ['reference' => $r2['reference'], 'token' => $r2['access_token'], 'message' => 'Here'])->assertOk();
        Notification::assertSentTo([$this->member, $this->lead], RegistrationAlertNotification::class);
    }

    public function test_a_failing_mail_server_never_blocks_the_application_and_the_failure_is_recorded_for_staff(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down api-key xkeysib-' . str_repeat('a', 30)));
        $f = $this->publishedForm();

        $r = $this->apply($f, $this->validAnswers())->assertStatus(201);

        $s = RegistrationFormSubmission::where('reference', $r->json('reference'))->firstOrFail();
        $this->assertDatabaseHas('registration_form_submission_events', ['submission_id' => $s->id, 'type' => 'email_failed']);
        $this->assertStringNotContainsString('xkeysib', json_encode($s->events()->get()->toArray()), 'no secret from the mail error is stored');
    }

    public function test_form_approval_alerts_go_to_management_and_back_to_the_submitter(): void
    {
        Notification::fake();
        $f = $this->makeForm();

        $this->asUser($this->member)->postJson("/api/registration/forms/{$f->id}/submit-for-approval")->assertOk();
        Notification::assertSentTo($this->admin, RegistrationAlertNotification::class);
        Notification::assertNotSentTo($this->lead, RegistrationAlertNotification::class);   // default: Management approves

        $this->asUser($this->admin)->postJson("/api/registration/forms/{$f->id}/publish")->assertOk();
        Notification::assertSentTo($this->member, RegistrationAlertNotification::class);
    }

    public function test_only_management_is_alerted_for_approval_even_with_a_legacy_lead_setting(): void
    {
        Notification::fake();
        config(['forms.publish_approver' => 'lead']);
        $f = $this->makeForm();

        $this->asUser($this->member)->postJson("/api/registration/forms/{$f->id}/submit-for-approval")->assertOk();

        Notification::assertSentTo($this->admin, RegistrationAlertNotification::class);
        Notification::assertNotSentTo($this->lead, RegistrationAlertNotification::class);
    }
}
