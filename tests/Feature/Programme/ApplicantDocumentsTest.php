<?php
// LOCATION: tests/Feature/Programme/ApplicantDocumentsTest.php
// Cloudinary REQUIRED (no silent fallback), initial CV / supporting documents, store-readback-hash-before-record, retryable failures, cleanup / reconciliation
// logging, secret-free logs, validation, ownership and authorisation, replacement preservation, legacy documents, storage migration.
// The Cloudinary transport is an in-memory FAKE: this proves our logic, not the real service.

namespace Tests\Feature\Programme;

use App\Models\Applicant\{ApplicantAccount, ApplicantApplication, ApplicantAuditLog, ApplicantChangeRequest, ApplicantDocument};
use App\Services\Applicant\{DocumentRejected, DocumentStorageFailed};
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Log, Storage};

class ApplicantDocumentsTest extends ApplicantTestCase
{
    private array $logs = [];
    private function captureLogs(): void { Log::listen(function ($e) { $this->logs[] = ['level' => $e->level, 'message' => $e->message, 'context' => $e->context]; }); }
    private function logged(string $message): array { return array_values(array_filter($this->logs, fn ($l) => $l['message'] === $message)); }

    private function openRequest(ApplicantApplication $a): ApplicantChangeRequest { return $this->svc->requestChange($a, 'document', ['cv'], 'Please upload your CV', $this->member); }

    private function upload(ApplicantApplication $a, UploadedFile $f, int $rid, ?int $replaces = null, string $kind = 'cv')
    {
        return $this->as($a)->post($this->u($a, 'documents'), ['file' => $f, 'kind' => $kind, 'request_id' => $rid] + ($replaces ? ['replaces_id' => $replaces] : []), ['Accept' => 'application/json']);
    }

    // ── Cloudinary required, no fallback ─────────────────────────────────────────────────────────────────────────────────────────────────
    public function test_cloudinary_is_the_default_driver_with_no_automatic_selection(): void
    {
        $src = file_get_contents(base_path('config/applicant_documents.php'));
        $this->assertStringContainsString("env('APPLICANT_DOCUMENTS_DRIVER', 'cloudinary')", $src);
        $this->assertStringNotContainsString('cloudinaryConfigured', $src);                              // revision 2's auto-select is gone
    }

    public function test_missing_cloudinary_credentials_fail_safely_with_no_local_fallback(): void
    {
        config(['applicant_documents.driver' => 'cloudinary', 'cloudinary.cloud_url' => 'cloudinary://:@']);
        foreach ([\App\Services\Applicant\Storage\ApplicantDocumentStorage::class, \App\Services\Applicant\ApplicantDocumentService::class, \App\Services\Applicant\ApplicantService::class] as $c) $this->app->forgetInstance($c);
        $this->svc = app(\App\Services\Applicant\ApplicantService::class);
        $a = $this->apply(); $req = $this->openRequest($a);
        $res = $this->upload($a, $this->pdf(), $req->id)->assertStatus(503)->assertJsonPath('retryable', true);
        $this->assertStringContainsString('Nothing was saved', $res->json('message'));
        $this->assertSame(0, ApplicantDocument::count());
        $this->assertSame([], Storage::disk('applicant_documents')->allFiles()); $this->assertSame([], Storage::disk('local')->allFiles());   // nothing written anywhere
        $this->assertSame('open', $req->fresh()->status);                                                   // safe retry stays possible
    }

    public function test_the_private_local_driver_is_refused_in_production(): void
    {
        $a = $this->apply(); $req = $this->openRequest($a);                                                 // driver = private (explicit test choice)
        $this->app['env'] = 'production';
        $this->upload($a, $this->pdf(), $req->id)->assertStatus(503);
        $this->assertSame(0, ApplicantDocument::count()); $this->assertSame([], Storage::disk('applicant_documents')->allFiles());
    }

    public function test_an_unknown_or_legacy_driver_can_never_receive_new_files(): void
    {
        foreach (['legacy_local', 'nonsense'] as $driver) {
            config(['applicant_documents.driver' => $driver]); $refused = false;
            try { app(\App\Services\Applicant\Storage\ApplicantDocumentStorage::class)->forNew(); } catch (DocumentStorageFailed) { $refused = true; }
            $this->assertTrue($refused, "$driver must be refused for new files");
        }
    }

    public function test_cloudinary_outage_does_not_fall_back_and_records_nothing(): void
    {
        $fake = $this->useCloudinaryFake(); $fake->failUploadAfter = 0;
        $a = $this->apply(); $req = $this->openRequest($a);
        $this->upload($a, $this->pdf(), $req->id)->assertStatus(503)->assertJsonPath('retryable', true);
        $this->assertSame(0, ApplicantDocument::count()); $this->assertSame([], $fake->objects); $this->assertSame([], Storage::disk('applicant_documents')->allFiles());
        $fake->failUploadAfter = null;                                                                      // service restored: the SAME request can be retried
        $this->upload($a, $this->pdf(), $req->id)->assertCreated(); $this->assertSame(1, ApplicantDocument::count());
    }

    public function test_cloudinary_driver_stores_verifies_and_streams_without_exposing_a_url(): void
    {
        $fake = $this->useCloudinaryFake(); $a = $this->apply(); $req = $this->openRequest($a);
        $id = $this->upload($a, $this->pdf(), $req->id)->assertCreated()->json('document.id');
        $d = ApplicantDocument::find($id); $this->assertSame('cloudinary', $d->storage_driver); $this->assertCount(1, $fake->objects); $this->assertNotEmpty($d->sha256);
        $res = $this->get($this->u($a, "documents/$id/download"))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('%PDF-1.4', $res->streamedContent());
        $json = $this->getJson($this->u($a, 'documents'))->getContent();
        foreach (['cloudinary', 'fakecloud', 'fakesecret', 'http', '"path"', 'sha256', 'storage_driver'] as $leak) $this->assertStringNotContainsString($leak, $json, $leak);
    }

    public function test_a_failed_read_back_records_nothing_and_removes_the_object(): void
    {
        $fake = $this->useCloudinaryFake(); $fake->corrupt = true; $a = $this->apply(); $req = $this->openRequest($a);
        $this->upload($a, $this->pdf(), $req->id)->assertStatus(503);
        $this->assertSame(0, ApplicantDocument::count()); $this->assertSame([], $fake->objects); $this->assertSame('open', $req->fresh()->status);
    }

    public function test_cleanup_that_cannot_be_confirmed_is_logged_for_reconciliation(): void
    {
        $fake = $this->useCloudinaryFake(); $fake->corrupt = true; $fake->failDelete = true; $this->captureLogs();
        $a = $this->apply(); $req = $this->openRequest($a);
        $this->upload($a, $this->pdf(), $req->id)->assertStatus(503);
        $this->assertSame(0, ApplicantDocument::count());
        $c = $this->logged('applicant_document_cleanup_unconfirmed'); $this->assertCount(1, $c); $this->assertSame('critical', $c[0]['level']); $this->assertSame('cloudinary', $c[0]['context']['driver']); $this->assertArrayHasKey('key', $c[0]['context']);
        $this->assertCount(1, $fake->objects);                                                              // the orphan is known (and logged), never silently lost
    }

    public function test_delete_that_reports_success_but_leaves_the_object_is_also_logged(): void
    {
        $fake = $this->useCloudinaryFake(); $fake->corrupt = true; $fake->deleteIsNoop = true; $this->captureLogs();
        $a = $this->apply(); $req = $this->openRequest($a);
        $this->upload($a, $this->pdf(), $req->id)->assertStatus(503);
        $c = $this->logged('applicant_document_cleanup_unconfirmed'); $this->assertCount(1, $c); $this->assertSame('still_present_after_delete', $c[0]['context']['reason']);
    }

    public function test_logs_never_contain_credentials_signatures_or_document_contents(): void
    {
        $fake = $this->useCloudinaryFake(); $fake->failUploadAfter = 0; $fake->leakySecret = 'SUPERSECRET123'; $this->captureLogs();
        $a = $this->apply(); $req = $this->openRequest($a);
        $res = $this->upload($a, $this->pdf('cv.pdf', 'PRIVATE-CONTENT-MARKER'), $req->id)->assertStatus(503);
        $this->assertStringNotContainsString('SUPERSECRET123', $res->getContent());
        $this->assertNotEmpty($this->logs);
        foreach ($this->logs as $l) foreach (['SUPERSECRET123', 'PRIVATE-CONTENT-MARKER', 'fakesecret'] as $secret) $this->assertStringNotContainsString($secret, json_encode($l), "log entry leaks [$secret]");
        $f = $this->logged('applicant_document_storage_failure'); $this->assertNotEmpty($f); $this->assertSame('store', $f[0]['context']['operation']);
    }

    public function test_replacement_keeps_the_previous_document_and_file_until_the_new_one_is_verified(): void
    {
        $fake = $this->useCloudinaryFake(); $a = $this->apply(); $req = $this->openRequest($a);
        $first = $this->upload($a, $this->pdf('one.pdf'), $req->id)->assertCreated()->json('document.id'); $oldKey = ApplicantDocument::find($first)->path;
        $fake->corrupt = true;                                                                              // replacement fails verification
        $this->upload($a, $this->pdf('two.pdf', 'x'), $req->id, $first)->assertStatus(503);
        $this->assertTrue((bool) ApplicantDocument::find($first)->is_current);                              // old record still current
        $this->assertCount(1, $fake->objects); $this->assertTrue($fake->exists('ssi/applicant-documents/' . $oldKey));   // old file untouched
        $fake->corrupt = false;
        $second = $this->upload($a, $this->pdf('two.pdf', 'x'), $req->id, $first)->assertCreated()->json('document.id');
        $this->assertFalse((bool) ApplicantDocument::find($first)->is_current); $this->assertTrue((bool) ApplicantDocument::find($second)->is_current);
        $this->assertCount(2, $fake->objects); $this->assertSame(2, ApplicantDocument::count());           // nothing deleted
    }

    public function test_response_to_a_correction_request_with_a_document_uses_the_same_private_path(): void
    {
        $fake = $this->useCloudinaryFake(); $a = $this->apply(); $req = $this->svc->requestChange($a, 'document', ['supporting'], 'Send a certificate', $this->member);
        $this->upload($a, $this->png('cert.png'), $req->id, null, 'supporting')->assertCreated();
        $this->assertSame('cloudinary', ApplicantDocument::first()->storage_driver); $this->assertCount(1, $fake->objects);
    }

    // ── initial documents from the integration ───────────────────────────────────────────────────────────────────────────────────────────
    public function test_initial_cv_and_supporting_documents_are_stored_privately_during_application_creation(): void
    {
        $fake = $this->useCloudinaryFake(); $tmp = tempnam(sys_get_temp_dir(), 'cv'); file_put_contents($tmp, "%PDF-1.4\n%%EOF\n");
        $a = $this->apply('init@example.test', 'Support', 'Init Person', [['kind' => 'cv', 'file' => $this->pdf('cv.pdf')], ['kind' => 'supporting', 'file' => ['path' => $tmp, 'name' => 'reference.pdf']]]);
        $docs = ApplicantDocument::where('application_id', $a->id)->orderBy('id')->get();
        $this->assertSame(['cv', 'supporting'], $docs->pluck('kind')->all()); $this->assertCount(2, $fake->objects);
        foreach ($docs as $d) { $this->assertSame(['integration', 'cloudinary', 'pending', 'application/pdf'], [$d->uploaded_by, $d->storage_driver, $d->review_status, $d->mime]); $this->assertNotEmpty($d->sha256); }
        $this->assertSame(2, ApplicantAuditLog::where('application_id', $a->id)->where('action', 'document.initial_uploaded')->count());
        $this->as($a)->getJson($this->u($a, 'documents'))->assertOk()->assertJsonCount(2, 'documents');
        $this->get($this->u($a, "documents/{$docs[0]->id}/download"))->assertOk();
    }

    public function test_an_invalid_initial_document_creates_nothing(): void
    {
        $accounts = ApplicantAccount::count();
        try { $this->apply('bad@example.test', 'X', 'Bad', [['kind' => 'cv', 'file' => $this->pdf()], ['kind' => 'supporting', 'file' => UploadedFile::fake()->createWithContent('run.exe', 'MZ')]]); $this->fail('expected DocumentRejected'); }
        catch (DocumentRejected) {}
        $this->assertSame([$accounts, 0, 0], [ApplicantAccount::count(), ApplicantApplication::count(), ApplicantDocument::count()]);
        $this->assertSame([], Storage::disk('applicant_documents')->allFiles());
    }

    public function test_a_storage_failure_rolls_back_the_application_and_removes_objects_it_just_wrote(): void
    {
        $fake = $this->useCloudinaryFake(); $fake->failUploadAfter = 1;
        try { $this->apply('fail@example.test', 'X', 'Fail', [['kind' => 'cv', 'file' => $this->pdf()], ['kind' => 'supporting', 'file' => $this->pdf('b.pdf')]]); $this->fail('expected failure'); }
        catch (DocumentStorageFailed) {}
        $this->assertSame(0, ApplicantApplication::count()); $this->assertSame(0, ApplicantDocument::count()); $this->assertSame([], $fake->objects);
    }

    // ── validation ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function test_file_validation_type_size_and_content(): void
    {
        $a = $this->apply(); $req = $this->openRequest($a);
        $try = fn (UploadedFile $f) => $this->upload($a, $f, $req->id, null, 'supporting');
        $try(UploadedFile::fake()->createWithContent('old.doc', "\xD0\xCF\x11\xE0"))->assertStatus(422);
        $try(UploadedFile::fake()->createWithContent('page.html', '<script>alert(1)</script>'))->assertStatus(422);
        $try(UploadedFile::fake()->createWithContent('fake.pdf', 'this is not a pdf'))->assertStatus(422);
        $try(UploadedFile::fake()->createWithContent('fake.png', "%PDF-1.4\n%%EOF"))->assertStatus(422);
        $try(UploadedFile::fake()->createWithContent('empty.pdf', ''))->assertStatus(422);
        config(['applicant_documents.max_kb' => 1]);
        $try($this->pdf('big.pdf', str_repeat('A', 3000)))->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'too large'));
        config(['applicant_documents.max_kb' => 5120]);
        $try($this->png())->assertCreated(); $try($this->pdf('ok.pdf'))->assertCreated();
        $this->assertSame(2, ApplicantDocument::count());
    }

    public function test_docx_with_macros_is_refused_and_plain_docx_is_accepted(): void
    {
        $a = $this->apply(); $req = $this->openRequest($a);
        $make = function (array $entries) { $p = tempnam(sys_get_temp_dir(), 'dx') . '.docx'; $z = new \ZipArchive(); $z->open($p, \ZipArchive::CREATE); foreach ($entries as $n => $c) $z->addFromString($n, $c); $z->close(); return new UploadedFile($p, 'cv.docx', null, null, true); };
        $this->upload($a, $make(['[Content_Types].xml' => '<Types/>', 'word/document.xml' => '<w:document/>', 'word/vbaProject.bin' => 'x']), $req->id)->assertStatus(422);
        $this->upload($a, $make(['[Content_Types].xml' => '<Types/>', 'word/document.xml' => '<w:document/>']), $req->id)->assertCreated();
    }

    // ── authorisation ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function test_authorisation_is_checked_before_any_document_is_read(): void
    {
        $a = $this->apply('a@example.test', 'X', 'A', [['kind' => 'cv', 'file' => $this->pdf()]]); $b = $this->apply('b@example.test', 'X', 'B'); $d = ApplicantDocument::first();
        $this->getJson($this->u($a, "documents/{$d->id}/download"))->assertUnauthorized();                                         // no token
        $this->as($b)->getJson($this->u($a, "documents/{$d->id}/download"))->assertNotFound();                                    // another applicant: not-found (no enumeration)
        $this->getJson($this->u($b, "documents/{$d->id}/download"))->assertNotFound();                                            // own application, someone else's document
        foreach ([$this->member, $this->lead, $this->admin, $this->financial, $this->investor] as $u) $this->staff($u)->getJson($this->u($a, "documents/{$d->id}/download"))->assertForbidden();   // staff/investor tokens are not applicant tokens
        $p = \App\Models\Programme\ProgrammeParticipant::create(['full_name' => 'P', 'email' => 'p@example.test', 'password' => 'x']);
        \Laravel\Sanctum\Sanctum::actingAs($p, ['programme-participant']); $this->getJson($this->u($a, "documents/{$d->id}/download"))->assertForbidden();
        $this->as($a)->get($this->u($a, "documents/{$d->id}/download"))->assertOk();
    }

    public function test_no_route_streams_applicant_documents_to_staff_from_this_project(): void
    {
        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $r) $this->assertFalse(str_contains($r->uri(), 'applicant-admin'), $r->uri());
    }

    public function test_legacy_documents_from_the_first_release_remain_readable_but_are_never_written(): void
    {
        $a = $this->apply(); Storage::disk('local')->put('applicant-documents/' . $a->id . '/old.pdf', "%PDF-1.4\n%%EOF\n");
        $d = ApplicantDocument::create(['application_id' => $a->id, 'kind' => 'cv', 'original_name' => 'old.pdf', 'path' => 'applicant-documents/' . $a->id . '/old.pdf', 'mime' => 'application/pdf', 'size' => 15]);
        $this->assertSame('legacy_local', $d->fresh()->storage_driver);
        $this->as($a)->get($this->u($a, "documents/{$d->id}/download"))->assertOk();
    }

    public function test_tampered_storage_is_detected_on_download(): void
    {
        $a = $this->apply('t@example.test', 'X', 'T', [['kind' => 'cv', 'file' => $this->pdf()]]); $d = ApplicantDocument::first();
        Storage::disk('applicant_documents')->put($d->path, 'tampered');
        $this->as($a)->getJson($this->u($a, "documents/{$d->id}/download"))->assertStatus(503);
    }

    public function test_migrate_storage_command_verifies_copies_and_never_deletes_the_source(): void
    {
        $a = $this->apply(); Storage::disk('local')->put('applicant-documents/1/legacy.pdf', "%PDF-1.4\nlegacy\n%%EOF\n");
        $ok = ApplicantDocument::create(['application_id' => $a->id, 'kind' => 'cv', 'original_name' => 'legacy.pdf', 'path' => 'applicant-documents/1/legacy.pdf', 'size' => 20]);
        $gone = ApplicantDocument::create(['application_id' => $a->id, 'kind' => 'supporting', 'original_name' => 'gone.pdf', 'path' => 'applicant-documents/1/gone.pdf', 'size' => 20]);
        $this->artisan('applicant:documents:migrate-storage', ['--to' => 'private', '--dry-run' => true])->assertSuccessful();
        $this->assertSame('legacy_local', $ok->fresh()->storage_driver);
        $this->artisan('applicant:documents:migrate-storage', ['--to' => 'private'])->assertSuccessful();
        $this->assertSame('private', $ok->fresh()->storage_driver); Storage::disk('applicant_documents')->assertExists($ok->fresh()->path); Storage::disk('local')->assertExists('applicant-documents/1/legacy.pdf');
        $this->assertSame('legacy_local', $gone->fresh()->storage_driver);
    }

    public function test_migrate_storage_to_cloudinary_requires_configuration_and_private_target_is_refused_in_production(): void
    {
        config(['cloudinary.cloud_url' => 'cloudinary://:@']); $this->artisan('applicant:documents:migrate-storage', ['--to' => 'cloudinary'])->assertFailed();
        $this->app['env'] = 'production'; $this->artisan('applicant:documents:migrate-storage', ['--to' => 'private'])->assertFailed();
    }

    public function test_storage_fields_never_appear_in_any_applicant_json(): void
    {
        $a = $this->apply('j@example.test', 'X', 'J', [['kind' => 'cv', 'file' => $this->pdf()]]);
        $j = $this->as($a)->getJson($this->u($a, 'documents'))->getContent() . $this->getJson($this->u($a))->getContent();
        foreach (['"path"', 'storage_driver', 'sha256', 'applicant-documents/'] as $leak) $this->assertStringNotContainsString($leak, $j, $leak);
    }
}
