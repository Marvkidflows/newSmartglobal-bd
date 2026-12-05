<?php
// Who can apply (Management, 4 Dec 2026): four audiences chosen by Registration Officers / Leads; KYC required for every investor application;
// rank rule only for "ranked investors only"; changes apply to future submissions and are audited; Recruitment stays public.

namespace Tests\Feature\Forms;

use App\Models\InvestorRank;
use App\Models\RegistrationForm;
use App\Models\RegistrationFormEvent;
use App\Models\RegistrationFormSubmission;
use App\Models\User;

class FormAudienceEligibilityTest extends FormsTestCase
{
    private const INV = '/api/investor-investment/registration-forms/';

    private function programmeForm(array $over = []): RegistrationForm
    {
        return $this->publishedForm($over + ['slug' => 'prog', 'category' => 'programme', 'title' => 'SSI Family Benefits Project', 'programme_name' => 'SSI Family Benefits Project']);
    }

    private function investorApply(User $u, string $slug = 'prog')
    {
        $this->app['auth']->forgetGuards();
        return $this->asUser($u->fresh())->post(self::INV . $slug . '/applications', ['answers' => $this->validAnswers()], ['Accept' => 'application/json']);
    }

    private function setAudience(User $who, RegistrationForm $f, string $audience, array $extra = [])
    {
        $this->app['auth']->forgetGuards();
        return $this->asUser($who)->putJson("/api/registration/forms/{$f->id}", ['audience' => $audience] + $extra);
    }

    public function test_officers_and_leads_set_each_of_the_four_audiences_and_every_change_is_audited(): void
    {
        $f = $this->programmeForm();
        $expect = [
            'ranked_investors'     => [false, true, true],
            'investors'            => [false, true, false],
            'public'               => [true, false, false],
            'investors_and_public' => [true, true, false],
        ];
        $who = [$this->member, $this->lead, $this->member, $this->lead];
        $i = 0;
        foreach ($expect as $audience => [$pub, $inv, $rank]) {
            $this->setAudience($who[$i++], $f, $audience)->assertOk()->assertJsonPath('data.audience', $audience);
            $f->refresh();
            $this->assertSame([$pub, $inv, $rank], [(bool) $f->visibility_public, (bool) $f->visibility_investor, $f->requirementConfig()['investor_rank_required']], $audience);
        }

        $events = RegistrationFormEvent::where('form_id', $f->id)->where('type', 'eligibility_changed')->orderBy('id')->get();
        $this->assertCount(4, $events, 'one audit entry per change (the form started as public, so the first change is public -> ranked)');
        $this->assertSame('public', $events[0]->meta['previous']['audience']);
        $this->assertSame('ranked_investors', $events[0]->meta['new']['audience']);
        $this->assertSame($this->member->id, $events[0]->actor_id);
        $this->assertNotNull($events[0]->created_at);

        $this->setAudience($this->member, $f, 'everyone')->assertStatus(422)->assertJsonValidationErrors('audience');
        $this->setAudience($this->financial, $f, 'public')->assertStatus(403);
    }

    public function test_every_investor_application_needs_an_active_account_and_approved_kyc(): void
    {
        $this->programmeForm(['visibility_public' => false, 'visibility_investor' => true]);   // all eligible investors (no rank)

        foreach ([['pending', false], ['approved', false], ['rejected', true], ['not_submitted', false]] as [$status, $verified]) {
            $this->investor->forceFill(['kyc_status' => $status, 'kyc_verified' => $verified])->save();
            $this->investorApply($this->investor)->assertStatus(403)->assertJsonPath('code', 'kyc_required');
        }
        $card = collect($this->asUser($this->investor->fresh())->getJson(rtrim(self::INV, '/'))->json('data'))->firstWhere('slug', 'prog');
        $this->assertFalse($card['investor_eligible']);
        $this->assertSame('kyc_required', $card['ineligible_code']);

        $this->investor->forceFill(['kyc_status' => 'approved', 'kyc_verified' => true, 'investor_rank_id' => null])->save();
        $this->investorApply($this->investor)->assertCreated();   // no rank needed for "all eligible investors"

        $this->investor->forceFill(['status' => 'suspended'])->save();
        $this->assertSame('account_inactive', $this->programmeForm(['slug' => 'prog2', 'visibility_public' => false, 'visibility_investor' => true])
            ->investorEligibility($this->investor->fresh())['ineligible_code']);
    }

    public function test_ranked_only_needs_kyc_and_an_active_rank_at_or_above_the_minimum(): void
    {
        $f = $this->programmeForm(['visibility_public' => false, 'visibility_investor' => true]);
        $this->setAudience($this->member, $f, 'ranked_investors', ['configuration' => ['minimum_rank_level' => 3]])->assertOk();
        $lvl = fn (int $l) => InvestorRank::where('level', $l)->value('id');

        $this->investor->forceFill(['investor_rank_id' => $lvl(4), 'rank_status' => 'active', 'kyc_status' => 'pending', 'kyc_verified' => false])->save();
        $this->investorApply($this->investor)->assertStatus(403)->assertJsonPath('code', 'kyc_required');

        $this->investor->forceFill(['kyc_status' => 'approved', 'kyc_verified' => true, 'investor_rank_id' => null])->save();
        $this->investorApply($this->investor)->assertStatus(403)->assertJsonPath('code', 'rank_required');
        foreach (['suspended', 'revoked'] as $state) {
            $this->investor->forceFill(['investor_rank_id' => $lvl(4), 'rank_status' => $state])->save();
            $this->investorApply($this->investor)->assertStatus(403)->assertJsonPath('code', 'rank_required');
        }
        $this->investor->forceFill(['investor_rank_id' => $lvl(2), 'rank_status' => 'active'])->save();
        $this->investorApply($this->investor)->assertStatus(403)->assertJsonPath('code', 'rank_required');

        $this->investor->forceFill(['investor_rank_id' => $lvl(3), 'rank_status' => 'active'])->save();
        $this->investorApply($this->investor)->assertCreated();
    }

    public function test_public_applicants_need_no_account_and_investor_only_audiences_refuse_them(): void
    {
        $f = $this->programmeForm(['visibility_public' => true, 'visibility_investor' => false]);
        $this->apply($f, $this->validAnswers())->assertCreated();
        $this->asUser($this->investor)->getJson(self::INV . 'prog')->assertNotFound();   // public-only: not offered in the Investor Portal

        foreach (['investors', 'ranked_investors'] as $a) {
            $this->setAudience($this->lead, $f, $a)->assertOk();
            $this->app['auth']->forgetGuards();
            $this->apply($f->fresh(), $this->validAnswers(['email' => "new-$a@example.test"]))->assertNotFound();
        }
        $this->setAudience($this->lead, $f, 'investors_and_public')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->apply($f->fresh(), $this->validAnswers(['email' => 'both@example.test']))->assertCreated();
        $this->investorApply($this->investor)->assertCreated();
    }

    public function test_changing_the_audience_never_touches_existing_applications(): void
    {
        $f = $this->programmeForm(['visibility_public' => true, 'visibility_investor' => false]);
        $ref = $this->submitApplication($f)['reference'];
        $before = RegistrationFormSubmission::where('reference', $ref)->firstOrFail();
        $this->assertSame('public', $before->eligibility_snapshot['audience']);
        $this->assertSame('public', $before->eligibility_snapshot['channel']);
        $this->assertFalse($before->eligibility_snapshot['kyc_required']);

        $this->setAudience($this->member, $f, 'ranked_investors')->assertOk();

        $after = RegistrationFormSubmission::where('reference', $ref)->firstOrFail();
        $this->assertSame([$before->status, 'public', null, $before->eligibility_snapshot], [$after->status, $after->channel, $after->user_id, $after->eligibility_snapshot],
            'not deleted, not converted, original channel and original rules kept');
        $this->app['auth']->forgetGuards();
        $this->asUser($this->lead)->getJson("/api/registration/form-applications/{$after->id}")->assertOk()
            ->assertJsonPath('data.eligibility_snapshot.audience', 'public')->assertJsonPath('data.access_path', 'programme_applicant_portal');
    }

    public function test_investor_applications_record_kyc_and_channel_in_their_snapshot(): void
    {
        $this->programmeForm(['visibility_public' => true, 'visibility_investor' => true]);
        $ref = $this->investorApply($this->investor)->assertCreated()->json('reference');
        $s = RegistrationFormSubmission::where('reference', $ref)->firstOrFail();
        $this->assertSame(['investors_and_public', 'investor', true], [$s->eligibility_snapshot['audience'], $s->eligibility_snapshot['channel'], $s->eligibility_snapshot['kyc_required']]);
    }

    public function test_the_public_profile_recruitment_form_always_stays_public(): void
    {
        $f = $this->publishedForm(['slug' => 'recruit', 'category' => 'recruitment']);
        foreach (['investors', 'ranked_investors', 'investors_and_public'] as $a) {
            $this->setAudience($this->lead, $f, $a)->assertStatus(422)->assertJsonValidationErrors('audience');
        }
        $this->setAudience($this->lead, $f, 'public')->assertOk();
        $this->assertSame([true, false], [(bool) $f->fresh()->visibility_public, (bool) $f->fresh()->visibility_investor]);
        $this->asUser($this->lead)->getJson("/api/registration/forms/{$f->id}")->assertJsonPath('data.audience_locked', true);
    }

    public function test_showing_the_flyer_publicly_stays_separate_from_who_can_apply(): void
    {
        $f = $this->programmeForm(['visibility_public' => false, 'visibility_investor' => true]);
        $this->setAudience($this->member, $f, 'ranked_investors', ['configuration' => ['public_listing' => true]])->assertOk();
        $this->app['auth']->forgetGuards();
        $card = collect($this->getJson('/api/public/registration-forms')->json('data'))->firstWhere('slug', 'prog');
        $this->assertNotNull($card, 'listed on the website');
        $this->assertSame('investor_dashboard', $card['apply_via'], 'but the public cannot apply');

        $this->setAudience($this->member, $f, 'ranked_investors', ['configuration' => ['public_listing' => false]])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->assertNull(collect($this->getJson('/api/public/registration-forms')->json('data'))->firstWhere('slug', 'prog'));
        $this->assertTrue(RegistrationFormEvent::where('form_id', $f->id)->where('type', 'eligibility_changed')
            ->get()->contains(fn ($e) => $e->meta['previous']['public_listing'] === true && $e->meta['new']['public_listing'] === false));
    }
}
