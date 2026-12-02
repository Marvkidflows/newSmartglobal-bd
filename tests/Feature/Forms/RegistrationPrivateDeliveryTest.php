<?php
// Registration applicant documents on Cloudinary PRIVATE delivery ('cloudinary_private'). OFFLINE: the Cloudinary transport is the in-memory
// Tests\Support\FakeCloudinaryRawClient, so these tests prove the APPLICATION logic only (routing, encryption, integrity, authorisation, fail-closed,
// migration, no secrets in logs). They prove NOTHING about Cloudinary itself: that is `php artisan registration:verify-document-privacy` on staging.

namespace Tests\Feature\Forms;

use App\Models\RegistrationFormFile;
use App\Services\Applicant\Storage\CloudinaryRawClient;
use App\Services\Forms\RegistrationDocumentDisk;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeCloudinaryRawClient;

class RegistrationPrivateDeliveryTest extends FormsTestCase
{
    private FakeCloudinaryRawClient $cld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cld = new FakeCloudinaryRawClient();
        $this->app->instance(CloudinaryRawClient::class, $this->cld);
        config(['forms.files.disk' => RegistrationDocumentDisk::PRIVATE, 'cloudinary.cloud_url' => 'cloudinary://123456:topsecretvalue@demo-cloud']);
    }

    private function applyWithCv(): RegistrationFormFile
    {
        $this->submitApplication($this->publishedForm(), null, ['cv' => [$this->pdf('cv.pdf')]]);
        return RegistrationFormFile::firstOrFail();
    }

    public function test_documents_go_to_the_private_folder_as_ciphertext_and_nowhere_else(): void
    {
        $f = $this->applyWithCv();

        $this->assertSame(RegistrationDocumentDisk::PRIVATE, $f->disk);
        $id = 'ssi/registration-documents/' . $f->path;
        $this->assertArrayHasKey($id, $this->cld->objects);
        $this->assertStringNotContainsString('%PDF', $this->cld->objects[$id], 'stored object is encrypted');
        Storage::disk('forms_private')->assertDirectoryEmpty('.');   // no local copy, no fallback
        $this->assertStringNotContainsString('applicant-documents', $id, 'separate from the Applicant Portal folder');
    }

    public function test_only_authorised_staff_retrieve_the_original_bytes_through_the_backend(): void
    {
        $f = $this->applyWithCv();
        $s = $f->submission_id;
        $url = "/api/registration/form-applications/{$s}/files/{$f->id}";

        $r = $this->asUser($this->member)->get($url)->assertOk();
        $this->assertSame($f->sha256, hash('sha256', $r->getContent()));
        $this->asUser($this->admin)->get($url)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->asUser($this->investor)->getJson($url)->assertStatus(403);
        $this->app['auth']->forgetGuards();
        $this->asUser($this->financial)->getJson($url)->assertStatus(403);
        $this->app['auth']->forgetGuards();
        $this->getJson($url)->assertStatus(401);
    }

    public function test_a_tampered_or_deleted_object_is_never_served(): void
    {
        $f = $this->applyWithCv();
        $url = "/api/registration/form-applications/{$f->submission_id}/files/{$f->id}";

        $this->cld->corrupt = true;
        $this->asUser($this->member)->getJson($url)->assertNotFound();
        $this->cld->corrupt = false;

        app(RegistrationDocumentDisk::class)->delete($f->disk, $f->path);
        $this->asUser($this->member)->getJson($url)->assertNotFound();
    }

    public function test_a_failed_private_upload_leaves_no_record_and_no_fallback_copy(): void
    {
        $this->cld->failUploadAfter = 0;
        $this->apply($this->publishedForm(), $this->validAnswers(), ['cv' => [$this->pdf('cv.pdf')]])->assertStatus(503);
        $this->assertSame(0, RegistrationFormFile::count());
        Storage::disk('forms_private')->assertDirectoryEmpty('.');
    }

    public function test_production_refuses_document_uploads_to_the_public_cloudinary_disk(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['forms.files.disk' => 'cloudinary', 'filesystems.disks.cloudinary' => ['driver' => 'cloudinary', 'url' => 'cloudinary://k:s@c']]);

        $this->apply($this->publishedForm(), $this->validAnswers(), ['cv' => [$this->pdf('cv.pdf')]])->assertStatus(503);
        $this->assertSame([0, 0], [RegistrationFormFile::count(), $this->cld->uploads]);
    }

    public function test_verify_storage_requires_unsigned_access_to_be_refused(): void
    {
        $this->artisan('registration:verify-storage', ['--allow-local' => true])->assertSuccessful();

        $this->cld->unsignedStatuses = ['upload' => 200, 'private' => 401, 'authenticated' => 401];
        \Illuminate\Support\Facades\Cache::flush();
        $this->artisan('registration:verify-storage', ['--allow-local' => true])->assertFailed();

        $this->cld->unsignedStatuses = null;
        $this->cld->unsignedUndeterminable = true;   // cannot determine = failure, never "private"
        $this->artisan('registration:verify-storage', ['--allow-local' => true])->assertFailed();
    }

    public function test_verify_storage_flags_documents_left_on_the_public_disk(): void
    {
        config(['forms.files.disk' => 'cloudinary', 'filesystems.disks.cloudinary' => ['driver' => 'cloudinary', 'url' => 'cloudinary://k:s@c']]);
        $this->artisan('registration:verify-storage', ['--allow-local' => true])->assertFailed();
    }

    public function test_migration_moves_public_documents_to_private_delivery_and_only_the_separate_purge_deletes_originals(): void
    {
        config(['forms.files.disk' => 'forms_private']);   // legacy upload on another disk
        $f = $this->applyWithCv();
        $old = $f->path;
        Storage::disk('forms_private')->assertExists($old);

        $this->artisan('registration:migrate-files', ['--to' => RegistrationDocumentDisk::PRIVATE])->assertSuccessful();
        Storage::disk('forms_private')->assertExists($old);                       // the copy operation never deletes
        $this->artisan('registration:migrate-files', ['--purge-originals' => true])->assertSuccessful();   // separate, explicit operation

        $f->refresh();
        $this->assertSame(RegistrationDocumentDisk::PRIVATE, $f->disk);
        $this->assertArrayHasKey('ssi/registration-documents/' . $f->path, $this->cld->objects);
        Storage::disk('forms_private')->assertMissing($old);
        $r = $this->asUser($this->member)->get("/api/registration/form-applications/{$f->submission_id}/files/{$f->id}")->assertOk();
        $this->assertSame($f->sha256, hash('sha256', $r->getContent()));
    }

    public function test_a_failed_private_copy_leaves_the_row_and_the_original_untouched(): void
    {
        config(['forms.files.disk' => 'forms_private']);
        $f = $this->applyWithCv();
        $this->cld->failUploadAfter = 0;

        $this->artisan('registration:migrate-files', ['--to' => RegistrationDocumentDisk::PRIVATE])->assertFailed();
        $this->assertSame('forms_private', $f->fresh()->disk);
        Storage::disk('forms_private')->assertExists($f->path);
    }

    public function test_no_secret_reaches_the_log_when_cloudinary_fails(): void
    {
        $logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logs) { $logs[] = $e->message . ' ' . json_encode($e->context); });
        $this->cld->leakySecret = 'topsecretvalue';
        $this->cld->failUploadAfter = 0;

        $this->apply($this->publishedForm(), $this->validAnswers(), ['cv' => [$this->pdf('cv.pdf')]])->assertStatus(503);
        $this->assertNotEmpty($logs);
        foreach ($logs as $line) {
            $this->assertStringNotContainsString('topsecretvalue', $line);
        }
    }

    public function test_flyers_and_banners_remain_on_their_own_public_media_disk(): void
    {
        $this->assertSame('forms_media', config('forms.media.disk'));
        $this->assertNull(\App\Services\Forms\StorageHealth::configProblem('media'));
    }
}
