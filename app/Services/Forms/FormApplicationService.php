<?php
// LOCATION: app/Services/Forms/FormApplicationService.php   (NEW — Central Form Management System)
//
// Public / programme APPLICATIONS. HARD BOUNDARIES (each is covered by a test):
//   * a submission never creates, links to or changes a user (investor OR staff), a KYC record, a wallet, a ledger or any financial row;
//   * the same email may apply to many forms and to the same form again — there is no global one-per-email rule;
//   * internal notes, assignments, internal reasons, staff-only documents and staff identities never leave this class through applicantView();
//   * application statuses are their own vocabulary (config forms.application_statuses) and never touch users.status.

namespace App\Services\Forms;

use App\Models\RegistrationForm;
use App\Models\RegistrationFormFile;
use App\Models\RegistrationFormSubmission;
use App\Models\RegistrationFormSubmissionEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FormApplicationService
{
    public const STATUS_LABELS = [
        'submitted' => 'Submitted', 'under_review' => 'Under review', 'pending_information' => 'Pending information',
        'approved' => 'Approved', 'rejected' => 'Rejected', 'closed' => 'Closed',
    ];
    private const FINAL = ['approved', 'rejected', 'closed'];
    private const ASSIGNABLE_ROLES = ['registration_member', 'registration_lead', 'admin'];

    public function __construct(private FormFileStore $files, private FormNotifier $notifier) {}

    // ═══ submission ═══════════════════════════════════════════════════════════════════════════════════════════════════════════════

    /**
     * @param  array<string,mixed>                  $answers  raw `answers` from the request
     * @param  array<string,array<int,UploadedFile>> $uploads  field key => uploaded files
     * @return array{submission: RegistrationFormSubmission, token: string}
     */
    /** The receipt of an earlier submission made with the same idempotency key, or null. Lets a retried request be answered without a second application. */
    public function existingReceipt(RegistrationForm $form, ?string $submissionKey): ?array
    {
        if ($submissionKey === null) {
            return null;
        }
        $s = RegistrationFormSubmission::where('form_id', $form->id)->where('idempotency_key', $submissionKey)->first();

        return $s ? ['submission' => $s, 'token' => RegistrationFormSubmission::tokenForKey($submissionKey, $form->id), 'duplicate' => true] : null;
    }

    public function submit(RegistrationForm $form, array $answers, array $uploads, string $channel, ?User $user, ?string $ip, ?string $submissionKey = null): array
    {
        if ($dup = $this->existingReceipt($form, $submissionKey)) {
            return $dup;   // a retry of something we already accepted (e.g. the response was lost): same application, same code, no second record or e-mail
        }
        if (! $form->acceptsApplications($channel)) {
            abort(409, 'This form is not accepting applications.');
        }

        $form->loadMissing('fields');
        $defs = $form->fields->map(fn ($f) => $f->definition())->values()->all();

        [$clean, $errors, $visible] = FormRuntime::validate($defs, $answers);
        $fileErrors = $this->validateUploads($visible, $uploads);
        if ($errors !== [] || $fileErrors !== []) {
            throw ValidationException::withMessages($errors + $fileErrors);
        }

        $contact = $this->contact($defs, $clean);
        if ($contact['name'] === null || $contact['email'] === null) {
            throw ValidationException::withMessages(['form' => 'This form has no applicant name/email question; it cannot accept applications.']);
        }

        $token  = $submissionKey !== null ? RegistrationFormSubmission::tokenForKey($submissionKey, $form->id) : RegistrationFormSubmission::newAccessToken();
        $stored = [];

        try {
            $submission = DB::transaction(function () use ($form, $defs, $clean, $visible, $uploads, $channel, $user, $ip, $token, $contact, $submissionKey, &$stored) {
                $s = RegistrationFormSubmission::create([
                    'reference' => RegistrationFormSubmission::generateReference(),
                    'form_id' => $form->id, 'form_version' => $form->version, 'form_title' => $form->title, 'category' => $form->category, 'programme_name' => $form->programme_name,
                    'applicant_name' => mb_substr($contact['name'], 0, 200), 'applicant_email' => mb_substr($contact['email'], 0, 190), 'applicant_phone' => $contact['phone'] ? mb_substr($contact['phone'], 0, 60) : null,
                    'answers' => $clean, 'fields_snapshot' => $defs, 'eligibility_snapshot' => $form->eligibilitySnapshot($channel),
                    'channel' => $channel, 'user_id' => $channel === 'investor' ? $user?->id : null,
                    'status' => 'submitted', 'department' => $form->responsible_department,
                    'access_token_hash' => RegistrationFormSubmission::hashToken($token), 'idempotency_key' => $submissionKey,
                    'ip_hash' => $ip ? hash_hmac('sha256', $ip, (string) config('app.key')) : null,
                    'submitted_at' => now(), 'last_applicant_activity_at' => now(),
                ]);

                foreach ($visible as $f) {
                    if ($f['type'] !== 'file') { continue; }
                    foreach ($uploads[$f['key']] ?? [] as $file) {
                        $row = $this->files->store($file, $s, $f['key'], 'applicant', null, false, null, $f['validation']['allowed_ext'] ?? null, $f['validation']['max_kb'] ?? null, 'files.' . $f['key']);
                        $stored[] = [$row->disk, $row->path];
                    }
                }

                $this->event($s, 'submitted', 'applicant', 'applicant', null, $contact['name'], null, 'submitted');

                return $s;
            });
        } catch (\Throwable $e) {
            $this->files->discard($stored);   // the transaction rolled the rows back; do not leave orphan documents behind
            // Two requests with the same key raced: the unique index let one win. Answer the loser with the winner's receipt.
            if ($e instanceof \Illuminate\Database\QueryException && ($dup = $this->existingReceipt($form, $submissionKey))) {
                return $dup;
            }
            throw $e;
        }

        $assignee = $this->autoAssign($submission, $form);
        $notify = (array) ($form->requirementConfig()['notifications'] ?? []);
        if ($notify['notify_team_on_submission'] ?? true) {
            $this->notifier->newApplication($submission);
        }
        if ($assignee && ($notify['notify_assignee'] ?? true)) {
            $this->notifier->assigned($submission, $assignee);
        }
        $this->notifier->confirmation($submission, $token);   // always sent: it carries the applicant's reference and access code

        return ['submission' => $submission->fresh(), 'token' => $token];
    }

    /** @param array<int,array<string,mixed>> $visible @param array<string,mixed> $uploads @return array<string,array<int,string>> */
    private function validateUploads(array $visible, array $uploads): array
    {
        $errors = [];
        $limit  = (int) config('forms.files.max_files_per_field');

        foreach ($visible as $f) {
            if ($f['type'] !== 'file') { continue; }
            $list = array_values(array_filter((array) ($uploads[$f['key']] ?? []), fn ($x) => $x instanceof UploadedFile));
            $max  = min((int) ($f['validation']['max_files'] ?? $limit), $limit);
            $key  = 'files.' . $f['key'];

            if (! empty($f['required']) && $list === []) { $errors[$key][] = $f['label'] . ' is required.'; continue; }
            if (count($list) > $max)                     { $errors[$key][] = "At most {$max} file(s) for {$f['label']}."; continue; }
            foreach ($list as $file) {
                try {
                    $this->files->inspect($file, $key, $f['validation']['allowed_ext'] ?? null, $f['validation']['max_kb'] ?? null);
                } catch (ValidationException $e) {
                    $errors[$key] = array_merge($errors[$key] ?? [], $e->errors()[$key] ?? []);
                }
            }
        }

        return $errors;
    }

    /** @return array{name:?string,email:?string,phone:?string} */
    private function contact(array $defs, array $clean): array
    {
        $by = fn (string $map) => collect($defs)->firstWhere('maps_to', $map)['key'] ?? null;
        $get = fn (?string $key) => $key !== null && isset($clean[$key]) && is_string($clean[$key]) ? $clean[$key] : null;

        $email = $get($by('applicant_email'));

        return ['name' => $get($by('applicant_name')), 'email' => $email !== null ? strtolower(trim($email)) : null, 'phone' => $get($by('applicant_phone'))];
    }

    // ═══ applicant side ══════════════════════════════════════════════════════════════════════════════════════════════════════════

    /** Reference + access code → application, or null. Constant-time on the code; the caller must answer identically for "not found" and "wrong code". */
    public function findForApplicant(string $reference, string $token): ?RegistrationFormSubmission
    {
        $s = RegistrationFormSubmission::where('reference', strtoupper(trim($reference)))->first();

        return $s && $s->tokenMatches(trim($token)) ? $s : null;
    }

    /** Everything an applicant may see. Whitelisted — never serialise the model directly. */
    public function applicantView(RegistrationFormSubmission $s): array
    {
        $events = $s->events()->where('visibility', 'applicant')->get();
        $request = $s->status === 'pending_information' ? $events->where('type', 'information_requested')->last() : null;

        return [
            'reference' => $s->reference, 'form_title' => $s->form_title, 'programme_name' => $s->programme_name,
            'category_label' => config('forms.categories.' . $s->category, $s->category),
            'status' => $s->status, 'status_label' => self::STATUS_LABELS[$s->status] ?? $s->status,
            'submitted_at' => optional($s->submitted_at)->toIso8601String(),
            'decision_note' => in_array($s->status, self::FINAL, true) ? $s->decision_note : null,
            'pending_request' => $request?->note,
            'can_reply' => $s->status === 'pending_information',
            'timeline' => $events->map(fn ($e) => $this->applicantEvent($e))->values()->all(),
            'answers' => $this->answerRows($s, false)['rows'],
            'files' => $s->files()->where('staff_only', false)->where('uploaded_by_type', 'applicant')->get()
                ->map(fn ($f) => ['id' => $f->id, 'name' => $f->original_name, 'size_bytes' => $f->size_bytes, 'field' => $f->field_key])->values()->all(),
        ];
    }

    private function applicantEvent(RegistrationFormSubmissionEvent $e): array
    {
        $label = match ($e->type) {
            'submitted' => 'Application submitted',
            'status_changed' => 'Status: ' . (self::STATUS_LABELS[$e->to_status] ?? $e->to_status),
            'information_requested' => 'The Registration Team asked for more information',
            'applicant_replied' => 'You responded',
            default => 'Update',
        };

        // Only these three keys can ever leave: no actor identity, no meta (meta may hold an internal reason).
        return ['type' => $e->type, 'label' => $label, 'note' => $e->note, 'at' => optional($e->created_at)->toIso8601String()];
    }

    public function applicantReply(RegistrationFormSubmission $s, string $message, array $uploads): RegistrationFormSubmission
    {
        if ($s->status !== 'pending_information') {
            abort(409, 'We are not waiting for information on this application.');
        }
        $message = FormRuntime::text($message, true);
        $limit = (int) config('forms.limits.message_max');
        if ($message === '' || mb_strlen($message) > $limit) {
            throw ValidationException::withMessages(['message' => "Write a reply of 1–{$limit} characters."]);
        }
        $list = array_values(array_filter($uploads, fn ($x) => $x instanceof UploadedFile));
        $maxFiles = (int) config('forms.files.max_files_per_reply');
        if (count($list) > $maxFiles) {
            throw ValidationException::withMessages(['files' => "At most {$maxFiles} files."]);
        }
        foreach ($list as $f) {
            $this->files->inspect($f, 'files');
        }

        $stored = [];
        try {
            $event = DB::transaction(function () use ($s, $message, $list, &$stored) {
                $e = $this->event($s, 'applicant_replied', 'applicant', 'applicant', null, $s->applicant_name, 'pending_information', 'under_review', $message);
                foreach ($list as $f) {
                    $row = $this->files->store($f, $s, null, 'applicant', null, false, $e->id);
                    $stored[] = [$row->disk, $row->path];
                }
                $s->update(['status' => 'under_review', 'last_applicant_activity_at' => now()]);

                return $e;
            });
        } catch (\Throwable $e) {
            $this->files->discard($stored);
            throw $e;
        }

        $this->notifier->applicantReplied($s->fresh(), $event->id);

        return $s->fresh();
    }

    public function applicantFile(RegistrationFormSubmission $s, int $fileId): RegistrationFormFile
    {
        return RegistrationFormFile::where('submission_id', $s->id)->where('id', $fileId)->where('staff_only', false)->where('uploaded_by_type', 'applicant')->firstOrFail();
    }

    // ═══ staff side: access scope ═════════════════════════════════════════════════════════════════════════════════════════════════

    /** Management / leads see everything; a member sees applications that are unassigned (the shared pool) or assigned to them. */
    public function scopeFor(User $user): Builder
    {
        $q = RegistrationFormSubmission::query();
        if (! FormPermissions::can($user, 'view_applications')) {
            return $q->whereRaw('1 = 0');
        }
        if (in_array($user->role, ['admin', 'registration_lead'], true)) {
            return $q;
        }

        return $q->where(fn ($w) => $w->whereNull('assigned_to')->orWhere('assigned_to', $user->id));
    }

    public function authorizeAccess(RegistrationFormSubmission $s, User $user): void
    {
        FormPermissions::authorize($user, 'view_applications');
        abort_unless($this->scopeFor($user)->whereKey($s->id)->exists(), 403, 'This application is assigned to someone else.');
    }

    /** @param array<string,mixed> $f */
    public function listQuery(User $user, array $f): Builder
    {
        $q = $this->scopeFor($user);

        foreach (['form_id', 'category', 'status', 'department', 'programme_name'] as $col) {
            if (isset($f[$col]) && is_scalar($f[$col]) && (string) $f[$col] !== '') { $q->where($col, (string) $f[$col]); }   // ?status[]=x style input is ignored, never a 500
        }
        if (isset($f['programme']) && is_scalar($f['programme']) && (string) $f['programme'] !== '') { $q->where('programme_name', (string) $f['programme']); }
        if (($f['assigned'] ?? null) === 'me')       { $q->where('assigned_to', $user->id); }
        elseif (($f['assigned'] ?? null) === 'none') { $q->whereNull('assigned_to'); }
        elseif (isset($f['assigned']) && is_scalar($f['assigned']) && ctype_digit((string) $f['assigned'])) { $q->where('assigned_to', (int) $f['assigned']); }
        $isDate = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1;
        if ($isDate($f['from'] ?? null)) { $q->where('submitted_at', '>=', $f['from'] . ' 00:00:00'); }
        if ($isDate($f['to'] ?? null))   { $q->where('submitted_at', '<=', $f['to'] . ' 23:59:59'); }
        if (isset($f['q']) && is_string($f['q']) && trim($f['q']) !== '') {
            $term = '%' . str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $f['q'])) . '%';
            $q->where(fn ($w) => $w->where('reference', 'like', $term)->orWhere('applicant_name', 'like', $term)->orWhere('applicant_email', 'like', $term));
        }

        return $q->orderByDesc('submitted_at')->orderByDesc('id');
    }

    // ═══ staff side: actions ═════════════════════════════════════════════════════════════════════════════════════════════════════

    public function changeStatus(RegistrationFormSubmission $s, User $actor, string $to, ?string $reason, ?string $publicNote): RegistrationFormSubmission
    {
        $this->authorizeAccess($s, $actor);

        $from = $s->status;
        if (! in_array($to, (array) config('forms.application_statuses'), true)) {
            throw ValidationException::withMessages(['status' => 'Unknown status.']);
        }
        if (! in_array($to, (array) config('forms.transitions.' . $from, []), true)) {
            abort(409, "An application cannot move from {$from} to {$to}.");
        }
        if ($to === 'pending_information') {
            throw ValidationException::withMessages(['status' => 'Use "request information" so the applicant is told what is missing.']);
        }

        $reopen = in_array($from, self::FINAL, true) && $to === 'under_review';
        if ($to === 'approved') {
            FormPermissions::authorize($actor, 'approve_applications', 'Only Management can give final approval. Record a recommendation for Management instead.');
        }
        FormPermissions::authorize($actor, (in_array($to, self::FINAL, true) || $reopen) ? 'decide_applications' : 'review_applications',
            'Only a Registration Lead or Management can approve, reject, close or reopen an application.');

        $needsReason = $to === 'rejected' || $to === 'closed' || $reopen;
        $reason = $this->cleanText($reason);
        if ($needsReason && mb_strlen((string) $reason) < (int) config('forms.limits.min_reason_length')) {
            throw ValidationException::withMessages(['reason' => 'A reason of at least ' . config('forms.limits.min_reason_length') . ' characters is required.']);
        }
        $public = $this->cleanText($publicNote);

        DB::transaction(function () use ($s, $actor, $from, $to, $reason, $public, $reopen) {
            $update = ['status' => $to, 'last_staff_activity_at' => now()];
            if (in_array($to, self::FINAL, true)) {
                $update += ['decided_at' => now(), 'decided_by' => $actor->id, 'decision_note' => $public];
            } elseif ($reopen) {
                $update += ['decided_at' => null, 'decided_by' => null, 'decision_note' => null];
            }
            $s->update($update);
            $this->event($s, 'status_changed', 'applicant', 'staff', $actor->id, $actor->name ?? $actor->full_name, $from, $to, $public, ['reason' => $reason]);
        });

        if (in_array($to, self::FINAL, true)) {
            $this->notifier->decision($s->fresh(), $to, $public);
        }

        return $s->fresh();
    }

    public function requestInformation(RegistrationFormSubmission $s, User $actor, string $message): RegistrationFormSubmission
    {
        $this->authorizeAccess($s, $actor);
        FormPermissions::authorize($actor, 'review_applications');
        if (in_array($s->status, self::FINAL, true)) {
            abort(409, 'Reopen the application before asking for more information.');
        }
        $message = $this->cleanText($message);
        if ($message === null) {
            throw ValidationException::withMessages(['message' => 'Say what information is needed.']);
        }

        $from = $s->status;
        DB::transaction(function () use ($s, $actor, $message, $from) {
            $s->update(['status' => 'pending_information', 'last_staff_activity_at' => now()]);
            $this->event($s, 'information_requested', 'applicant', 'staff', $actor->id, $actor->name ?? $actor->full_name, $from, 'pending_information', $message);
        });
        $this->notifier->informationRequested($s->fresh(), $message);

        return $s->fresh();
    }

    public function addNote(RegistrationFormSubmission $s, User $actor, string $note): RegistrationFormSubmissionEvent
    {
        $this->authorizeAccess($s, $actor);
        FormPermissions::authorize($actor, 'review_applications');
        $note = $this->cleanText($note);
        if ($note === null) {
            throw ValidationException::withMessages(['note' => 'Write the note.']);
        }
        $s->update(['last_staff_activity_at' => now()]);

        return $this->event($s, 'note_added', 'staff', 'staff', $actor->id, $actor->name ?? $actor->full_name, null, null, $note);
    }

    /** @param string|null $department only a lead / admin may change it */
    public function assign(RegistrationFormSubmission $s, User $actor, ?int $assigneeId, ?string $department = null, bool $changeDepartment = false): RegistrationFormSubmission
    {
        $this->authorizeAccess($s, $actor);
        FormPermissions::authorize($actor, 'review_applications');

        $canAssignOthers = FormPermissions::can($actor, 'assign_applications');
        if (! $canAssignOthers) {
            $okClaim   = $assigneeId === $actor->id && ($s->assigned_to === null || $s->assigned_to === $actor->id);
            $okRelease = $assigneeId === null && $s->assigned_to === $actor->id;
            abort_unless(($okClaim || $okRelease) && ! $changeDepartment, 403, 'You can only take an unassigned application or release one assigned to you.');
        }

        $assignee = null;
        if ($assigneeId !== null) {
            $assignee = User::where('id', $assigneeId)->whereIn('role', self::ASSIGNABLE_ROLES)->where('status', 'active')->first();
            if (! $assignee) {
                throw ValidationException::withMessages(['assigned_to' => 'Choose an active Registration Team member or administrator.']);
            }
        }

        $from = $s->assigned_to;
        $fromDept = $s->department;
        $update = ['assigned_to' => $assigneeId, 'last_staff_activity_at' => now()];
        if ($changeDepartment) {
            $update['department'] = $department !== null && trim($department) !== '' ? mb_substr(FormRuntime::text($department), 0, 160) : null;
        }
        $s->update($update);
        $this->event($s, 'assigned', 'staff', 'staff', $actor->id, $actor->name ?? $actor->full_name, null, null, null, ['from_user' => $from, 'to_user' => $assigneeId, 'from_department' => $fromDept, 'to_department' => $s->department]);

        if ($assignee && $assignee->id !== $actor->id) {
            $this->notifier->assigned($s, $assignee);
        }

        return $s->fresh();
    }

    public function attachStaffFile(RegistrationFormSubmission $s, User $actor, UploadedFile $file): RegistrationFormFile
    {
        $this->authorizeAccess($s, $actor);
        FormPermissions::authorize($actor, 'review_applications');

        $stored = [];
        try {
            // File record + history entry succeed or fail together; an object written for a failed attempt is removed again.
            return DB::transaction(function () use ($s, $actor, $file, &$stored) {
                $row = $this->files->store($file, $s, null, 'staff', $actor->id, true);
                $stored[] = [$row->disk, $row->path];
                $this->event($s, 'staff_file_added', 'staff', 'staff', $actor->id, $actor->name ?? $actor->full_name, null, null, null, ['file_id' => $row->id, 'name' => $row->original_name]);

                return $row;
            });
        } catch (\Throwable $e) {
            $this->files->discard($stored);
            throw $e;
        }
    }

    /** Authorise + audit a staff document download. */
    public function staffFile(RegistrationFormSubmission $s, User $actor, int $fileId): RegistrationFormFile
    {
        $this->authorizeAccess($s, $actor);
        $file = RegistrationFormFile::where('submission_id', $s->id)->where('id', $fileId)->firstOrFail();
        $this->event($s, 'document_viewed', 'staff', 'staff', $actor->id, $actor->name ?? $actor->full_name, null, null, null, ['file_id' => $file->id, 'name' => $file->original_name]);

        return $file;
    }

    // ═══ staff side: presentation ═══════════════════════════════════════════════════════════════════════════════════════════════

    public function rowFor(RegistrationFormSubmission $s): array
    {
        return [
            'id' => $s->id, 'reference' => $s->reference, 'form_id' => $s->form_id, 'form_title' => $s->form_title, 'form_version' => $s->form_version,
            'category' => $s->category, 'category_label' => config('forms.categories.' . $s->category, $s->category), 'programme_name' => $s->programme_name,
            'applicant_name' => $s->applicant_name, 'applicant_email' => $s->applicant_email, 'channel' => $s->channel,
            'status' => $s->status, 'status_label' => self::STATUS_LABELS[$s->status] ?? $s->status, 'department' => $s->department,
            'assigned_to' => $s->assigned_to, 'assigned_name' => $s->assignee?->name ?? $s->assignee?->full_name,
            'submitted_at' => optional($s->submitted_at)->toIso8601String(), 'last_applicant_activity_at' => optional($s->last_applicant_activity_at)->toIso8601String(),
        ];
    }

    public function staffView(RegistrationFormSubmission $s, User $viewer): array
    {
        $s->loadMissing('assignee', 'events', 'files');
        $answers = $this->answerRows($s, true);

        return $this->rowFor($s) + [
            'applicant_phone' => $s->applicant_phone,
            'decision_note' => $s->decision_note, 'decided_at' => optional($s->decided_at)->toIso8601String(),
            'answers' => $answers['rows'],
            'files' => $s->files->map(fn ($f) => [
                'id' => $f->id, 'name' => $f->original_name, 'size_bytes' => $f->size_bytes, 'field' => $f->field_key, 'staff_only' => $f->staff_only,
                'uploaded_by' => $f->uploaded_by_type, 'at' => optional($f->created_at)->toIso8601String(),
            ])->values()->all(),
            'events' => $s->events->map(fn ($e) => [
                'id' => $e->id, 'type' => $e->type, 'visibility' => $e->visibility, 'actor_type' => $e->actor_type, 'actor_name' => $e->actor_name,
                'from_status' => $e->from_status, 'to_status' => $e->to_status, 'note' => $e->note, 'meta' => $e->meta, 'at' => optional($e->created_at)->toIso8601String(),
            ])->values()->all(),
            'allowed_transitions' => $this->allowedTransitions($s, $viewer),
            'can' => [
                'review' => FormPermissions::can($viewer, 'review_applications'),
                'decide' => FormPermissions::can($viewer, 'decide_applications'),
                'approve' => FormPermissions::can($viewer, 'approve_applications'),
                'assign_others' => FormPermissions::can($viewer, 'assign_applications'),
            ],
            // Recommendation (Registration Team) + Management-controlled programme / Applicant Portal links.
            'management' => app(\App\Services\Registration\RegistrationApprovalService::class)->staffSummary($s, $viewer),
            // Staff corrections: the as-submitted answers are preserved; every change is listed with reason and author.
            'original_answers' => $s->original_answers,
            'corrections' => app(ApplicationCorrectionService::class)->history($s),
            // Existing SSI investor account(s) this applicant may be (Family Benefits etc. are open to the public AND investors).
            // Read-only identification for authorised staff: nothing is linked, created or changed, and no balances are shown.
            'investor_matches' => $this->investorMatches($s),
            // What the applicant DECLARED (never treated as verified) and what staff have verified, if anything.
            'investor_identification' => $this->investorIdentification($s),
            // The form's own review configuration (set by the Registration Team), shown beside the application as the reviewer's reference.
            'form_requirements' => $this->formRequirements($s),
            // The audience rules in force when this application was submitted (NULL for applications sent before Dec 2026). Later changes to the form
            // never re-judge it. access_path: how the applicant opens an approved programme (from the channel, never from the e-mail address).
            'eligibility_snapshot' => $s->eligibility_snapshot,
            'access_path' => $s->channel === 'investor' && $s->user_id ? 'investor_portal' : ($s->category === 'recruitment' ? 'applicant_portal' : 'programme_applicant_portal'),
        ];
    }

    /** Review criteria, scoring, approval/rejection requirements and correction procedure of the application's form (staff only). */
    private function formRequirements(RegistrationFormSubmission $s): ?array
    {
        $form = RegistrationForm::find($s->form_id);
        if (! $form) {
            return null;
        }
        $c = $form->requirementConfig();

        return [
            'review_criteria' => $form->review_criteria, 'responsible_department' => $form->responsible_department, 'who_can_apply' => $form->eligibility_notes,
            'not_eligible' => $c['not_eligible'] ?? null, 'required_information' => $c['required_information'] ?? null, 'supporting_documents' => $c['supporting_documents'] ?? null,
            'approval_requirements' => $c['approval_requirements'] ?? null, 'rejection_requirements' => $c['rejection_requirements'] ?? null,
            'correction_procedure' => $c['correction_procedure'] ?? null, 'scoring' => array_values((array) ($c['scoring'] ?? [])),
        ];
    }

    /**
     * Apply the form's assignment rule to a NEW application (config: manual | specific | round_robin). Recorded as a system event; never throws —
     * an application is never lost because automatic assignment could not be applied.
     */
    private function autoAssign(RegistrationFormSubmission $s, RegistrationForm $form): ?User
    {
        try {
            $c = $form->requirementConfig();
            $rule = $c['assignment_rule'] ?? 'manual';
            $assignee = null;
            if ($rule === 'specific' && ! empty($c['assign_to_user_id'])) {
                $assignee = User::whereKey($c['assign_to_user_id'])->whereIn('role', self::ASSIGNABLE_ROLES)->where('status', 'active')->first();
            } elseif ($rule === 'round_robin') {
                // The active Registration Team officer with the fewest open applications on this form (ties: lowest id). Admins are not in the rotation.
                $assignee = User::whereIn('role', ['registration_member', 'registration_lead'])->where('status', 'active')->get()
                    ->sortBy(fn (User $u) => sprintf('%08d-%010d', RegistrationFormSubmission::where('form_id', $form->id)->where('assigned_to', $u->id)
                        ->whereNotIn('status', self::FINAL)->count(), $u->id))
                    ->first();
            }
            if (! $assignee) {
                return null;
            }
            $s->update(['assigned_to' => $assignee->id]);
            $this->event($s, 'assigned', 'staff', 'system', null, 'Automatic assignment', null, null, null, ['from_user' => null, 'to_user' => $assignee->id, 'rule' => $rule]);

            return $assignee;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Automatic assignment failed', ['submission_id' => $s->id, 'error' => class_basename($e)]);
            return null;
        }
    }

    /** Declared connection (from the applicant's own answers) + staff verification state. A declaration alone is never verified status. */
    public function investorIdentification(RegistrationFormSubmission $s): array
    {
        $a = (array) $s->answers;
        $declared = $a['ssi_relationship'] ?? (isset($a['is_investor']) ? ($a['is_investor'] === 'Yes' ? 'Existing SSI investor' : 'Not an SSI investor') : null);
        $e = $s->events()->reorder()->whereIn('type', ['investor_verified', 'investor_not_verified'])->latest('id')->first();

        return [
            'declared' => $declared,
            'declared_investor_email' => $a['investor_email'] ?? null,
            'verification' => $e ? [
                'state' => $e->type === 'investor_verified' ? 'verified' : 'not_verified',
                'user_id' => $e->meta['user_id'] ?? null, 'by' => $e->actor_name, 'at' => optional($e->created_at)->toIso8601String(), 'note' => $e->note,
            ] : ['state' => 'unverified'],
        ];
    }

    /**
     * Staff record the outcome of checking a declared investor connection. 'verified' must name one of the investor accounts that match this
     * application (no arbitrary linking); 'not_verified' records that no account could be confirmed. Only an event is written: the investor
     * account, the application's user_id and the applicant's answers are never changed, and no account is ever created.
     */
    public function verifyInvestor(RegistrationFormSubmission $s, User $actor, string $decision, ?int $userId, ?string $note): RegistrationFormSubmissionEvent
    {
        $this->authorizeAccess($s, $actor);
        FormPermissions::authorize($actor, 'review_applications');
        if (! in_array($decision, ['verified', 'not_verified'], true)) {
            throw ValidationException::withMessages(['decision' => 'Choose verified or not verified.']);
        }
        $note = $this->cleanText($note);
        $meta = [];
        if ($decision === 'verified') {
            $match = collect($this->investorMatches($s))->firstWhere('id', $userId);
            if (! $match) {
                throw ValidationException::withMessages(['user_id' => 'Choose one of the investor accounts that match this application.']);
            }
            $meta = ['user_id' => $match['id'], 'matched_on' => $match['matched_on']];
        } elseif ($note === null) {
            throw ValidationException::withMessages(['note' => 'Say why the connection could not be verified.']);
        }
        $s->update(['last_staff_activity_at' => now()]);

        return $this->event($s, $decision === 'verified' ? 'investor_verified' : 'investor_not_verified', 'staff', 'staff', $actor->id, $actor->name ?? $actor->full_name, null, null, $note, $meta);
    }

    /** @return array<int,array> investor accounts matching the applicant's email, the investor email they gave, or the account they applied from */
    public function investorMatches(RegistrationFormSubmission $s): array
    {
        $byEmail = [];
        foreach (['applicant_email' => $s->applicant_email, 'investor_email' => $s->answers['investor_email'] ?? null] as $source => $email) {
            $email = strtolower(trim((string) $email));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) { $byEmail[$email] ??= $source; }
        }
        $q = User::query()->where('role', 'investor')->where(function ($w) use ($byEmail, $s) {
            $w->whereRaw('1 = 0');
            if ($byEmail) { $w->orWhereIn(\Illuminate\Support\Facades\DB::raw('LOWER(email)'), array_keys($byEmail)); }
            if ($s->user_id) { $w->orWhere('id', $s->user_id); }
        });

        return $q->limit(5)->get(['id', 'name', 'email', 'status', 'kyc_status'])->map(fn (User $u) => [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'status' => $u->status, 'kyc_status' => $u->kyc_status,
            'matched_on' => $s->user_id === $u->id ? 'submitted_from_investor_account' : ($byEmail[strtolower((string) $u->email)] ?? 'email'),
        ])->values()->all();
    }

    /** @return array<int,string> statuses this viewer may move the application to (excluding "pending_information", which has its own action). */
    public function allowedTransitions(RegistrationFormSubmission $s, User $viewer): array
    {
        $out = [];
        foreach ((array) config('forms.transitions.' . $s->status, []) as $to) {
            if ($to === 'pending_information') { continue; }
            $reopen = in_array($s->status, self::FINAL, true) && $to === 'under_review';
            $ability = (in_array($to, self::FINAL, true) || $reopen) ? 'decide_applications' : 'review_applications';
            if ($to === 'approved' && ! FormPermissions::can($viewer, 'approve_applications')) { continue; }   // Management-only final approval
            if (FormPermissions::can($viewer, $ability)) { $out[] = $to; }
        }
        return $out;
    }

    /** @return array{rows: array<int,array<string,mixed>>} answers laid out against the form AS IT WAS when this application was submitted. */
    private function answerRows(RegistrationFormSubmission $s, bool $forStaff): array
    {
        $rows = [];
        foreach ((array) $s->fields_snapshot as $f) {
            if (($f['type'] ?? '') === 'info') { continue; }
            $value = $s->answers[$f['key']] ?? null;
            if (($f['type'] ?? '') === 'file') {
                $value = $s->files()->where('field_key', $f['key'])->where('staff_only', false)->pluck('original_name')->all() ?: null;
            }
            // contact mapping is staff information; applicants just see their own answers
            $rows[] = ['key' => $f['key'], 'label' => $f['label'], 'type' => $f['type'], 'section' => $f['section'] ?? null, 'value' => $value] + ($forStaff ? ['maps_to' => $f['maps_to'] ?? null] : []);
        }

        return ['rows' => $rows];
    }

    // ═══ internals ═══════════════════════════════════════════════════════════════════════════════════════════════════════════════

    private function event(RegistrationFormSubmission $s, string $type, string $visibility, string $actorType, ?int $actorId, ?string $actorName, ?string $from, ?string $to, ?string $note = null, array $meta = []): RegistrationFormSubmissionEvent
    {
        return RegistrationFormSubmissionEvent::create([
            'submission_id' => $s->id, 'type' => $type, 'visibility' => $visibility, 'actor_type' => $actorType, 'actor_id' => $actorId, 'actor_name' => $actorName,
            'from_status' => $from, 'to_status' => $to, 'note' => $note, 'meta' => $meta ?: null,
        ]);
    }

    private function cleanText(?string $s): ?string
    {
        $s = FormRuntime::text((string) $s, true);
        if ($s === '') {
            return null;
        }
        return mb_substr($s, 0, (int) config('forms.limits.message_max'));
    }
}
