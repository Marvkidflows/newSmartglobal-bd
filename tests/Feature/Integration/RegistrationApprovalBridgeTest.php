<?php
// Central Registration -> programme enrolment / SSI Applicant Portal, under Management control (SSI instruction §3).

namespace Tests\Feature\Integration;

use App\Mail\RegistrationApplicantMail;
use App\Models\Applicant\ApplicantAccount;
use App\Models\Applicant\ApplicantApplication;
use App\Models\PortalInvitation;
use App\Models\Programme\ProgrammeAuditLog;
use App\Models\Programme\ProgrammeEnrolment;
use App\Models\Programme\ProgrammeParticipant;
use App\Models\RegistrationFormSubmission;
use App\Models\RegistrationPortalLink;
use App\Models\User;
use App\Services\Registration\PortalInvitationService;
use App\Support\Programmes\ProgrammeCatalog;
use Database\Seeders\ProgrammeCatalogSeeder;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Forms\FormsTestCase;

class RegistrationApprovalBridgeTest extends FormsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ProgrammeCatalogSeeder::class);
    }

    private function programmeApplication(string $title = 'SSI Kids Future Project', string $email = 'parent@example.test'): RegistrationFormSubmission
    {
        $form = $this->publishedForm(['category' => 'programme', 'title' => $title, 'programme_name' => $title]);
        $this->apply($form, $this->validAnswers(['email' => $email]))->assertCreated();
        return RegistrationFormSubmission::latest('id')->firstOrFail();
    }

    private function recruitmentApplication(string $email = 'candidate@example.test'): RegistrationFormSubmission
    {
        $this->apply($this->publishedForm(), $this->validAnswers(['email' => $email]))->assertCreated();
        return RegistrationFormSubmission::latest('id')->firstOrFail();
    }

    private function u(RegistrationFormSubmission $s, string $suffix): string { return "/api/registration/form-applications/{$s->id}{$suffix}"; }

    public function test_workflow_1_officer_recommends_management_approves_and_enrols_exactly_once(): void
    {
        $s = $this->programmeApplication();
        $usersBefore = User::count();

        $this->asUser($this->member)->postJson($this->u($s, '/recommend'), ['recommendation' => 'approve', 'note' => 'Complete'])->assertOk()
            ->assertJsonPath('data.management.recommendation', 'approve');
        $this->asUser($this->member)->postJson($this->u($s, '/enrol'))->assertStatus(403);
        $this->asUser($this->lead)->postJson($this->u($s, '/enrol'))->assertStatus(403);
        $this->assertSame(0, ProgrammeEnrolment::count(), 'nothing is created before Management acts');

        $r = $this->asUser($this->admin)->postJson($this->u($s, '/enrol'), ['note' => 'Welcome'])->assertCreated();
        $r->assertJsonPath('duplicate', false)->assertJsonPath('invitation', 'sent');

        $e = ProgrammeEnrolment::sole();
        $this->assertSame([ProgrammeCatalog::KIDS, 'approved', $s->reference], [$e->programme_key, $e->status, $e->external_application_ref]);
        $this->assertSame('parent@example.test', ProgrammeParticipant::sole()->email);
        $this->assertSame('approved', $s->fresh()->status);
        $this->assertSame($this->admin->id, $s->fresh()->decided_by);
        $link = RegistrationPortalLink::sole();
        $this->assertSame(['programme', 'linked', $e->id, $this->admin->id], [$link->target, $link->status, (int) $link->target_id, $link->actor_id]);
        $this->assertTrue(ProgrammeAuditLog::where('action', 'enrolment.approved_from_registration')->where('actor_id', $this->admin->id)->exists());
        $this->assertSame(1, PortalInvitation::where('portal', 'programme')->count());
        // Dec 2026: the set-password link and the login link are both in the e-mail, as buttons (actions), not buried in the text.
        Mail::assertSent(RegistrationApplicantMail::class, fn ($m) => str_contains($m->messageBody, $e->reference)
            && collect($m->actions)->contains(fn ($a) => $a['label'] === 'Set Your Password' && str_contains($a['url'], '/programmes/activate#token='))
            && collect($m->actions)->contains(fn ($a) => $a['label'] === 'Log in to Your Programme Dashboard' && str_ends_with($a['url'], '/programmes/login')));

        // Repeat: no second enrolment, participant, link or invitation.
        $this->asUser($this->admin)->postJson($this->u($s, '/enrol'))->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame([1, 1, 1, 1], [ProgrammeEnrolment::count(), ProgrammeParticipant::count(), RegistrationPortalLink::count(), PortalInvitation::count()]);
        $this->assertSame($usersBefore, User::count(), 'no users/investor row is created for a programme participant');
    }

    public function test_an_applicant_is_only_enrolled_in_the_programme_they_applied_for(): void
    {
        $s = $this->programmeApplication();
        $this->asUser($this->admin)->postJson($this->u($s, '/enrol'), ['programme_key' => ProgrammeCatalog::HEALTH])->assertStatus(422);
        $this->assertSame(0, ProgrammeEnrolment::count());
    }

    public function test_recruitment_and_programme_actions_cannot_be_crossed(): void
    {
        $rec = $this->recruitmentApplication();
        $this->asUser($this->admin)->postJson($this->u($rec, '/enrol'))->assertStatus(422);
        $prog = $this->programmeApplication();
        $this->asUser($this->admin)->postJson($this->u($prog, '/portal-access'))->assertStatus(422);
        $this->assertSame([0, 0], [ProgrammeEnrolment::count(), ApplicantApplication::count()]);
    }

    public function test_failure_is_reported_clearly_and_leaves_nothing_half_made(): void
    {
        $s = $this->programmeApplication();
        // The same person already has a REJECTED enrolment for this programme.
        $existing = app(\App\Services\Programme\ProgrammeService::class)->createEnrolment(['email' => 'parent@example.test', 'full_name' => 'P'], ProgrammeCatalog::KIDS);
        $existing->forceFill(['status' => 'rejected'])->save();

        $this->asUser($this->admin)->postJson($this->u($s, '/enrol'))->assertStatus(422)->assertJsonValidationErrors('enrolment');
        $this->assertSame(1, ProgrammeEnrolment::count());
        $this->assertSame('failed', RegistrationPortalLink::sole()->status);
        $this->assertTrue($s->events()->where('type', 'programme_enrolment_failed')->exists());
    }

    public function test_workflow_2_recruitment_applicant_gets_separate_applicant_portal_access_never_an_investor_account(): void
    {
        $s = $this->recruitmentApplication();
        $this->asUser($this->member)->postJson($this->u($s, '/request-info'), ['message' => 'Please confirm your phone'])->assertOk();
        $usersBefore = User::count();

        $this->asUser($this->lead)->postJson($this->u($s, '/portal-access'))->assertStatus(403);
        $this->asUser($this->admin)->postJson($this->u($s, '/portal-access'), ['opportunity' => 'Support'])->assertCreated()->assertJsonPath('invitation', 'sent');

        $app = ApplicantApplication::sole();
        $this->assertSame([$s->reference, 'Support'], [$app->external_application_ref, $app->opportunity]);
        $this->assertSame('candidate@example.test', ApplicantAccount::sole()->email);
        $this->assertSame($usersBefore, User::count(), 'no users / investor / wallet / KYC row is created');
        $this->assertSame(0, User::where('email', 'candidate@example.test')->count());

        $this->asUser($this->admin)->postJson($this->u($s, '/portal-access'))->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame([1, 1, 1], [ApplicantApplication::count(), ApplicantAccount::count(), PortalInvitation::count()]);
    }

    public function test_invitation_sets_the_password_once_and_the_person_can_then_sign_in(): void
    {
        $account = ApplicantAccount::create(['full_name' => 'Cand', 'email' => 'c@example.test', 'password' => 'unused-' . str_repeat('x', 20)]);
        $svc = app(PortalInvitationService::class);
        $first = $svc->issue('applicant', $account->id, $account->email, $this->admin, null);
        $again = $svc->issue('applicant', $account->id, $account->email, $this->admin, null);
        $this->assertFalse($again['created'], 'no duplicate invitation while one is pending');

        $pw = 'A-strong-passw0rd!';
        $this->postJson('/api/applicant-portal/activate', ['token' => $first['token'], 'password' => $pw, 'password_confirmation' => $pw])->assertOk();
        $this->postJson('/api/applicant-portal/activate', ['token' => $first['token'], 'password' => $pw, 'password_confirmation' => $pw])->assertStatus(422);
        $this->postJson('/api/applicant-portal/login', ['email' => 'c@example.test', 'password' => $pw])->assertOk()->assertJsonStructure(['token']);
        // a programme token cannot be used on the applicant portal
        $this->postJson('/api/programme-portal/activate', ['token' => $first['token'], 'password' => $pw, 'password_confirmation' => $pw])->assertStatus(422);
    }

    public function test_corrections_preserve_the_original_submission_and_are_audited(): void
    {
        $s = $this->recruitmentApplication('wrong@example.test');
        $this->asUser($this->member)->patchJson($this->u($s, '/answers'), ['answers' => ['email' => 'right@example.test']])->assertStatus(422);   // reason required
        $this->asUser($this->member)->patchJson($this->u($s, '/answers'), ['answers' => ['email' => 'not-an-email'], 'reason' => 'Typo in email'])->assertStatus(422);
        $this->asUser($this->member)->patchJson($this->u($s, '/answers'), ['answers' => ['email' => 'right@example.test'], 'reason' => 'Applicant confirmed by phone'])->assertOk()
            ->assertJsonPath('data.corrections.0.field_key', 'email')->assertJsonPath('data.corrections.0.old_value', 'wrong@example.test');

        $s = $s->fresh();
        $this->assertSame('right@example.test', $s->applicant_email);
        $this->assertSame('wrong@example.test', $s->original_answers['email']);
        $this->assertTrue($s->events()->where('type', 'answers_corrected')->exists());

        $this->asUser($this->admin)->postJson($this->u($s, '/status'), ['status' => 'approved'])->assertOk();
        $this->asUser($this->member)->patchJson($this->u($s, '/answers'), ['answers' => ['experience' => 'x'], 'reason' => 'Late change'])->assertStatus(409);
    }

    public function test_the_competing_applicant_admin_api_is_still_absent(): void
    {
        $this->asUser($this->admin)->getJson('/api/applicant-admin/applications')->assertNotFound();
        $this->assertFalse(class_exists(\App\Http\Controllers\Applicant\ApplicantStaffController::class));
    }
}
