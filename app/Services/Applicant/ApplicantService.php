<?php
// LOCATION: app/Services/Applicant/ApplicantService.php
//
// SSI Applicant Portal rules. Nothing here creates a `users` row, an investor account, a wallet, a ledger entry or a KYC record, and nothing here
// creates a staff account: approval is only a status. Staff onboarding is a separate Management-approved process that later writes onboarding_stage.
// Every important action writes an append-only row to applicant_audit_logs (staff-only; never read by an applicant route).

namespace App\Services\Applicant;

use App\Models\Applicant\{ApplicantAccount, ApplicantApplication, ApplicantAuditLog, ApplicantChangeRequest, ApplicantDocument, ApplicantMessage, ApplicantNotification,
    ApplicantProfileRevision, ApplicantStatusHistory};
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ApplicantService
{
    public const SECTIONS = ['contact', 'education', 'professional'];
    public const ALWAYS_EDITABLE = ['contact'];   // education / professional only when staff opened a correction request that names the section

    public function __construct(private ApplicantDocumentService $documents) {}

    // ── INTEGRATION SEAM ────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    // The public profile registration module calls this ONCE per submitted application. Not wired to any route; assumes nothing about that module's tables.
    //
    //   $identity   ['email' => required, 'full_name' => required, 'phone' => optional, 'password' => optional (random if omitted)]
    //   $opportunity the department / opportunity the applicant selected (string, as submitted)
    //   $externalRef the registration system's own application id/reference (stored, never interpreted)
    //   $profile    ['personal' => [...], 'contact' => [...], 'education' => [...], 'professional' => [...]]  (flat string values)
    //   $documents  list of ['kind' => 'cv'|'supporting', 'file' => UploadedFile | ['path' => absolute server path, 'name' => original file name]]
    //
    // ALL documents are validated BEFORE anything is written. Application row, history, notification and document rows are created in one DB
    // transaction; if any document cannot be stored AND read back, nothing is kept and storage objects written by this call are removed.
    public function createApplication(array $identity, string $opportunity, ?string $externalRef = null, array $profile = [], array $documents = []): ApplicantApplication
    {
        $inspected = [];
        foreach ($documents as $d) $inspected[] = ['kind' => $d['kind'] ?? 'supporting', 'info' => $this->documents->inspect($d['file'])];   // throws DocumentRejected, writes nothing

        $stored = [];
        try {
            return DB::transaction(function () use ($identity, $opportunity, $externalRef, $profile, $inspected, &$stored) {
                $email = strtolower(trim($identity['email']));
                $account = ApplicantAccount::where('email', $email)->first()
                    ?? tap(new ApplicantAccount(['full_name' => $identity['full_name'], 'email' => $email, 'phone' => $identity['phone'] ?? null, 'password' => $identity['password'] ?? Str::random(40)]))->save();
                $app = new ApplicantApplication();
                $app->forceFill(['reference' => $this->newReference(), 'account_id' => $account->id, 'opportunity' => $opportunity, 'status' => 'application_submitted',
                    'external_application_ref' => $externalRef, 'profile' => $profile, 'submitted_at' => now()])->save();
                ApplicantStatusHistory::create(['application_id' => $app->id, 'from_status' => null, 'to_status' => 'application_submitted', 'created_at' => now()]);
                $this->notify($app, 'application_submitted', 'Application submitted', 'Your application ' . $app->reference . ' was received.');
                $this->audit($app, null, 'application.created', ['opportunity' => $opportunity, 'external_ref' => $externalRef, 'documents' => count($inspected)], 'system');
                foreach ($inspected as $i) {
                    $doc = $this->documents->store($app, $i['info'], $i['kind'], null, null, 'integration');
                    $stored[] = $doc;
                    $this->audit($app, null, 'document.initial_uploaded', ['document_id' => $doc->id, 'kind' => $doc->kind, 'name' => $doc->original_name, 'size' => $doc->size], 'system');
                }
                return $app;
            });
        } catch (\Throwable $e) {
            foreach ($stored as $doc) { $this->documents->cleanupOrLog(app(Storage\ApplicantDocumentStorage::class)->forDriver($doc->storage_driver), $doc->path, $doc->application_id); }   // objects created by THIS failed call only
            throw $e;
        }
    }

    public function newReference(): string
    {
        do { $ref = 'APP-' . now()->format('Y') . '-' . strtoupper(Str::random(6)); } while (ApplicantApplication::where('reference', $ref)->exists());
        return $ref;
    }

    // ── audit ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    /** Append-only. Details are staff-only; keep message BODIES and document CONTENTS out of them. */
    public function audit(ApplicantApplication $app, ?User $actor, string $action, array $details = [], ?string $actorType = null): ApplicantAuditLog
    {
        return ApplicantAuditLog::create(['application_id' => $app->id, 'application_reference' => $app->reference, 'actor_type' => $actorType ?? ($actor ? 'staff' : 'system'), 'actor_id' => $actor?->id, 'actor_role' => $actor?->role,
            'actor_name' => $actor?->name, 'action' => $action, 'details' => $details, 'created_at' => now()]);
    }

    /** Audit history for an application (newest first). Retention-safe: works by id even if the application row was removed. AUTHORISATION IS THE CALLER'S RESPONSIBILITY. */
    public function auditTrail(int $applicationId, int $limit = 500): \Illuminate\Support\Collection
    {
        return ApplicantAuditLog::where('application_id', $applicationId)->orderByDesc('id')->limit($limit)->get();
    }

    // ── status / assignment / placement ─────────────────────────────────────────────────────────────────────────────────────────────────
    public function transition(ApplicantApplication $app, string $to, User $actor, ?string $note = null): ApplicantApplication
    {
        if (!in_array($to, ApplicantApplication::TRANSITIONS[$app->status] ?? [], true)) throw new InvalidArgumentException("An application cannot move from {$app->status} to {$to}.");
        return DB::transaction(function () use ($app, $to, $actor, $note) {
            $from = $app->status;
            ApplicantStatusHistory::create(['application_id' => $app->id, 'from_status' => $from, 'to_status' => $to, 'changed_by' => $actor->id, 'note' => $note, 'created_at' => now()]);
            $app->forceFill(['status' => $to])->save();
            $this->notify($app, in_array($to, ['approved', 'rejected']) ? 'decision' : 'status_changed', 'Application update', 'Your application status is now: ' . str_replace('_', ' ', $to) . '.');
            $this->audit($app, $actor, 'status.changed', ['from' => $from, 'to' => $to, 'note_shown_to_applicant' => $note]);
            return $app->fresh();
        });
    }

    public function assignOfficer(ApplicantApplication $app, User $officer, User $actor): ApplicantApplication
    {
        if (!in_array($officer->role, ['registration_member', 'registration_lead', 'admin'], true) || ($officer->status ?? 'active') !== 'active') {
            throw new InvalidArgumentException('The Registration Officer must be an active Registration Team member.');
        }
        $previous = $app->assigned_officer_id;
        $app->forceFill(['assigned_officer_id' => $officer->id])->save();
        $this->audit($app, $actor, 'officer.assigned', ['previous_officer_id' => $previous, 'officer_id' => $officer->id, 'officer_name' => $officer->name]);
        return $app;
    }

    public function setPlacement(ApplicantApplication $app, string $department, ?string $instructions, User $actor): ApplicantApplication
    {
        if (!in_array($app->status, ['department_assignment', 'approved'], true)) throw new InvalidArgumentException('A department placement can only be recorded at the department assignment stage or after approval.');
        $previous = $app->placement_department;
        $app->forceFill(['placement_department' => $department, 'placement_instructions' => $instructions])->save();
        $this->notify($app, 'department_assignment', 'Department assignment', 'You have been placed with: ' . $department . '.');
        $this->audit($app, $actor, 'placement.recorded', ['previous_department' => $previous, 'department' => $department, 'instructions_set' => $instructions !== null && $instructions !== '']);
        return $app;
    }

    // ── profile (append-only revisions) ─────────────────────────────────────────────────────────────────────────────────────────────────
    public function canEditSection(ApplicantApplication $app, string $section): bool
    {
        if ($app->isFinal() || !in_array($section, self::SECTIONS, true)) return false;
        if (in_array($section, self::ALWAYS_EDITABLE, true)) return true;
        return $app->changeRequests()->where('kind', 'correction')->where('status', 'open')->get()->contains(fn ($c) => in_array($section, $c->fields ?? [], true));
    }

    public function updateSection(ApplicantApplication $app, string $section, array $values, string $byType = 'applicant', ?int $changeRequestId = null): ApplicantApplication
    {
        if ($byType === 'applicant' && !$this->canEditSection($app, $section)) throw new InvalidArgumentException('This section cannot be edited right now.');
        return DB::transaction(function () use ($app, $section, $values, $byType, $changeRequestId) {
            $profile = $app->profile ?? [];
            $previous = $profile[$section] ?? [];
            $current = array_merge($previous, $values);
            ApplicantProfileRevision::create(['application_id' => $app->id, 'section' => $section, 'previous' => $previous, 'current' => $current, 'changed_by_type' => $byType,
                'change_request_id' => $changeRequestId, 'created_at' => now()]);   // the history row is written BEFORE the live value changes
            $profile[$section] = $current;
            $app->forceFill(['profile' => $profile])->save();
            $this->audit($app, null, 'profile.updated', ['section' => $section, 'fields' => array_keys($values), 'by' => $byType], $byType === 'applicant' ? 'applicant' : 'system');
            return $app;
        });
    }

    // ── change requests ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function requestChange(ApplicantApplication $app, string $kind, array $fields, string $message, User $staff): ApplicantChangeRequest
    {
        if (!in_array($kind, ['correction', 'document'], true)) throw new InvalidArgumentException('Unknown request type.');
        if ($app->isFinal()) throw new InvalidArgumentException('This application is closed.');
        $c = ApplicantChangeRequest::create(['application_id' => $app->id, 'kind' => $kind, 'fields' => $fields, 'message' => $message, 'requested_by' => $staff->id]);
        $this->notify($app, $kind === 'document' ? 'document_request' : 'correction_request', $kind === 'document' ? 'Additional document requested' : 'Correction requested', $message);
        $this->audit($app, $staff, $kind === 'document' ? 'request.document' : 'request.correction', ['request_id' => $c->id, 'fields' => $fields]);
        return $c;
    }

    public function respond(ApplicantChangeRequest $c, string $response): ApplicantChangeRequest
    {
        if ($c->status !== 'open') throw new InvalidArgumentException('This request is no longer open.');
        $c->forceFill(['status' => 'responded', 'response' => $response, 'responded_at' => now()])->save();
        $this->audit($c->application, null, 'request.responded', ['request_id' => $c->id], 'applicant');
        return $c;
    }

    // ── messages ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function message(ApplicantApplication $app, string $senderType, ?User $staff, string $body, ?string $subject = null): ApplicantMessage
    {
        if ($app->status === 'closed') throw new InvalidArgumentException('This application is closed; messaging is disabled.');
        $m = ApplicantMessage::create(['application_id' => $app->id, 'sender_type' => $senderType, 'sender_user_id' => $staff?->id, 'subject' => $subject, 'body' => $body]);
        if ($senderType === 'staff') {
            $this->notify($app, 'message', 'New message from the Registration Team', $subject);
            $this->audit($app, $staff, 'message.sent', ['message_id' => $m->id, 'subject' => $subject, 'length' => mb_strlen($body)]);   // body is NOT copied into the audit trail
        }
        return $m;
    }

    // ── documents ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    /** Applicant upload. Allowed ONLY to answer an OPEN document request (the original workflow is unchanged). */
    public function storeDocument(ApplicantApplication $app, UploadedFile $file, string $kind, ?ApplicantChangeRequest $request, ?ApplicantDocument $replaces = null): ApplicantDocument
    {
        if ($app->isFinal()) throw new InvalidArgumentException('This application is closed.');
        if (!$request || $request->status !== 'open' || $request->kind !== 'document' || $request->application_id !== $app->id) throw new InvalidArgumentException('Documents can only be uploaded in response to an open document request.');
        $doc = $this->documents->store($app, $this->documents->inspect($file), $kind, $request, $replaces, 'applicant');
        $this->audit($app, null, 'document.uploaded', ['document_id' => $doc->id, 'kind' => $kind, 'request_id' => $request->id, 'replaces' => $replaces?->id], 'applicant');
        return $doc;
    }

    public function reviewDocument(ApplicantDocument $doc, string $status, User $staff): ApplicantDocument
    {
        $previous = $doc->review_status;
        $this->documents->review($doc, $status, $staff);
        $this->audit($doc->application, $staff, 'document.reviewed', ['document_id' => $doc->id, 'from' => $previous, 'to' => $status]);
        return $doc;
    }

    /** Staff retrieval is itself audited (who opened an applicant's private document). */
    public function readDocumentForStaff(ApplicantDocument $doc, User $staff): array
    {
        $file = $this->documents->read($doc);
        $this->audit($doc->application, $staff, 'document.downloaded', ['document_id' => $doc->id]);
        return $file;
    }

    public function notify(ApplicantApplication $app, string $type, string $title, ?string $message = null): ApplicantNotification
    {
        return ApplicantNotification::create(['account_id' => $app->account_id, 'application_id' => $app->id, 'type' => $type, 'title' => $title, 'message' => $message]);
    }

    /** Timeline built ONLY from recorded history: a stage that never occurred is "not_reached", never "done". */
    public function timeline(ApplicantApplication $app): array
    {
        $reached = $app->history()->get()->groupBy('to_status');
        return collect(ApplicantApplication::STATUSES)->map(function ($s) use ($app, $reached) {
            $row = $reached->get($s)?->last();
            return ['status' => $s, 'state' => $app->status === $s ? 'current' : ($row ? 'done' : 'not_reached'), 'at' => $row?->created_at, 'note' => $row?->note];
        })->all();
    }
}
