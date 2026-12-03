<?php
// LOCATION: tests/Feature/Forms/FormPublicAccessTest.php   (NEW)   WRITTEN, NOT EXECUTED (no PHP runtime in the build environment).
// Public listing, direct URLs, availability windows (published / unpublished / disabled / expired), abuse protection.

namespace Tests\Feature\Forms;

use App\Models\RegistrationFormSubmission;
use Illuminate\Support\Carbon;

class FormPublicAccessTest extends FormsTestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_landing_list_shows_only_published_enabled_public_forms_that_are_open_or_opening_soon(): void
    {
        $open   = $this->publishedForm(['title' => 'Open now', 'slug' => 'open-now']);
        $soon   = $this->publishedForm(['title' => 'Soon', 'slug' => 'soon', 'opens_at' => now()->addDays(2)]);
        $this->publishedForm(['title' => 'Closed', 'slug' => 'closed', 'closes_at' => now()->subMinute()]);
        $this->makeForm(['slug' => 'draft-one']);
        $this->makeForm(['slug' => 'pending-one', 'status' => 'pending_approval']);
        $this->makeForm(['slug' => 'unpub-one', 'status' => 'unpublished', 'version' => 1]);
        $this->publishedForm(['slug' => 'off-one', 'enabled' => false]);
        $this->publishedForm(['slug' => 'investors-only', 'visibility_public' => false, 'visibility_investor' => true]);

        $r = $this->getJson('/api/public/registration-forms')->assertOk();

        // Investor-dashboard-only forms are SHOWN to visitors (flyer, benefits, requirements) but marked as applied for via the Investor Dashboard.
        $this->assertEqualsCanonicalizing(['open-now', 'soon', 'investors-only'], array_column($r->json('data'), 'slug'));
        $this->assertSame('investor_dashboard', collect($r->json('data'))->firstWhere('slug', 'investors-only')['apply_via']);
        $this->assertSame('public', collect($r->json('data'))->firstWhere('slug', 'open-now')['apply_via']);
        $this->assertSame('open', collect($r->json('data'))->firstWhere('slug', 'open-now')['availability']);
        $this->assertSame('opens_soon', collect($r->json('data'))->firstWhere('slug', 'soon')['availability']);
        $this->assertNotSame('soon', $r->json('data.0.slug'), 'open forms are listed before forms that are only opening soon');
    }

    public function test_expired_forms_can_be_listed_when_management_chooses(): void
    {
        config(['forms.list_closed' => true]);
        $this->publishedForm(['slug' => 'closed', 'closes_at' => now()->subMinute()]);

        $this->assertSame(['closed'], array_column($this->getJson('/api/public/registration-forms')->json('data'), 'slug'));
    }

    public function test_a_card_carries_what_the_landing_page_needs_and_nothing_staff_only(): void
    {
        $this->publishedForm(['slug' => 'card', 'title' => 'Card', 'programme_name' => 'Alpha', 'category' => 'programme', 'opens_at' => now()->subDay(), 'closes_at' => now()->addDay(), 'instructions' => 'Read first']);

        $card = $this->getJson('/api/public/registration-forms')->json('data.0');

        foreach (['slug', 'title', 'description', 'programme_name', 'category_label', 'opens_at', 'closes_at', 'availability', 'flyer', 'banner', 'instructions'] as $k) {
            $this->assertArrayHasKey($k, $card, $k);
        }
        $json = json_encode($card);
        foreach (['purpose', 'target_audience', 'eligibility_notes', 'review_criteria', 'responsible_department', 'approval_note', 'created_by'] as $private) {
            $this->assertStringNotContainsString($private, $json);
        }
    }

    public function test_a_published_form_is_available_at_a_stable_public_url_with_its_questions_and_no_contact_mapping(): void
    {
        $f = $this->publishedForm(['slug' => 'stable-url']);

        $r = $this->getJson('/api/public/registration-forms/stable-url')->assertOk();
        $r->assertJsonPath('data.slug', 'stable-url')->assertJsonCount(count($this->defs()), 'data.fields');
        $this->assertStringNotContainsString('maps_to', json_encode($r->json()));

        $f->update(['version' => 2]);   // a new version never changes the address
        $this->getJson('/api/public/registration-forms/stable-url')->assertOk();
    }

    public function test_unpublished_disabled_draft_pending_and_investor_only_forms_do_not_exist_for_the_public(): void
    {
        $this->makeForm(['slug' => 'a-draft']);
        $this->makeForm(['slug' => 'a-pending', 'status' => 'pending_approval']);
        $this->makeForm(['slug' => 'an-unpublished', 'status' => 'unpublished', 'version' => 1]);
        $this->publishedForm(['slug' => 'a-disabled', 'enabled' => false]);
        $this->publishedForm(['slug' => 'investors-only', 'visibility_public' => false, 'visibility_investor' => true]);

        foreach (['a-draft', 'a-pending', 'an-unpublished', 'a-disabled', 'investors-only', 'does-not-exist'] as $slug) {
            if ($slug !== 'investors-only') {
                $this->getJson("/api/public/registration-forms/$slug")->assertStatus(404);
            }
            $this->post("/api/public/registration-forms/$slug/applications", ['answers' => $this->validAnswers()], ['Accept' => 'application/json'])->assertStatus(404);
        }
        // An investor-only form is described publicly (so visitors can read it) but its questions are not served and it cannot be submitted.
        $d = $this->getJson('/api/public/registration-forms/investors-only')->assertOk()->json('data');
        $this->assertSame('investor_dashboard', $d['apply_via']);
        $this->assertArrayNotHasKey('fields', $d);
        $this->assertSame(0, RegistrationFormSubmission::count());
    }

    public function test_an_expired_form_explains_it_closed_and_refuses_applications_even_via_its_old_direct_url(): void
    {
        $f = $this->publishedForm(['closes_at' => now()->subHour()]);

        $this->getJson('/api/public/registration-forms/' . $f->slug)->assertOk()->assertJsonPath('data.availability', 'closed');
        $this->apply($f, $this->validAnswers())->assertStatus(422)->assertJsonPath('code', 'closed');
        $this->assertSame(0, RegistrationFormSubmission::count());
    }

    public function test_a_form_that_has_not_opened_yet_refuses_applications(): void
    {
        $f = $this->publishedForm(['opens_at' => now()->addHour()]);

        $this->apply($f, $this->validAnswers())->assertStatus(422)->assertJsonPath('code', 'not_open');
        $this->assertSame(0, RegistrationFormSubmission::count());
    }

    public function test_opening_and_closing_are_enforced_to_the_second(): void
    {
        $f = $this->publishedForm(['opens_at' => '2026-12-01 00:00:00', 'closes_at' => '2026-12-15 23:59:59']);

        Carbon::setTestNow('2026-11-30 23:59:59');
        $this->apply($f, $this->validAnswers())->assertStatus(422);

        Carbon::setTestNow('2026-12-01 00:00:00');
        $this->apply($f, $this->validAnswers())->assertStatus(201);

        Carbon::setTestNow('2026-12-15 23:59:58');
        $this->apply($f, $this->validAnswers())->assertStatus(201);

        Carbon::setTestNow('2026-12-15 23:59:59');   // closes_at is exclusive
        $this->apply($f, $this->validAnswers())->assertStatus(422);
    }

    public function test_switching_a_live_form_off_stops_new_applications_immediately_and_back_on_resumes_them(): void
    {
        $f = $this->publishedForm();
        $this->apply($f, $this->validAnswers())->assertStatus(201);

        $f->update(['enabled' => false]);
        $this->apply($f, $this->validAnswers())->assertStatus(404);

        $f->update(['enabled' => true]);
        $this->apply($f, $this->validAnswers())->assertStatus(201);
    }

    public function test_the_honeypot_looks_like_success_but_stores_nothing(): void
    {
        $f = $this->publishedForm();

        $r = $this->apply($f, $this->validAnswers(), [], ['website' => 'http://spam.example'])->assertStatus(201);

        $this->assertNotEmpty($r->json('reference'));
        $this->assertSame(0, RegistrationFormSubmission::count());
    }

    public function test_the_submit_endpoint_is_rate_limited(): void
    {
        $f = $this->publishedForm();
        $codes = [];
        for ($i = 0; $i < 8; $i++) {
            $codes[] = $this->apply($f, [])->getStatusCode();   // invalid on purpose: attempts still count
        }

        $this->assertSame(422, $codes[0]);
        $this->assertContains(429, $codes);
    }

    public function test_the_daily_per_connection_cap_is_enforced(): void
    {
        config(['forms.throttle.daily_submissions_per_ip' => 2]);
        $f = $this->publishedForm();

        $this->apply($f, $this->validAnswers())->assertStatus(201);
        $this->apply($f, $this->validAnswers())->assertStatus(201);
        $this->apply($f, $this->validAnswers())->assertStatus(429);
    }
}
