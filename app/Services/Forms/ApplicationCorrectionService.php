<?php
// LOCATION: app/Services/Forms/ApplicationCorrectionService.php
//
// Registration Team correction of an applicant's submitted answers. The original submission is NEVER silently overwritten:
//   * the first correction copies the as-submitted answers into submissions.original_answers (kept for good);
//   * every changed field gets an append-only row in registration_form_submission_revisions (old, new, reason, actor, time);
//   * the merged answers are re-validated with the SAME rules as the public form (FormRuntime), against the form AS IT WAS when submitted;
//   * the application's history gets an 'answers_corrected' entry. Files are not edited here (staff attach documents separately).

namespace App\Services\Forms;

use App\Models\RegistrationFormSubmission;
use App\Models\RegistrationFormSubmissionEvent;
use App\Models\RegistrationFormSubmissionRevision;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApplicationCorrectionService
{
    private const FINAL = ['approved', 'rejected', 'closed'];

    public function __construct(private FormApplicationService $apps) {}

    /** @param array<string,mixed> $changes field key => new value */
    public function correct(RegistrationFormSubmission $s, User $actor, array $changes, string $reason): RegistrationFormSubmission
    {
        $this->apps->authorizeAccess($s, $actor);
        FormPermissions::authorize($actor, 'review_applications');
        if (in_array($s->status, self::FINAL, true)) {
            abort(409, 'Reopen the application before correcting it.');
        }
        $reason = FormRuntime::text($reason, true);
        if (mb_strlen($reason) < (int) config('forms.limits.min_reason_length', 5)) {
            throw ValidationException::withMessages(['reason' => 'Say why the information is being corrected.']);
        }

        $defs = collect((array) $s->fields_snapshot)->keyBy('key');
        foreach (array_keys($changes) as $key) {
            $f = $defs->get($key);
            if (!$f || in_array($f['type'] ?? '', ['file', 'info'], true)) {
                throw ValidationException::withMessages(["answers.$key" => 'This field cannot be corrected here.']);
            }
        }
        if ($changes === []) {
            throw ValidationException::withMessages(['answers' => 'Nothing to correct.']);
        }

        $current = (array) $s->answers;
        $merged = array_merge($current, $changes);
        [$clean, $errors] = FormRuntime::validate(array_values((array) $s->fields_snapshot), $merged);
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($s, $actor, $changes, $reason, $current, $clean, $defs) {
            $s = RegistrationFormSubmission::whereKey($s->id)->lockForUpdate()->first();
            $changed = [];
            foreach (array_keys($changes) as $key) {
                $old = $current[$key] ?? null;
                $new = $clean[$key] ?? null;
                if ($old === $new) continue;
                RegistrationFormSubmissionRevision::create([
                    'submission_id' => $s->id, 'field_key' => $key, 'field_label' => $defs[$key]['label'] ?? $key,
                    'old_value' => ['v' => $old], 'new_value' => ['v' => $new], 'reason' => $reason,
                    'actor_id' => $actor->id, 'actor_name' => $actor->name ?? $actor->full_name,
                ]);
                $changed[] = $key;
            }
            if ($changed === []) {
                return $s;
            }

            $answers = $current;
            foreach ($changed as $key) {
                if (array_key_exists($key, $clean)) { $answers[$key] = $clean[$key]; } else { unset($answers[$key]); }
            }
            $update = ['answers' => $answers, 'last_staff_activity_at' => now()];
            if ($s->original_answers === null) {
                $update['original_answers'] = $current;   // as submitted — preserved permanently
            }
            foreach (['applicant_name' => 200, 'applicant_email' => 190, 'applicant_phone' => 60] as $map => $len) {
                $key = $defs->firstWhere('maps_to', $map)['key'] ?? null;
                if ($key !== null && in_array($key, $changed, true)) {
                    $val = $answers[$key] ?? null;
                    $update[$map] = $val === null ? null : mb_substr($map === 'applicant_email' ? strtolower(trim((string) $val)) : (string) $val, 0, $len);
                }
            }
            $s->update($update);
            RegistrationFormSubmissionEvent::create([
                'submission_id' => $s->id, 'type' => 'answers_corrected', 'visibility' => 'staff', 'actor_type' => 'staff', 'actor_id' => $actor->id,
                'actor_name' => $actor->name ?? $actor->full_name, 'note' => $reason, 'meta' => ['fields' => $changed],
            ]);

            return $s->fresh();
        });
    }

    public function history(RegistrationFormSubmission $s): array
    {
        return $s->revisions()->get()->map(fn ($r) => [
            'id' => $r->id, 'field_key' => $r->field_key, 'field_label' => $r->field_label,
            'old_value' => $r->old_value['v'] ?? null, 'new_value' => $r->new_value['v'] ?? null,
            'reason' => $r->reason, 'actor_name' => $r->actor_name, 'at' => optional($r->created_at)->toIso8601String(),
        ])->values()->all();
    }
}
