<?php
// LOCATION: tests/Feature/Forms/FormDefaultsArchiveStorageTest.php   (NEW — Management's final instruction: team control, timezone, archiving, Cloudinary rules)
// WRITTEN, NOT EXECUTED in the build environment (no PHP runtime) — see the report.

namespace Tests\Feature\Forms;

use App\Models\RegistrationForm;
use App\Models\RegistrationFormEvent;
use App\Models\RegistrationFormFile;
use App\Models\RegistrationFormSubmission;
use App\Models\RegistrationFormVersion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class FormDefaultsArchiveStorageTest extends FormsTestCase
{
    // ── Registration Team configures everything; Management publishes ──────────────────────────────────────────────────────────────
    public function test_registration_team_configures_a_form_end_to_end_and_only_management_publishes(): void
    {
        $id = $this->asUser($this->member)->postJson('/api/registration/forms', [
            'title' => 'SSI Test Programme', 'category' => 'programme', 'programme_name' => 'Test', 'description' => 'D', 'instructions' => 'Read first.',
            'purpose' => 'P', 'target_audience' => 'Everyone', 'eligibility_notes' => 'Set by the team.', 'review_criteria' => 'Completeness', 'responsible_department' => 'Registration Team',
            'timezone' => 'Africa/Lagos', 'opens_at' => '2026-12-01T00:00', 'closes_at' => '2026-12-16T00:00',
        ])->assertCreated()->json('data.id');

        $this->asUser($this->member)->putJson("/api/registration/forms/{$id}/fields", ['fields' => [
            ['key' => 'full_name', 'label' => 'Full name', 'type' => 'text', 'required' => true, 'maps_to' => 'applicant_name'],
            ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true, 'maps_to' => 'applicant_email'],
            ['key' => 'doc', 'label' => 'Certificate', 'type' => 'file', 'required' => false, 'validation' => ['allowed_ext' => ['pdf', 'png'], 'max_kb' => 2048, 'max_files' => 2]],
            ['key' => 'why', 'label' => 'Why?', 'type' => 'textarea', 'required' => false, 'show_if' => ['field' => 'full_name', 'op' => 'filled']],
        ]])->assertOk();
        // reorder + rename + change optionality
        $this->asUser($this->member)->putJson("/api/registration/forms/{$id}/fields", ['fields' => [
            ['key' => 'email', 'label' => 'Your email address', 'type' => 'email', 'required' => true, 'maps_to' => 'applicant_email'],
            ['key' => 'full_name', 'label' => 'Full name', 'type' => 'text', 'required' => false, 'maps_to' => 'applicant_name'],
        ]])->assertOk()->assertJsonPath('data.fields.0.label', 'Your email address');

        $this->asUser($this->member)->getJson("/api/registration/forms/{$id}/preview")->assertOk();
        $this->asUser($this->member)->postJson("/api/registration/forms/{$id}/submit-for-approval")->assertOk();

        // Nothing is live until someone with the publish ability publishes it (Dec 2026: the Registration Team may; Management always may).
        $this->assertSame('pending_approval', RegistrationForm::find($id)->status);
        $this->getJson('/api/public/registration-forms')->assertOk()->assertJsonMissing(['title' => 'SSI Test Programme']);

        $this->asUser($this->lead)->postJson("/api/registration/forms/{$id}/publish")->assertOk()->assertJsonPath('data.status', 'published');
    }

    public function test_dates_are_entered_in_the_forms_timezone_and_stored_as_utc(): void
    {
        $f = $this->makeForm();
        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}", ['timezone' => 'Africa/Lagos', 'opens_at' => '2026-12-01T00:00', 'closes_at' => '2026-12-16T00:00'])->assertOk();
        $f->refresh();
        $this->assertSame('2026-11-30 23:00:00', $f->opens_at->utc()->format('Y-m-d H:i:s'));   // WAT = UTC+1
        $this->assertSame('2026-12-15 23:00:00', $f->closes_at->utc()->format('Y-m-d H:i:s'));

        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}", ['timezone' => 'America/New_York', 'opens_at' => '2026-12-01T00:00'])->assertOk();
        $this->assertSame('2026-12-01 05:00:00', $f->fresh()->opens_at->utc()->format('Y-m-d H:i:s'));

        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}", ['opens_at' => '2026-12-01T00:00:00+00:00'])->assertOk();   // explicit offset wins
        $this->assertSame('2026-12-01 00:00:00', $f->fresh()->opens_at->utc()->format('Y-m-d H:i:s'));

        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}", ['timezone' => 'Mars/Olympus'])->assertStatus(422)->assertJsonValidationErrors('timezone');
    }

    public function test_new_forms_default_to_africa_lagos(): void
    {
        $this->asUser($this->member)->postJson('/api/registration/forms', ['title' => 'Tz default', 'category' => 'other'])->assertCreated()->assertJsonPath('data.timezone', 'Africa/Lagos');
    }

    public function test_a_form_opens_and_closes_exactly_at_its_configured_instants(): void
    {
        $f = $this->publishedForm(['timezone' => 'Africa/Lagos', 'opens_at' => '2026-11-30 23:00:00', 'closes_at' => '2026-12-15 23:00:00']);   // 1 Dec 00:00 – 16 Dec 00:00 WAT

        Carbon::setTestNow('2026-11-30 22:59:59');   // 23:59:59 WAT on 30 Nov
        $this->assertSame('opens_soon', $f->fresh()->availability());
        $this->apply($f, $this->validAnswers())->assertStatus(422)->assertJsonPath('code', 'not_open');

        Carbon::setTestNow('2026-11-30 23:00:00');   // 00:00 WAT 1 Dec
        $this->assertSame('open', $f->fresh()->availability());

        Carbon::setTestNow('2026-12-15 22:59:59');   // 23:59:59 WAT on 15 Dec — still inclusive
        $this->assertSame('open', $f->fresh()->availability());
        $this->apply($f, $this->validAnswers())->assertStatus(201);

        Carbon::setTestNow('2026-12-15 23:00:00');   // 00:00 WAT 16 Dec
        $this->assertSame('closed', $f->fresh()->availability());
        $this->apply($f, $this->validAnswers(['email' => 'late@example.test']))->assertStatus(422)->assertJsonPath('code', 'closed');
        Carbon::setTestNow();
    }

    public function test_a_live_forms_audience_is_changed_by_the_registration_team_or_management_only(): void
    {
        $f = $this->publishedForm(['category' => 'programme']);   // programme form: the Recruitment form's audience is locked to public (Dec 2026)
        $this->asUser($this->financial)->putJson("/api/registration/forms/{$f->id}", ['visibility_investor' => true])->assertStatus(403);
        $this->app['auth']->forgetGuards();
        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}", ['visibility_investor' => true])->assertOk();
        $this->asUser($this->lead)->putJson("/api/registration/forms/{$f->id}", ['instructions' => 'Updated by the lead'])->assertOk();
        $this->asUser($this->admin)->putJson("/api/registration/forms/{$f->id}", ['visibility_investor' => false])->assertOk();

        // the team's own route: unpublish → change → submit for approval
        $this->asUser($this->lead)->postJson("/api/registration/forms/{$f->id}/unpublish", ['reason' => 'Audience change'])->assertOk();
        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}", ['visibility_investor' => false])->assertOk();
        $this->asUser($this->member)->postJson("/api/registration/forms/{$f->id}/submit-for-approval")->assertOk();
    }

    // ── archiving ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function test_archiving_needs_a_reason_and_the_right_role_and_notifies_management(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $f = $this->publishedForm();

        $this->asUser($this->member)->postJson("/api/registration/forms/{$f->id}/archive", ['reason' => 'Done'])->assertStatus(403);
        $this->asUser($this->lead)->postJson("/api/registration/forms/{$f->id}/archive", [])->assertStatus(422);
        $this->asUser($this->lead)->postJson("/api/registration/forms/{$f->id}/archive", ['reason' => 'Programme ended'])->assertOk()->assertJsonPath('data.status', 'archived');

        $f->refresh();
        $this->assertNotNull($f->archived_at);
        $this->assertSame('Programme ended', $f->archive_reason);
        $this->assertSame('published', $f->status_before_archive);
        \Illuminate\Support\Facades\Notification::assertSentTo($this->admin, \App\Notifications\RegistrationAlertNotification::class);
        $this->assertTrue(RegistrationFormEvent::where('form_id', $f->id)->where('type', 'archived')->exists());
    }

    public function test_an_archived_form_is_offline_and_cannot_be_edited_toggled_or_published(): void
    {
        $f = $this->publishedForm(['slug' => 'will-archive']);
        $this->asUser($this->admin)->postJson("/api/registration/forms/{$f->id}/archive", ['reason' => 'Superseded'])->assertOk();

        $this->getJson('/api/public/registration-forms')->assertOk()->assertJsonMissing(['slug' => 'will-archive']);
        $this->getJson('/api/public/registration-forms/will-archive')->assertNotFound();
        $this->apply($f, $this->validAnswers())->assertNotFound();

        $this->asUser($this->admin)->putJson("/api/registration/forms/{$f->id}", ['instructions' => 'x'])->assertStatus(409);
        $this->asUser($this->admin)->putJson("/api/registration/forms/{$f->id}/fields", ['fields' => []])->assertStatus(409);
        $this->asUser($this->admin)->postJson("/api/registration/forms/{$f->id}/enabled", ['enabled' => false])->assertStatus(409);
        $this->asUser($this->admin)->postJson("/api/registration/forms/{$f->id}/publish")->assertStatus(409);
        $this->asUser($this->member)->postJson("/api/registration/forms/{$f->id}/submit-for-approval")->assertStatus(409);

        // tucked away from the default list, but never lost
        $this->assertNotContains($f->id, array_column($this->asUser($this->lead)->getJson('/api/registration/forms')->json('data'), 'id'));
        $this->assertContains($f->id, array_column($this->asUser($this->lead)->getJson('/api/registration/forms?status=archived')->json('data'), 'id'));
    }

    public function test_archiving_deletes_nothing_and_applicants_can_still_track_and_staff_still_see_documents(): void
    {
        $f = $this->publishedForm();
        $r = $this->submitApplication($f, null, ['cv' => [$this->pdf('cv.pdf')]]);
        $sub = RegistrationFormSubmission::where('reference', $r['reference'])->firstOrFail();
        $file = RegistrationFormFile::firstOrFail();
        $events = RegistrationFormEvent::where('form_id', $f->id)->count();
        RegistrationFormVersion::create(['form_id' => $f->id, 'version' => 1, 'published_by' => $this->admin->id, 'published_at' => now(), 'created_at' => now(), 'snapshot' => ['x' => 1]]);

        $this->asUser($this->lead)->postJson("/api/registration/forms/{$f->id}/archive", ['reason' => 'Closed programme'])->assertOk();

        $this->assertSame(1, RegistrationFormSubmission::count());
        $this->assertSame(1, RegistrationFormFile::count());
        $this->assertSame(1, RegistrationFormVersion::where('form_id', $f->id)->count());
        $this->assertGreaterThan($events, RegistrationFormEvent::where('form_id', $f->id)->count());   // history only grew
        Storage::disk('forms_private')->assertExists($file->path);

        $this->statusCall($r['reference'], $r['access_token'])->assertOk();                                                                         // applicant tracking still works
        $this->asUser($this->lead)->getJson("/api/registration/form-applications/{$sub->id}")->assertOk();                                          // staff can still work it
        $this->asUser($this->lead)->get("/api/registration/form-applications/{$sub->id}/files/{$file->id}")->assertOk();                            // and read the document
    }

    public function test_only_management_can_restore_and_a_restored_form_is_not_live(): void
    {
        $f = $this->publishedForm(['slug' => 'restore-me']);
        $this->asUser($this->lead)->postJson("/api/registration/forms/{$f->id}/archive", ['reason' => 'Paused'])->assertOk();

        $this->asUser($this->lead)->postJson("/api/registration/forms/{$f->id}/restore")->assertStatus(403);
        $this->asUser($this->admin)->postJson("/api/registration/forms/{$f->id}/restore")->assertOk()->assertJsonPath('data.status', 'unpublished');
        $f->refresh();
        $this->assertNull($f->archived_at);
        $this->getJson('/api/public/registration-forms/restore-me')->assertNotFound();   // going live again still needs Management to publish
        $this->asUser($this->admin)->postJson("/api/registration/forms/{$f->id}/restore")->assertStatus(409);
    }

    // ── Cloudinary rules: no silent fallback, honest errors, limits ────────────────────────────────────────────────────────────────
    public function test_a_storage_failure_returns_503_keeps_nothing_logs_it_and_never_falls_back_to_another_disk(): void
    {
        $f = $this->publishedForm();
        Log::spy();
        Storage::shouldReceive('disk')->with('forms_private')->andThrow(new \RuntimeException('cloudinary://key:SECRETVALUE1234@cloud timed out'));
        Storage::shouldReceive('disk')->with('local')->never();
        Storage::shouldReceive('disk')->with('public')->never();
        Storage::shouldReceive('disk')->with('registration_applications')->never();

        $this->apply($f, $this->validAnswers(), ['cv' => [$this->pdf('cv.pdf')]])
            ->assertStatus(503)->assertJsonPath('code', 'storage_unavailable');

        $this->assertSame(0, RegistrationFormSubmission::count(), 'the failed upload must not leave a half-submitted application');
        $this->assertSame(0, RegistrationFormFile::count(), 'a file must never be reported as stored');
        Log::shouldHaveReceived('error')->withArgs(fn ($msg, $ctx = []) => str_contains($msg, 'storage FAILED') && ! str_contains(json_encode($ctx), 'SECRETVALUE1234'))->atLeast()->once();
    }

    public function test_production_refuses_uploads_when_cloudinary_is_not_the_document_disk(): void
    {
        $f = $this->publishedForm();
        $this->app->detectEnvironment(fn () => 'production');
        config(['forms.files.require_cloudinary_in_production' => true]);   // test disk 'forms_private' is a local fake, not Cloudinary

        $this->apply($f, $this->validAnswers(), ['cv' => [$this->pdf('cv.pdf')]])->assertStatus(503)->assertJsonPath('code', 'storage_unavailable');
        $this->assertSame(0, RegistrationFormFile::count());
        Storage::disk('forms_private')->assertDirectoryEmpty('.');
    }

    public function test_production_refuses_cloudinary_without_credentials_or_with_encryption_off(): void
    {
        // Applicant documents now require PRIVATE delivery ('cloudinary_private'); see Tests\Feature\Forms\RegistrationPrivateDeliveryTest.
        $this->app->detectEnvironment(fn () => 'production');
        config(['forms.files.disk' => 'cloudinary_private', 'cloudinary.cloud_url' => 'cloudinary://:@']);
        $this->assertStringContainsString('CLOUDINARY_URL', \App\Services\Forms\StorageHealth::configProblem('documents'));

        config(['cloudinary.cloud_url' => 'cloudinary://k:s@c', 'forms.files.encrypt' => false]);
        $this->assertStringContainsString('encryption', \App\Services\Forms\StorageHealth::configProblem('documents'));

        config(['forms.files.encrypt' => true]);
        $this->assertNull(\App\Services\Forms\StorageHealth::configProblem('documents'));

        // The PUBLIC Cloudinary disk is refused for documents even with credentials and encryption (encryption alone is not privacy).
        config(['forms.files.disk' => 'cloudinary', 'filesystems.disks.cloudinary' => ['driver' => 'cloudinary', 'url' => 'cloudinary://k:s@c']]);
        $this->assertStringContainsString('private delivery', \App\Services\Forms\StorageHealth::configProblem('documents'));
        // Flyers and banners stay public marketing assets on the public disk.
        config(['forms.media.disk' => 'cloudinary']);
        $this->assertNull(\App\Services\Forms\StorageHealth::configProblem('media'));
    }

    public function test_the_largest_allowed_upload_still_fits_cloudinary_once_encrypted(): void
    {
        $store = app(\App\Services\Forms\FormFileStore::class);
        foreach ([10485760, 20971520, 41943040] as $cap) {   // Free / Plus / Advanced
            config(['forms.files.max_object_bytes' => $cap, 'forms.files.max_kb' => 99999, 'forms.files.encrypt' => true]);
            $kb = $store->effectiveMaxKb();
            $this->assertLessThanOrEqual($cap, \App\Services\Forms\FormFileStore::encryptedSize($kb * 1024), "cap {$cap}");
            $this->assertGreaterThan($cap, \App\Services\Forms\FormFileStore::encryptedSize(($kb + 64) * 1024), 'the limit is not needlessly low');
        }
        config(['forms.files.max_object_bytes' => 10485760, 'forms.files.max_kb' => 5120]);
        $this->assertSame(5120, $store->effectiveMaxKb(), 'the default 5 MB limit fits the free plan');
    }

    public function test_the_encrypted_size_estimate_is_not_an_underestimate(): void
    {
        foreach ([1, 1000, 65536, 1048576] as $n) {
            $actual = strlen(\Illuminate\Support\Facades\Crypt::encryptString(random_bytes($n)));
            $this->assertGreaterThanOrEqual($actual, \App\Services\Forms\FormFileStore::encryptedSize($n), "n={$n}");
        }
    }

    public function test_storage_health_is_visible_to_staff_and_reports_a_working_disk(): void
    {
        $this->asUser($this->member)->getJson('/api/registration/forms-storage-health')->assertOk()->assertJsonPath('data.status', 'ok');
        $this->asGuest()->getJson('/api/registration/forms-storage-health')->assertStatus(401);
        $this->asUser($this->financial)->getJson('/api/registration/forms-storage-health')->assertStatus(403);
    }

    public function test_flyer_upload_failure_is_a_503_and_leaves_no_record(): void
    {
        Storage::shouldReceive('disk')->with('forms_media')->andThrow(new \RuntimeException('down'));
        $this->asUser($this->member)->post('/api/registration/form-media', ['file' => \Illuminate\Http\UploadedFile::fake()->image('flyer.png', 600, 600), 'name' => 'F'], ['Accept' => 'application/json'])
            ->assertStatus(503)->assertJsonPath('code', 'storage_unavailable');
        $this->assertSame(0, \App\Models\RegistrationFormMedia::count());
    }

    // ── retry safety / failed-upload recovery ─────────────────────────────────────────────────────────────────────────────────────
    public function test_a_retry_with_the_same_key_returns_the_same_application_and_code_and_creates_nothing_new(): void
    {
        $f = $this->publishedForm();
        $key = 'retry-key-0123456789abcdef';

        $first = $this->apply($f, $this->validAnswers(), ['cv' => [$this->pdf('cv.pdf')]], ['submission_key' => $key])->assertStatus(201)->json();
        $again = $this->apply($f, $this->validAnswers(), ['cv' => [$this->pdf('cv.pdf')]], ['submission_key' => $key])->assertStatus(200)->json();

        $this->assertSame($first['reference'], $again['reference']);
        $this->assertSame($first['access_token'], $again['access_token']);
        $this->assertSame(1, RegistrationFormSubmission::count());
        $this->assertSame(1, RegistrationFormFile::count(), 'the retry must not store the document a second time');
        $this->statusCall($again['reference'], $again['access_token'])->assertOk();

        $other = $this->apply($f, $this->validAnswers(['email' => 'other@example.test']), [], ['submission_key' => 'another-key-0123456789abcd'])->assertStatus(201)->json();
        $this->assertNotSame($first['reference'], $other['reference']);
        $this->assertSame(2, RegistrationFormSubmission::count());
    }

    public function test_the_applicant_can_retry_after_a_storage_outage_without_duplicates_or_leftovers(): void
    {
        $f = $this->publishedForm();
        $key = 'outage-key-0123456789abcdef';

        Storage::shouldReceive('disk')->with('forms_private')->andThrow(new \RuntimeException('cloudinary unavailable'));
        $this->apply($f, $this->validAnswers(), ['cv' => [$this->pdf('cv.pdf')]], ['submission_key' => $key])->assertStatus(503);
        $this->assertSame(0, RegistrationFormSubmission::count());
        $this->assertSame(0, RegistrationFormFile::count());

        Storage::swap(new \Illuminate\Filesystem\FilesystemManager(app()));   // drop the outage mock
        Storage::fake('forms_private');   // storage is back
        $ok = $this->apply($f, $this->validAnswers(), ['cv' => [$this->pdf('cv.pdf')]], ['submission_key' => $key])->assertStatus(201)->json();

        $this->assertSame(1, RegistrationFormSubmission::count());
        $this->assertSame(1, RegistrationFormFile::count());
        Storage::disk('forms_private')->assertExists(RegistrationFormFile::firstOrFail()->path);
        $this->statusCall($ok['reference'], $ok['access_token'])->assertOk();
    }

    public function test_failed_uploads_do_not_use_up_the_daily_submission_allowance(): void
    {
        config(['forms.throttle.daily_submissions_per_ip' => 2]);
        $f = $this->publishedForm();

        Storage::shouldReceive('disk')->with('forms_private')->andThrow(new \RuntimeException('down'));
        for ($i = 0; $i < 4; $i++) {
            $this->apply($f, $this->validAnswers(), ['cv' => [$this->pdf('cv.pdf')]])->assertStatus(503);
        }
        Storage::swap(new \Illuminate\Filesystem\FilesystemManager(app()));   // drop the outage mock
        Storage::fake('forms_private');

        $this->apply($f, $this->validAnswers(['email' => 'a1@example.test']))->assertStatus(201);
        $this->apply($f, $this->validAnswers(['email' => 'a2@example.test']))->assertStatus(201);
        $this->apply($f, $this->validAnswers(['email' => 'a3@example.test']))->assertStatus(429);
    }

    public function test_an_object_that_does_not_read_back_intact_is_never_recorded_and_is_cleaned_up(): void
    {
        $f = $this->publishedForm();
        $deleted = [];
        $disk = \Mockery::mock();
        $disk->shouldReceive('put')->andReturn(true);
        $disk->shouldReceive('get')->andReturn('tampered-or-truncated');
        $disk->shouldReceive('delete')->andReturnUsing(function ($path) use (&$deleted) { $deleted[] = $path; return true; });
        Storage::shouldReceive('disk')->with('forms_private')->andReturn($disk);

        $this->apply($f, $this->validAnswers(), ['cv' => [$this->pdf('cv.pdf')]])->assertStatus(503)->assertJsonPath('code', 'storage_unavailable');

        $this->assertSame(0, RegistrationFormSubmission::count());
        $this->assertSame(0, RegistrationFormFile::count());
        $this->assertNotEmpty($deleted, 'the unverified object must be removed again');
    }

    public function test_when_the_second_file_fails_the_first_stored_file_is_removed_and_nothing_is_recorded(): void
    {
        $f = $this->publishedForm();
        $written = []; $deleted = []; $puts = 0;
        $disk = \Mockery::mock();
        $disk->shouldReceive('put')->andReturnUsing(function ($path, $stream) use (&$written, &$puts) {
            if (++$puts === 2) { throw new \RuntimeException('cloudinary dropped the second upload'); }
            $written[$path] = stream_get_contents($stream);
            return true;
        });
        $disk->shouldReceive('get')->andReturnUsing(fn ($path) => $written[$path] ?? null);
        $disk->shouldReceive('delete')->andReturnUsing(function ($path) use (&$deleted) { $deleted[] = $path; return true; });
        Storage::shouldReceive('disk')->with('forms_private')->andReturn($disk);

        $this->apply($f, $this->validAnswers(), ['cv' => [$this->pdf('a.pdf'), $this->pdf('b.pdf')]])->assertStatus(503);

        $this->assertSame(0, RegistrationFormSubmission::count());
        $this->assertSame(0, RegistrationFormFile::count());
        $this->assertContains(array_key_first($written), $deleted, 'the first file was stored, so it must be deleted when the application is rolled back');
    }

    // ── retention: nothing that is audit history can be deleted ───────────────────────────────────────────────────────────────────
    public function test_forms_submissions_documents_and_history_cannot_be_deleted(): void
    {
        $f = $this->publishedForm();
        $this->submitApplication($f, null, ['cv' => [$this->pdf('cv.pdf')]]);
        $sub = RegistrationFormSubmission::firstOrFail();
        app(\App\Services\Forms\FormDefinitionService::class)->audit($f, 'published', $this->admin);   // publishedForm() skips the service, so record one form-history entry

        foreach ([$f, $sub, RegistrationFormFile::firstOrFail(), $sub->events()->firstOrFail(), RegistrationFormEvent::where('form_id', $f->id)->firstOrFail()] as $model) {
            try { $model->delete(); $this->fail(get_class($model) . ' must not be deletable'); } catch (\LogicException) { $this->addToAssertionCount(1); }
        }
        $this->expectException(\Illuminate\Database\QueryException::class);   // and the database refuses it even if the model guard is bypassed
        \Illuminate\Support\Facades\DB::table('registration_forms')->where('id', $f->id)->delete();
    }

    // ── migration of existing files ──────────────────────────────────────────────────────────────────────────────────────────────
    public function test_migrate_files_is_safe_to_re_run_and_handles_a_corrupt_original(): void
    {
        [, , $file] = $this->oneApplicationWithCv();
        Storage::fake('forms_target');
        config(['filesystems.disks.forms_target' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/forms_target')]]);

        $this->artisan('registration:migrate-files', ['--to' => 'forms_target', '--dry-run' => true])->assertSuccessful();
        $this->assertSame('forms_private', $file->fresh()->disk, 'a dry run changes nothing');

        $this->artisan('registration:migrate-files', ['--to' => 'forms_target'])->assertSuccessful();
        $after = $file->fresh();
        $this->artisan('registration:migrate-files', ['--to' => 'forms_target'])->assertSuccessful();   // second run: nothing left to do
        $this->assertSame($after->path, $file->fresh()->path, 're-running must not create a second copy or change the record');
        $this->assertSame(1, RegistrationFormFile::count());

        // a corrupt original is reported, left untouched, and the command exits non-zero
        Storage::disk('forms_target')->put($after->path, 'corrupt');
        $after->update(['disk' => 'forms_private']);
        Storage::disk('forms_private')->put($after->path, 'corrupt');
        $this->artisan('registration:migrate-files', ['--to' => 'forms_target'])->assertFailed();
        $this->assertSame('forms_private', $after->fresh()->disk);
    }

    // ── verify-storage must fail loudly ────────────────────────────────────────────────────────────────────────────────────────────
    public function test_verify_storage_fails_when_credentials_are_missing(): void
    {
        config(['forms.files.disk' => 'cloudinary', 'forms.media.disk' => 'cloudinary', 'filesystems.disks.cloudinary' => ['driver' => 'cloudinary', 'url' => null]]);
        $this->artisan('registration:verify-storage')->assertFailed();
    }

    public function test_verify_storage_fails_when_the_upload_fails(): void
    {
        Storage::shouldReceive('disk')->with('forms_private')->andThrow(new \RuntimeException('upload refused'));
        Storage::shouldReceive('disk')->with('forms_media')->andThrow(new \RuntimeException('upload refused'));
        $this->artisan('registration:verify-storage', ['--allow-local' => true])->assertFailed();
    }

    public function test_verify_storage_fails_when_the_read_back_does_not_match(): void
    {
        $disk = \Mockery::mock();
        $disk->shouldReceive('put')->andReturn(true);
        $disk->shouldReceive('get')->andReturn('something else');
        $disk->shouldReceive('delete')->andReturn(true);
        $disk->shouldReceive('exists')->andReturn(false);
        Storage::shouldReceive('disk')->andReturn($disk);
        $this->artisan('registration:verify-storage', ['--allow-local' => true])->assertFailed();
    }

    public function test_verify_storage_fails_when_the_test_object_cannot_be_cleaned_up(): void
    {
        $store = [];
        $disk = \Mockery::mock();
        $disk->shouldReceive('put')->andReturnUsing(function ($p, $stream) use (&$store) { $store[$p] = stream_get_contents($stream); return true; });
        $disk->shouldReceive('get')->andReturnUsing(fn ($p) => $store[$p] ?? null);
        $disk->shouldReceive('exists')->andReturn(true);   // still there after delete
        $disk->shouldReceive('delete')->andReturn(true);
        $disk->shouldReceive('url')->andThrow(new \RuntimeException('no url'));
        Storage::shouldReceive('disk')->andReturn($disk);
        $this->artisan('registration:verify-storage', ['--allow-local' => true])->assertFailed();
    }

    public function test_verify_storage_flags_a_disk_that_publicly_serves_readable_documents(): void
    {
        config(['forms.files.encrypt' => false]);   // unencrypted documents on a publicly reachable URL
        \Illuminate\Support\Facades\Http::fake(fn ($request) => \Illuminate\Support\Facades\Http::response($GLOBALS['__verify_plain'] ?? '', 200));
        $store = [];
        $disk = \Mockery::mock();
        $disk->shouldReceive('put')->andReturnUsing(function ($p, $stream) use (&$store) { $store[$p] = stream_get_contents($stream); $GLOBALS['__verify_plain'] = $store[$p]; return true; });
        $disk->shouldReceive('get')->andReturnUsing(fn ($p) => $store[$p] ?? null);
        $disk->shouldReceive('exists')->andReturn(false);
        $disk->shouldReceive('delete')->andReturn(true);
        $disk->shouldReceive('url')->andReturn('https://res.cloudinary.example/raw/upload/x.bin');
        Storage::shouldReceive('disk')->andReturn($disk);

        $this->artisan('registration:verify-storage', ['--allow-local' => true])->assertFailed();
        unset($GLOBALS['__verify_plain']);
    }
}
