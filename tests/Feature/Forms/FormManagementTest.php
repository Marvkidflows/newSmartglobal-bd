<?php
// LOCATION: tests/Feature/Forms/FormManagementTest.php   (NEW)   WRITTEN, NOT EXECUTED (no PHP runtime in the build environment).
// Registration Team workspace: creating, duplicating, editing forms, fields, the approval/publication workflow, permissions and the audit trail.

namespace Tests\Feature\Forms;

use App\Models\RegistrationForm;
use App\Models\RegistrationFormEvent;
use App\Models\RegistrationFormVersion;
use App\Notifications\RegistrationAlertNotification;
use Illuminate\Support\Facades\Notification;

class FormManagementTest extends FormsTestCase
{
    private function create(array $over = [], $user = null)
    {
        return $this->asUser($user ?? $this->member)->postJson('/api/registration/forms', $over + [
            'title' => 'Recruitment profile', 'category' => 'recruitment', 'description' => 'Tell us about yourself.',
        ]);
    }

    // ── access ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function test_only_registration_staff_and_admin_can_reach_the_form_workspace(): void
    {
        $this->getJson('/api/registration/forms')->assertStatus(401);

        foreach (['financial', 'marvflow', 'investor'] as $who) {
            $this->asUser($this->{$who})->getJson('/api/registration/forms')->assertStatus(403);
            $this->asUser($this->{$who})->postJson('/api/registration/forms', ['title' => 'X', 'category' => 'other'])->assertStatus(403);
        }
        foreach (['member', 'lead', 'admin'] as $who) {
            $this->asUser($this->{$who})->getJson('/api/registration/forms')->assertOk();
        }
    }

    // ── create / multiple independent forms ────────────────────────────────────────────────────────────────────────────────────
    public function test_a_member_can_create_a_draft_form(): void
    {
        $r = $this->create();

        $r->assertStatus(201)->assertJsonPath('data.status', 'draft')->assertJsonPath('data.version', 0)->assertJsonPath('data.slug', 'recruitment-profile');
        $this->assertDatabaseHas('registration_form_events', ['type' => 'created', 'actor_id' => $this->member->id]);
    }

    public function test_title_and_a_known_category_are_required(): void
    {
        $this->asUser($this->member)->postJson('/api/registration/forms', ['category' => 'programme'])->assertStatus(422)->assertJsonValidationErrors('title');
        $this->asUser($this->member)->postJson('/api/registration/forms', ['title' => 'X'])->assertStatus(422)->assertJsonValidationErrors('category');
        $this->asUser($this->member)->postJson('/api/registration/forms', ['title' => 'X', 'category' => 'nonsense'])->assertStatus(422)->assertJsonValidationErrors('category');
    }

    public function test_many_independent_forms_with_distinct_programmes_slugs_and_fields_coexist(): void
    {
        $a = $this->create(['title' => 'Programme A', 'category' => 'programme', 'programme_name' => 'Alpha'])->json('data');
        $b = $this->create(['title' => 'Programme A', 'category' => 'programme', 'programme_name' => 'Beta'])->json('data');
        $c = $this->create(['title' => 'Open roles', 'category' => 'recruitment'])->json('data');

        $this->assertSame(['programme-a', 'programme-a-2', 'open-roles'], [$a['slug'], $b['slug'], $c['slug']]);

        $this->asUser($this->member)->putJson("/api/registration/forms/{$a['id']}/fields", ['fields' => [['label' => 'Child age', 'type' => 'number']]])->assertOk();
        $this->asUser($this->member)->putJson("/api/registration/forms/{$b['id']}/fields", ['fields' => [['label' => 'Business name', 'type' => 'text'], ['label' => 'Sector', 'type' => 'text']]])->assertOk();

        $this->asUser($this->member)->getJson("/api/registration/forms/{$a['id']}")->assertJsonCount(1, 'data.fields')->assertJsonPath('data.fields.0.key', 'child_age');
        $this->asUser($this->member)->getJson("/api/registration/forms/{$b['id']}")->assertJsonCount(2, 'data.fields');
        $this->asUser($this->member)->getJson('/api/registration/forms')->assertJsonCount(3, 'data');
    }

    public function test_new_forms_need_no_code_there_is_no_hardcoded_programme_list(): void
    {
        $this->assertSame(0, RegistrationForm::count());
        $this->create(['title' => 'A brand new future programme', 'category' => 'programme'])->assertStatus(201);
        $this->assertSame(1, RegistrationForm::count());
    }

    // ── duplicate / edit ───────────────────────────────────────────────────────────────────────────────────────────────────────
    public function test_duplicating_makes_a_new_draft_with_the_same_questions_and_no_dates(): void
    {
        $src = $this->publishedForm(['opens_at' => now()->subDay(), 'closes_at' => now()->addDay(), 'programme_name' => 'Alpha']);

        $r = $this->asUser($this->member)->postJson("/api/registration/forms/{$src->id}/duplicate")->assertStatus(201);

        $r->assertJsonPath('data.status', 'draft')->assertJsonPath('data.version', 0)->assertJsonPath('data.programme_name', 'Alpha')
            ->assertJsonPath('data.opens_at', null)->assertJsonPath('data.closes_at', null)->assertJsonCount(count($this->defs()), 'data.fields');
        $this->assertNotSame($src->slug, $r->json('data.slug'));
        $this->assertSame($src->id, RegistrationFormEvent::where('type', 'duplicated')->first()->meta['source_form_id']);
        $this->assertSame('published', $src->fresh()->status, 'the source form is not touched');
    }

    public function test_a_draft_can_be_edited_and_the_change_is_audited(): void
    {
        $f = $this->makeForm(['category' => 'programme']);   // programme form: the Recruitment form's audience is locked to public (Dec 2026)

        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}", ['title' => 'Renamed', 'programme_name' => 'Gamma', 'visibility_investor' => true])
            ->assertOk()->assertJsonPath('data.title', 'Renamed')->assertJsonPath('data.visibility_investor', true);

        $this->assertDatabaseHas('registration_form_events', ['form_id' => $f->id, 'type' => 'settings_updated']);
    }

    public function test_closing_before_opening_is_rejected(): void
    {
        $f = $this->makeForm();

        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}", ['opens_at' => '2026-12-15 00:00:00', 'closes_at' => '2026-12-01 00:00:00'])
            ->assertStatus(422)->assertJsonValidationErrors('closes_at');
    }

    // ── fields ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function test_fields_can_be_added_edited_removed_and_reordered_in_one_save(): void
    {
        $f = $this->makeForm(defs: [['key' => 'full_name', 'label' => 'Full name', 'type' => 'text', 'maps_to' => 'applicant_name']]);

        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}/fields", ['fields' => [
            ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'maps_to' => 'applicant_email'],
            ['key' => 'full_name', 'label' => 'Your full name', 'type' => 'text', 'maps_to' => 'applicant_name', 'section' => 'About you'],
            ['label' => 'Skills', 'type' => 'multiselect', 'options' => ['Writing', 'Design']],
        ]])->assertOk()->assertJsonPath('data.fields.0.key', 'email')->assertJsonPath('data.fields.1.label', 'Your full name')->assertJsonPath('data.fields.1.section', 'About you')
            ->assertJsonPath('data.fields.2.key', 'skills');

        $order = $f->fresh()->fields()->pluck('key')->all();
        $this->assertSame(['email', 'full_name', 'skills'], $order);

        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}/fields", ['fields' => [
            ['key' => 'skills', 'label' => 'Skills', 'type' => 'multiselect', 'options' => ['Writing']],
        ]])->assertOk()->assertJsonCount(1, 'data.fields');
        $this->assertSame(['skills'], $f->fresh()->fields()->pluck('key')->all());
    }

    public function test_invalid_field_definitions_are_refused(): void
    {
        $f = $this->makeForm();
        $put = fn (array $fields) => $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}/fields", ['fields' => $fields]);

        $put([['label' => 'X', 'type' => 'unknown']])->assertStatus(422)->assertJsonValidationErrors('fields.0.type');
        $put([['label' => 'Pick', 'type' => 'select']])->assertStatus(422)->assertJsonValidationErrors('fields.0.options');
        $put([['label' => '', 'type' => 'text']])->assertStatus(422)->assertJsonValidationErrors('fields.0.label');
        $put([['key' => 'a', 'label' => 'A', 'type' => 'text'], ['key' => 'a', 'label' => 'B', 'type' => 'text']])->assertStatus(422)->assertJsonValidationErrors('fields.1.key');
        $put([['label' => 'Mail', 'type' => 'text', 'maps_to' => 'applicant_email']])->assertStatus(422)->assertJsonValidationErrors('fields.0.maps_to');
        $put([['key' => 'a', 'label' => 'A', 'type' => 'text', 'show_if' => ['field' => 'b', 'op' => 'filled']], ['key' => 'b', 'label' => 'B', 'type' => 'text']])
            ->assertStatus(422)->assertJsonValidationErrors('fields.0.show_if');
        $put([['key' => 'a', 'label' => 'A', 'type' => 'select', 'options' => ['x']], ['key' => 'b', 'label' => 'B', 'type' => 'text', 'show_if' => ['field' => 'a', 'op' => 'equals', 'value' => 'zzz']]])
            ->assertStatus(422)->assertJsonValidationErrors('fields.1.show_if');
        $put([['label' => 'Upload', 'type' => 'file', 'validation' => ['allowed_ext' => ['exe']]]])->assertStatus(422)->assertJsonValidationErrors('fields.0.validation.allowed_ext');
        $put([['label' => 'N', 'type' => 'number', 'validation' => ['min' => 10, 'max' => 1]]])->assertStatus(422)->assertJsonValidationErrors('fields.0.validation.min');

        $this->assertSame(count($this->defs()), $f->fresh()->fields()->count(), 'a rejected save changes nothing');
    }

    public function test_conditional_questions_are_saved_normalised(): void
    {
        $f = $this->makeForm(defs: [['key' => 'full_name', 'label' => 'Full name', 'type' => 'text', 'maps_to' => 'applicant_name']]);

        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}/fields", ['fields' => [
            ['key' => 'kind', 'label' => 'Kind', 'type' => 'radio', 'options' => ['Individual', 'Business']],
            ['key' => 'biz', 'label' => 'Business name', 'type' => 'text', 'show_if' => ['field' => 'kind', 'op' => 'in', 'value' => ['Business']]],
        ]])->assertOk()->assertJsonPath('data.fields.1.show_if', ['field' => 'kind', 'op' => 'in', 'value' => ['Business']]);
    }

    // ── approval workflow ───────────────────────────────────────────────────────────────────────────────────────────────────────
    public function test_submitting_for_approval_needs_the_requirements_review_pack_and_a_valid_form(): void
    {
        $f = $this->makeForm(['purpose' => '', 'review_criteria' => null, 'visibility_public' => false], [['label' => 'Note', 'type' => 'text']]);

        $r = $this->asUser($this->member)->postJson("/api/registration/forms/{$f->id}/submit-for-approval")->assertStatus(422);
        $text = json_encode($r->json());
        foreach (['purpose', 'review criteria', 'Choose where the form is shown', "applicant's name", "applicant's email"] as $needle) {
            $this->assertStringContainsString($needle, $text);
        }
        $this->assertSame('draft', $f->fresh()->status);
    }

    public function test_submit_for_approval_then_admin_approves_and_it_goes_live_with_a_version_snapshot(): void
    {
        Notification::fake();
        $f = $this->makeForm();

        $this->asUser($this->member)->postJson("/api/registration/forms/{$f->id}/submit-for-approval")->assertOk()->assertJsonPath('data.status', 'pending_approval');
        Notification::assertSentTo($this->admin, RegistrationAlertNotification::class);
        $this->assertSame('pending_approval', $f->fresh()->status);

        $this->asUser($this->admin)->postJson("/api/registration/forms/{$f->id}/publish", ['note' => 'Looks good'])->assertOk()
            ->assertJsonPath('data.status', 'published')->assertJsonPath('data.version', 1)->assertJsonPath('data.approval_note', 'Looks good');
        Notification::assertSentTo($this->member, RegistrationAlertNotification::class);

        $v = RegistrationFormVersion::where('form_id', $f->id)->where('version', 1)->firstOrFail();
        $this->assertCount(count($this->defs()), $v->snapshot['fields']);
        $this->assertSame($f->title, $v->snapshot['title']);
    }

    public function test_the_registration_team_publishes_directly_by_default(): void
    {
        // Management directive (Dec 2026): no separate Management approval is required for every form.
        $pending = $this->makeForm(['status' => 'pending_approval', 'submitted_for_approval_by' => $this->member->id]);
        $this->asUser($this->member)->postJson("/api/registration/forms/{$pending->id}/publish")->assertOk()->assertJsonPath('data.status', 'published');

        $draft = $this->makeForm();
        $this->asUser($this->lead)->postJson("/api/registration/forms/{$draft->id}/publish")->assertOk()->assertJsonPath('data.status', 'published');
        $this->assertTrue(RegistrationFormEvent::where('form_id', $draft->id)->where('type', 'published')->first()->meta['direct']);
        $this->asUser($this->lead)->postJson("/api/registration/forms/{$draft->id}/publish")->assertStatus(409);   // already live
    }

    public function test_every_registration_officer_can_publish_and_unpublish_and_no_setting_restricts_it_to_leads(): void
    {
        // Management decision (3 Dec 2026): a legacy / attempted Lead-only setting must have NO effect.
        config(['forms.publish_roles' => ['registration_lead']]);
        putenv('FORMS_PUBLISH_ROLES=registration_lead');
        $f = $this->makeForm();
        $this->asUser($this->member)->postJson("/api/registration/forms/{$f->id}/publish")->assertOk()->assertJsonPath('data.status', 'published');
        $this->asUser($this->member)->postJson("/api/registration/forms/{$f->id}/unpublish", ['reason' => 'Correcting dates'])->assertOk();
        $this->asUser($this->member)->postJson("/api/registration/forms/{$f->id}/publish")->assertOk();
        putenv('FORMS_PUBLISH_ROLES');

        // Everything is in the audit trail with the officer, their role and the time.
        $events = RegistrationFormEvent::where('form_id', $f->id)->whereIn('type', ['published', 'unpublished'])->orderBy('id')->get();
        $this->assertSame(['published', 'unpublished', 'published'], $events->pluck('type')->all());
        foreach ($events as $e) {
            $this->assertSame($this->member->id, $e->actor_id);
            $this->assertSame('registration_member', $e->actor_role);
            $this->assertNotNull($e->created_at);
        }
        // Nobody outside the Registration Team / Management can publish.
        foreach (['financial', 'marvflow', 'investor'] as $who) {
            $this->app['auth']->forgetGuards();
            $this->asUser($this->{$who})->postJson("/api/registration/forms/{$f->id}/unpublish", ['reason' => 'Not allowed'])->assertStatus(403);
        }
    }

    public function test_management_can_publish_a_draft_directly_and_may_approve_their_own_submission(): void
    {
        $draft = $this->makeForm();
        $this->asUser($this->admin)->postJson("/api/registration/forms/{$draft->id}/publish")->assertOk()->assertJsonPath('data.status', 'published');
        $this->assertTrue(RegistrationFormEvent::where('form_id', $draft->id)->where('type', 'published')->first()->meta['direct']);

        $own = $this->makeForm(['status' => 'pending_approval', 'submitted_for_approval_by' => $this->admin->id]);
        $this->asUser($this->admin)->postJson("/api/registration/forms/{$own->id}/publish")->assertOk();
    }

    public function test_publishing_an_incomplete_form_is_refused_even_for_management(): void
    {
        $f = $this->makeForm(['target_audience' => null]);

        $this->asUser($this->admin)->postJson("/api/registration/forms/{$f->id}/publish")->assertStatus(422);
        $this->assertSame('draft', $f->fresh()->status);
    }

    public function test_rejecting_a_publication_needs_a_reason_and_returns_the_form_to_draft(): void
    {
        Notification::fake();
        $f = $this->makeForm(['status' => 'pending_approval', 'submitted_for_approval_by' => $this->member->id]);

        $this->asUser($this->admin)->postJson("/api/registration/forms/{$f->id}/reject", ['reason' => 'x'])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->asUser($this->admin)->postJson("/api/registration/forms/{$f->id}/reject", ['reason' => 'Eligibility text is missing'])->assertOk()
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.approval_note', 'Eligibility text is missing');
        Notification::assertSentTo($this->member, RegistrationAlertNotification::class);
    }

    public function test_a_form_waiting_for_approval_is_locked_but_can_be_returned_to_draft(): void
    {
        $f = $this->makeForm(['status' => 'pending_approval', 'submitted_for_approval_by' => $this->member->id]);

        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}", ['title' => 'Edit'])->assertStatus(409);
        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}/fields", ['fields' => []])->assertStatus(409);
        $this->asUser($this->member)->postJson("/api/registration/forms/{$f->id}/return-to-draft")->assertOk()->assertJsonPath('data.status', 'draft');
    }

    // ── live forms ──────────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function test_a_live_form_keeps_its_structure_and_address_but_the_team_can_adjust_operational_settings(): void
    {
        $f = $this->publishedForm();

        $this->asUser($this->lead)->putJson("/api/registration/forms/{$f->id}/fields", ['fields' => []])->assertStatus(409);
        $this->asUser($this->lead)->putJson("/api/registration/forms/{$f->id}", ['title' => 'New title'])->assertStatus(409);
        $this->asUser($this->lead)->putJson("/api/registration/forms/{$f->id}", ['slug' => 'another-address'])->assertStatus(409);

        $close = now()->addDays(10)->format('Y-m-d H:i:s');
        $this->asUser($this->lead)->putJson("/api/registration/forms/{$f->id}", ['closes_at' => $close, 'instructions' => 'Bring your ID'])->assertOk();
        $this->assertSame('Bring your ID', $f->fresh()->instructions);

        $later = now()->addDays(12)->format('Y-m-d H:i:s');
        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}", ['closes_at' => $later])->assertOk();   // officers extend periods too
        $this->asUser($this->financial)->putJson("/api/registration/forms/{$f->id}", ['closes_at' => $close])->assertStatus(403);
        $this->assertSame(1, $f->fresh()->version, 'operational edits do not create a new version');
    }

    public function test_any_registration_officer_may_unpublish_and_a_reason_is_mandatory(): void
    {
        $f = $this->publishedForm();

        $this->asUser($this->member)->postJson("/api/registration/forms/{$f->id}/unpublish", ['reason' => ''])->assertStatus(422);
        $this->asUser($this->member)->postJson("/api/registration/forms/{$f->id}/unpublish", ['reason' => 'Campaign ended'])->assertOk()->assertJsonPath('data.status', 'unpublished');
        $this->assertDatabaseHas('registration_form_events', ['form_id' => $f->id, 'type' => 'unpublished', 'reason' => 'Campaign ended']);
    }

    public function test_any_registration_officer_may_close_and_reopen_applications_and_closing_needs_a_reason(): void
    {
        $f = $this->publishedForm();

        $this->asUser($this->member)->postJson("/api/registration/forms/{$f->id}/enabled", ['enabled' => false])->assertStatus(422);
        $this->asUser($this->member)->postJson("/api/registration/forms/{$f->id}/enabled", ['enabled' => false, 'reason' => 'Pause'])->assertOk()->assertJsonPath('data.enabled', false);
        $this->asUser($this->member)->postJson("/api/registration/forms/{$f->id}/enabled", ['enabled' => true])->assertOk();
        $this->asUser($this->lead)->postJson("/api/registration/forms/{$f->id}/enabled", ['enabled' => false])->assertStatus(422);
        $this->asUser($this->lead)->postJson("/api/registration/forms/{$f->id}/enabled", ['enabled' => false, 'reason' => 'Pause for review'])->assertOk()->assertJsonPath('data.enabled', false);
        $this->asUser($this->lead)->postJson("/api/registration/forms/{$f->id}/enabled", ['enabled' => true])->assertOk()->assertJsonPath('data.enabled', true);
    }

    public function test_an_unpublished_form_can_be_edited_resubmitted_and_republished_as_version_two(): void
    {
        $f = $this->publishedForm();
        RegistrationFormVersion::create(['form_id' => $f->id, 'version' => 1, 'snapshot' => ['fields' => []], 'published_at' => now(), 'created_at' => now()]);

        $this->asUser($this->lead)->postJson("/api/registration/forms/{$f->id}/unpublish", ['reason' => 'Updating questions'])->assertOk();
        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}/fields", ['fields' => array_merge($this->defs(), [['label' => 'Extra', 'type' => 'text']])])->assertOk();
        $this->asUser($this->member)->postJson("/api/registration/forms/{$f->id}/submit-for-approval")->assertOk();
        $this->asUser($this->admin)->postJson("/api/registration/forms/{$f->id}/publish")->assertOk()->assertJsonPath('data.version', 2);

        $this->assertSame([1, 2], RegistrationFormVersion::where('form_id', $f->id)->orderBy('version')->pluck('version')->all());
        $this->asUser($this->member)->getJson("/api/registration/forms/{$f->id}/versions")->assertJsonCount(2, 'data');
    }

    public function test_every_lifecycle_action_is_in_the_audit_trail_with_the_actor(): void
    {
        $f = $this->makeForm();
        $this->asUser($this->member)->postJson("/api/registration/forms/{$f->id}/submit-for-approval")->assertOk();
        $this->asUser($this->admin)->postJson("/api/registration/forms/{$f->id}/publish")->assertOk();
        $this->asUser($this->lead)->postJson("/api/registration/forms/{$f->id}/enabled", ['enabled' => false, 'reason' => 'Pause'])->assertOk();
        $this->asUser($this->lead)->postJson("/api/registration/forms/{$f->id}/unpublish", ['reason' => 'Ended'])->assertOk();

        $events = $this->asUser($this->member)->getJson("/api/registration/forms/{$f->id}/events")->json('data');
        $this->assertSame(['submitted_for_approval', 'published', 'disabled', 'unpublished'], array_column($events, 'type'));
        $this->assertSame(['registration_member', 'admin', 'registration_lead', 'registration_lead'], array_column($events, 'actor_role'));
    }

    public function test_audit_events_cannot_be_altered_or_deleted(): void
    {
        $f = $this->makeForm();
        $e = RegistrationFormEvent::create(['form_id' => $f->id, 'type' => 'x']);

        $this->expectException(\LogicException::class);
        $e->delete();
    }

    // ── preview ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function test_staff_can_preview_a_draft_exactly_as_the_public_will_see_it_without_staff_only_data(): void
    {
        $f = $this->makeForm();

        $r = $this->asUser($this->member)->getJson("/api/registration/forms/{$f->id}/preview")->assertOk()->assertJsonPath('preview', true);
        $r->assertJsonCount(count($this->defs()), 'data.fields');
        $json = json_encode($r->json());
        foreach (['purpose', 'target_audience', 'eligibility_notes', 'review_criteria', 'maps_to', 'Collect interest from people'] as $private) {
            $this->assertStringNotContainsString($private, $json);
        }
    }

    public function test_the_staff_detail_carries_the_readiness_report_and_the_users_permissions(): void
    {
        $f = $this->makeForm();

        $r = $this->asUser($this->member)->getJson("/api/registration/forms/{$f->id}")->assertOk();
        // Management decision (3 Dec 2026): every Registration Officer publishes; suspending and restoring stay with Management.
        $r->assertJsonPath('data.readiness.problems', [])->assertJsonPath('data.permissions.publish', true)->assertJsonPath('data.permissions.edit_forms', true)
            ->assertJsonPath('data.permissions.unpublish', true)->assertJsonPath('data.permissions.suspend_forms', false)->assertJsonPath('data.permissions.restore_forms', false);
        $this->asUser($this->admin)->getJson("/api/registration/forms/{$f->id}")->assertJsonPath('data.permissions.publish', true);
    }
}
