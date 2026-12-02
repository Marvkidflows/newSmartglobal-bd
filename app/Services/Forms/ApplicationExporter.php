<?php
// LOCATION: app/Services/Forms/ApplicationExporter.php   (NEW — Central Form Management System)
//
// CSV export of application records for the Registration Team ("export where authorised").
//   * Needs the `export_applications` ability (Registration Lead / Management by default — config/forms.php).
//   * Uses the SAME scope + filters as the application list (FormApplicationService::listQuery), so a user can only export rows they may already see.
//   * NEVER exports internal notes, staff-only events, internal audit details, access-token hashes, IP hashes or file paths.
//   * Spreadsheet-formula injection is neutralised: any cell that starts with = + - @ TAB or CR is prefixed with an apostrophe.
//   * Every exported application gets an "exported" entry in its staff-only history (who, when, how many rows), so exports are auditable.
//   * Capped at config('forms.export.max_rows') rows per download.

namespace App\Services\Forms;

use App\Models\RegistrationFormSubmission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ApplicationExporter
{
    private const HEADERS = ['Reference', 'Form', 'Category', 'Programme', 'Applicant name', 'Applicant email', 'Applicant phone', 'Status', 'Department', 'Assigned officer', 'Submitted at (UTC)', 'Decided at (UTC)', 'Answers', 'Documents (count)'];

    public function __construct(private FormApplicationService $apps) {}

    public function download(User $actor, array $filters): StreamedResponse
    {
        FormPermissions::authorize($actor, 'export_applications', 'Only a Registration Lead or Management can export applications.');

        $max   = (int) config('forms.export.max_rows', 5000);
        $query = $this->apps->listQuery($actor, $filters)->with('assignee')->withCount('files')->limit($max);
        $rows  = $query->get();

        $now = now();
        DB::transaction(function () use ($rows, $actor, $now) {
            foreach ($rows->chunk(500) as $chunk) {
                DB::table('registration_form_submission_events')->insert($chunk->map(fn ($s) => [
                    'submission_id' => $s->id, 'type' => 'exported', 'visibility' => 'staff', 'actor_type' => 'staff', 'actor_id' => $actor->id,
                    'actor_name' => mb_substr((string) ($actor->name ?? $actor->full_name ?? ''), 0, 160), 'note' => 'Application exported to CSV.',
                    'meta' => json_encode(['rows' => $rows->count()]), 'created_at' => $now,
                ])->all());
            }
        });
        Log::info('Registration applications exported', ['user_id' => $actor->id, 'rows' => $rows->count(), 'filters' => array_intersect_key($filters, array_flip(['form_id', 'category', 'status', 'department', 'assigned', 'from', 'to', 'q']))]);

        $name = 'applications-' . $now->format('Ymd-His') . '.csv';

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");   // UTF-8 BOM so Excel reads accents correctly
            fputcsv($out, self::HEADERS);
            foreach ($rows as $s) {
                fputcsv($out, array_map([self::class, 'safe'], $this->row($s)));
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function row(RegistrationFormSubmission $s): array
    {
        $labels  = collect((array) $s->fields_snapshot)->pluck('label', 'key');
        $types   = collect((array) $s->fields_snapshot)->pluck('type', 'key');
        $answers = [];
        foreach ((array) $s->answers as $key => $value) {
            if (($types[$key] ?? null) === 'file') { continue; }
            $answers[] = ($labels[$key] ?? $key) . ': ' . (is_array($value) ? implode(', ', array_map('strval', $value)) : (string) $value);
        }

        return [
            $s->reference, $s->form_title, config('forms.categories.' . $s->category, $s->category), $s->programme_name, $s->applicant_name, $s->applicant_email,
            $s->applicant_phone, FormApplicationService::STATUS_LABELS[$s->status] ?? $s->status, $s->department, $s->assignee?->name ?? $s->assignee?->full_name,
            self::utc($s->submitted_at), self::utc($s->decided_at), implode(' | ', $answers), (string) $s->files_count,
        ];
    }

    /** UTC timestamp for a cell; blank when the date is not set (e.g. an application with no decision yet). */
    private static function utc(mixed $at): string
    {
        if ($at === null || $at === '') { return ''; }
        return \Illuminate\Support\Carbon::parse($at)->copy()->utc()->format('Y-m-d H:i');
    }

    /** Neutralise spreadsheet formulas (CSV injection). */
    public static function safe(mixed $v): string
    {
        $v = (string) $v;
        return $v !== '' && preg_match('/^[=+\-@\t\r]/', $v) === 1 ? "'" . $v : $v;
    }
}
