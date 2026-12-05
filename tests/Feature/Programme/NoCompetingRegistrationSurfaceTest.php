<?php
// LOCATION: tests/Feature/Programme/NoCompetingRegistrationSurfaceTest.php
// Responsibility boundary: this project must not contain a second Registration Team applicant-management system, and must not modify investor / financial
// systems. These tests fail if such a surface (re)appears.

namespace Tests\Feature\Programme;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Gate, Route};
use Tests\TestCase;

class NoCompetingRegistrationSurfaceTest extends TestCase
{
    use RefreshDatabase;   // the workflow test below creates users / enrolments

    public function test_no_applicant_management_or_application_decision_routes_exist(): void
    {
        foreach (Route::getRoutes() as $r) {
            $u = $r->uri();
            $this->assertFalse(str_starts_with($u, 'api/applicant-admin'), "competing staff applicant route: $u");
            $this->assertFalse(str_contains($u, 'programmes/staff/enrolments') && str_ends_with($u, '/status'), "competing programme application decision route: $u");
        }
    }

    public function test_the_staff_applicant_controller_and_applicant_gates_are_gone(): void
    {
        $this->assertFalse(class_exists(\App\Http\Controllers\Applicant\ApplicantStaffController::class));
        foreach (['applicant.view', 'applicant.review', 'applicant.decide', 'applicant.assign', 'applicant.view-audit', 'programme.decide'] as $g) $this->assertFalse(Gate::has($g), $g);
    }

    public function test_the_project_only_adds_its_own_route_groups(): void
    {
        $prefixes = collect(Route::getRoutes())->map(fn ($r) => $r->uri())->filter(fn ($u) => str_contains($u, 'programme') || str_contains($u, 'applicant'))->map(fn ($u) => implode('/', array_slice(explode('/', $u), 0, 2)))->unique()->sort()->values()->all();
        // Dec 2026: Investor Portal -> My Programmes (Management decision) adds exactly three investor routes, and nothing else under investor-investment.
        $this->assertSame(['api/applicant-portal', 'api/investor-investment', 'api/programme-portal', 'api/programmes'], $prefixes);
        $investor = collect(Route::getRoutes())->map(fn ($r) => $r->uri())
            ->filter(fn ($u) => str_starts_with($u, 'api/investor-investment/') && (str_contains($u, 'programme') || str_contains($u, 'applicant')))->sort()->values()->all();
        $this->assertSame(['api/investor-investment/my-programmes', 'api/investor-investment/my-programmes/close', 'api/investor-investment/my-programmes/{reference}/open'], $investor);
    }

    public function test_programme_and_applicant_workflows_create_no_investor_staff_or_financial_records(): void
    {
        $users = \App\Models\User::count(); $money = [\App\Models\WalletLedgerEntry::count(), \App\Models\Transaction::count(), \App\Models\InvestmentAccount::count()];
        $svc = app(\App\Services\Programme\ProgrammeService::class); $actor = \App\Models\User::factory()->create(['role' => 'registration_lead', 'status' => 'active']); $users++;
        $e = $svc->createEnrolment(['email' => 'p@example.test', 'full_name' => 'P'], 'kids_future');
        foreach (['under_review', 'approved'] as $s) $e = $svc->transition($e, $s, $actor);
        app(\App\Services\Applicant\ApplicantService::class)->createApplication(['email' => 'a@example.test', 'full_name' => 'A'], 'Support');
        $this->assertSame($users, \App\Models\User::count());
        $this->assertSame($money, [\App\Models\WalletLedgerEntry::count(), \App\Models\Transaction::count(), \App\Models\InvestmentAccount::count()]);
        $this->assertSame(0, \App\Models\Programme\ProgrammeBenefitDecision::count());          // approval activates no benefit
        $this->assertSame(0, \App\Models\Programme\ProgrammeBenefit::where('rules_active', true)->count());
    }
}
