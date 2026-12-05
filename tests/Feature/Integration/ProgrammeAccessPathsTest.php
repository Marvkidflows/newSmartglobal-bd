<?php
// Programme access paths (Management, 4 Dec 2026):
//   applied while signed in to the Investor Portal -> opened from Investor Portal -> My Programmes with the existing session (no new password);
//   applied on the public form                     -> Programme Applicant Portal (set-password e-mail with "Set Your Password" + login link).
// Decided by the authenticated application channel, never by e-mail address. Ownership is enforced server-side on every route.

namespace Tests\Feature\Integration;

use App\Mail\RegistrationApplicantMail;
use App\Models\Applicant\ApplicantAccount;
use App\Models\PortalInvitation;
use App\Models\Programme\ProgrammeEnrolment;
use App\Models\Programme\ProgrammeParticipant;
use App\Models\RegistrationForm;
use App\Models\RegistrationFormSubmission;
use App\Models\RegistrationPortalLink;
use App\Models\User;
use App\Services\Registration\PortalInvitationService;
use Database\Seeders\ProgrammeCatalogSeeder;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Forms\FormsTestCase;

class ProgrammeAccessPathsTest extends FormsTestCase
{
    private const PW = 'A-strong-passw0rd!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ProgrammeCatalogSeeder::class);
    }

    private function kidsForm(bool $public = true, bool $investor = true, string $title = 'SSI Kids Future Project', string $slug = 'kids'): RegistrationForm
    {
        return $this->publishedForm(['slug' => $slug, 'category' => 'programme', 'title' => $title, 'programme_name' => $title,
            'visibility_public' => $public, 'visibility_investor' => $investor]);
    }

    private function guest(): static { $this->app['auth']->forgetGuards(); $this->flushHeaders(); return $this; }

    private function investorApplication(User $investor, string $slug = 'kids'): RegistrationFormSubmission
    {
        $ref = $this->guest()->asUser($investor)->post("/api/investor-investment/registration-forms/{$slug}/applications", ['answers' => $this->validAnswers(['email' => $investor->email])], ['Accept' => 'application/json'])
            ->assertCreated()->json('reference');
        return RegistrationFormSubmission::where('reference', $ref)->firstOrFail();
    }

    private function publicApplication(RegistrationForm $f, string $email): RegistrationFormSubmission
    {
        $ref = $this->guest()->submitApplication($f, $this->validAnswers(['email' => $email]))['reference'];
        return RegistrationFormSubmission::where('reference', $ref)->firstOrFail();
    }

    private function enrol(RegistrationFormSubmission $s)
    {
        return $this->guest()->asUser($this->admin)->postJson("/api/registration/form-applications/{$s->id}/enrol");
    }

    private function bearer(string $token): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        return $this->withHeader('Authorization', 'Bearer ' . $token);
    }

    private function otherInvestor(string $email = 'other.investor@example.test'): User
    {
        return User::factory()->create(['role' => 'investor', 'status' => 'active', 'email' => $email, 'registration_completed' => true, 'registration_stage' => 4,
            'kyc_status' => 'approved', 'kyc_verified' => true]);
    }

    public function test_investor_portal_application_opens_from_the_investor_portal_with_no_new_password(): void
    {
        $this->kidsForm(false, true);
        $s = $this->investorApplication($this->investor);
        $usersBefore = User::count();

        $this->enrol($s)->assertCreated()->assertJsonPath('invitation', 'investor_portal');

        $e = ProgrammeEnrolment::sole();
        $p = ProgrammeParticipant::sole();
        $this->assertSame([$this->investor->id, null, 'investor'], [(int) $p->investor_user_id, $p->email, $e->access_channel]);
        $this->assertSame(0, PortalInvitation::count(), 'no set-password e-mail, no separate credentials');
        $this->assertSame($usersBefore, User::count(), 'no new account of any kind');
        $this->assertSame('investor_portal', RegistrationPortalLink::sole()->account_type);
        Mail::assertSent(RegistrationApplicantMail::class, fn ($m) => str_contains($m->messageBody, $e->reference)
            && !str_contains($m->messageBody, 'activate') && collect($m->actions)->contains(fn ($a) => str_ends_with($a['url'], '/login?next=%2Finvestor%2Fmy-programmes'))
            && !collect($m->actions)->contains(fn ($a) => $a['label'] === 'Set Your Password'));

        // Investor Portal -> My Programme Applications and My Programmes both offer the dashboard.
        $this->guest()->asUser($this->investor)->getJson('/api/investor-investment/form-applications')->assertOk()
            ->assertJsonPath('data.0.programme_reference', $e->reference)->assertJsonPath('data.0.can_open_programme', true);
        $this->guest()->asUser($this->investor)->getJson('/api/investor-investment/my-programmes')->assertOk()
            ->assertJsonPath('programmes.0.reference', $e->reference)->assertJsonPath('programmes.0.can_open', true);

        // Open with the existing investor session; the dashboard API then works with full features.
        $token = $this->guest()->asUser($this->investor)->postJson("/api/investor-investment/my-programmes/{$e->reference}/open")->assertOk()->json('token');
        $this->bearer($token)->getJson("/api/programme-portal/enrolments/{$e->reference}/overview")->assertOk()
            ->assertJsonPath('access', 'full')->assertJsonPath('opened_from', 'investor_portal')->assertJsonPath('participant.full_name', 'Ivy Investor');
        $this->bearer($token)->getJson("/api/programme-portal/enrolments/{$e->reference}/tasks")->assertOk();
        $this->bearer($token)->getJson("/api/programme-portal/enrolments/{$e->reference}/needs")->assertOk();

        // There is no e-mail/password login for it.
        $this->guest()->postJson('/api/programme-portal/login', ['email' => $this->investor->email, 'password' => 'password'])->assertStatus(401);
        $this->guest()->postJson('/api/public-portal/login', ['email' => $this->investor->email, 'password' => 'password'])->assertStatus(401);
    }

    public function test_another_investor_or_participant_cannot_reach_it_by_changing_the_reference(): void
    {
        $this->kidsForm(true, true);
        $s = $this->investorApplication($this->investor);
        $this->enrol($s)->assertCreated();
        $ref = ProgrammeEnrolment::sole()->reference;

        $other = $this->otherInvestor();
        $this->guest()->asUser($other)->getJson('/api/investor-investment/my-programmes')->assertOk()->assertJsonCount(0, 'programmes');
        $this->guest()->asUser($other)->postJson("/api/investor-investment/my-programmes/{$ref}/open")->assertNotFound();

        // The other investor has their own programme; their dashboard token cannot open the first investor's enrolment.
        $this->kidsForm(true, true, 'SSI Family Benefits Project', 'family');
        $s2 = $this->investorApplication($other, 'family');
        $this->enrol($s2)->assertCreated();
        $ref2 = ProgrammeEnrolment::where('external_application_ref', $s2->reference)->value('reference');
        $t2 = $this->guest()->asUser($other)->postJson("/api/investor-investment/my-programmes/{$ref2}/open")->assertOk()->json('token');
        $this->bearer($t2)->getJson("/api/programme-portal/enrolments/{$ref}/overview")->assertNotFound();
        $this->bearer($t2)->getJson("/api/programme-portal/enrolments/{$ref}/tasks")->assertNotFound();

        // ... and the first investor cannot open the other investor's.
        $this->guest()->asUser($this->investor)->postJson("/api/investor-investment/my-programmes/{$ref2}/open")->assertNotFound();
        // Staff and public tokens cannot use the investor endpoints.
        $this->guest()->asUser($this->member)->getJson('/api/investor-investment/my-programmes')->assertStatus(403);
    }

    public function test_dashboard_session_ends_when_closed_or_when_the_investor_account_is_no_longer_active(): void
    {
        $this->kidsForm(false, true);
        $this->enrol($this->investorApplication($this->investor))->assertCreated();
        $ref = ProgrammeEnrolment::sole()->reference;

        $t1 = $this->guest()->asUser($this->investor)->postJson("/api/investor-investment/my-programmes/{$ref}/open")->json('token');
        $t2 = $this->guest()->asUser($this->investor)->postJson("/api/investor-investment/my-programmes/{$ref}/open")->json('token');
        $this->bearer($t1)->getJson("/api/programme-portal/enrolments/{$ref}/overview")->assertStatus(401);   // replaced by the newer one
        $this->bearer($t2)->getJson("/api/programme-portal/enrolments/{$ref}/overview")->assertOk();

        $this->guest()->asUser($this->investor)->postJson('/api/investor-investment/my-programmes/close')->assertOk();
        $this->bearer($t2)->getJson("/api/programme-portal/enrolments/{$ref}/overview")->assertStatus(401);

        $t3 = $this->guest()->asUser($this->investor)->postJson("/api/investor-investment/my-programmes/{$ref}/open")->json('token');
        $this->investor->forceFill(['status' => 'suspended'])->save();
        $this->bearer($t3)->getJson("/api/programme-portal/enrolments/{$ref}/overview")->assertStatus(401);
    }

    public function test_public_application_gets_set_password_and_login_links_and_is_never_linked_to_an_investor_by_email(): void
    {
        $f = $this->kidsForm(true, true);
        $s = $this->publicApplication($f, strtoupper($this->investor->email));   // same e-mail as an existing investor, but submitted publicly

        $this->enrol($s)->assertCreated()->assertJsonPath('invitation', 'sent');
        $p = ProgrammeParticipant::sole();
        $this->assertSame([null, strtolower($this->investor->email), 'public'], [$p->investor_user_id, $p->email, ProgrammeEnrolment::sole()->access_channel]);
        $this->assertSame(1, PortalInvitation::where('portal', 'programme')->count());
        Mail::assertSent(RegistrationApplicantMail::class, fn ($m) => str_contains($m->messageBody, 'separate from an SSI Investor Account')
            && collect($m->actions)->pluck('label')->all() === ['Set Your Password', 'Log in to Your Programme Dashboard']);
        $this->guest()->asUser($this->investor)->getJson('/api/investor-investment/my-programmes')->assertOk()->assertJsonCount(0, 'programmes');
        $this->guest()->asUser($this->investor)->getJson('/api/investor-investment/form-applications')->assertOk()->assertJsonCount(0, 'data');

        // The same person also applies to another programme FROM the Investor Portal: a separate, investor-linked identity.
        $this->kidsForm(false, true, 'SSI Family Benefits Project', 'family');
        $this->enrol($this->investorApplication($this->investor, 'family'))->assertCreated();
        $this->assertSame(2, ProgrammeParticipant::count());
        $this->assertSame(1, ProgrammeParticipant::where('investor_user_id', $this->investor->id)->count());
        $this->assertSame(1, ProgrammeEnrolment::where('participant_id', $p->id)->count(), 'the public login still only sees the public enrolment');
    }

    public function test_activation_signs_the_applicant_in_and_one_login_page_serves_both_public_portals(): void
    {
        $f = $this->kidsForm(true, false);
        $this->enrol($this->publicApplication($f, 'parent@example.test'))->assertCreated();
        $p = ProgrammeParticipant::sole();
        PortalInvitation::query()->delete();
        $inv = app(PortalInvitationService::class)->issue('programme', $p->id, $p->email, $this->admin, null);

        $r = $this->guest()->postJson('/api/programme-portal/activate', ['token' => $inv['token'], 'password' => self::PW, 'password_confirmation' => self::PW])->assertOk();
        $this->assertNotEmpty($r->json('token'));
        $this->bearer($r->json('token'))->getJson('/api/programme-portal/me')->assertOk()->assertJsonPath('participant.email', 'parent@example.test');
        $this->guest()->postJson('/api/programme-portal/activate', ['token' => $inv['token'], 'password' => self::PW, 'password_confirmation' => self::PW])->assertStatus(422);   // single use

        // Returning user: one sign-in page.
        $login = $this->guest()->postJson('/api/public-portal/login', ['email' => 'PARENT@example.test', 'password' => self::PW])->assertOk();
        $this->assertNull($login->json('applicant_token'));
        $this->assertSame(ProgrammeEnrolment::sole()->reference, $login->json('programmes.0.reference'));
        $this->bearer($login->json('programme_token'))->getJson('/api/programme-portal/enrolments')->assertOk()->assertJsonCount(1, 'enrolments');
        $this->guest()->postJson('/api/public-portal/login', ['email' => 'parent@example.test', 'password' => 'wrong-password'])->assertStatus(401);

        // Also a Recruitment applicant with the same e-mail: each account is checked with ITS OWN password.
        ApplicantAccount::create(['full_name' => 'Parent', 'email' => 'parent@example.test', 'password' => 'Different-passw0rd!']);
        $only = $this->guest()->postJson('/api/public-portal/login', ['email' => 'parent@example.test', 'password' => self::PW])->assertOk();
        $this->assertNull($only->json('applicant_token'), 'a different password does not open the other account');
        $both = $this->guest()->postJson('/api/public-portal/login', ['email' => 'parent@example.test', 'password' => 'Different-passw0rd!'])->assertOk();
        $this->assertNotNull($both->json('applicant_token'));
        $this->assertNull($both->json('programme_token'));
        $this->bearer($both->json('applicant_token'))->getJson('/api/applicant-portal/applications')->assertOk();
        $this->bearer($both->json('applicant_token'))->getJson('/api/programme-portal/enrolments')->assertStatus(403);   // tokens never cross portals
    }

    public function test_reconcile_command_moves_earlier_investor_portal_approvals_without_locking_anyone_out(): void
    {
        // An approval made BEFORE the correction: investor-channel application enrolled under an e-mail participant with a set-password link.
        $this->kidsForm(true, true);
        $s = $this->investorApplication($this->investor);
        $svc = app(\App\Services\Programme\ProgrammeService::class);
        $e = $svc->createEnrolment(['email' => $this->investor->email, 'full_name' => 'Ivy'], 'kids_future', $s->reference);
        $e = $svc->transition($svc->transition($e, 'under_review', $this->admin), 'approved', $this->admin);
        RegistrationPortalLink::create(['submission_id' => $s->id, 'target' => 'programme', 'status' => 'linked', 'target_id' => $e->id, 'target_reference' => $e->reference,
            'account_type' => 'programme_participant', 'account_id' => $e->participant_id, 'actor_id' => $this->admin->id, 'linked_at' => now(), 'programme_key' => 'kids_future']);
        $old = ProgrammeParticipant::sole();
        $inv = app(PortalInvitationService::class)->issue('programme', $old->id, $old->email, $this->admin, $s->id);
        // ... and an unrelated PUBLIC approval that must not be touched.
        $pub = $this->publicApplication($this->kidsForm(true, false, 'SSI Family Benefits Project', 'family'), 'public.person@example.test');
        $this->enrol($pub)->assertCreated();
        $pubEnrolment = ProgrammeEnrolment::where('external_application_ref', $pub->reference)->firstOrFail();

        $this->artisan('programmes:reconcile-access')->expectsOutputToContain('DRY RUN')->assertSuccessful();
        $this->assertSame($old->id, (int) $e->fresh()->participant_id, 'dry run changes nothing');

        $this->artisan('programmes:reconcile-access', ['--apply' => true, '--notify' => true])->assertSuccessful();
        $moved = $e->fresh();
        $this->assertSame([$this->investor->id, 'investor', $e->reference, 'approved'], [(int) $moved->participant->investor_user_id, $moved->access_channel, $moved->reference, $moved->status]);
        $this->assertNotNull(PortalInvitation::find($inv['invitation']->id)->revoked_at, 'the unused set-password link is revoked');
        $this->assertNotNull(ProgrammeParticipant::find($old->id), 'nothing is deleted');
        $this->assertSame([$pubEnrolment->participant_id, 'public'], [(int) $pubEnrolment->fresh()->participant_id, $pubEnrolment->fresh()->access_channel]);
        $this->assertTrue($s->events()->where('type', 'programme_access_moved')->exists());
        Mail::assertSent(RegistrationApplicantMail::class, fn ($m) => str_contains($m->emailSubject, 'How to open your') && str_contains($m->messageBody, 'no longer need it'));

        $this->guest()->asUser($this->investor)->postJson("/api/investor-investment/my-programmes/{$e->reference}/open")->assertOk();
        $this->artisan('programmes:reconcile-access')->expectsOutputToContain('Nothing to change')->assertSuccessful();
    }
}
