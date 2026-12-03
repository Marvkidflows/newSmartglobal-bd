<?php
// LOCATION: tests/Feature/Programme/ProgrammeTestCase.php — shared fixtures. Isolated in-memory SQLite database (phpunit.xml). No real data touched.
// STATUS: written, NOT EXECUTED (no PHP in the authoring sandbox). Run: php artisan test --filter=Programme

namespace Tests\Feature\Programme;

use App\Models\Programme\{ProgrammeEnrolment, ProgrammeParticipant};
use App\Models\User;
use App\Services\Programme\ProgrammeService;
use App\Support\Programmes\ProgrammeCatalog;
use Database\Seeders\ProgrammeCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

abstract class ProgrammeTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $member, $lead, $admin, $financial, $investor;
    protected ProgrammeService $svc;
    protected bool $keepSeededDailyTasks = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ProgrammeCatalogSeeder::class);
        // The seeder pre-configures daily tasks for Kids Future and Business Benefits. Tests about other features start with them OFF so task
        // counts stay exact; daily-task tests switch them on explicitly (see DailyTaskAutomationTest / ProgrammeDailyTasksAndNeedsTest).
        if (! $this->keepSeededDailyTasks) {
            foreach (\App\Models\Programme\ProgrammeSetting::all() as $st) {
                $f = is_array($st->features) ? $st->features : [];
                if (isset($f['daily_tasks'])) { $f['daily_tasks']['enabled'] = false; $st->forceFill(['features' => $f])->save(); }
            }
        }
        $this->svc = app(ProgrammeService::class);
        $this->member    = User::factory()->create(['role' => 'registration_member', 'status' => 'active']);
        $this->lead      = User::factory()->create(['role' => 'registration_lead', 'status' => 'active']);
        $this->admin     = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->financial = User::factory()->create(['role' => 'financial', 'status' => 'active']);
        $this->investor  = User::factory()->create(['role' => 'investor', 'status' => 'active']);
    }

    protected function enrol(string $email, string $programme, string $status = 'approved', string $name = 'Test Person'): ProgrammeEnrolment
    {
        $e = $this->svc->createEnrolment(['email' => $email, 'full_name' => $name, 'password' => 'Passw0rd!x'], $programme);
        if ($status !== 'submitted') $e->forceFill(['status' => $status])->save();
        return $e->fresh();
    }

    protected function asParticipant(ProgrammeEnrolment|ProgrammeParticipant $who): static
    {
        $p = $who instanceof ProgrammeEnrolment ? $who->participant : $who;
        Sanctum::actingAs($p, [ProgrammeParticipant::TOKEN_ABILITY]);
        return $this;
    }

    protected function asStaff(User $u): static { Sanctum::actingAs($u, ['*']); return $this; }

    protected function url(ProgrammeEnrolment $e, string $path = 'overview'): string { return "/api/programme-portal/enrolments/{$e->reference}/{$path}"; }
}
