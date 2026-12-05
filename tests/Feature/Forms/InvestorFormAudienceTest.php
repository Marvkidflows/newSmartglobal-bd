<?php
// LOCATION: tests/Feature/Forms/InvestorFormAudienceTest.php   (NEW)   WRITTEN, NOT EXECUTED (no PHP runtime in the build environment).
// Visibility: public website / investor dashboard / both. An investor application is still only an application record.

namespace Tests\Feature\Forms;

use App\Models\RegistrationFormSubmission;
use App\Models\User;

class InvestorFormAudienceTest extends FormsTestCase
{
    private const BASE = '/api/investor-investment';

    public function test_forms_follow_their_visibility_setting(): void
    {
        $this->publishedForm(['slug' => 'public-only', 'visibility_public' => true, 'visibility_investor' => false]);
        $this->publishedForm(['slug' => 'investor-only', 'visibility_public' => false, 'visibility_investor' => true]);
        $this->publishedForm(['slug' => 'both', 'visibility_public' => true, 'visibility_investor' => true]);

        $public = array_column($this->getJson('/api/public/registration-forms')->json('data'), 'slug');
        $investor = array_column($this->asUser($this->investor)->getJson(self::BASE . '/registration-forms')->json('data'), 'slug');

        $this->assertEqualsCanonicalizing(['public-only', 'investor-only', 'both'], $public);   // investor-only is shown, marked "apply via Investor Dashboard"
        $cards = collect($this->getJson('/api/public/registration-forms')->json('data'))->keyBy('slug');
        $this->assertSame('investor_dashboard', $cards['investor-only']['apply_via']);
        $this->assertSame('public', $cards['both']['apply_via']);
        $this->assertEqualsCanonicalizing(['investor-only', 'both'], $investor);
    }

    public function test_only_signed_in_investors_reach_the_investor_endpoints(): void
    {
        $this->getJson(self::BASE . '/registration-forms')->assertStatus(401);
        foreach (['member', 'lead', 'financial'] as $who) {
            $this->asUser($this->{$who})->getJson(self::BASE . '/registration-forms')->assertStatus(403);
        }
    }

    public function test_an_investor_applies_and_the_application_is_linked_but_changes_nothing_about_the_investor(): void
    {
        $f = $this->publishedForm(['slug' => 'inv', 'visibility_public' => false, 'visibility_investor' => true]);
        $snapshot = fn () => User::find($this->investor->id)->only(['role', 'status', 'kyc_status', 'balance', 'registration_stage', 'registration_completed', 'password']);
        $before = $snapshot();

        $r = $this->asUser($this->investor)->post(self::BASE . '/registration-forms/inv/applications', ['answers' => $this->validAnswers()], ['Accept' => 'application/json'])->assertStatus(201);

        $s = RegistrationFormSubmission::where('reference', $r->json('reference'))->firstOrFail();
        $this->assertSame(['investor', $this->investor->id, 'submitted'], [$s->channel, $s->user_id, $s->status]);
        $this->assertSame($before, $snapshot());
    }

    public function test_an_investor_only_form_is_invisible_and_unsubmittable_on_the_public_side_and_vice_versa(): void
    {
        $this->publishedForm(['slug' => 'inv', 'visibility_public' => false, 'visibility_investor' => true]);
        $this->publishedForm(['slug' => 'pub', 'visibility_public' => true, 'visibility_investor' => false]);

        $this->assertArrayNotHasKey('fields', $this->getJson('/api/public/registration-forms/inv')->assertOk()->json('data'));
        $this->post('/api/public/registration-forms/inv/applications', ['answers' => $this->validAnswers()], ['Accept' => 'application/json'])->assertStatus(404);
        $this->asUser($this->investor)->getJson(self::BASE . '/registration-forms/pub')->assertStatus(404);
        $this->asUser($this->investor)->post(self::BASE . '/registration-forms/pub/applications', ['answers' => $this->validAnswers()], ['Accept' => 'application/json'])->assertStatus(404);
    }

    public function test_availability_windows_apply_to_investor_applications_too(): void
    {
        $this->publishedForm(['slug' => 'closed', 'visibility_investor' => true, 'closes_at' => now()->subMinute()]);

        $this->asUser($this->investor)->post(self::BASE . '/registration-forms/closed/applications', ['answers' => $this->validAnswers()], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('code', 'closed');
    }

    public function test_an_investor_sees_and_answers_only_their_own_applications(): void
    {
        $f = $this->publishedForm(['slug' => 'inv', 'visibility_investor' => true]);
        $other = User::factory()->create(['role' => 'investor', 'status' => 'active', 'registration_completed' => true, 'registration_stage' => 4, 'kyc_status' => 'approved', 'kyc_verified' => true]);
        $mine = $this->asUser($this->investor)->post(self::BASE . '/registration-forms/inv/applications', ['answers' => $this->validAnswers()], ['Accept' => 'application/json'])->json('reference');
        $theirs = $this->asUser($other)->post(self::BASE . '/registration-forms/inv/applications', ['answers' => $this->validAnswers()], ['Accept' => 'application/json'])->json('reference');
        $publicOne = $this->submitApplication($f, $this->validAnswers(['email' => $this->investor->email]))['reference'];

        $list = array_column($this->asUser($this->investor)->getJson(self::BASE . '/form-applications')->json('data'), 'reference');
        $this->assertSame([$mine], $list, 'neither another investor\'s nor a public application with the same email appears');

        $this->asUser($this->investor)->getJson(self::BASE . "/form-applications/$mine")->assertOk()->assertJsonPath('data.reference', $mine);
        $this->asUser($this->investor)->getJson(self::BASE . "/form-applications/$theirs")->assertStatus(404);
        $this->asUser($this->investor)->getJson(self::BASE . "/form-applications/$publicOne")->assertStatus(404);
        $this->asUser($this->investor)->postJson(self::BASE . "/form-applications/$theirs/reply", ['message' => 'hi'])->assertStatus(404);
    }

    public function test_an_investor_can_reply_to_an_information_request_on_their_own_application(): void
    {
        $this->publishedForm(['slug' => 'inv', 'visibility_investor' => true]);
        $ref = $this->asUser($this->investor)->post(self::BASE . '/registration-forms/inv/applications', ['answers' => $this->validAnswers()], ['Accept' => 'application/json'])->json('reference');
        $s = RegistrationFormSubmission::where('reference', $ref)->first();
        $this->asUser($this->lead)->postJson("/api/registration/form-applications/{$s->id}/request-info", ['message' => 'More please'])->assertOk();

        $this->asUser($this->investor)->postJson(self::BASE . "/form-applications/$ref/reply", ['message' => 'Here it is'])->assertOk()->assertJsonPath('data.status', 'under_review');
    }

    public function test_investor_applications_stay_inside_the_application_workspace_not_investor_registration(): void
    {
        $this->publishedForm(['slug' => 'inv', 'visibility_investor' => true]);
        $this->asUser($this->investor)->post(self::BASE . '/registration-forms/inv/applications', ['answers' => $this->validAnswers()], ['Accept' => 'application/json'])->assertStatus(201);

        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('registration_applications')->count());
        $this->asUser($this->lead)->getJson('/api/registration/form-applications')->assertJsonPath('meta.total', 1);
    }

    /** Dec 2026 verification against SSI's ranking system: holding investor_rank_id is not enough. */
    public function test_rank_rule_requires_an_active_rank_and_respects_a_minimum_rank(): void
    {
        $f = $this->publishedForm(['slug' => 'ranked', 'visibility_public' => false, 'visibility_investor' => true]);
        $f->update(['configuration' => ['investor_rank_required' => true]]);
        $bronze = \App\Models\InvestorRank::where('level', 1)->value('id');
        $gold   = \App\Models\InvestorRank::where('level', 3)->value('id');
        $send = fn (string $email) => $this->post(self::BASE . '/registration-forms/ranked/applications', ['answers' => $this->validAnswers(['email' => $email])], ['Accept' => 'application/json']);
        $as = function (array $state) { $this->investor->forceFill($state)->save(); $this->app['auth']->forgetGuards(); $this->asUser($this->investor->fresh()); };

        $as(['investor_rank_id' => null, 'rank_status' => 'active']);
        $send('a@example.test')->assertStatus(403)->assertJsonPath('code', 'rank_required');

        // A suspended or revoked rank keeps investor_rank_id in the database, but it does NOT qualify.
        foreach (['suspended', 'revoked'] as $state) {
            $as(['investor_rank_id' => $bronze, 'rank_status' => $state]);
            $row = collect($this->getJson(self::BASE . '/registration-forms')->json('data'))->firstWhere('slug', 'ranked');
            $this->assertFalse($row['investor_eligible'], "$state rank must not qualify");
            $send("$state@example.test")->assertStatus(403);
        }

        // Any ACTIVE rank qualifies by default.
        $as(['investor_rank_id' => $bronze, 'rank_status' => 'active']);
        $send('bronze@example.test')->assertStatus(201);

        // A form may set a minimum rank (e.g. Gold, level 3).
        $f->update(['configuration' => ['investor_rank_required' => true, 'minimum_rank_level' => 3]]);
        $as(['investor_rank_id' => $bronze, 'rank_status' => 'active']);
        $this->assertStringContainsString('Gold or above', collect($this->getJson(self::BASE . '/registration-forms')->json('data'))->firstWhere('slug', 'ranked')['ineligible_reason']);
        $send('bronze2@example.test')->assertStatus(403);
        $as(['investor_rank_id' => $gold, 'rank_status' => 'active']);
        $send('gold@example.test')->assertStatus(201);

        $this->assertSame(0, \App\Models\RegistrationFormSubmission::where('applicant_email', 'like', '%suspended%')->orWhere('applicant_email', 'like', '%revoked%')->count());
    }
}
