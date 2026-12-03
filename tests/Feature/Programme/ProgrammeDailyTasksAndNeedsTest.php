<?php
// LOCATION: tests/Feature/Programme/ProgrammeDailyTasksAndNeedsTest.php   (NEW — 2027 programmes)
// "Tasks 4 times daily" from programme settings (idempotent, approved participants only), and the needs calendar (description + date only,
// participant-owned, visible to staff). Nothing here creates money, projections or amounts.

namespace Tests\Feature\Programme;

use App\Models\Programme\ProgrammeNeed;
use App\Models\Programme\ProgrammeTask;
use App\Models\Programme\ProgrammeTaskAssignment;
use Illuminate\Support\Facades\Schema;

class ProgrammeDailyTasksAndNeedsTest extends ProgrammeTestCase
{
    private function enableDaily(string $key, array $extra = []): void
    {
        $this->asStaff($this->lead)->putJson("/api/programmes/staff/settings/{$key}", ['features' => ['daily_tasks' => $extra + [
            'enabled' => true, 'title' => 'Daily task', 'description' => 'Complete today\'s activity in your dashboard.']]])->assertOk();
    }

    public function test_four_daily_tasks_are_created_and_assigned_once_per_day_to_approved_participants(): void
    {
        // "Today" is 8 Dec, so the dashboard's automatic top-up (today's tasks) adds nothing beyond the two runs below.
        $this->travelTo(\Carbon\Carbon::parse('2026-12-08 10:00', 'Africa/Lagos')->utc());
        $approved = $this->enrol('a@example.test', 'kids_future');
        $pending  = $this->enrol('p@example.test', 'kids_future', 'under_review');
        $other    = $this->enrol('b@example.test', 'business_benefits');
        $this->enableDaily('kids_future');

        $this->artisan('programme:daily-tasks', ['--date' => '2026-12-07'])->expectsOutputToContain('kids_future')->assertSuccessful();
        $tasks = ProgrammeTask::where('programme_key', 'kids_future')->where('category', 'daily')->orderBy('due_at')->get();
        $this->assertCount(4, $tasks);
        $this->assertSame(['05:00', '11:00', '15:00', '19:00'], $tasks->map(fn ($t) => $t->due_at->copy()->utc()->format('H:i'))->all(), '6am, 12pm, 4pm, 8pm Lagos');
        $this->assertSame(4, ProgrammeTaskAssignment::where('enrolment_id', $approved->id)->count());
        $this->assertSame(0, ProgrammeTaskAssignment::where('enrolment_id', $pending->id)->count(), 'only approved participants');
        $this->assertSame(0, ProgrammeTask::where('programme_key', 'business_benefits')->count(), 'a programme without daily tasks enabled gets none');

        // Re-running the same day changes nothing; the next day adds four more.
        $this->artisan('programme:daily-tasks', ['--date' => '2026-12-07'])->assertSuccessful();
        $this->assertSame(4, ProgrammeTask::where('category', 'daily')->count());
        $this->artisan('programme:daily-tasks', ['--date' => '2026-12-08'])->assertSuccessful();
        $this->assertSame(8, ProgrammeTaskAssignment::where('enrolment_id', $approved->id)->count());

        // The participant sees them as ordinary tasks.
        $this->assertCount(8, collect($this->asParticipant($approved)->getJson($this->url($approved, 'tasks'))->assertOk()->json('tasks'))->where('category', 'daily'));
    }

    public function test_daily_task_settings_are_validated_and_merge_with_other_features(): void
    {
        $plan = \App\Models\InvestmentPlan::create(['name' => 'Kids Future 2027', 'min_amount' => 100, 'max_amount' => 6000, 'status' => 'active']);
        $this->asStaff($this->admin)->putJson('/api/programmes/staff/settings/kids_future', ['features' => ['investment_plan_id' => $plan->id]])->assertOk();
        $this->asStaff($this->lead)->putJson('/api/programmes/staff/settings/kids_future', ['features' => ['daily_tasks' => ['enabled' => true, 'slots' => ['25:00']]]])->assertStatus(422);
        $this->enableDaily('kids_future', ['slots' => ['07:30', '19:30']]);

        $features = \App\Models\Programme\ProgrammeSetting::where('programme_key', 'kids_future')->value('features');
        $features = is_array($features) ? $features : json_decode((string) $features, true);
        $this->assertSame($plan->id, $features['investment_plan_id'], 'saving daily tasks must not erase the plan link');
        $this->assertSame(['07:30', '19:30'], $features['daily_tasks']['slots']);

        $this->enrol('a@example.test', 'kids_future');
        $this->artisan('programme:daily-tasks', ['--date' => '2026-12-07'])->assertSuccessful();
        $this->assertSame(2, ProgrammeTask::where('category', 'daily')->count());
    }

    public function test_needs_calendar_is_owned_by_the_participant_visible_to_staff_and_holds_no_amounts(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 5));
        $mine  = $this->enrol('a@example.test', 'kids_future');
        $other = $this->enrol('b@example.test', 'kids_future');

        $this->asParticipant($mine)->postJson($this->url($mine, 'needs'), ['title' => 'School uniform', 'needed_on' => '2027-01-10', 'note' => 'Before resumption'])->assertCreated();
        $this->asParticipant($mine)->postJson($this->url($mine, 'needs'), ['title' => 'Past date', 'needed_on' => '2026-11-01'])->assertStatus(422);
        $this->asParticipant($mine)->postJson($this->url($mine, 'needs'), ['needed_on' => '2027-01-10'])->assertStatus(422);
        $needs = $this->asParticipant($mine)->getJson($this->url($mine, 'needs'))->assertOk()->json('needs');
        $this->assertCount(1, $needs);
        $this->assertSame('School uniform', $needs[0]['title']);

        // Another participant can neither see nor delete it.
        $this->assertCount(0, $this->asParticipant($other)->getJson($this->url($other, 'needs'))->json('needs'));
        $this->asParticipant($other)->deleteJson($this->url($other, 'needs/' . $needs[0]['id']))->assertNotFound();

        // Staff see it for the programme.
        $staff = $this->asStaff($this->member)->getJson('/api/programmes/staff/needs?programme_key=kids_future')->assertOk()->json('needs');
        $this->assertSame('School uniform', $staff[0]['title']);
        $this->assertSame($mine->reference, $staff[0]['reference']);

        // No money or projection columns exist on the calendar.
        foreach (['amount', 'projected_gain', 'gain', 'value', 'total'] as $col) { $this->assertFalse(Schema::hasColumn('programme_needs', $col)); }

        $this->asParticipant($mine)->deleteJson($this->url($mine, 'needs/' . $needs[0]['id']))->assertOk();
        $this->assertSame(0, ProgrammeNeed::count());
    }
}
