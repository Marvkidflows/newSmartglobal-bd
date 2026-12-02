<?php
// LOCATION: tests/Feature/Forms/FormsRegressionTest.php   (NEW)   WRITTEN, NOT EXECUTED (no PHP runtime in the build environment).
// The new system must leave investor registration and the existing Registration Team routes exactly as they were.

namespace Tests\Feature\Forms;

use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Registration\RegistrationApplicationController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

class FormsRegressionTest extends FormsTestCase
{
    public static function investorRegistrationRoutes(): array
    {
        return [
            ['POST', '/api/register/stage1', RegisterController::class . '@submitStage1'],
            ['POST', '/api/register/verify', RegisterController::class . '@verify'],
            ['POST', '/api/register/resume/verify', RegisterController::class . '@verify'],
            ['POST', '/api/register/stage2', RegisterController::class . '@submitStage2'],
            ['POST', '/api/register/stage3', RegisterController::class . '@submitStage3'],
            ['POST', '/api/register/stage4', RegisterController::class . '@submitStage4'],
        ];
    }

    #[DataProvider('investorRegistrationRoutes')]
    public function test_investor_registration_endpoints_are_untouched(string $verb, string $uri, string $action): void
    {
        $this->assertSame($action, app('router')->getRoutes()->match(Request::create($uri, $verb))->getActionName());
    }

    public function test_the_existing_investor_registration_review_routes_still_belong_to_their_own_controller(): void
    {
        $route = app('router')->getRoutes()->match(Request::create('/api/registration/applications', 'GET'));

        $this->assertSame(RegistrationApplicationController::class, $route->getControllerClass());
    }

    public function test_public_form_endpoints_never_route_to_the_investor_registration_controller(): void
    {
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            if (str_contains($uri, 'registration-form') || str_contains($uri, 'form-applications') || str_contains($uri, 'form-media')) {
                $this->assertNotSame(RegisterController::class, $route->getControllerClass(), $uri);
                $this->assertStringStartsWith('App\\Http\\Controllers\\Forms\\', (string) $route->getControllerClass(), $uri);
            }
        }
    }

    public function test_no_form_route_can_create_a_user_the_whole_forms_code_never_touches_user_creation(): void
    {
        $dirs = [base_path('app/Services/Forms'), base_path('app/Http/Controllers/Forms')];
        foreach ($dirs as $dir) {
            foreach (glob($dir . '/*.php') as $file) {
                $code = file_get_contents($file);
                foreach (['User::create', 'User::forceCreate', 'User::firstOrCreate', 'User::updateOrCreate', 'new User', 'createToken', 'Hash::make', 'bcrypt('] as $needle) {
                    $this->assertStringNotContainsString($needle, $code, basename($file) . ' must not contain ' . $needle);
                }
            }
        }
    }

    public function test_the_new_tables_are_separate_from_investor_registration_and_financial_tables(): void
    {
        foreach (['registration_forms', 'registration_form_fields', 'registration_form_submissions', 'registration_form_submission_events', 'registration_form_files', 'registration_form_media', 'registration_form_versions', 'registration_form_events'] as $t) {
            $this->assertTrue(Schema::hasTable($t), $t);
        }
        $this->assertFalse(Schema::hasColumn('registration_form_submissions', 'balance'));
        $this->assertTrue(Schema::hasTable('registration_applications'), 'the investor registration table is still there');
        $this->assertTrue(Schema::hasColumn('registration_applications', 'user_id'));
    }

    public function test_application_statuses_are_a_separate_vocabulary_from_account_statuses(): void
    {
        $accountStatuses = ['active', 'inactive', 'suspended', 'frozen', 'deactivated'];

        $this->assertSame([], array_values(array_intersect((array) config('forms.application_statuses'), $accountStatuses)));
    }

    public function test_the_legacy_redirects_from_stage_1_still_work_alongside_the_new_public_pages(): void
    {
        $this->get('/register')->assertRedirect('https://staging-site.example.test/register');
        $this->get('/login')->assertRedirect('https://staging-site.example.test/login');
        $this->getJson('/api/public/registration-forms')->assertOk();
    }
}
