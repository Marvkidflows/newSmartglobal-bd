<?php
// LOCATION: tests/Feature/Forms/FormApplicationSubmissionTest.php   (NEW)   WRITTEN, NOT EXECUTED (no PHP runtime in the build environment).
// Public applications: validation, conditional questions, documents, references, versioning — and the hard rule that an application is never an account.

namespace Tests\Feature\Forms;

use App\Models\RegistrationFormFile;
use App\Models\RegistrationFormSubmission;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class FormApplicationSubmissionTest extends FormsTestCase
{
    public function test_a_valid_application_creates_a_record_with_reference_token_version_and_snapshot(): void
    {
        $f = $this->publishedForm(['version' => 3, 'programme_name' => 'Alpha', 'category' => 'programme']);

        $r = $this->apply($f, $this->validAnswers())->assertStatus(201);

        $this->assertMatchesRegularExpression('/^SSI-APP-[A-Z2-9]{8}$/', $r->json('reference'));
        $this->assertSame(32, strlen($r->json('access_token')));
        $s = RegistrationFormSubmission::firstOrFail();
        $this->assertSame([3, 'programme', 'Alpha', 'submitted'], [$s->form_version, $s->category, $s->programme_name, $s->status]);
        $this->assertSame('ada@example.test', $s->applicant_email, 'email is normalised');
        $this->assertSame('Ada Okafor', $s->applicant_name);
        $this->assertSame('Registration Team', $s->department);
        $this->assertCount(count($this->defs()), $s->fields_snapshot);
        $this->assertDatabaseHas('registration_form_submission_events', ['submission_id' => $s->id, 'type' => 'submitted', 'visibility' => 'applicant']);
    }

    public function test_the_access_code_is_stored_only_as_a_hash(): void
    {
        $f = $this->publishedForm();
        $r = $this->submitApplication($f);

        $s = RegistrationFormSubmission::firstOrFail();
        $this->assertNotSame($r['access_token'], $s->access_token_hash);
        $this->assertTrue($s->tokenMatches($r['access_token']));
        $this->assertStringNotContainsString($r['access_token'], json_encode($s->toArray()), 'hidden from serialisation');
        $this->assertStringNotContainsString($r['access_token'], (string) DB::table('registration_form_submissions')->value('answers'));
    }

    public function test_references_are_unique(): void
    {
        $f = $this->publishedForm();
        $refs = [];
        for ($i = 0; $i < 6; $i++) {
            $refs[] = $this->submitApplication($f)['reference'];
        }

        $this->assertCount(6, array_unique($refs));
        $this->assertSame(6, RegistrationFormSubmission::distinct('reference')->count('reference'));
    }

    public function test_the_same_email_may_apply_to_different_forms_and_to_the_same_form_again(): void
    {
        $a = $this->publishedForm(['title' => 'Form A']);
        $b = $this->publishedForm(['title' => 'Form B']);

        $this->submitApplication($a);
        $this->submitApplication($b);
        $this->submitApplication($a);

        $this->assertSame(3, RegistrationFormSubmission::where('applicant_email', 'ada@example.test')->count());
        $this->assertSame(2, RegistrationFormSubmission::where('form_id', $a->id)->count());
    }

    public function test_a_public_application_never_creates_an_investor_or_staff_account_or_any_financial_or_registration_record(): void
    {
        $f = $this->publishedForm();
        $tables = ['users', 'personal_access_tokens', 'registration_applications', 'deposits', 'withdrawals', 'balance_adjustments', 'investment_accounts', 'referrals', 'financial_audit_logs', 'financial_approval_requests'];
        $before = array_map(fn ($t) => DB::table($t)->count(), $tables);

        $this->submitApplication($f, $this->validAnswers(['email' => 'brand-new-person@example.test']));

        $this->assertSame($before, array_map(fn ($t) => DB::table($t)->count(), $tables));
        $this->assertSame(0, User::where('email', 'brand-new-person@example.test')->count());
    }

    public function test_applying_with_an_existing_staff_or_investor_email_changes_that_account_in_no_way(): void
    {
        $f = $this->publishedForm();
        $snapshot = fn () => User::whereIn('id', [$this->investor->id, $this->member->id])->get()->map->only(['id', 'role', 'status', 'name', 'email', 'password', 'kyc_status', 'balance'])->all();
        $before = $snapshot();

        $this->submitApplication($f, $this->validAnswers(['email' => $this->investor->email]));
        $this->submitApplication($f, $this->validAnswers(['email' => $this->member->email]));

        $this->assertSame($before, $snapshot());
        $this->assertNull(RegistrationFormSubmission::where('applicant_email', strtolower($this->investor->email))->value('user_id'), 'public applications are never linked to accounts');
    }

    public function test_required_fields_and_formats_are_validated_on_the_server(): void
    {
        $f = $this->publishedForm();

        $this->apply($f, [])->assertStatus(422)->assertJsonValidationErrors(['answers.full_name', 'answers.email', 'answers.department']);
        $this->apply($f, $this->validAnswers(['email' => 'not-an-email']))->assertStatus(422)->assertJsonValidationErrors('answers.email');
        $this->apply($f, $this->validAnswers(['department' => 'Space travel']))->assertStatus(422)->assertJsonValidationErrors('answers.department');
        $this->apply($f, $this->validAnswers(['phone' => 'abc']))->assertStatus(422)->assertJsonValidationErrors('answers.phone');
        $this->assertSame(0, RegistrationFormSubmission::count());
    }

    public function test_conditional_questions_are_required_only_when_shown_and_hidden_answers_are_discarded(): void
    {
        $f = $this->publishedForm();

        $this->apply($f, $this->validAnswers(['department' => 'Other']))->assertStatus(422)->assertJsonValidationErrors('answers.department_other');
        $this->apply($f, $this->validAnswers(['department' => 'Other', 'department_other' => 'Legal']))->assertStatus(201);
        $this->apply($f, $this->validAnswers(['department' => 'Support', 'department_other' => 'smuggled']))->assertStatus(201);

        $answers = RegistrationFormSubmission::orderBy('id')->get()->map->answers->all();
        $this->assertSame('Legal', $answers[0]['department_other']);
        $this->assertArrayNotHasKey('department_other', $answers[1]);
    }

    public function test_answers_are_stripped_of_markup(): void
    {
        $f = $this->publishedForm();
        $this->submitApplication($f, $this->validAnswers(['experience' => '<script>alert(1)</script>Five years']));

        $this->assertStringNotContainsString('<script>', json_encode(RegistrationFormSubmission::firstOrFail()->answers));
    }

    public function test_answers_may_arrive_as_a_json_string(): void
    {
        $f = $this->publishedForm();

        $this->post('/api/public/registration-forms/' . $f->slug . '/applications', ['answers' => json_encode($this->validAnswers())], ['Accept' => 'application/json'])->assertStatus(201);
    }

    // ── documents ───────────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function test_a_document_is_stored_privately_under_a_random_name_and_never_gets_a_url(): void
    {
        $f = $this->publishedForm();
        $this->submitApplication($f, null, ['cv' => [$this->pdf('My CV.pdf')]]);

        $file = RegistrationFormFile::firstOrFail();
        Storage::disk('forms_private')->assertExists($file->path);
        $this->assertMatchesRegularExpression('#^\d+/[0-9a-f\-]{36}\.txt$#', $file->path);   // encrypted at rest: the object name never reveals the type
        $this->assertTrue($file->encrypted);
        $this->assertSame('application/pdf', $file->mime);
        $this->assertSame('cv', $file->field_key);
        $this->assertFalse($file->staff_only);
        $this->assertArrayNotHasKey('path', $file->toArray());
        $this->assertStringNotContainsString($file->path, json_encode(RegistrationFormSubmission::firstOrFail()->toArray()));
    }

    public function test_bad_documents_are_refused_and_nothing_is_stored(): void
    {
        $f = $this->publishedForm();

        $this->apply($f, $this->validAnswers(), ['cv' => [UploadedFile::fake()->createWithContent('cv.exe', 'MZ....')]])->assertStatus(422)->assertJsonValidationErrors('files.cv');
        $this->apply($f, $this->validAnswers(), ['cv' => [UploadedFile::fake()->createWithContent('cv.pdf', 'MZ not really a pdf')]])->assertStatus(422)->assertJsonValidationErrors('files.cv');
        $this->apply($f, $this->validAnswers(), ['cv' => [$this->png('cv.png')]])->assertStatus(422)->assertJsonValidationErrors('files.cv');   // png is not in this field's allowed list
        $this->apply($f, $this->validAnswers(), ['cv' => [UploadedFile::fake()->createWithContent('cv.pdf', '')]])->assertStatus(422);

        $this->assertSame(0, RegistrationFormSubmission::count());
        $this->assertSame(0, RegistrationFormFile::count());
        $this->assertSame([], Storage::disk('forms_private')->allFiles());
    }

    public function test_size_and_count_limits_apply(): void
    {
        config(['forms.files.max_kb' => 1]);
        $f = $this->publishedForm();
        $big = UploadedFile::fake()->createWithContent('cv.pdf', "%PDF-1.4\n" . str_repeat('x', 3000));

        $this->apply($f, $this->validAnswers(), ['cv' => [$big]])->assertStatus(422)->assertJsonValidationErrors('files.cv');

        config(['forms.files.max_kb' => 5120]);
        $this->apply($f, $this->validAnswers(), ['cv' => [$this->pdf('1.pdf'), $this->pdf('2.pdf'), $this->pdf('3.pdf'), $this->pdf('4.pdf'), $this->pdf('5.pdf'), $this->pdf('6.pdf')]])
            ->assertStatus(422)->assertJsonValidationErrors('files.cv');
    }

    public function test_a_required_document_must_be_supplied_and_a_hidden_upload_is_ignored(): void
    {
        $defs = $this->defs();
        $defs[6]['required'] = true;
        $f = $this->publishedForm([], $defs);

        $this->apply($f, $this->validAnswers())->assertStatus(422)->assertJsonValidationErrors('files.cv');
        $this->submitApplication($f, null, ['cv' => [$this->pdf()]]);

        $defs2 = $this->defs();
        $defs2[6]['show_if'] = ['field' => 'department', 'op' => 'equals', 'value' => 'Other'];
        $g = $this->publishedForm([], $defs2);
        $this->submitApplication($g, $this->validAnswers(['department' => 'Support']), ['cv' => [$this->pdf()]]);
        $this->assertSame(1, RegistrationFormFile::count(), 'the upload for a hidden question was discarded');
    }

    // ── form versions never corrupt old applications ───────────────────────────────────────────────────────────────────────────
    public function test_an_old_application_keeps_the_form_as_it_was_after_the_form_is_edited_and_republished(): void
    {
        $f = $this->publishedForm();
        $old = $this->submitApplication($f);

        // unpublish -> relabel a question + drop another -> republish as version 2
        $this->asUser($this->lead)->postJson("/api/registration/forms/{$f->id}/unpublish", ['reason' => 'Updating questions'])->assertOk();
        $defs = array_values(array_filter($this->defs(), fn ($d) => $d['key'] !== 'experience'));
        $defs[0]['label'] = 'Your legal name';
        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}/fields", ['fields' => $defs])->assertOk();
        $this->asUser($this->admin)->postJson("/api/registration/forms/{$f->id}/publish")->assertOk()->assertJsonPath('data.version', 2);

        $new = $this->submitApplication($f->fresh(), $this->validAnswers());

        $oldRow = RegistrationFormSubmission::where('reference', $old['reference'])->first();
        $newRow = RegistrationFormSubmission::where('reference', $new['reference'])->first();
        $this->assertSame([1, 2], [$oldRow->form_version, $newRow->form_version]);

        $view = $this->asUser($this->lead)->getJson("/api/registration/form-applications/{$oldRow->id}")->assertOk()->json('data.answers');
        $labels = array_column($view, 'label');
        $this->assertContains('Full name', $labels);
        $this->assertContains('Work experience', $labels, 'the old application still shows the question that was later removed');
        $this->assertNotContains('Your legal name', $labels);
        $this->assertNotContains('Work experience', array_column($this->asUser($this->lead)->getJson("/api/registration/form-applications/{$newRow->id}")->json('data.answers'), 'label'));
    }

    public function test_the_application_snapshot_carries_its_own_title_category_and_programme(): void
    {
        $f = $this->publishedForm(['title' => 'Original title', 'programme_name' => 'Alpha']);
        $this->submitApplication($f);

        $f->update(['title' => 'Renamed later', 'programme_name' => 'Beta']);

        $s = RegistrationFormSubmission::firstOrFail();
        $this->assertSame(['Original title', 'Alpha'], [$s->form_title, $s->programme_name]);
    }
}
