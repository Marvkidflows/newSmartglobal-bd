<?php
// LOCATION: database/seeders/ProgrammeCatalogSeeder.php
//
// Reference data ONLY, safe in every environment (idempotent firstOrCreate, never overwrites an edit made by staff): the five programme settings rows
// and the benefits ADVERTISED on the flyers. Benefits start with rules_active = false and no amounts. The registration window below is DATA the flyers
// state (1-15 December 2026; Kids Future and Business Benefits 1-10 December), in Africa/Lagos time; it lives in programme_settings so Registration Team / Management can change it in the admin interface. No code reads it
// as a constant.

namespace Database\Seeders;

use App\Models\Programme\{ProgrammeBenefit, ProgrammeSetting};
use App\Support\Programmes\ProgrammeCatalog;
use Illuminate\Database\Seeder;

class ProgrammeCatalogSeeder extends Seeder
{
    /** Programme dates are Africa/Lagos wall-clock times (the flyers), stored as UTC instants (app timezone is UTC). */
    private const TZ = 'Africa/Lagos';

    /**
     * Developer-configured default daily tasks (2027 flyers: "tasks 4 times daily") for the programmes that advertise them. Applied ONLY when the
     * programme has no daily-task settings yet; an authorised programme administrator (Programmes admin -> Daily tasks & needs) can change the
     * wording or times, or switch them off. The wording is neutral: no earnings, rewards or projections are attached to a task.
     */
    private const DAILY_TASKS = ['kids_future', 'business_benefits'];
    private const DAILY_DEFAULT = [
        'enabled' => true, 'slots' => ['06:00', '12:00', '16:00', '20:00'], 'title' => 'Daily programme check-in',
        'description' => 'Open your programme dashboard, read today\'s update from the SSI Programme team and mark this task as done.',
    ];

    private function lagos(string $wall): \Carbon\Carbon
    {
        return \Carbon\Carbon::parse($wall, self::TZ)->utc();
    }

    public function run(): void
    {
        foreach (ProgrammeCatalog::all() as $key => $c) {
            $opens  = '2026-12-01 00:00:00';
            $closes = $c['closes'] ?? '2026-12-15 23:59:59';
            $setting = ProgrammeSetting::firstOrCreate(['programme_key' => $key], [
                'title' => $c['title'], 'programme_label' => $c['label'],
                'registration_opens_at' => $this->lagos($opens), 'registration_closes_at' => $this->lagos($closes),
            ]);
            // Correction (Dec 2026): earlier runs stored these Lagos times as if they were UTC (one hour late). Fix them ONLY if they still hold
            // exactly that untouched seeded value; a date staff changed is never touched. This moves nothing later — it removes the extra hour.
            foreach (['registration_opens_at' => $opens, 'registration_closes_at' => $closes] as $col => $wall) {
                $v = $setting->{$col};
                if ($v && $v->copy()->utc()->format('Y-m-d H:i:s') === $wall) {
                    $setting->forceFill([$col => $this->lagos($wall)])->save();
                }
            }
            if (in_array($key, self::DAILY_TASKS, true)) {
                $features = is_array($setting->features) ? $setting->features : [];
                if (! array_key_exists('daily_tasks', $features)) {
                    $setting->forceFill(['features' => $features + ['daily_tasks' => self::DAILY_DEFAULT]])->save();
                }
            }
            foreach ($c['benefits'] as $bk => $title) {
                ProgrammeBenefit::firstOrCreate(['programme_key' => $key, 'benefit_key' => $bk], ['title' => $title, 'advertised_on_flyer' => true, 'rules_active' => false]);
            }
            // A newer flyer no longer advertises a benefit: keep the row (history, any decisions) but stop advertising it.
            ProgrammeBenefit::where('programme_key', $key)->whereNotIn('benefit_key', array_keys($c['benefits']))->update(['advertised_on_flyer' => false]);
            // Default wording replaced by the 2027 Kids flyer — only if staff never changed it.
            ProgrammeBenefit::where('programme_key', $key)->where('benefit_key', 'and_more')->where('title', 'And More…')->update(['title' => $c['benefits']['and_more'] ?? 'And More…']);
        }
    }
}
