<?php
// LOCATION: tests/Feature/Programme/ApplicantDocumentSelfTestTest.php
// The self-test must return SUCCESS only when EVERY storage and security check passes. A publicly reachable asset, a refused authorised retrieval, a failed
// read-back, a failed delete, a missing SDK capability, missing credentials, the wrong driver or an undeterminable check must all be FAILURES (exit code 1).
// Uses the in-memory fake transport: this verifies the self-test's own logic, NOT Cloudinary.

namespace Tests\Feature\Programme;

use App\Services\Applicant\Storage\{ApplicantDocumentSelfTest, CloudinaryRawClient};
use Illuminate\Support\Facades\Log;
use Tests\Support\FakeCloudinaryRawClient;
use Tests\TestCase;

class ApplicantDocumentSelfTestTest extends TestCase
{
    private FakeCloudinaryRawClient $fake;
    private array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fake = new FakeCloudinaryRawClient();
        $this->app->instance(CloudinaryRawClient::class, $this->fake);
        config(['applicant_documents.driver' => 'cloudinary', 'cloudinary.cloud_url' => 'cloudinary://fakekey:fakesecret@fakecloud', 'applicant_documents.max_kb' => 8, 'applicant_documents.selftest_max_kb' => 0]);
        Log::listen(function ($e) { $this->logs[] = json_encode([$e->level, $e->message, $e->context]); });
    }

    private function run_(): ApplicantDocumentSelfTest { return app(ApplicantDocumentSelfTest::class)->run(); }
    private function failedNames(ApplicantDocumentSelfTest $t): array { return array_column(array_filter($t->checks(), fn ($c) => !$c['passed']), 'name'); }

    public function test_every_check_passing_is_success_and_the_command_exits_zero(): void
    {
        $t = $this->run_(); $this->assertTrue($t->passed(), json_encode($t->checks()));
        $this->assertCount(9, $t->checks());
        $this->assertSame([8 * 1024], $this->fake->uploadedSizes);                                  // round-trips a file of the LARGEST accepted size
        $this->assertSame([], $this->fake->objects);                                                // throw-away asset removed
        $this->artisan('applicant:documents:selftest')->expectsOutputToContain('SELF-TEST PASSED')->assertExitCode(0);
    }

    public function test_a_publicly_accessible_asset_is_a_security_failure_with_exit_code_one(): void
    {
        foreach (['upload', 'private', 'authenticated'] as $form) {
            $this->fake = new FakeCloudinaryRawClient(); $this->app->instance(CloudinaryRawClient::class, $this->fake);
            $this->fake->unsignedStatuses = ['upload' => 404, 'private' => 401, 'authenticated' => 401, $form => 200];
            $t = $this->run_(); $this->assertFalse($t->passed(), "public via $form must fail");
            $this->assertSame(['unsigned public access is refused on every delivery form'], $this->failedNames($t));
            $this->assertStringContainsString('SECURITY FAILURE', json_encode($t->checks()));
        }
        $this->fake->unsignedStatuses = ['upload' => 200, 'private' => 401, 'authenticated' => 401];
        $this->artisan('applicant:documents:selftest')->expectsOutputToContain('SELF-TEST FAILED')->assertExitCode(1);
    }

    public function test_a_redirect_to_the_asset_also_counts_as_public(): void
    {
        $this->fake->unsignedStatuses = ['upload' => 302, 'private' => 401, 'authenticated' => 401];
        $this->assertFalse($this->run_()->passed());
    }

    public function test_an_undeterminable_public_access_check_is_a_failure_not_a_pass(): void
    {
        $this->fake->unsignedUndeterminable = true; $t = $this->run_();
        $this->assertFalse($t->passed()); $this->assertContains('unsigned public access is refused on every delivery form', $this->failedNames($t));
        $this->artisan('applicant:documents:selftest')->assertExitCode(1);
    }

    public function test_refused_private_authorisation_fails(): void
    {
        $this->fake->failDownload = true; $t = $this->run_();
        $this->assertFalse($t->passed()); $this->assertContains('authorised read-back returns identical bytes (SHA-256)', $this->failedNames($t));
        $this->assertSame([], $this->fake->objects);                                                // still cleaned up
        $this->artisan('applicant:documents:selftest')->assertExitCode(1);
    }

    public function test_a_failed_integrity_check_fails(): void
    {
        $this->fake->corrupt = true; $t = $this->run_();
        $this->assertFalse($t->passed()); $this->assertContains('authorised read-back returns identical bytes (SHA-256)', $this->failedNames($t));
    }

    public function test_a_failed_upload_fails_and_every_later_check_is_reported_as_failed_not_skipped_silently(): void
    {
        $this->fake->failUploadAfter = 0; $t = $this->run_();
        $this->assertFalse($t->passed());
        $this->assertCount(9, $t->checks()); $this->assertCount(6, $this->failedNames($t));          // the upload + the 5 dependent checks are ALL reported as failed (never "not run = fine")
        $this->artisan('applicant:documents:selftest')->assertExitCode(1);
    }

    public function test_a_failed_delete_fails_and_is_logged_for_manual_removal(): void
    {
        $this->fake->failDelete = true; $t = $this->run_();
        $this->assertFalse($t->passed()); $this->assertContains('delete removes the asset', $this->failedNames($t));
        $this->assertContains('cleanup of the throw-away asset', $this->failedNames($t));
        $this->assertNotEmpty(array_filter($this->logs, fn ($l) => str_contains($l, 'applicant_documents_selftest_cleanup_unconfirmed')));
    }

    public function test_a_delete_that_leaves_the_asset_in_place_fails(): void
    {
        $this->fake->deleteIsNoop = true; $t = $this->run_();
        $this->assertFalse($t->passed()); $this->assertContains('delete removes the asset', $this->failedNames($t));
    }

    public function test_the_wrong_driver_fails_the_self_test(): void
    {
        config(['applicant_documents.driver' => 'private']); $t = $this->run_();
        $this->assertFalse($t->passed()); $this->assertSame(0, $this->fake->uploads);
        $this->artisan('applicant:documents:selftest')->assertExitCode(1);
    }

    public function test_missing_credentials_fail_the_self_test_without_touching_cloudinary(): void
    {
        config(['cloudinary.cloud_url' => 'cloudinary://:@']); $t = $this->run_();
        $this->assertFalse($t->passed()); $this->assertSame(0, $this->fake->uploads);
    }

    public function test_a_missing_sdk_capability_fails_the_self_test(): void
    {
        $this->fake->missingCapabilities = ['UploadApi::privateDownloadUrl']; $t = $this->run_();
        $this->assertFalse($t->passed()); $this->assertSame(0, $this->fake->uploads);
        $this->assertStringContainsString('privateDownloadUrl', json_encode($t->checks()));
    }

    public function test_an_empty_report_is_never_a_pass(): void
    {
        $this->assertFalse((new ApplicantDocumentSelfTest($this->fake))->passed());
    }

    public function test_output_never_contains_credentials_urls_signatures_or_document_bytes(): void
    {
        $this->fake->leakySecret = 'SUPERSECRET123'; $this->fake->failDownload = true;
        $t = $this->run_(); $blob = json_encode($t->checks()) . implode('', $this->logs);
        foreach (['SUPERSECRET123', 'fakesecret', 'fakekey', 'http', 'signature', 'api_secret'] as $leak) $this->assertStringNotContainsString($leak, $blob, $leak);
        $this->artisan('applicant:documents:selftest')->doesntExpectOutputToContain('fakesecret')->assertExitCode(1);
    }
}
