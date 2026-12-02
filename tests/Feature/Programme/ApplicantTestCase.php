<?php
// LOCATION: tests/Feature/Programme/ApplicantTestCase.php — shared fixtures for the Applicant Portal tests.
// There is deliberately NO staff HTTP surface in this project (Registration Team applicant management belongs to the Central Registration system), so staff
// behaviour is exercised through the services that system will call.

namespace Tests\Feature\Programme;

use App\Models\Applicant\{ApplicantAccount, ApplicantApplication};
use App\Models\User;
use App\Services\Applicant\ApplicantService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeCloudinaryRawClient;
use Tests\TestCase;

abstract class ApplicantTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $member, $lead, $admin, $financial, $investor;
    protected ApplicantService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        config(['applicant_documents.driver' => 'private']);          // explicit local/testing choice; never the developer's .env
        Storage::fake('applicant_documents'); Storage::fake('local');
        $this->svc = app(ApplicantService::class);
        $this->member = User::factory()->create(['role' => 'registration_member', 'status' => 'active', 'name' => 'Rhea Officer']);
        $this->lead = User::factory()->create(['role' => 'registration_lead', 'status' => 'active', 'name' => 'Lena Lead']);
        $this->admin = User::factory()->create(['role' => 'admin', 'status' => 'active', 'name' => 'Ada Admin']);
        $this->financial = User::factory()->create(['role' => 'financial', 'status' => 'active']);
        $this->investor = User::factory()->create(['role' => 'investor', 'status' => 'active']);
    }

    /** Switch to the Cloudinary driver backed by an in-memory fake with FAKE credentials. */
    protected function useCloudinaryFake(): FakeCloudinaryRawClient
    {
        $fake = new FakeCloudinaryRawClient();
        $this->app->instance(\App\Services\Applicant\Storage\CloudinaryRawClient::class, $fake);
        config(['applicant_documents.driver' => 'cloudinary', 'cloudinary.cloud_url' => 'cloudinary://fakekey:fakesecret@fakecloud', 'applicant_documents.max_kb' => 64]);
        foreach ([\App\Services\Applicant\Storage\ApplicantDocumentStorage::class, \App\Services\Applicant\ApplicantDocumentService::class, ApplicantService::class] as $c) $this->app->forgetInstance($c);
        $this->svc = app(ApplicantService::class);
        return $fake;
    }

    protected function apply(string $email = 'ada@example.test', string $opp = 'Customer Support', string $name = 'Ada Applicant', array $documents = []): ApplicantApplication
    {
        return $this->svc->createApplication(['email' => $email, 'full_name' => $name, 'password' => 'Passw0rd!x'], $opp, null,
            ['contact' => ['phone' => '111', 'city' => 'Lagos'], 'education' => ['highest_qualification' => 'BSc'], 'professional' => ['current_role' => 'Analyst']], $documents);
    }

    protected function pdf(string $name = 'cv.pdf', string $extra = ''): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<< /Type /Catalog >>endobj\ntrailer<< /Root 1 0 R >>\n%%EOF\n" . $extra);
    }

    protected function png(string $name = 'id.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
    }

    protected function as(ApplicantApplication $a): static { Sanctum::actingAs($a->account, [ApplicantAccount::TOKEN_ABILITY]); return $this; }
    protected function u(ApplicantApplication $a, string $p = ''): string { return "/api/applicant-portal/applications/{$a->reference}" . ($p ? "/{$p}" : ''); }
    protected function staff(User $u): static { Sanctum::actingAs($u, ['*']); return $this; }
}
