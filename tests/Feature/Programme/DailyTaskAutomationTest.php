<?php
// LOCATION: tests/Feature/Programme/DailyTaskAutomationTest.php   (Dec 2026 — "Management should not run commands")
// Daily tasks appear WITHOUT anyone running programme:daily-tasks: a participant gets today's tasks the moment they are approved, and again
// whenever they open their dashboard (in case the nightly scheduler did not run). Never duplicated; one "tasks are ready" notification per day.

namespace Tests\Feature\Programme;

use App\Models\Programme\ProgrammeNotification;
use App\Models\Programme\ProgrammeTask;
use App\Models\Programme\ProgrammeTaskAssignment;
use Carbon\Carbon;

class DailyTaskAutomationTest extends ProgrammeTestCase
{
    private function enableDaily(): void
    {
        $this->asStaff($this->lead)->putJson('/api/programmes/staff/settings/kids_future', ['features' => ['daily_tasks' => [
            'enabled' => true, 'title' => 'Daily task', 'description' => 'Complete today\'s activity.']]])->assertOk();
    }

    public function test_a_newly_approved_participant_gets_todays_tasks_without_any_command(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07 09:00', 'Africa/Lagos')->utc());
        $this->enableDaily();
        $e = $this->enrol('new@example.test', 'kids_future', 'under_review');
        $this->assertSame(0, ProgrammeTaskAssignment::where('enrolment_id', $e->id)->count());

        $this->svc->transition($e, 'approved', $this->admin);

        $this->assertSame(4, ProgrammeTaskAssignment::where('enrolment_id', $e->id)->count(), 'four tasks for today, created on approval');
        $this->assertSame(1, ProgrammeNotification::where('enrolment_id', $e->id)->where('type', 'daily_tasks')->count());

        // The nightly run for the same day, and the dashboard, change nothing (no duplicates, no second notification).
        $this->artisan('programme:daily-tasks', ['--date' => '2026-12-07'])->assertSuccessful();
        $this->asParticipant($e)->getJson($this->url($e, 'tasks'))->assertOk();
        $this->assertSame(4, ProgrammeTask::where('category', 'daily')->count());
        $this->assertSame(4, ProgrammeTaskAssignment::where('enrolment_id', $e->id)->count());
        $this->assertSame(1, ProgrammeNotification::where('enrolment_id', $e->id)->where('type', 'daily_tasks')->count());
    }

    public function test_opening_the_dashboard_tops_up_todays_tasks_if_the_scheduler_did_not_run(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 07:00', 'Africa/Lagos')->utc());
        $this->enableDaily();
        $e = $this->enrol('a@example.test', 'kids_future');        // approved earlier; no scheduler ran today
        $pending = $this->enrol('p@example.test', 'kids_future', 'under_review');

        $this->asParticipant($e)->getJson($this->url($e, 'overview'))->assertOk()->assertJsonPath('counts.tasks_assigned', 4);
        $tasks = collect($this->asParticipant($e)->getJson($this->url($e, 'tasks'))->assertOk()->json('tasks'))->where('category', 'daily');
        $this->assertCount(4, $tasks);
        $this->assertSame(0, ProgrammeTaskAssignment::where('enrolment_id', $pending->id)->count(), 'only approved participants receive tasks');

        // Next day: the dashboard adds that day's tasks, once.
        $this->travelTo(Carbon::parse('2026-12-10 08:00', 'Africa/Lagos')->utc());
        $this->asParticipant($e)->getJson($this->url($e, 'tasks'))->assertOk();
        $this->asParticipant($e)->getJson($this->url($e, 'tasks'))->assertOk();
        $this->assertSame(8, ProgrammeTaskAssignment::where('enrolment_id', $e->id)->count());
        $this->assertSame(2, ProgrammeNotification::where('enrolment_id', $e->id)->where('type', 'daily_tasks')->count());
    }

    public function test_a_programme_without_daily_tasks_enabled_gets_none(): void
    {
        $e = $this->enrol('b@example.test', 'family_benefits', 'under_review');
        $this->svc->transition($e, 'approved', $this->admin);
        $this->asParticipant($e)->getJson($this->url($e, 'tasks'))->assertOk();
        $this->assertSame(0, ProgrammeTask::where('category', 'daily')->count());
    }

    public function test_the_four_daily_tasks_are_pre_configured_for_kids_and_business_with_flyer_dates_in_lagos_time(): void
    {
        // Run the seeder as on Railway (the test fixture switches the defaults off; re-seeding a fresh table shows the shipped configuration).
        \App\Models\Programme\ProgrammeSetting::query()->delete();
        $this->seed(\Database\Seeders\ProgrammeCatalogSeeder::class);
        foreach (['kids_future', 'business_benefits'] as $key) {
            $s = \App\Models\Programme\ProgrammeSetting::where('programme_key', $key)->first();
            $d = $s->features['daily_tasks'];
            $this->assertTrue($d['enabled'], "$key daily tasks are configured by the developer");
            $this->assertSame(['06:00', '12:00', '16:00', '20:00'], $d['slots']);
            $this->assertSame('2026-12-01 00:00', $s->registration_opens_at->copy()->setTimezone('Africa/Lagos')->format('Y-m-d H:i'));
            $this->assertSame('2026-12-10 23:59', $s->registration_closes_at->copy()->setTimezone('Africa/Lagos')->format('Y-m-d H:i'), "$key closes with 10 Dec (flyer)");
        }
        $this->assertArrayNotHasKey('daily_tasks', (array) \App\Models\Programme\ProgrammeSetting::where('programme_key', 'family_benefits')->value('features'));

        // A wording / time change made by the programme administrator is never overwritten by re-seeding.
        $this->asStaff($this->lead)->putJson('/api/programmes/staff/settings/kids_future', ['features' => ['daily_tasks' => ['title' => 'Read today\'s lesson']]])->assertOk();
        $this->seed(\Database\Seeders\ProgrammeCatalogSeeder::class);
        $kids = \App\Models\Programme\ProgrammeSetting::where('programme_key', 'kids_future')->first()->features['daily_tasks'];
        $this->assertSame('Read today\'s lesson', $kids['title']);
        $this->assertSame(['06:00', '12:00', '16:00', '20:00'], $kids['slots'], 'changing the wording keeps the four times');
    }

    /** Not only Kids / Business: any programme gets automatic daily tasks once a Lead switches them on, and can be linked to a plan. */
    public function test_daily_tasks_and_the_plan_link_work_for_every_programme(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07 09:00', 'Africa/Lagos')->utc());
        $this->asStaff($this->lead)->putJson('/api/programmes/staff/settings/family_benefits', ['features' => ['daily_tasks' => [
            'enabled' => true, 'slots' => ['08:00', '18:00'], 'title' => 'Family check-in', 'description' => 'Share one family update.']]])->assertOk();
        $plan = \App\Models\InvestmentPlan::create(['name' => 'Family 2027', 'min_amount' => 50, 'max_amount' => 1000, 'status' => 'active']);
        $this->asStaff($this->lead)->putJson('/api/programmes/staff/settings/family_benefits', ['features' => ['investment_plan_id' => $plan->id]])->assertOk();

        $e = $this->enrol('family@example.test', 'family_benefits', 'under_review');
        $this->svc->transition($e, 'approved', $this->admin);

        $this->assertSame(2, ProgrammeTaskAssignment::where('enrolment_id', $e->id)->count(), 'two slots configured -> two tasks today');
        // Each daily task is titled "<title> <n> of <slots> — <day, time>" so participants can tell the slots apart.
        $titles = ProgrammeTask::where('programme_key', 'family_benefits')->where('category', 'daily')->orderBy('due_at')->pluck('title')->all();
        $this->assertCount(2, $titles);
        $this->assertStringStartsWith('Family check-in 1 of 2', $titles[0]);
        $this->assertStringStartsWith('Family check-in 2 of 2', $titles[1]);
        $ov = $this->asParticipant($e)->getJson($this->url($e, 'overview'))->assertOk();
        $this->assertTrue($ov->json('programme.features.daily_tasks.enabled'));
        $this->assertSame('Family 2027', $ov->json('programme.investment.plan.name'));
        $this->assertSame(0, ProgrammeTaskAssignment::whereHas('task', fn ($q) => $q->where('programme_key', 'kids_future'))->where('enrolment_id', $e->id)->count(), 'tasks stay in their own programme');
    }
}
