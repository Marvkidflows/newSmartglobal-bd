<?php
// LOCATION: database/seeders/ProgrammeCatalogSeeder.php
//
// Reference data ONLY, safe in every environment (idempotent firstOrCreate, never overwrites an edit made by staff): the five programme settings rows
// and the benefits ADVERTISED on the flyers. Benefits start with rules_active = false and no amounts. The registration window below is DATA the flyers
// state (1-15 December 2026); it lives in programme_settings so Registration Team / Management can change it in the admin interface. No code reads it
// as a constant.

namespace Database\Seeders;

use App\Models\Programme\{ProgrammeBenefit, ProgrammeSetting};
use App\Support\Programmes\ProgrammeCatalog;
use Illuminate\Database\Seeder;

class ProgrammeCatalogSeeder extends Seeder
{
    public function run(): void
    {
        foreach (ProgrammeCatalog::all() as $key => $c) {
            ProgrammeSetting::firstOrCreate(['programme_key' => $key], [
                'title' => $c['title'], 'programme_label' => $c['label'],
                'registration_opens_at' => '2026-12-01 00:00:00', 'registration_closes_at' => $c['closes'] ?? '2026-12-15 23:59:59',
            ]);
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
