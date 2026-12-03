<?php
// LOCATION: app/Console/Commands/RegistrationFormsStatus.php   (NEW — go-live preparation, Dec 2026)
// READ-ONLY report for the December window: for every registration form, its real status, window (in the form's own timezone), what an
// applicant sees right now, whether the Registration Team review is recorded, and exactly what still blocks publication.
// It changes nothing — no status, date, setting or record is written. Safe to run on production at any time.
//     php artisan registration:forms-status            (all non-archived forms)
//     php artisan registration:forms-status --json     (machine-readable)

namespace App\Console\Commands;

use App\Models\RegistrationForm;
use App\Services\Forms\FormDefinitionService;
use Illuminate\Console\Command;

class RegistrationFormsStatus extends Command
{
    protected $signature = 'registration:forms-status {--json : print JSON instead of a table}';
    protected $description = 'Read-only: status, window, public availability, Registration Team review and publication blockers of every registration form.';

    public function handle(FormDefinitionService $forms): int
    {
        $now = now();
        $rows = RegistrationForm::whereNull('archived_at')->with('fields')->orderBy('id')->get()->map(function (RegistrationForm $f) use ($forms) {
            $tz = $f->timezone ?: config('forms.default_timezone', 'Africa/Lagos');
            $fmt = fn ($d) => $d ? $d->copy()->setTimezone($tz)->format('Y-m-d H:i') . " ($tz)" : '—';
            $review = $forms->teamReviewSummary($f);
            $blockers = $f->status === 'published' ? [] : $forms->readiness($f)['problems'];
            if ($review['required'] && $review['recorded'] === null && $f->status !== 'published') {
                $blockers[] = $f->status === 'pending_approval'
                    ? 'Sent to Management, but no Registration Team review is recorded (return it to the team, or the team publishes it with the checklist).'
                    : 'Not published yet: the Registration Team completes the review checklist and clicks "Publish".';
            }
            if ($f->status === 'pending_approval' && $review['recorded'] !== null) {
                $blockers[] = 'Sent to Management for a look before publishing (optional route): Management or the Registration Team can publish it.';
            }

            return [
                'slug' => $f->slug, 'status' => $f->status, 'enabled' => (bool) $f->enabled,
                // Who may APPLY (effective: a ranked-only form never takes public applications) and whether the card is listed publicly.
                'audience' => trim(($f->acceptsPublicApplications() ? 'public ' : '') . ($f->visibility_investor ? 'investor' : '')) ?: 'none',
                'listed_publicly' => $f->listedPublicly(),
                'opens' => $fmt($f->opens_at), 'closes' => $fmt($f->closes_at),
                'applicants_see' => $f->isSuspended() ? 'not listed (suspended by Management)' : ($f->status === 'published' && $f->enabled ? $f->availability() : 'not listed (not published)'),
                'questions' => $f->fields->where('type', '!=', 'info')->count(),
                'team_review' => $review['required'] ? ($review['recorded'] ? 'recorded by ' . ($review['recorded']['by'] ?? '?') : 'not recorded') : 'not required',
                'applications' => $f->submissions()->count(),
                // Who may apply (per-form configuration, Dec 2026): visible in --json for verification against the report.
                'rank_rule' => ($c = $f->requirementConfig())['investor_rank_required']
                    ? 'active rank' . (! empty($c['minimum_rank_level']) ? ', minimum level ' . $c['minimum_rank_level'] : ', any level') : 'none',
                'assignment_rule' => $c['assignment_rule'] ?? 'manual',
                'suspended' => $f->isSuspended(),
                'blockers' => array_values(array_unique($blockers)),
            ];
        })->all();

        if ($this->option('json')) {
            $this->line(json_encode(['server_now_utc' => $now->copy()->utc()->toIso8601String(), 'app_timezone' => config('app.timezone'), 'forms' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            return self::SUCCESS;
        }

        $this->info('Server time: ' . $now->copy()->utc()->format('Y-m-d H:i') . ' UTC  |  ' . $now->copy()->setTimezone('Africa/Lagos')->format('Y-m-d H:i') . ' Africa/Lagos  |  app.timezone = ' . config('app.timezone'));
        if (! $rows) { $this->warn('No registration forms exist yet (run registration:import-flyers and registration:seed-forms — needs Management approval).'); return self::SUCCESS; }
        $this->table(['Form', 'Status', 'Audience', 'Opens', 'Closes', 'Applicants see', 'Qs', 'Team review', 'Apps'],
            array_map(fn ($r) => [$r['slug'], $r['status'] . ($r['enabled'] ? '' : ' (disabled)'), $r['audience'], $r['opens'], $r['closes'], $r['applicants_see'], $r['questions'], $r['team_review'], $r['applications']], $rows));
        foreach ($rows as $r) {
            if ($r['blockers']) {
                $this->line("<comment>{$r['slug']}</comment> — blocking publication:");
                foreach ($r['blockers'] as $b) { $this->line("   • $b"); }
            }
        }
        return self::SUCCESS;
    }
}
