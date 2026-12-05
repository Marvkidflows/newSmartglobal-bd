<?php
// LOCATION: tests/Feature/Forms/FormsTestCase.php   (NEW — Central Form Management System)
// Shared fixtures. Everything lives in the isolated per-test database (in-memory SQLite, phpunit.xml) and fake storage disks; mail is faked.
// WRITTEN, NOT EXECUTED in the build environment (no PHP runtime) — see the stage report.

namespace Tests\Feature\Forms;

use App\Models\RegistrationForm;
use App\Models\User;
use App\Services\Forms\FieldDefinitionValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

abstract class FormsTestCase extends TestCase
{
    use RefreshDatabase;

    // 1x1 transparent PNG
    protected const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAX+XDSwAAAABJRU5ErkJggg==';

    protected User $member;
    protected User $lead;
    protected User $admin;
    protected User $financial;
    protected User $marvflow;
    protected User $investor;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('forms_private');
        Storage::fake('forms_media');
        Mail::fake();
        config([
            'forms.files.disk' => 'forms_private', 'forms.media.disk' => 'forms_media',
            'app.frontend_url' => 'https://staging-site.example.test', 'app.frontend_url_explicit' => true,
            'forms.list_closed' => false,
            'forms.files.encrypt' => true, 'app.key' => 'base64:' . base64_encode(random_bytes(32)),
        ]);

        $this->member    = User::factory()->create(['role' => 'registration_member', 'status' => 'active', 'name' => 'Rhea Member']);
        $this->lead      = User::factory()->create(['role' => 'registration_lead', 'status' => 'active', 'name' => 'Leo Lead']);
        $this->admin     = User::factory()->create(['role' => 'admin', 'status' => 'active', 'name' => 'Ada Admin']);
        $this->financial = User::factory()->create(['role' => 'financial', 'status' => 'active', 'name' => 'Fay Fin']);
        $this->marvflow  = User::factory()->create(['role' => 'marvflow_member', 'status' => 'active', 'name' => 'Mo Marv']);
        // Dec 2026: every Investor Portal application needs an active account with completed and APPROVED KYC (RegistrationForm::investorEligibility).
        $this->investor  = User::factory()->create(['role' => 'investor', 'status' => 'active', 'name' => 'Ivy Investor', 'registration_completed' => true, 'registration_stage' => 4,
            'kyc_status' => 'approved', 'kyc_verified' => true]);
    }

    protected function asUser(User $u): static
    {
        return $this->actingAs($u, 'sanctum');
    }

    /** Drop the user set by an earlier actingAs() in the same test, so the next request is genuinely unauthenticated. */
    protected function asGuest(): static
    {
        $this->app['auth']->forgetGuards();

        return $this;
    }

    /** A realistic recruitment-style definition. The fields are ordinary test data — they are NOT a product default. */
    protected function defs(): array
    {
        return [
            ['key' => 'full_name', 'label' => 'Full name', 'type' => 'text', 'required' => true, 'maps_to' => 'applicant_name'],
            ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true, 'maps_to' => 'applicant_email'],
            ['key' => 'phone', 'label' => 'Phone / WhatsApp', 'type' => 'phone', 'required' => false, 'maps_to' => 'applicant_phone'],
            ['key' => 'department', 'label' => 'Preferred department', 'type' => 'select', 'required' => true, 'options' => ['Support', 'Marketing', 'Other']],
            ['key' => 'department_other', 'label' => 'Which department?', 'type' => 'text', 'required' => true, 'show_if' => ['field' => 'department', 'op' => 'equals', 'value' => 'Other']],
            ['key' => 'experience', 'label' => 'Work experience', 'type' => 'textarea', 'required' => false],
            ['key' => 'cv', 'label' => 'CV', 'type' => 'file', 'required' => false, 'validation' => ['allowed_ext' => ['pdf']]],
        ];
    }

    protected function validAnswers(array $over = []): array
    {
        return $over + ['full_name' => 'Ada Okafor', 'email' => 'ADA@Example.test', 'phone' => '+234 801 234 5678', 'department' => 'Support', 'experience' => 'Five years of customer support.'];
    }

    /** A COMPLETE draft (review pack filled in) created straight through the models for speed. */
    protected function makeForm(array $over = [], ?array $defs = null): RegistrationForm
    {
        $n = ++$this->seq;
        $form = RegistrationForm::create($over + [
            'slug' => 'test-form-' . $n, 'title' => 'Test form ' . $n, 'description' => 'Description ' . $n, 'category' => 'recruitment', 'programme_name' => null,
            'purpose' => 'Collect interest from people who want to work with SSI.', 'target_audience' => 'General public',
            'eligibility_notes' => 'None stated by Management.', 'responsible_department' => 'Registration Team', 'review_criteria' => 'Completeness of the answers.',
            'status' => 'draft', 'version' => 0, 'enabled' => true, 'visibility_public' => true, 'visibility_investor' => false,
            'created_by' => $this->member->id, 'updated_by' => $this->member->id,
        ]);

        [$norm, $errors] = FieldDefinitionValidator::normalise($defs ?? $this->defs());
        $this->assertSame([], $errors, 'fixture field definitions must be valid');
        foreach ($norm as $f) {
            $form->fields()->create($f);
        }

        return $form->fresh(['fields']);
    }

    protected function publishedForm(array $over = [], ?array $defs = null): RegistrationForm
    {
        return $this->makeForm($over + ['status' => 'published', 'version' => 1, 'published_at' => now(), 'approved_at' => now(), 'approved_by' => $this->admin->id], $defs);
    }

    protected function pdf(string $name = 'cv.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
    }

    protected function png(string $name = 'flyer.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode(self::PNG));
    }

    protected function apply(RegistrationForm $form, array $answers, array $files = [], array $extra = [])
    {
        $data = ['answers' => $answers] + ($files ? ['files' => $files] : []) + $extra;

        return $this->post('/api/public/registration-forms/' . $form->slug . '/applications', $data, ['Accept' => 'application/json']);
    }

    /** Submit a valid application and return the decoded receipt (reference + access_token). */
    protected function submitApplication(RegistrationForm $form, ?array $answers = null, array $files = []): array
    {
        $r = $this->apply($form, $answers ?? $this->validAnswers(), $files);
        $r->assertStatus(201);

        return $r->json();
    }

    protected function statusCall(string $reference, string $token)
    {
        return $this->postJson('/api/public/registration-form-applications/status', ['reference' => $reference, 'token' => $token]);
    }

    protected function slug(string $title): string
    {
        return Str::slug($title);
    }

    /** One submitted application carrying a CV. Shared by the storage tests. */
    protected function oneApplicationWithCv(): array
    {
        $f = $this->publishedForm();
        $r = $this->submitApplication($f, null, ['cv' => [$this->pdf('cv.pdf')]]);

        return [$f, $r, \App\Models\RegistrationFormFile::firstOrFail()];
    }
}
