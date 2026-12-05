<?php
// LOCATION: tests/Feature/Forms/FormConfigurationTest.php   (Dec 2026 — per-form requirements configured by the Registration Team)
// Each form keeps its own requirements: who is not eligible, documents, review/scoring criteria, approval/rejection requirements, correction
// procedure, assignment rule and notification settings. Nothing is hard-coded per programme; Management can inspect everything.

namespace Tests\Feature\Forms;

use App\Models\RegistrationFormSubmission;
use App\Notifications\RegistrationAlertNotification;
use Illuminate\Support\Facades\Notification;

class FormConfigurationTest extends FormsTestCase
{
    public function test_the_registration_team_configures_each_form_independently_and_management_can_inspect_it(): void
    {
        $a = $this->makeForm(['slug' => 'form-a']);
        $b = $this->makeForm(['slug' => 'form-b']);

        $this->asUser($this->member)->putJson("/api/registration/forms/{$a->id}", ['configuration' => [
            'not_eligible' => 'Current SSI staff.', 'supporting_documents' => 'Proof of address (PDF).', 'required_information' => 'Name, email, phone.',
            'approval_requirements' => 'All documents verified.', 'rejection_requirements' => 'Outside the target audience.',
            'correction_procedure' => 'We request information once; the applicant replies within 7 days.',
            'scoring' => [['criterion' => 'Need', 'max_points' => 10], ['criterion' => 'Completeness', 'max_points' => 5], ['criterion' => '', 'max_points' => 3]],
            'notifications' => ['notify_team_on_submission' => false], 'unknown_key' => 'dropped',
        ]])->assertOk();

        $this->app['auth']->forgetGuards();
        $cfg = $this->asUser($this->admin)->getJson("/api/registration/forms/{$a->id}")->assertOk()->json('data.configuration');
        $this->assertSame('Current SSI staff.', $cfg['not_eligible']);
        $this->assertCount(2, $cfg['scoring']);
        $this->assertFalse($cfg['notifications']['notify_team_on_submission']);
        $this->assertTrue($cfg['notifications']['notify_assignee'], 'unspecified settings keep their defaults');
        $this->assertArrayNotHasKey('unknown_key', $cfg);
        $this->assertNull($this->asUser($this->admin)->getJson("/api/registration/forms/{$b->id}")->json('data.configuration.not_eligible'), 'forms are independent');

        // Validation.
        $this->asUser($this->member)->putJson("/api/registration/forms/{$a->id}", ['configuration' => ['scoring' => [['criterion' => 'X', 'max_points' => 500]]]])->assertStatus(422);
        $this->asUser($this->member)->putJson("/api/registration/forms/{$a->id}", ['configuration' => ['assignment_rule' => 'random']])->assertStatus(422);
        $this->asUser($this->member)->putJson("/api/registration/forms/{$a->id}", ['configuration' => ['assignment_rule' => 'specific', 'assign_to_user_id' => $this->investor->id]])->assertStatus(422);

        // Public requirements are shown publicly; staff-only ones are not.
        $this->app['auth']->forgetGuards();
        $a->update(['status' => 'published', 'version' => 1]);
        $pub = $this->getJson('/api/public/registration-forms/form-a')->assertOk()->json('data');
        $this->assertSame('Current SSI staff.', $pub['not_eligible']);
        $this->assertSame('Proof of address (PDF).', $pub['supporting_documents']);
        $this->assertArrayNotHasKey('approval_requirements', $pub);
        $this->assertArrayNotHasKey('scoring', $pub);
        $this->assertArrayNotHasKey('configuration', $pub);
    }

    public function test_assignment_rules_and_notification_settings_apply_to_new_applications(): void
    {
        Notification::fake();
        $f = $this->publishedForm(['slug' => 'auto']);
        $f->update(['configuration' => ['assignment_rule' => 'specific', 'assign_to_user_id' => $this->member->id, 'notifications' => ['notify_team_on_submission' => false]]]);

        $ref = $this->apply($f, $this->validAnswers())->assertCreated()->json('reference');
        $s = RegistrationFormSubmission::where('reference', $ref)->firstOrFail();
        $this->assertSame($this->member->id, $s->assigned_to);
        $this->assertSame('system', $s->events()->where('type', 'assigned')->value('actor_type'));
        Notification::assertSentTo($this->member, RegistrationAlertNotification::class);      // the assignee is told
        Notification::assertNotSentTo($this->lead, RegistrationAlertNotification::class);     // the team-wide alert is switched off for this form

        // Round robin shares work across the active Registration Team.
        $g = $this->publishedForm(['slug' => 'rr']);
        $g->update(['configuration' => ['assignment_rule' => 'round_robin']]);
        $assigned = [];
        foreach (['one@example.test', 'two@example.test'] as $email) {
            $r = $this->apply($g, $this->validAnswers(['email' => $email]))->assertCreated()->json('reference');
            $assigned[] = RegistrationFormSubmission::where('reference', $r)->value('assigned_to');
        }
        $this->assertEqualsCanonicalizing([$this->member->id, $this->lead->id], $assigned);
    }

    public function test_a_live_form_can_have_its_period_extended_or_closed_by_the_team_and_every_change_is_audited(): void
    {
        $f = $this->publishedForm(['closes_at' => now()->addDays(2)]);
        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}", ['closes_at' => now()->addDays(9)->format('Y-m-d H:i:s')])->assertOk();
        $this->asUser($this->member)->postJson("/api/registration/forms/{$f->id}/enabled", ['enabled' => false, 'reason' => 'Closing early'])->assertOk();
        $this->assertSame('unavailable', $f->fresh()->availability());

        $types = collect($this->asUser($this->admin)->getJson("/api/registration/forms/{$f->id}/events")->json('data'));
        $this->assertNotNull($types->firstWhere('type', 'settings_updated'));
        $this->assertSame('registration_member', $types->firstWhere('type', 'disabled')['actor_role']);
    }

    /**
     * Management (3 Dec 2026): public VISIBILITY and application ELIGIBILITY are separate. A "Ranked SSI investors only" form stays on the public
     * website (card, flyer, description, requirements) but never accepts a public application — even if "the public can apply" is still ticked
     * (as on forms seeded before this release) — and the backend checks the investor's active rank before accepting.
     */
    public function test_ranked_only_forms_stay_publicly_visible_but_never_take_public_applications(): void
    {
        $f = $this->publishedForm(['slug' => 'kids-like', 'visibility_public' => true, 'visibility_investor' => true]);
        $f->update(['configuration' => ['investor_rank_required' => true, 'supporting_documents' => 'Investor ID.']]);

        $card = collect($this->getJson('/api/public/registration-forms')->assertOk()->json('data'))->firstWhere('slug', 'kids-like');
        $this->assertNotNull($card, 'the card stays on the public website');
        $this->assertSame('investor_dashboard', $card['apply_via']);
        $this->assertSame('Investor ID.', $card['supporting_documents']);
        $page = $this->getJson('/api/public/registration-forms/kids-like')->assertOk()->json('data');
        $this->assertArrayNotHasKey('fields', $page, 'no public questions are served');
        $this->apply($f, $this->validAnswers())->assertNotFound();
        $this->assertSame(0, RegistrationFormSubmission::count());

        // Logged-in investors: an unranked one is refused by the backend; one with an active rank is accepted.
        $this->investor->forceFill(['investor_rank_id' => null])->save();
        $this->asUser($this->investor->fresh())->post('/api/investor-investment/registration-forms/kids-like/applications', ['answers' => $this->validAnswers()], ['Accept' => 'application/json'])
            ->assertStatus(403)->assertJsonPath('code', 'rank_required');
        $this->investor->forceFill(['investor_rank_id' => \App\Models\InvestorRank::where('level', 1)->value('id'), 'rank_status' => 'active'])->save();
        $this->app['auth']->forgetGuards();
        $this->asUser($this->investor->fresh())->post('/api/investor-investment/registration-forms/kids-like/applications', ['answers' => $this->validAnswers()], ['Accept' => 'application/json'])
            ->assertCreated();
        $this->assertSame(['investor'], RegistrationFormSubmission::pluck('channel')->all());

        // Hiding the card is its own setting: the investor dashboard still offers the form.
        $f->update(['configuration' => ['investor_rank_required' => true, 'public_listing' => false]]);
        $this->app['auth']->forgetGuards();
        $this->assertNull(collect($this->getJson('/api/public/registration-forms')->json('data'))->firstWhere('slug', 'kids-like'));
        $this->getJson('/api/public/registration-forms/kids-like')->assertNotFound();
        $this->assertNotNull(collect($this->asUser($this->investor->fresh())->getJson('/api/investor-investment/registration-forms')->json('data'))->firstWhere('slug', 'kids-like'));

        // A public form (Family Benefits style) is unaffected: listed and accepts public applications.
        $this->app['auth']->forgetGuards();
        $fam = $this->publishedForm(['slug' => 'family-like', 'visibility_public' => true, 'visibility_investor' => true]);
        $this->assertSame('public', collect($this->getJson('/api/public/registration-forms')->json('data'))->firstWhere('slug', 'family-like')['apply_via']);
        $this->apply($fam, $this->validAnswers(['email' => 'fam@example.test']))->assertCreated();
    }

    public function test_a_ranked_only_form_must_accept_investor_dashboard_applications_before_it_can_publish(): void
    {
        // A programme form: the Public Profile / Recruitment form is locked to public applicants (Dec 2026), so it cannot take investor applications.
        $f = $this->makeForm(['category' => 'programme', 'visibility_public' => true, 'visibility_investor' => false]);
        $f->update(['configuration' => ['investor_rank_required' => true]]);
        $this->asUser($this->member)->postJson("/api/registration/forms/{$f->id}/publish")->assertStatus(422);
        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}", ['visibility_investor' => true])->assertOk();
        $this->asUser($this->member)->postJson("/api/registration/forms/{$f->id}/publish")->assertOk();
    }

    /** Kids / Business forms seeded BEFORE this release (public + investor ticked, rank setting never saved) are safe without any edit. */
    public function test_kids_and_business_seeded_before_this_release_are_ranked_only_and_still_listed(): void
    {
        $kids = $this->publishedForm(['slug' => 'ssi-kids-future-project', 'visibility_public' => true, 'visibility_investor' => true]);
        $this->assertNull($kids->configuration);
        $card = collect($this->getJson('/api/public/registration-forms')->json('data'))->firstWhere('slug', 'ssi-kids-future-project');
        $this->assertSame('investor_dashboard', $card['apply_via']);
        $this->assertTrue($card['listed_publicly']);
        $this->apply($kids, $this->validAnswers())->assertNotFound();
        \Illuminate\Support\Facades\Artisan::call('registration:forms-status', ['--json' => true]);
        $row = collect(json_decode(\Illuminate\Support\Facades\Artisan::output(), true)['forms'])->firstWhere('slug', 'ssi-kids-future-project');
        $this->assertSame('investor', $row['audience']);
        $this->assertSame('active rank, any level', $row['rank_rule']);
    }
}
