<?php
// The three security corrections of 2 Dec 2026:
//   A. registration:migrate-files never deletes an original unless the record verifiably references the verified copy (and only when asked);
//   B. the storage health check removes its throw-away object on EVERY exit path and fails if it cannot;
//   C. real document downloads use an explicit, short, fail-closed signed-link expiry; signed links never leave the server.
//
// HONESTY NOTE: A and B use the in-memory Tests\Support\FakeCloudinaryRawClient (application logic only). C's
// test_the_real_installed_sdk_* tests use the REAL installed Cloudinary SDK to sign links (pure computation, no network) and are skipped if the
// SDK is not installed. Whether Cloudinary REJECTS expired / tampered links can only be proven against the real service:
// `php artisan registration:verify-document-privacy` on staging.

namespace Tests\Feature\Forms;

use App\Models\RegistrationDocumentMigration;
use App\Models\RegistrationFormFile;
use App\Services\Applicant\Storage\CloudinaryRawClient;
use App\Services\Applicant\Storage\SdkCloudinaryRawClient;
use App\Services\Forms\FormFileStore;
use App\Services\Forms\RegistrationDocumentDisk;
use App\Services\Forms\StorageHealth;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeCloudinaryRawClient;

class RegistrationSecurityCorrectionsTest extends FormsTestCase
{
    private FakeCloudinaryRawClient $cld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cld = new FakeCloudinaryRawClient();
        $this->app->instance(CloudinaryRawClient::class, $this->cld);
        config(['cloudinary.cloud_url' => 'cloudinary://123456789012345:topsecretvalue@demo-cloud', 'forms.files.disk' => RegistrationDocumentDisk::PRIVATE]);
    }

    /** A document uploaded the OLD way (on the "public" disk, here the local fake forms_private). */
    private function legacyDocument(): RegistrationFormFile
    {
        config(['forms.files.disk' => 'forms_private']);
        $this->submitApplication($this->publishedForm(), null, ['cv' => [$this->pdf('cv.pdf')]]);
        config(['forms.files.disk' => RegistrationDocumentDisk::PRIVATE]);
        return RegistrationFormFile::firstOrFail();
    }

    private function migrate(array $opts = [])
    {
        return $this->artisan('registration:migrate-files', ['--to' => RegistrationDocumentDisk::PRIVATE] + $opts);
    }

    private function assertUntouched(RegistrationFormFile $before): void
    {
        $now = $before->fresh();
        $this->assertSame(['forms_private', $before->path], [$now->disk, $now->path], 'record unchanged');
        Storage::disk('forms_private')->assertExists($before->path);   // original preserved
    }

    // ═══ A. migration safety ═══════════════════════════════════════════════════════════════════════════════════════════════════

    public function test_successful_migration_repoints_the_record_and_preserves_the_original_by_default(): void
    {
        $f = $this->legacyDocument();
        $this->migrate()->assertSuccessful();

        $now = $f->fresh();
        $this->assertSame(RegistrationDocumentDisk::PRIVATE, $now->disk);
        $this->assertArrayHasKey(RegistrationDocumentDisk::publicId($now->path), $this->cld->objects);
        Storage::disk('forms_private')->assertExists($f->path);                       // NOT deleted without an explicit request
        $m = RegistrationDocumentMigration::sole();
        $this->assertSame(['copied', 'forms_private', $f->path, $now->path], [$m->status, $m->from_disk, $m->from_path, $m->to_path]);
        $r = $this->asUser($this->member)->get("/api/registration/form-applications/{$f->submission_id}/files/{$f->id}")->assertOk();
        $this->assertSame($f->sha256, hash('sha256', $r->getContent()));
    }

    public function test_sha256_mismatch_of_the_original_changes_nothing(): void
    {
        $f = $this->legacyDocument();
        Storage::disk('forms_private')->put($f->path, 'corrupt');
        $this->migrate()->assertFailed();

        $this->assertSame('forms_private', $f->fresh()->disk);
        $this->assertSame([], $this->cld->objects);
        $this->assertSame('failed', RegistrationDocumentMigration::sole()->status);
    }

    public function test_private_upload_failure_preserves_record_and_original(): void
    {
        $f = $this->legacyDocument();
        $this->cld->failUploadAfter = 0;
        $this->migrate()->assertFailed();
        $this->assertUntouched($f);
        $this->assertSame([], $this->cld->objects);
    }

    public function test_a_database_update_failure_removes_the_unused_copy_and_never_deletes_the_original(): void
    {
        $f = $this->legacyDocument();
        RegistrationFormFile::updating(function () { throw new \RuntimeException('simulated database failure'); });

        $this->migrate()->assertFailed();
        $this->assertUntouched($f);
        $this->assertSame([], $this->cld->objects, 'the verified but unreferenced copy was removed');
        $this->assertSame('failed', RegistrationDocumentMigration::sole()->status);
    }

    public function test_an_eloquent_event_cancelling_the_update_is_a_failure_then_a_retry_succeeds(): void
    {
        $f = $this->legacyDocument();
        $cancel = true;
        RegistrationFormFile::updating(function () use (&$cancel) { return $cancel ? false : null; });

        $this->migrate()->assertFailed();
        $this->assertUntouched($f);
        $this->assertSame([], $this->cld->objects);

        $cancel = false;                                     // retry after the cause is fixed
        $this->migrate()->assertSuccessful();
        $this->assertSame(RegistrationDocumentDisk::PRIVATE, $f->fresh()->disk);
        $m = RegistrationDocumentMigration::sole();
        $this->assertSame(['copied', 2], [$m->status, $m->attempts]);
        Storage::disk('forms_private')->assertExists($f->path);
    }

    public function test_repeated_runs_create_no_duplicate_records_or_objects_and_a_lost_db_write_reuses_the_verified_copy(): void
    {
        $f = $this->legacyDocument();
        $this->migrate()->assertSuccessful();
        $this->migrate()->assertSuccessful();               // nothing left to do
        $this->assertSame([1, 1, 1], [RegistrationFormFile::count(), count($this->cld->objects), RegistrationDocumentMigration::count()]);
        $uploads = $this->cld->uploads;

        // Simulate a crash after the private upload but before the DB write: the record points at the original again.
        DB::table('registration_form_files')->where('id', $f->id)->update(['disk' => 'forms_private', 'path' => $f->path]);
        $this->migrate()->assertSuccessful();
        $this->assertSame($uploads, $this->cld->uploads, 'the verified copy at the deterministic name was reused, not uploaded again');
        $this->assertSame([1, 1], [count($this->cld->objects), RegistrationDocumentMigration::count()]);
    }

    public function test_originals_are_deleted_only_by_the_explicit_purge_step_after_re_verification(): void
    {
        $f = $this->legacyDocument();
        $this->migrate()->assertSuccessful();

        $this->artisan('registration:migrate-files', ['--purge-originals' => true, '--dry-run' => true])->assertSuccessful();
        Storage::disk('forms_private')->assertExists($f->path);                     // dry run deletes nothing

        $this->cld->corrupt = true;                                                  // the copy no longer verifies -> refuse
        $this->artisan('registration:migrate-files', ['--purge-originals' => true])->assertFailed();
        Storage::disk('forms_private')->assertExists($f->path);
        $this->assertSame('purge_failed', RegistrationDocumentMigration::sole()->status);

        $this->cld->corrupt = false;                                                 // retry once the copy verifies
        $this->artisan('registration:migrate-files', ['--purge-originals' => true])->assertSuccessful();
        Storage::disk('forms_private')->assertMissing($f->path);
        $m = RegistrationDocumentMigration::sole();
        $this->assertSame('original_deleted', $m->status);
        $this->assertNotNull($m->original_deleted_at);

        $this->artisan('registration:migrate-files', ['--report' => true])->expectsOutputToContain('original_deleted')->assertSuccessful();
    }

    // ═══ A2. removal of immediate deletion; post-commit verification and recovery ═════════════════════════════════════════════

    public function test_the_copy_operation_has_no_immediate_deletion_path(): void
    {
        $this->assertFalse(
            $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->all()['registration:migrate-files']->getDefinition()->hasOption('delete-originals'),
            '--delete-originals must not exist'
        );
        $f = $this->legacyDocument();
        $this->migrate()->assertSuccessful();
        Storage::disk('forms_private')->assertExists($f->path);
        $this->artisan('registration:migrate-files', ['--to' => RegistrationDocumentDisk::PRIVATE, '--purge-originals' => true])->assertFailed();   // operations cannot be combined
        Storage::disk('forms_private')->assertExists($f->path);
    }

    /** Fake whose Nth download returns wrong bytes (the post-commit read-back when the target is new: #1 = verify, #2 = post-commit). */
    private function corruptNthDownload(int $nth): FakeCloudinaryRawClient
    {
        $cld = new class extends FakeCloudinaryRawClient {
            public int $n = 0; public int $bad = 0;
            public function download(string $publicId, ?int $ttlSeconds = null): string
            {
                return ++$this->n === $this->bad ? 'tampered' : parent::download($publicId, $ttlSeconds);
            }
        };
        $cld->bad = $nth;
        $this->app->instance(CloudinaryRawClient::class, $cld);
        $this->cld = $cld;
        return $cld;
    }

    public function test_a_committed_repoint_whose_post_commit_check_fails_is_verify_failed_not_failed_and_nothing_is_removed(): void
    {
        $f = $this->legacyDocument();
        $cld = $this->corruptNthDownload(2);

        $this->migrate()->assertFailed();
        $now = $f->fresh();
        $this->assertSame(RegistrationDocumentDisk::PRIVATE, $now->disk, 'the repoint committed');
        $m = RegistrationDocumentMigration::sole();
        $this->assertSame(['verify_failed', $now->path], [$m->status, $m->to_path]);
        $this->assertArrayHasKey(RegistrationDocumentDisk::publicId($now->path), $cld->objects, 'the referenced copy is NOT removed');
        Storage::disk('forms_private')->assertExists($f->path);                       // original preserved
    }

    public function test_purge_is_blocked_while_verify_failed_and_reconcile_settles_the_real_state(): void
    {
        $f = $this->legacyDocument();
        $this->corruptNthDownload(2);
        $this->migrate()->assertFailed();

        $this->artisan('registration:migrate-files', ['--purge-originals' => true])->expectsOutputToContain('NOT purge-eligible')->assertSuccessful();
        Storage::disk('forms_private')->assertExists($f->path);                       // blocked: nothing deleted
        $this->assertSame('verify_failed', RegistrationDocumentMigration::sole()->status);

        $this->artisan('registration:migrate-files', ['--reconcile' => true])->assertSuccessful();   // the copy actually reads back fine
        $this->assertSame('copied', RegistrationDocumentMigration::sole()->status);

        $this->artisan('registration:migrate-files', ['--purge-originals' => true])->assertSuccessful();
        Storage::disk('forms_private')->assertMissing($f->path);
        $this->assertSame('original_deleted', RegistrationDocumentMigration::sole()->status);
    }

    public function test_reconcile_reverts_a_record_pointing_at_a_bad_copy_and_a_retry_repairs_it_without_duplicates(): void
    {
        $f = $this->legacyDocument();
        $this->corruptNthDownload(2);
        $this->migrate()->assertFailed();
        $copyPath = $f->fresh()->path;
        $pid = RegistrationDocumentDisk::publicId($copyPath);
        $this->cld->objects[$pid] = 'garbage';                                          // the committed copy really IS bad

        $this->artisan('registration:migrate-files', ['--reconcile' => true])->assertSuccessful();
        $this->assertSame(['forms_private', $f->path], [$f->fresh()->disk, $f->fresh()->path], 'record pointed back at the verified original');
        $this->assertSame('failed', RegistrationDocumentMigration::sole()->status);
        $this->artisan('registration:migrate-files', ['--purge-originals' => true])->assertSuccessful();
        Storage::disk('forms_private')->assertExists($f->path);                       // never purged in this state

        $this->cld->bad = 0;                                                            // storage healthy again; plain retry of the copy
        $this->migrate()->assertSuccessful();
        $now = $f->fresh();
        $this->assertSame([RegistrationDocumentDisk::PRIVATE, $copyPath], [$now->disk, $now->path], 'same deterministic name');
        $this->assertSame($f->sha256, hash('sha256', \Illuminate\Support\Facades\Crypt::decryptString($this->cld->objects[$pid])), 'corrupt occupant replaced by a verified copy');
        $this->assertSame([1, 1, 1], [RegistrationFormFile::count(), count($this->cld->objects), RegistrationDocumentMigration::count()]);
        $this->assertSame('copied', RegistrationDocumentMigration::sole()->status);
    }

    public function test_reconcile_identifies_a_record_that_was_never_repointed(): void
    {
        $f = $this->legacyDocument();
        $cancel = true;
        RegistrationFormFile::updating(function () use (&$cancel) { return $cancel ? false : null; });
        $this->migrate()->assertFailed();
        $this->artisan('registration:migrate-files', ['--reconcile' => true])->expectsOutputToContain('not_migrated -> failed')->assertSuccessful();
        $this->assertSame('failed', RegistrationDocumentMigration::sole()->status);
        $this->assertSame('forms_private', $f->fresh()->disk);
    }

    // ═══ A3. deterministic target occupied by an existing object ═══════════════════════════════════════════════════════════════

    private function targetPid(RegistrationFormFile $f): string
    {
        $h = hash('sha256', 'ssi-registration-document-migration|' . $f->id . '|' . $f->sha256 . '|' . RegistrationDocumentDisk::PRIVATE);
        $uuid = substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20, 12);
        return RegistrationDocumentDisk::publicId($f->submission_id . '/' . $uuid . '.bin');
    }

    public function test_a_corrupt_unreferenced_occupant_is_removed_and_replaced_by_a_verified_copy(): void
    {
        $f = $this->legacyDocument();
        $pid = $this->targetPid($f);
        $this->cld->objects[$pid] = 'corrupt leftover';                                 // overwrite=false would otherwise keep this forever

        $this->migrate()->assertSuccessful();
        $this->assertContains($pid, $this->cld->deleted);
        $this->assertSame($f->sha256, hash('sha256', \Illuminate\Support\Facades\Crypt::decryptString($this->cld->objects[$pid])));
        $this->assertSame(RegistrationDocumentDisk::publicId($f->fresh()->path), $pid);
        $this->assertSame(1, RegistrationDocumentMigration::count());
    }

    public function test_a_corrupt_occupant_referenced_by_a_record_is_never_touched(): void
    {
        $f = $this->legacyDocument();
        $pid = $this->targetPid($f);
        $this->cld->objects[$pid] = 'someone else\'s object';
        $other = $f->replicate();
        $other->forceFill(['disk' => RegistrationDocumentDisk::PRIVATE, 'path' => substr($pid, strlen(RegistrationDocumentDisk::folder()) + 1), 'created_at' => now()])->save();

        $this->migrate()->assertFailed();
        $this->assertSame('someone else\'s object', $this->cld->objects[$pid]);
        $this->assertSame([], $this->cld->deleted);
        $this->assertUntouched($f);
        $this->assertSame('failed', RegistrationDocumentMigration::sole()->status);
    }

    public function test_failure_to_remove_a_corrupt_occupant_prevents_replacement(): void
    {
        $f = $this->legacyDocument();
        $pid = $this->targetPid($f);
        $this->cld->objects[$pid] = 'corrupt leftover';
        $this->cld->failDelete = true;

        $this->migrate()->assertFailed();
        $this->assertSame(0, $this->cld->uploads, 'no upload attempted');
        $this->assertSame('corrupt leftover', $this->cld->objects[$pid]);
        $this->assertUntouched($f);

        $this->cld->deleteIsNoop = true; $this->cld->failDelete = false;               // "deleted" but still there: still refused
        $this->migrate()->assertFailed();
        $this->assertSame(0, $this->cld->uploads);
        $this->assertSame(1, RegistrationDocumentMigration::count(), 'no duplicate tracking rows');
        $this->assertSame(2, RegistrationDocumentMigration::sole()->attempts);
    }

    public function test_retry_after_a_failed_upload_succeeds_with_one_tracking_row(): void
    {
        $f = $this->legacyDocument();
        $this->cld->failUploadAfter = 0;
        $this->migrate()->assertFailed();
        $this->cld->failUploadAfter = null;
        $this->migrate()->assertSuccessful();

        $this->assertSame(RegistrationDocumentDisk::PRIVATE, $f->fresh()->disk);
        $m = RegistrationDocumentMigration::sole();
        $this->assertSame(['copied', 2], [$m->status, $m->attempts]);
        $this->assertCount(1, $this->cld->objects);
    }

    // ═══ B. health-check cleanup ═══════════════════════════════════════════════════════════════════════════════════════════════

    private function roundTrip(): array
    {
        return StorageHealth::roundTrip(app(FormFileStore::class), RegistrationDocumentDisk::PRIVATE, true, true);
    }

    public function test_successful_health_check_removes_its_object(): void
    {
        [$ok, $detail] = $this->roundTrip();
        $this->assertTrue($ok, $detail);
        $this->assertSame([], $this->cld->objects);
        $this->assertCount(1, $this->cld->deleted);
    }

    public function test_failed_unsigned_access_check_still_cleans_up(): void
    {
        $this->cld->unsignedStatuses = ['upload' => 200, 'private' => 401, 'authenticated' => 401];
        [$ok, $detail] = $this->roundTrip();
        $this->assertFalse($ok);
        $this->assertStringContainsString('PUBLIC ACCESS POSSIBLE', $detail);
        $this->assertSame([], $this->cld->objects);
    }

    public function test_upload_failure_still_attempts_cleanup(): void
    {
        $this->cld->failUploadAfter = 0;
        [$ok] = $this->roundTrip();
        $this->assertFalse($ok);
        $this->assertCount(1, $this->cld->deleted, 'cleanup was attempted even though the upload failed');
    }

    public function test_read_back_failure_still_cleans_up(): void
    {
        $this->cld->failDownload = true;
        [$ok, $detail] = $this->roundTrip();
        $this->assertFalse($ok);
        $this->assertStringContainsString('read back', $detail);
        $this->assertSame([], $this->cld->objects);
    }

    public function test_an_exception_during_verification_still_cleans_up(): void
    {
        $cld = new class extends FakeCloudinaryRawClient {
            public int $n = 0;
            public function download(string $publicId, ?int $ttlSeconds = null): string
            {
                if (++$this->n === 2) throw new \LogicException('unexpected failure mid-verification');
                return parent::download($publicId, $ttlSeconds);
            }
        };
        $this->app->instance(CloudinaryRawClient::class, $cld);

        [$ok] = $this->roundTrip();
        $this->assertFalse($ok);
        $this->assertSame([], $cld->objects);
    }

    public function test_cleanup_failure_fails_the_health_check(): void
    {
        $this->cld->deleteIsNoop = true;                    // "deleted" but still there
        [$ok, $detail] = $this->roundTrip();
        $this->assertFalse($ok);
        $this->assertStringContainsString('CLEANUP FAILED', $detail);

        $this->cld->deleteIsNoop = false;
        $this->cld->failDelete = true;                      // delete throws
        [$ok, $detail] = $this->roundTrip();
        $this->assertFalse($ok);
        $this->assertStringContainsString('CLEANUP FAILED', $detail);
        $this->artisan('registration:verify-storage', ['--allow-local' => true])->assertFailed();
    }

    // ═══ C. explicit, fail-closed signed-link expiry ═══════════════════════════════════════════════════════════════════════════

    public function test_real_document_downloads_pass_the_configured_explicit_expiry(): void
    {
        config(['forms.files.signed_url_ttl_seconds' => 45]);
        $this->submitApplication($this->publishedForm(), null, ['cv' => [$this->pdf('cv.pdf')]]);
        $f = RegistrationFormFile::firstOrFail();
        $this->cld->downloadTtls = [];

        $this->asUser($this->member)->get("/api/registration/form-applications/{$f->submission_id}/files/{$f->id}")->assertOk();
        $this->assertSame([45], $this->cld->downloadTtls);

        config(['forms.files.signed_url_ttl_seconds' => 86400]);                       // never long-lived
        $this->assertSame(SdkCloudinaryRawClient::MAX_TTL, RegistrationDocumentDisk::signedUrlTtl());
    }

    public function test_expiry_check_rejects_links_without_the_exact_expiry_or_signature(): void
    {
        $t = 1_900_000_000;
        $this->assertTrue(SdkCloudinaryRawClient::carriesExpiry("https://api.cloudinary.com/v1_1/c/raw/download?expires_at={$t}&signature=abc", $t));
        $this->assertFalse(SdkCloudinaryRawClient::carriesExpiry('https://api.cloudinary.com/v1_1/c/raw/download?signature=abc', $t));
        $this->assertFalse(SdkCloudinaryRawClient::carriesExpiry('https://api.cloudinary.com/v1_1/c/raw/download?expires_at=' . ($t + 3600) . '&signature=abc', $t));
        $this->assertFalse(SdkCloudinaryRawClient::carriesExpiry("https://api.cloudinary.com/v1_1/c/raw/download?expires_at={$t}", $t));
    }

    public function test_an_sdk_that_ignores_the_expiry_fails_closed_and_nothing_is_fetched(): void
    {
        Http::fake();
        $client = new class extends SdkCloudinaryRawClient {
            public function capabilityProblems(): array { return []; }
            protected function rawPrivateDownloadUrl(string $publicId, array $options): string
            {
                return 'https://api.cloudinary.com/v1_1/demo/raw/download?public_id=x&signature=SIGMARKER123&api_key=1';   // expiry silently dropped
            }
        };
        try { $client->download('ssi/registration-documents/1/x.bin', 60); $this->fail('must refuse'); }
        catch (\RuntimeException $e) { $this->assertStringContainsString('did not apply the requested link expiry', $e->getMessage()); }
        Http::assertNothingSent();
    }

    public function test_a_missing_sdk_capability_fails_closed(): void
    {
        Http::fake();
        $client = new class extends SdkCloudinaryRawClient {
            public function capabilityProblems(): array { return ['UploadApi::privateDownloadUrl']; }
        };
        $this->expectException(\RuntimeException::class);
        try { $client->download('ssi/registration-documents/1/x.bin', 60); } finally { Http::assertNothingSent(); }
    }

    public function test_the_signed_link_never_reaches_the_browser_or_the_logs(): void
    {
        // Real SdkCloudinaryRawClient download()/signedDownloadUrl() code; only the transport ends (upload/exists/delete, signing, HTTP) are local.
        $client = new class extends SdkCloudinaryRawClient {
            public array $objects = []; public string $last = '';
            public function capabilityProblems(): array { return []; }
            public function upload(string $realPath, string $publicId): void { $this->objects[$publicId] = file_get_contents($realPath); }
            public function exists(string $publicId): bool { return isset($this->objects[$publicId]); }
            public function delete(string $publicId): void { unset($this->objects[$publicId]); }
            protected function rawPrivateDownloadUrl(string $publicId, array $options): string
            {
                $this->last = $publicId;
                return 'https://api.cloudinary.com/v1_1/demo/raw/download?public_id=' . urlencode($publicId) . '&expires_at=' . $options['expires_at'] . '&signature=SIGMARKER123&api_key=123456789012345';
            }
        };
        $this->app->instance(CloudinaryRawClient::class, $client);
        $fail = false;   // ONE stub (Http::fake keeps the first matching stub, so a second fake() call would not take effect)
        Http::fake(['api.cloudinary.com/*' => function () use ($client, &$fail) {
            return $fail ? Http::response('', 500) : Http::response($client->objects[$client->last] ?? '', 200);
        }]);
        $logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logs) { $logs[] = $e->message . ' ' . json_encode($e->context); });

        $this->submitApplication($this->publishedForm(), null, ['cv' => [$this->pdf('cv.pdf')]]);
        $f = RegistrationFormFile::firstOrFail();
        $r = $this->asUser($this->member)->get("/api/registration/form-applications/{$f->submission_id}/files/{$f->id}")->assertOk();
        $this->assertSame($f->sha256, hash('sha256', $r->getContent()));
        $this->assertStringNotContainsString('SIGMARKER123', $r->getContent() . json_encode($r->headers->all()));

        $fail = true;    // a failing fetch is logged — without the link
        $this->asUser($this->member)->getJson("/api/registration/form-applications/{$f->submission_id}/files/{$f->id}")->assertStatus(503);
        $this->assertNotEmpty($logs);
        foreach ($logs as $line) {
            $this->assertStringNotContainsString('SIGMARKER123', $line);
            $this->assertStringNotContainsString('api.cloudinary.com', $line);
            $this->assertStringNotContainsString('topsecretvalue', $line);
        }
    }

    public function test_the_real_installed_sdk_signs_private_links_with_exactly_the_requested_expiry(): void
    {
        if (! class_exists(\Cloudinary\Cloudinary::class)) {
            $this->markTestSkipped('cloudinary/cloudinary_php is not installed');
        }
        $client = new SdkCloudinaryRawClient();
        $this->assertSame([], $client->capabilityProblems(), 'installed SDK provides upload, privateDownloadUrl, destroy, asset');

        $before = time();
        $url = $client->signedDownloadUrl('ssi/registration-documents/1/aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee.bin', 45);   // real SDK, no network
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertNotEmpty($q['signature'] ?? null);
        $this->assertGreaterThanOrEqual($before + 45, (int) $q['expires_at']);
        $this->assertLessThanOrEqual(time() + 45, (int) $q['expires_at']);
        $this->assertStringNotContainsString('topsecretvalue', $url, 'the API secret is never part of a link');
    }

    public function test_the_privacy_verification_refuses_to_run_against_a_fake_transport(): void
    {
        config(['forms.files.disk' => RegistrationDocumentDisk::PRIVATE]);
        $this->artisan('registration:verify-document-privacy')->assertFailed();   // the fake cannot prove anything about Cloudinary
        $this->assertSame(0, $this->cld->uploads, 'nothing was uploaded');
    }
}
