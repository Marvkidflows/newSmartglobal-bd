<?php
// LOCATION: app/Console/Commands/ProgrammeDailyTasks.php   (NEW — 2027 programmes "tasks 4 times daily")
// Creates the day's daily tasks for every programme whose settings enable them (features.daily_tasks.enabled) and assigns them to approved
// participants. Idempotent: safe to re-run for the same date. Scheduled daily at 00:05 Africa/Lagos (routes/console.php).
//     php artisan programme:daily-tasks                 (today, Lagos time)
//     php artisan programme:daily-tasks --date=2026-12-07

namespace App\Console\Commands;

use App\Services\Programme\ProgrammeService;
use App\Support\Programmes\ProgrammeCatalog;
use Carbon\Carbon;
use Illuminate\Console\Command;

class ProgrammeDailyTasks extends Command
{
    protected $signature = 'programme:daily-tasks {--date= : Y-m-d (Africa/Lagos); default today}';
    protected $description = "Create and assign the day's daily programme tasks (only programmes with daily tasks enabled).";

    public function handle(ProgrammeService $svc): int
    {
        try {
            $date = $this->option('date') ? Carbon::createFromFormat('Y-m-d', (string) $this->option('date'), 'Africa/Lagos') : Carbon::now('Africa/Lagos');
        } catch (\Throwable) {
            $this->error('--date must be YYYY-MM-DD.');
            return self::FAILURE;
        }
        foreach (array_keys(ProgrammeCatalog::all()) as $key) {
            $r = $svc->createDailyTasks($key, $date);
            $this->line(sprintf('%-22s %s: %d task(s) created, %d assignment(s) added', $key, $date->format('Y-m-d'), $r['created'], $r['assigned']));
        }
        return self::SUCCESS;
    }
}
