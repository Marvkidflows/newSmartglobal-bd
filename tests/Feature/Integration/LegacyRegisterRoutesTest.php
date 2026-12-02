<?php
// routes/web.php pointed GET /register and /register/stage1-4 at controller methods that did not exist (a 500 on direct navigation).
// They now send the visitor to the React registration page; the API registration flow is untouched.

namespace Tests\Feature\Integration;

use Tests\TestCase;

class LegacyRegisterRoutesTest extends TestCase
{
    public function test_every_legacy_register_url_redirects_to_the_react_registration_page(): void
    {
        config(['app.frontend_url' => 'https://front.example.test', 'app.frontend_url_explicit' => true]);
        foreach (['/register', '/register/verify-email', '/register/stage2', '/register/stage3', '/register/stage4'] as $path) {
            $this->get($path)->assertRedirect('https://front.example.test/register');
        }
    }

    public function test_a_referral_code_is_kept_and_anything_else_is_dropped(): void
    {
        config(['app.frontend_url' => 'https://front.example.test/', 'app.frontend_url_explicit' => true]);
        $this->get('/register?ref=ABC_123')->assertRedirect('https://front.example.test/register?ref=ABC_123');
        $this->get('/register?ref=%3Cscript%3E&next=https://evil.test')->assertRedirect('https://front.example.test/register');
    }

    public function test_without_an_explicit_frontend_url_outside_production_nothing_redirects_to_the_production_site(): void
    {
        config(['app.frontend_url_explicit' => false]);
        $this->get('/register/stage2')->assertNotFound();
        $this->get('/login')->assertOk();   // the old Blade page is still served
    }

    public function test_route_names_used_by_blade_links_still_resolve(): void
    {
        $this->assertStringEndsWith('/register', route('register'));
        $this->assertStringEndsWith('/register/stage2', route('register.stage2'));
    }
}
