<?php
// LOCATION: tests/Feature/Forms/FormStorageAndSeedTest.php   (NEW — written for the durable-storage + six-form work)
// WRITTEN, NOT EXECUTED in the build environment (no PHP runtime) — see the report.

namespace Tests\Feature\Forms;

use App\Models\RegistrationForm;
use App\Models\RegistrationFormFile;
use App\Models\RegistrationFormMedia;
use Illuminate\Support\Facades\Storage;

class FormStorageAndSeedTest extends FormsTestCase
{
    public function test_stored_object_is_ciphertext_and_download_returns_the_original_bytes(): void
    {
        [, , $file] = $this->oneApplicationWithCv();

        $raw = Storage::disk('forms_private')->get($file->path);
        $this->assertStringNotContainsString('%PDF-', $raw, 'plaintext must never reach the disk');
        $this->assertSame(hash('sha256', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF"), $file->sha256);

        $sub = $file->submission_id;
        $res = $this->asUser($this->lead)->get("/api/registration/form-applications/{$sub}/files/{$file->id}");
        $res->assertOk();
        $this->assertSame("%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF", $res->getContent());
        $res->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_a_tampered_or_missing_object_is_never_served(): void
    {
        [, , $file] = $this->oneApplicationWithCv();
        $sub = $file->submission_id;

        Storage::disk('forms_private')->put($file->path, 'not valid ciphertext');
        $this->asUser($this->lead)->get("/api/registration/form-applications/{$sub}/files/{$file->id}")->assertNotFound();

        Storage::disk('forms_private')->delete($file->path);
        $this->asUser($this->lead)->get("/api/registration/form-applications/{$sub}/files/{$file->id}")->assertNotFound();
    }

    public function test_a_legacy_unencrypted_document_is_still_readable(): void
    {
        [, , $file] = $this->oneApplicationWithCv();
        $plain = "%PDF-1.4\nlegacy\n%%EOF";
        $file->update(['encrypted' => false, 'sha256' => hash('sha256', $plain)]);
        Storage::disk('forms_private')->put($file->path, $plain);

        $res = $this->asUser($this->lead)->get("/api/registration/form-applications/{$file->submission_id}/files/{$file->id}");
        $res->assertOk();
        $this->assertSame($plain, $res->getContent());
    }

    public function test_an_applicant_cannot_fetch_another_applicants_document(): void
    {
        $f = $this->publishedForm();
        $a = $this->submitApplication($f, null, ['cv' => [$this->pdf('a.pdf')]]);
        $b = $this->submitApplication($f, $this->validAnswers(['email' => 'b@example.test']));
        $file = RegistrationFormFile::firstOrFail();

        $this->postJson('/api/public/registration-form-applications/files/' . $file->id, ['reference' => $b['reference'], 'token' => $b['access_token']])->assertStatus(404);
        $this->postJson('/api/public/registration-form-applications/files/' . $file->id, ['reference' => $a['reference'], 'token' => $a['access_token']])->assertOk();
    }

    public function test_migrate_files_copies_verifies_and_keeps_the_original(): void
    {
        [, , $file] = $this->oneApplicationWithCv();
        Storage::fake('forms_target');
        config(['filesystems.disks.forms_target' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/forms_target')]]);
        $oldPath = $file->path;

        $this->artisan('registration:migrate-files', ['--to' => 'forms_target'])->assertSuccessful();

        $file->refresh();
        $this->assertSame('forms_target', $file->disk);
        $this->assertNotSame($oldPath, $file->path);
        Storage::disk('forms_private')->assertExists($oldPath);      // the original is NEVER deleted
        Storage::disk('forms_target')->assertExists($file->path);
    }

    public function test_verify_storage_passes_on_a_working_disk_when_local_is_explicitly_allowed(): void
    {
        $this->artisan('registration:verify-storage', ['--allow-local' => true])->assertSuccessful();
    }

    public function test_verify_storage_fails_by_default_when_the_disks_are_not_cloudinary(): void
    {
        $this->artisan('registration:verify-storage')->assertFailed();   // the test disks are local fakes
    }

    public function test_seed_forms_creates_six_drafts_and_publishes_nothing(): void
    {
        $this->artisan('registration:import-flyers')->assertSuccessful();
        $this->assertSame(5, RegistrationFormMedia::count());

        $this->artisan('registration:seed-forms', ['--actor' => $this->admin->email])->assertSuccessful();
        $this->artisan('registration:seed-forms', ['--actor' => $this->admin->email])->assertSuccessful();   // idempotent

        $this->assertSame(6, RegistrationForm::count());
        $this->assertSame(0, RegistrationForm::where('status', '!=', 'draft')->count());
        $this->assertSame(5, RegistrationForm::whereNotNull('flyer_media_id')->count());
        $this->assertSame(5, RegistrationForm::where('category', 'programme')->whereNotNull('window_start_date')->count());
        // Management defaults: Africa/Lagos, opens 1 Dec 00:00 WAT, stored as UTC instants. Closes 16 Dec 00:00 WAT (15 Dec inclusive) — except
        // Kids Future and Business Benefits, whose 2027 flyers (3 Dec 2026) say 1 – 10 Dec: closes 11 Dec 00:00 WAT.
        $kids0 = RegistrationForm::where('slug', 'ssi-kids-future-project')->firstOrFail();
        $this->assertSame('Africa/Lagos', $kids0->timezone);
        $this->assertSame('2026-11-30 23:00:00', $kids0->opens_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-10 23:00:00', $kids0->closes_at->utc()->format('Y-m-d H:i:s'));
        $edu0 = RegistrationForm::where('slug', 'ssi-education-scholarship-project')->firstOrFail();
        $this->assertSame('2026-12-15 23:00:00', $edu0->closes_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(0, RegistrationForm::where('category', 'recruitment')->whereNotNull('opens_at')->count());
        $this->assertTrue(RegistrationForm::where('slug', 'ssi-family-benefits-project')->value('visibility_public'));
        // Programme forms now carry PROPOSED questions for Registration Team review (Dec 2026 directive) — still drafts, still blocked by readiness.
        $this->assertSame(5, RegistrationForm::where('category', 'programme')->has('fields')->count());
        $this->assertSame(0, RegistrationForm::whereNotNull('review_criteria')->count(), 'review criteria are the Registration Team\'s decision');

        $kids = RegistrationForm::where('slug', 'ssi-kids-future-project')->firstOrFail();
        $this->assertSame('c061acc064adbd37', substr($kids->flyer->sha256, 0, 16));

        $this->getJson('/api/public/registration-forms')->assertOk()->assertJsonMissing(['slug' => 'ssi-kids-future-project']);
    }

    public function test_a_form_with_only_a_flyer_window_cannot_go_for_approval_until_time_and_timezone_are_set(): void
    {
        $form = $this->makeForm(['window_start_date' => '2026-12-01', 'window_end_date' => '2026-12-15', 'opens_at' => null, 'closes_at' => null]);

        $this->asUser($this->member)->postJson("/api/registration/forms/{$form->id}/submit-for-approval")->assertStatus(422);

        $form->update(['opens_at' => '2026-12-01 00:00:00', 'closes_at' => '2026-12-16 00:00:00']);
        $this->asUser($this->member)->postJson("/api/registration/forms/{$form->id}/submit-for-approval")->assertOk();
    }

    // ── export ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function test_only_lead_and_management_may_export_and_the_csv_hides_internal_data_and_formulas(): void
    {
        $f = $this->publishedForm();
        $r = $this->submitApplication($f, $this->validAnswers(['full_name' => '=HYPERLINK("http://evil")']));
        $app = \App\Models\RegistrationFormSubmission::where('reference', $r['reference'])->firstOrFail();
        $this->asUser($this->lead)->postJson("/api/registration/form-applications/{$app->id}/notes", ['note' => 'SECRET-INTERNAL-NOTE'])->assertSuccessful();

        $this->asUser($this->member)->get('/api/registration/form-applications-export')->assertForbidden();
        $this->asUser($this->financial)->get('/api/registration/form-applications-export')->assertForbidden();

        $res = $this->asUser($this->lead)->get('/api/registration/form-applications-export');
        $res->assertOk();
        $csv = $res->streamedContent();
        $this->assertStringContainsString($r['reference'], $csv);
        $this->assertStringNotContainsString('SECRET-INTERNAL-NOTE', $csv);
        $this->assertStringNotContainsString($r['access_token'], $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv, 'formula cells are neutralised');
        $this->assertTrue(\App\Models\RegistrationFormSubmissionEvent::where('submission_id', $app->id)->where('type', 'exported')->where('visibility', 'staff')->exists());
    }
}
