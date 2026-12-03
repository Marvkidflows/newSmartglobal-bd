<?php
// LOCATION: tests/Feature/Forms/PublicRegistrationGoLiveTest.php   (public registration go-live, Dec 2026)
// The December window end to end, on the real seeded forms:
//   seed (drafts + proposed questions) -> Registration Team confirms the mandatory review checklist and publishes (Management oversees)
//   -> listed publicly with its flyer -> visitor applies -> reference + access code -> staff alerted and see it -> staff review -> applicant tracks.
// Plus the programme rules: Family open to public AND investors (no login, no new account, staff can identify the investor), Healthcare held,
// Kids privacy, the window boundaries in Africa/Lagos, and the read-only status report.

namespace Tests\Feature\Forms;

use App\Models\RegistrationForm;
use App\Models\RegistrationFormSubmission;
use App\Models\User;
use App\Notifications\RegistrationAlertNotification;
use App\Services\Forms\FormDefinitionService;
use App\Support\Countries;
use Carbon\Carbon;
use Illuminate\Support\Facades\Notification;

class PublicRegistrationGoLiveTest extends FormsTestCase
{
    private const PROGRAMMES = ['ssi-kids-future-project', 'ssi-family-benefits-project', 'ssi-business-benefits-project',
        'ssi-education-scholarship-project', 'ssi-healthcare-support-project'];

    private function seedForms(): void
    {
        $this->artisan('registration:import-flyers')->assertSuccessful();
        $this->artisan('registration:seed-forms', ['--actor' => $this->admin->email])->assertSuccessful();
    }

    private function fullReview(string $notes = 'Checked with the team on 3 Dec.'): array
    {
        return ['confirmations' => array_fill_keys(array_keys(config('forms.team_review.items')), true), 'notes' => $notes];
    }

    /** Registration Team completes its part (configuration + mandatory review checklist) and publishes directly (directive, Dec 2026). */
    private function goLive(RegistrationForm $form, array $extraSettings = []): void
    {
        $this->asUser($this->lead)->putJson("/api/registration/forms/{$form->id}", $extraSettings + [
            'review_criteria' => 'Complete contact details; answers match the programme. New applications: claimed by the officer on duty.', 'responsible_department' => 'Registration Team',
        ])->assertOk();
        $this->asUser($this->lead)->postJson("/api/registration/forms/{$form->id}/publish", ['review' => $this->fullReview(), 'note' => 'Ready for the December window.'])
            ->assertOk()->assertJsonPath('data.status', 'published');
        $this->app['auth']->forgetGuards();
    }

    public function test_every_programme_form_gets_valid_proposed_questions_but_stays_a_blocked_draft(): void
    {
        $this->seedForms();
        $svc = app(FormDefinitionService::class);

        foreach (self::PROGRAMMES as $slug) {
            $form = RegistrationForm::where('slug', $slug)->with('fields', 'flyer')->firstOrFail();
            $this->assertSame('draft', $form->status, "$slug must stay a draft");
            $this->assertNotNull($form->flyer, "$slug is connected to its flyer");
            $defs = $form->fields->map(fn ($f) => $f->definition());
            $this->assertGreaterThan(5, $defs->count(), "$slug has proposed questions");
            $this->assertContains('applicant_name', $defs->pluck('maps_to')->all());
            $this->assertContains('applicant_email', $defs->pluck('maps_to')->all());
            $this->assertNotNull($defs->firstWhere('key', 'benefits_of_interest'), "$slug asks about the benefits printed on its flyer");
            $country = $defs->firstWhere('key', 'country');
            $this->assertSame('select', $country['type']);
            $this->assertSame('Nigeria', $country['options'][0]);
            $this->assertSame('Other', end($country['options']));

            $problems = $svc->readiness($form)['problems'];
            $this->assertEmpty(array_filter($problems, fn ($p) => str_starts_with($p, 'Field problem')), "$slug: " . implode(' | ', $problems));
            $this->assertNotEmpty(array_filter($problems, fn ($p) => str_contains($p, 'review criteria')), "$slug must wait for review criteria");
            $this->assertTrue($svc->requiresTeamReview($form));
        }
        $this->assertTrue($svc->requiresTeamReview(RegistrationForm::where('slug', 'ssi-public-profile-recruitment')->firstOrFail()));
        $this->assertSame(197, count(Countries::options()));
        $this->assertSame(0, RegistrationForm::where('status', 'published')->count());
    }

    /** The exact lines quoted in docs/registration/GO_LIVE_RUNBOOK.md. */
    public function test_seeding_prints_the_runbook_output_and_publishes_nothing(): void
    {
        $this->artisan('registration:forms-status')->expectsOutputToContain('No registration forms exist yet')->assertSuccessful();
        $this->artisan('registration:import-flyers')->expectsOutputToContain('Imported 5, already present 0.')->assertSuccessful();
        $this->artisan('registration:seed-forms', ['--actor' => $this->admin->email])
            ->expectsOutputToContain('created  ssi-public-profile-recruitment (draft, no flyer, 13 questions)')
            ->expectsOutputToContain('created  ssi-kids-future-project (draft, flyer attached, 17 questions)')
            ->expectsOutputToContain('created  ssi-family-benefits-project (draft, flyer attached, 12 questions)')
            ->expectsOutputToContain('created  ssi-business-benefits-project (draft, flyer attached, 17 questions)')
            ->expectsOutputToContain('created  ssi-education-scholarship-project (draft, flyer attached, 14 questions)')
            ->expectsOutputToContain('created  ssi-healthcare-support-project (draft, flyer attached, 13 questions)')
            ->expectsOutputToContain('Done: 6 created. All forms are DRAFTS')
            ->doesntExpectOutputToContain('not found in the library')
            ->assertSuccessful();
        $this->artisan('registration:import-flyers')->expectsOutputToContain('Imported 0, already present 5.')->assertSuccessful();
        $this->artisan('registration:seed-forms', ['--actor' => $this->admin->email])->expectsOutputToContain('exists   ssi-kids-future-project (left untouched)')->assertSuccessful();
        $this->assertSame(6, RegistrationForm::where('status', 'draft')->count());
        $this->assertSame(0, RegistrationForm::where('status', 'published')->count());
    }

    public function test_fill_empty_drafts_only_touches_drafts_without_questions_or_applications(): void
    {
        $this->seedForms();
        $kids = RegistrationForm::where('slug', 'ssi-kids-future-project')->firstOrFail();
        $edu  = RegistrationForm::where('slug', 'ssi-education-scholarship-project')->firstOrFail();
        $kids->fields()->delete();
        $edu->fields()->delete(); $edu->update(['status' => 'pending_approval']);
        $recruitCount = RegistrationForm::where('slug', 'ssi-public-profile-recruitment')->firstOrFail()->fields()->count();

        $this->artisan('registration:seed-forms', ['--actor' => $this->admin->email, '--fill-empty-drafts' => true])->assertSuccessful();

        $this->assertGreaterThan(5, $kids->fields()->count());
        $this->assertSame(0, $edu->fields()->count());
        $this->assertSame($recruitCount, RegistrationForm::where('slug', 'ssi-public-profile-recruitment')->firstOrFail()->fields()->count());
        $this->assertSame(0, RegistrationForm::where('status', 'published')->count());
    }

    public function test_the_registration_team_publishes_directly_with_its_mandatory_review_and_management_keeps_oversight(): void
    {
        $this->seedForms();
        $form = RegistrationForm::where('slug', 'ssi-business-benefits-project')->firstOrFail();
        $this->asUser($this->lead)->putJson("/api/registration/forms/{$form->id}", ['review_criteria' => 'Criteria', 'responsible_department' => 'Registration Team'])->assertOk();

        // The team must confirm every checklist item in the same step as publishing.
        $this->asUser($this->lead)->postJson("/api/registration/forms/{$form->id}/publish")->assertStatus(422)->assertJsonValidationErrors('review');
        $partial = $this->fullReview(); $partial['confirmations']['documents'] = false;
        $this->asUser($this->lead)->postJson("/api/registration/forms/{$form->id}/publish", ['review' => $partial])->assertStatus(422);
        $this->assertSame('draft', $form->fresh()->status);

        // A Registration Team member publishes directly — no separate Management approval — and Management is told.
        Notification::fake();
        $this->app['auth']->forgetGuards();
        $this->asUser($this->member)->postJson("/api/registration/forms/{$form->id}/publish", ['review' => $this->fullReview('Department agreed.')])
            ->assertOk()->assertJsonPath('data.status', 'published');
        Notification::assertSentTo($this->admin, RegistrationAlertNotification::class, fn ($n) => str_contains($n->toArray($this->admin)['title'], 'published by the Registration Team'));
        $this->app['auth']->forgetGuards();
        $detail = $this->asUser($this->admin)->getJson("/api/registration/forms/{$form->id}")->assertOk()->json('data.team_review');
        $this->assertCount(7, $detail['recorded']['confirmed']);
        $this->assertSame('Department agreed.', $detail['recorded']['notes']);
        $this->assertSame('registration_member', $detail['recorded']['role']);
        $published = \App\Models\RegistrationFormEvent::where('form_id', $form->id)->where('type', 'published')->latest('id')->first();
        $this->assertSame('registration_member', $published->actor_role, 'the audit trail records who published');

        // Management oversight: suspend takes it offline and locks it for the team until Management lifts it.
        $this->asUser($this->member)->postJson("/api/registration/forms/{$form->id}/suspend", ['reason' => 'Pending legal check'])->assertStatus(403);
        $this->app['auth']->forgetGuards();
        $this->asUser($this->admin)->postJson("/api/registration/forms/{$form->id}/suspend", ['reason' => 'Pending legal check'])->assertOk()->assertJsonPath('data.suspended', true);
        $this->assertSame('unpublished', $form->fresh()->status);
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/registration-forms/{$form->slug}")->assertNotFound();
        $this->asUser($this->lead)->postJson("/api/registration/forms/{$form->id}/publish", ['review' => $this->fullReview()])->assertStatus(409);
        $this->app['auth']->forgetGuards();
        $this->asUser($this->admin)->postJson("/api/registration/forms/{$form->id}/lift-suspension")->assertOk()->assertJsonPath('data.suspended', false)
            ->assertJsonPath('data.status', 'unpublished');   // lifting never re-publishes: the team publishes again deliberately
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/registration-forms/{$form->slug}")->assertNotFound();
        $this->asUser($this->lead)->postJson("/api/registration/forms/{$form->id}/publish", ['review' => $this->fullReview()])->assertOk();

        // Management may publish without the team checklist, but it is recorded as an override.
        $edu = RegistrationForm::where('slug', 'ssi-education-scholarship-project')->firstOrFail();
        $this->app['auth']->forgetGuards();
        $this->asUser($this->admin)->putJson("/api/registration/forms/{$edu->id}", ['review_criteria' => 'Criteria', 'responsible_department' => 'Registration Team'])->assertOk();
        $this->asUser($this->admin)->postJson("/api/registration/forms/{$edu->id}/publish")->assertOk();
        $e = \App\Models\RegistrationFormEvent::where('form_id', $edu->id)->where('type', 'published')->latest('id')->first();
        $this->assertTrue($e->meta['management_override']);
    }

    public function test_the_complete_public_workflow_for_a_flyer_programme(): void
    {
        $this->travelTo(Carbon::parse('2026-12-05 10:00', 'Africa/Lagos')->utc());
        $this->seedForms();
        $form = RegistrationForm::where('slug', 'ssi-business-benefits-project')->firstOrFail();
        $this->getJson('/api/public/registration-forms')->assertOk()->assertJsonMissing(['slug' => $form->slug]);   // not public while a draft
        // The Registration Team opens it to public applications (per-form settings: public applications + no rank rule).
        $this->goLive($form, ['visibility_public' => true, 'configuration' => ['investor_rank_required' => false]]);

        // Visitor selects the flyer card.
        $card = collect($this->getJson('/api/public/registration-forms')->assertOk()->json('data'))->firstWhere('slug', $form->slug);
        $this->assertSame('open', $card['availability']);
        $this->assertNotNull($card['flyer']['url'] ?? null);
        $this->assertStringContainsString('Entrepreneurs', $card['who_can_apply']);
        $this->getJson("/api/public/registration-forms/{$form->slug}")->assertOk()->assertJsonPath('data.title', 'SSI Business Benefits Project');

        // Completes and submits; staff are alerted.
        Notification::fake();
        $r = $this->apply($form, [
            'full_name' => 'Ada Obi', 'email' => 'ada@example.com', 'phone' => '+2348012345678', 'country' => 'Nigeria', 'is_investor' => 'No',
            'business_stage' => 'Small business', 'business_name' => 'Ada Foods', 'business_description' => 'Packaged snacks for local shops.',
            'benefits_of_interest' => ['Branding support', 'Business growth support'], 'planned_investment' => 500, 'consent' => true,
        ])->assertStatus(201);
        $receipt = $r->json();
        $this->assertMatchesRegularExpression('/^[A-Z0-9-]{8,24}$/', $receipt['reference']);
        $this->assertGreaterThanOrEqual(16, strlen($receipt['access_token']));
        Notification::assertSentTo([$this->member, $this->lead], RegistrationAlertNotification::class);

        // Required answers are enforced server-side.
        $this->apply($form, ['full_name' => 'No Consent', 'email' => 'nc@example.com', 'phone' => '+2348000000000', 'country' => 'Nigeria', 'is_investor' => 'No',
            'business_stage' => 'Aspiring business owner', 'business_description' => 'Idea', 'benefits_of_interest' => ['Branding support']])->assertStatus(422);

        // Registration Team sees it (with its programme) and reviews it.
        $sub = RegistrationFormSubmission::where('reference', $receipt['reference'])->firstOrFail();
        $this->assertSame('SSI Business Benefits Project', $sub->programme_name);
        $this->assertContains($receipt['reference'], collect($this->asUser($this->lead)->getJson('/api/registration/form-applications')->assertOk()->json('data'))->pluck('reference')->all());
        $this->asUser($this->lead)->postJson("/api/registration/form-applications/{$sub->id}/request-info", ['message' => 'How many staff do you employ?'])->assertOk();

        // Applicant tracks progress and sees the request.
        $this->app['auth']->forgetGuards();
        $this->statusCall($receipt['reference'], $receipt['access_token'])->assertOk()->assertJsonPath('data.can_reply', true);
        $this->statusCall($receipt['reference'], 'wrong-token-wrong-token')->assertStatus(404);
    }

    public function test_family_benefits_is_open_to_the_public_and_investors_without_login_or_new_accounts(): void
    {
        $this->travelTo(Carbon::parse('2026-12-05 10:00', 'Africa/Lagos')->utc());
        $this->seedForms();
        $form = RegistrationForm::where('slug', 'ssi-family-benefits-project')->firstOrFail();
        $this->assertTrue((bool) $form->visibility_public);
        $this->assertTrue((bool) $form->visibility_investor);
        $this->assertStringContainsString('members of the public', $form->eligibility_notes);
        $this->assertStringContainsString('investors', $form->eligibility_notes);
        $this->goLive($form);

        // Public, no login.
        $this->assertNotNull(collect($this->getJson('/api/public/registration-forms')->json('data'))->firstWhere('slug', $form->slug));
        // Also offered inside the investor dashboard.
        $this->assertNotNull(collect($this->asUser($this->investor)->getJson('/api/investor-investment/registration-forms')->assertOk()->json('data'))->firstWhere('slug', $form->slug));
        $this->app['auth']->forgetGuards();

        $users = User::count();
        $base = ['phone' => '+2348011111111', 'country' => 'Nigeria', 'household_size' => 4, 'benefits_of_interest' => ['Grocery support'], 'consent' => true];
        // A member of the public.
        $pub = $this->apply($form, $base + ['full_name' => 'Pat Public', 'email' => 'pat@example.com', 'ssi_relationship' => 'Member of the public'])->assertStatus(201)->json();
        // A family member who names the investor account (by email) — no login.
        $fam = $this->apply($form, $base + ['full_name' => 'Fola Family', 'email' => 'fola@example.com', 'ssi_relationship' => 'Family member of an SSI investor',
            'investor_email' => strtoupper($this->investor->email)])->assertStatus(201)->json();
        $this->assertSame($users, User::count(), 'applying never creates an account');

        // Staff see both; the investor's family application identifies the existing account, the public one matches nothing.
        $famSub = RegistrationFormSubmission::where('reference', $fam['reference'])->firstOrFail();
        $pubSub = RegistrationFormSubmission::where('reference', $pub['reference'])->firstOrFail();
        $m = $this->asUser($this->lead)->getJson("/api/registration/form-applications/{$famSub->id}")->assertOk()->json('data.investor_matches');
        $this->assertCount(1, $m);
        $this->assertSame($this->investor->id, $m[0]['id']);
        $this->assertSame('investor_email', $m[0]['matched_on']);
        $this->assertArrayNotHasKey('balance', $m[0]);
        $this->assertSame([], $this->asUser($this->lead)->getJson("/api/registration/form-applications/{$pubSub->id}")->json('data.investor_matches'));
        $this->assertNull($famSub->user_id, 'a public application is never silently linked to an account');

        // A declaration is NOT verification.
        $this->app['auth']->forgetGuards();
        $id = $this->asUser($this->lead)->getJson("/api/registration/form-applications/{$famSub->id}")->json('data.investor_identification');
        $this->assertSame('Family member of an SSI investor', $id['declared']);
        $this->assertSame('unverified', $id['verification']['state']);

        // Staff can only confirm an account that actually matches this application.
        $stranger = User::factory()->create(['role' => 'investor', 'email' => 'someone-else@example.com']);
        $url = "/api/registration/form-applications/{$famSub->id}/investor-verification";
        $this->asUser($this->lead)->postJson($url, ['decision' => 'verified', 'user_id' => $stranger->id])->assertStatus(422);
        $this->asUser($this->lead)->postJson($url, ['decision' => 'not_verified'])->assertStatus(422);   // a reason is required
        $investorBefore = $this->investor->fresh()->toArray();
        $v = $this->asUser($this->lead)->postJson($url, ['decision' => 'verified', 'user_id' => $this->investor->id, 'note' => 'Called the investor; confirmed family member.'])
            ->assertOk()->json('data.investor_identification.verification');
        $this->assertSame('verified', $v['state']);
        $this->assertSame($this->investor->id, $v['user_id']);
        $this->assertNotEmpty($v['by']);
        $this->assertEquals($investorBefore, $this->investor->fresh()->toArray(), 'verification never changes the investor account');
        $this->assertNull($famSub->fresh()->user_id);
        $this->assertSame($users + 1, User::count(), 'only the test stranger was added; verification creates nothing');

        // A later outcome replaces the earlier one; the applicant never sees these staff records.
        $this->asUser($this->lead)->postJson($url, ['decision' => 'not_verified', 'note' => 'Investor says this person is not family.'])
            ->assertOk()->assertJsonPath('data.investor_identification.verification.state', 'not_verified');
        $this->app['auth']->forgetGuards();
        $timeline = collect($this->statusCall($fam['reference'], $fam['access_token'])->assertOk()->json('data.timeline'))->pluck('type')->all();
        $this->assertNotContains('investor_verified', $timeline);
        $this->assertNotContains('investor_not_verified', $timeline);

        // Someone who declares "Existing SSI investor" with no matching account stays unverified, with no match offered.
        $claim = $this->apply($form, $base + ['full_name' => 'Claims Investor', 'email' => 'claims@example.com', 'ssi_relationship' => 'Existing SSI investor'])->assertStatus(201)->json();
        $claimSub = RegistrationFormSubmission::where('reference', $claim['reference'])->firstOrFail();
        $d = $this->asUser($this->lead)->getJson("/api/registration/form-applications/{$claimSub->id}")->assertOk()->json('data');
        $this->assertSame([], $d['investor_matches']);
        $this->assertSame('Existing SSI investor', $d['investor_identification']['declared']);
        $this->assertSame('unverified', $d['investor_identification']['verification']['state']);
    }

    public function test_healthcare_stays_held_until_eligibility_is_confirmed(): void
    {
        $this->seedForms();
        $form = RegistrationForm::where('slug', 'ssi-healthcare-support-project')->firstOrFail();
        $this->assertNull($form->eligibility_notes);
        $this->assertStringContainsString('HOLD', (string) $form->target_audience);
        $keys = $form->fields()->pluck('key')->all();
        foreach (['medical_condition', 'diagnosis', 'medical_history', 'health_records', 'medication'] as $k) { $this->assertNotContains($k, $keys); }

        // It is seeded on a MANAGEMENT HOLD: no Registration Team member can submit or publish it, even with the full checklist.
        $this->assertTrue($form->isSuspended());
        $this->asUser($this->lead)->putJson("/api/registration/forms/{$form->id}", ['review_criteria' => 'Criteria', 'responsible_department' => 'Registration Team', 'eligibility_notes' => 'Guessed by staff'])->assertOk();
        $this->asUser($this->lead)->postJson("/api/registration/forms/{$form->id}/submit-for-approval", ['review' => $this->fullReview()])->assertStatus(409);
        $this->asUser($this->member)->postJson("/api/registration/forms/{$form->id}/publish", ['review' => $this->fullReview()])->assertStatus(409);
        $this->assertSame('draft', $form->fresh()->status);

        // Only Management lifts the hold; re-seeding never re-applies it after that.
        $this->asUser($this->lead)->postJson("/api/registration/forms/{$form->id}/lift-suspension")->assertStatus(403);
        $this->app['auth']->forgetGuards();
        $this->asUser($this->admin)->postJson("/api/registration/forms/{$form->id}/lift-suspension")->assertOk()->assertJsonPath('data.status', 'draft');
        $this->assertSame('draft', $form->fresh()->status, 'lifting the hold never publishes the form');
        $this->assertSame(0, $form->fresh()->version);
        $this->assertSame(0, \App\Models\RegistrationFormEvent::where('form_id', $form->id)->where('type', 'published')->count());
        $this->artisan('registration:seed-forms', ['--actor' => $this->admin->email])->expectsOutputToContain('exists   ssi-healthcare-support-project (left untouched)')->assertSuccessful();
        $this->artisan('registration:seed-forms', ['--actor' => $this->admin->email, '--fill-empty-drafts' => true])->assertSuccessful();
        $this->assertFalse($form->fresh()->isSuspended(), 're-seeding never reinstates a hold Management lifted');
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/registration-forms/{$form->slug}")->assertNotFound();
    }

    public function test_kids_future_collects_only_the_guardian_and_never_children_identities(): void
    {
        $this->travelTo(Carbon::parse('2026-12-05 10:00', 'Africa/Lagos')->utc());
        $this->seedForms();
        $form = RegistrationForm::where('slug', 'ssi-kids-future-project')->firstOrFail();
        $keys = $form->fields()->pluck('key')->all();
        foreach (['child_name', 'children_names', 'child_first_name', 'date_of_birth', 'child_dob', 'dob', 'birth_certificate', 'school_name'] as $k) { $this->assertNotContains($k, $keys); }
        $this->assertContains('relationship', $keys);
        $this->assertStringStartsWith('Parents and guardians.', $form->eligibility_notes);

        $this->goLive($form, ['visibility_public' => true, 'configuration' => ['investor_rank_required' => false]]);   // configured public here so the public endpoint can be exercised
        $r = $this->apply($form, ['full_name' => 'Grace Guardian', 'email' => 'grace@example.com', 'phone' => '+2348022222222', 'country' => 'Nigeria', 'is_investor' => 'No',
            'relationship' => 'Parent', 'children_count' => 2, 'children_ages' => ['5 – 9'], 'benefits_of_interest' => ['School materials assistance'], 'planned_investment' => 250, 'consent' => true,
            'child_name' => 'Should be dropped', 'date_of_birth' => '2018-01-01'])->assertStatus(201);
        $answers = RegistrationFormSubmission::where('reference', $r->json('reference'))->firstOrFail()->answers;
        $this->assertArrayNotHasKey('child_name', $answers, 'answers outside the published questions are never stored');
        $this->assertArrayNotHasKey('date_of_birth', $answers);
    }

    public function test_the_window_runs_1_to_15_december_lagos_time_and_is_never_extended(): void
    {
        $this->seedForms();
        $form = RegistrationForm::where('slug', 'ssi-education-scholarship-project')->firstOrFail();
        $this->assertSame('2026-11-30T23:00:00+00:00', $form->opens_at->copy()->utc()->toIso8601String());   // 1 Dec 00:00 Lagos
        $this->assertSame('2026-12-15T23:00:00+00:00', $form->closes_at->copy()->utc()->toIso8601String());   // 16 Dec 00:00 Lagos (15th included)
        $this->assertSame('Africa/Lagos', $form->timezone);
        $this->goLive($form);
        $closes = $form->fresh()->closes_at;

        $this->travelTo(Carbon::parse('2026-12-15 23:59', 'Africa/Lagos')->utc());
        $this->assertSame('open', $form->fresh()->availability());
        $this->travelTo(Carbon::parse('2026-12-16 00:00', 'Africa/Lagos')->utc());
        $this->assertSame('closed', $form->fresh()->availability());
        $this->apply($form->fresh(), ['full_name' => 'Late', 'email' => 'late@example.com'])->assertStatus(422)->assertJsonPath('code', 'closed');   // the public endpoint refuses a closed form
        $this->assertTrue($closes->equalTo($form->fresh()->closes_at), 'publishing never moves the closing date');
    }

    public function test_kids_and_business_2027_are_shown_publicly_but_applied_for_by_ranked_investors_on_the_dashboard(): void
    {
        $this->travelTo(Carbon::parse('2026-12-05 10:00', 'Africa/Lagos')->utc());
        $this->seedForms();
        $form = RegistrationForm::where('slug', 'ssi-kids-future-project')->firstOrFail();
        $this->assertFalse((bool) $form->visibility_public);
        $this->assertTrue((bool) $form->visibility_investor);
        $this->assertTrue($form->requirementConfig()['investor_rank_required']);
        $this->assertStringContainsString('ranked SSI investors', $form->eligibility_notes);
        $this->assertStringContainsString('$100 – $6,000', $form->eligibility_notes);
        $this->goLive($form);

        $answers = ['full_name' => 'Grace Guardian', 'email' => 'grace@example.com', 'phone' => '+2348022222222', 'country' => 'Nigeria', 'is_investor' => 'Yes',
            'relationship' => 'Parent', 'children_count' => 1, 'children_ages' => ['10 – 14'], 'benefits_of_interest' => ['Academic rewards'], 'planned_investment' => 300, 'consent' => true];

        // Public: the card, flyer and requirements are visible, the application is not.
        $card = collect($this->getJson('/api/public/registration-forms')->assertOk()->json('data'))->firstWhere('slug', $form->slug);
        $this->assertSame('investor_dashboard', $card['apply_via']);
        $this->assertTrue($card['investor_rank_required']);
        $this->assertNotNull($card['flyer']['url'] ?? null);
        $this->assertSame('/investor/apply/ssi-kids-future-project', $card['investor_apply_path']);
        $this->apply($form, $answers)->assertStatus(404);

        // Investor dashboard: listed, but an investor WITHOUT a rank cannot apply there.
        $this->investor->forceFill(['investor_rank_id' => null])->save();
        $row = collect($this->asUser($this->investor)->getJson('/api/investor-investment/registration-forms')->assertOk()->json('data'))->firstWhere('slug', $form->slug);
        $this->assertFalse($row['investor_eligible']);
        $this->assertTrue($row['requires_rank']);
        $this->post("/api/investor-investment/registration-forms/{$form->slug}/applications", ['answers' => $answers], ['Accept' => 'application/json'])
            ->assertStatus(403)->assertJsonPath('code', 'rank_required');

        // A ranked investor can; the planned amount must respect the flyer range.
        $this->investor->forceFill(['investor_rank_id' => \App\Models\InvestorRank::orderBy('level')->value('id')])->save();
        $this->app['auth']->forgetGuards();
        $this->asUser($this->investor->fresh());
        $this->assertTrue(collect($this->getJson('/api/investor-investment/registration-forms')->json('data'))->firstWhere('slug', $form->slug)['investor_eligible']);
        $this->post("/api/investor-investment/registration-forms/{$form->slug}/applications", ['answers' => ['planned_investment' => 7000] + $answers], ['Accept' => 'application/json'])->assertStatus(422);
        $this->post("/api/investor-investment/registration-forms/{$form->slug}/applications", ['answers' => ['email' => 'ivy-kids@example.com'] + $answers], ['Accept' => 'application/json'])->assertStatus(201);
        $this->assertSame(1, RegistrationFormSubmission::where('channel', 'investor')->where('user_id', $this->investor->id)->count());

        // The rule is a per-form setting: the Registration Team can switch it off without a code change.
        $this->app['auth']->forgetGuards();
        $this->asUser($this->lead)->putJson("/api/registration/forms/{$form->id}", ['configuration' => ['investor_rank_required' => false]])->assertOk();
        $this->assertFalse($form->fresh()->requirementConfig()['investor_rank_required']);
        $this->assertFalse(RegistrationForm::where('slug', 'ssi-family-benefits-project')->firstOrFail()->requirementConfig()['investor_rank_required']);
    }

    public function test_kids_and_business_close_after_10_december_lagos_time(): void
    {
        $this->seedForms();
        foreach (['ssi-kids-future-project', 'ssi-business-benefits-project'] as $slug) {
            $f = RegistrationForm::where('slug', $slug)->firstOrFail();
            $this->assertSame('2026-12-10T23:00:00+00:00', $f->closes_at->copy()->utc()->toIso8601String(), "$slug closes 11 Dec 00:00 Lagos");
            $this->assertSame('2026-12-10', $f->window_end_date->format('Y-m-d'));
        }
        $form = RegistrationForm::where('slug', 'ssi-business-benefits-project')->firstOrFail();
        $this->goLive($form);
        $this->travelTo(Carbon::parse('2026-12-10 23:59', 'Africa/Lagos')->utc());
        $this->assertSame('open', $form->fresh()->availability());
        $this->travelTo(Carbon::parse('2026-12-11 00:00', 'Africa/Lagos')->utc());
        $this->assertSame('closed', $form->fresh()->availability());
    }

    public function test_the_status_report_is_read_only_and_names_every_blocker(): void
    {
        $this->seedForms();
        $before = RegistrationForm::orderBy('id')->get(['id', 'status', 'updated_at'])->toArray();
        $this->artisan('registration:forms-status')
            ->expectsOutputToContain('Africa/Lagos')
            ->expectsOutputToContain('ssi-healthcare-support-project')
            ->expectsOutputToContain('the Registration Team completes the review checklist and clicks "Publish".')
            ->assertSuccessful();
        $this->artisan('registration:forms-status', ['--json' => true])->assertSuccessful();
        $this->assertSame($before, RegistrationForm::orderBy('id')->get(['id', 'status', 'updated_at'])->toArray());
    }

    /** The seeded defaults, read back exactly as `registration:forms-status --json` reports them (the report quotes these). */
    public function test_the_seeded_form_settings_match_the_report(): void
    {
        $this->seedForms();
        \Illuminate\Support\Facades\Artisan::call('registration:forms-status', ['--json' => true]);
        $rows = collect(json_decode(\Illuminate\Support\Facades\Artisan::output(), true)['forms'])->keyBy('slug');

        $expect = [
            'ssi-public-profile-recruitment'    => ['public', 'none', '—', '—'],
            'ssi-kids-future-project'           => ['investor', 'active rank, any level', '2026-12-01 00:00 (Africa/Lagos)', '2026-12-11 00:00 (Africa/Lagos)'],
            'ssi-business-benefits-project'     => ['investor', 'active rank, any level', '2026-12-01 00:00 (Africa/Lagos)', '2026-12-11 00:00 (Africa/Lagos)'],
            'ssi-family-benefits-project'       => ['public investor', 'none', '2026-12-01 00:00 (Africa/Lagos)', '2026-12-16 00:00 (Africa/Lagos)'],
            'ssi-education-scholarship-project' => ['public', 'none', '2026-12-01 00:00 (Africa/Lagos)', '2026-12-16 00:00 (Africa/Lagos)'],
            'ssi-healthcare-support-project'    => ['public', 'none', '2026-12-01 00:00 (Africa/Lagos)', '2026-12-16 00:00 (Africa/Lagos)'],
        ];
        $this->assertEqualsCanonicalizing(array_keys($expect), $rows->keys()->all());
        foreach ($expect as $slug => [$audience, $rank, $opens, $closes]) {
            $r = $rows[$slug];
            $this->assertSame('draft', $r['status'], $slug);
            $held = $slug === 'ssi-healthcare-support-project';
            $this->assertSame($held ? 'not listed (suspended by Management)' : 'not listed (not published)', $r['applicants_see'], $slug);
            $this->assertSame($audience, $r['audience'], "$slug audience");
            $this->assertSame($rank, $r['rank_rule'], "$slug rank rule");
            $this->assertSame($opens, $r['opens'], "$slug opens");
            $this->assertSame($closes, $r['closes'], "$slug closes");
            $this->assertSame('manual', $r['assignment_rule'], $slug);
            $this->assertSame('not recorded', $r['team_review'], "$slug needs the seven-item checklist");
            $this->assertSame($held, $r['suspended'], "$slug: only Healthcare is on Management hold");
            $this->assertTrue($r['listed_publicly'], "$slug: the card is shown on the public website once published (visibility is separate from eligibility)");
        }
        // Healthcare is held: it cannot be published while "who can apply" is undecided.
        $this->assertNotEmpty($rows['ssi-healthcare-support-project']['blockers']);
    }
}
