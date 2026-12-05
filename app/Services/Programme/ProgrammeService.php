<?php
// LOCATION: app/Services/Programme/ProgrammeService.php
//
// Single place for programme-dashboard rules. IMPORTANT: nothing here touches wallets, ledgers, transactions, investor accounts or KYC.
// A benefit "state" is a RECORD of a decision; it never moves money.

namespace App\Services\Programme;

use App\Models\Programme\{ProgrammeActivityLog, ProgrammeAuditLog, ProgrammeBenefit, ProgrammeBenefitDecision, ProgrammeEnrolment, ProgrammeNotification,
    ProgrammeParticipant, ProgrammeSetting, ProgrammeTask, ProgrammeTaskAssignment};
use App\Models\User;
use App\Support\Programmes\ProgrammeCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ProgrammeService
{
    /** Allowed application moves. approved/rejected/closed are decisions (Gate programme.decide); the rest are review steps (programme.review). */
    public const TRANSITIONS = [
        'submitted'           => ['under_review'],
        'under_review'        => ['pending_information', 'approved', 'rejected'],
        'pending_information' => ['under_review'],
        'approved'            => ['closed'],
        'rejected'            => ['closed'],
        'closed'              => [],
    ];
    public const DECISION_STATES = ['approved', 'rejected', 'closed'];

    // ── INTEGRATION SEAM ────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    // The future registration/Form Management integration calls this with: participant identity, programme key, its own application id, and the
    // approved-form fields. It is NOT wired to any route here, and it assumes nothing about the registration system's tables or controllers.
    public function createEnrolment(array $identity, string $programmeKey, ?string $externalRef = null, array $profile = []): ProgrammeEnrolment
    {
        if (!ProgrammeCatalog::exists($programmeKey)) throw new InvalidArgumentException("Unknown programme [$programmeKey].");
        return DB::transaction(function () use ($identity, $programmeKey, $externalRef, $profile) {
            $email = strtolower(trim($identity['email']));
            // PUBLIC applicants only: an investor-linked participant has no e-mail and is never found here.
            $participant = ProgrammeParticipant::whereNull('investor_user_id')->where('email', $email)->first();
            if (!$participant) {
                $participant = new ProgrammeParticipant(['full_name' => $identity['full_name'], 'email' => $email, 'phone' => $identity['phone'] ?? null,
                    'password' => $identity['password'] ?? Str::random(40)]);
                $participant->save();
            }
            return $this->enrolParticipant($participant, $programmeKey, $externalRef, $profile, 'public');
        });
    }

    /**
     * Investor Portal channel (Dec 2026): the enrolment belongs to the investor's own investor-linked participant (found or created by investor
     * user id). No e-mail lookup, no password, no invitation. The investor opens it from Investor Portal -> My Programmes.
     */
    public function createInvestorEnrolment(User $investor, string $programmeKey, ?string $externalRef = null, array $profile = []): ProgrammeEnrolment
    {
        if (!ProgrammeCatalog::exists($programmeKey)) throw new InvalidArgumentException("Unknown programme [$programmeKey].");
        return DB::transaction(function () use ($investor, $programmeKey, $externalRef, $profile) {
            return $this->enrolParticipant($this->investorParticipant($investor), $programmeKey, $externalRef, $profile, 'investor');
        });
    }

    /** The investor's own investor-linked participant (one per investor). */
    public function investorParticipant(User $investor): ProgrammeParticipant
    {
        $p = ProgrammeParticipant::where('investor_user_id', $investor->id)->lockForUpdate()->first();
        if ($p) return $p;
        $p = new ProgrammeParticipant(['full_name' => $investor->name ?: 'SSI investor', 'phone' => null, 'password' => Str::random(64)]);   // unusable: no e-mail login exists
        $p->forceFill(['investor_user_id' => $investor->id, 'email' => null])->save();
        return $p;
    }

    private function enrolParticipant(ProgrammeParticipant $participant, string $programmeKey, ?string $externalRef, array $profile, string $channel): ProgrammeEnrolment
    {
        if (ProgrammeEnrolment::where('participant_id', $participant->id)->where('programme_key', $programmeKey)->exists()) {
            throw new InvalidArgumentException('This participant already has an application for this programme.');
        }
        $e = new ProgrammeEnrolment();
        $e->forceFill(['reference' => $this->newReference($programmeKey), 'participant_id' => $participant->id, 'programme_key' => $programmeKey, 'access_channel' => $channel,
            'status' => 'submitted', 'external_application_ref' => $externalRef, 'profile' => $profile, 'submitted_at' => now()])->save();
        $this->log($e, 'application_submitted', 'Application submitted', 'system');
        $this->notify($e, 'application_submitted', 'Application received', 'Your application has been received and will be reviewed.');
        return $e;
    }

    public function newReference(string $programmeKey): string
    {
        do {
            $ref = ProgrammeCatalog::REFERENCE_PREFIX[$programmeKey] . '-' . now()->format('Y') . '-' . strtoupper(Str::random(6));
        } while (ProgrammeEnrolment::where('reference', $ref)->exists());
        return $ref;
    }

    public function transition(ProgrammeEnrolment $e, string $to, User $actor, ?string $note = null): ProgrammeEnrolment
    {
        $allowed = self::TRANSITIONS[$e->status] ?? [];
        if (!in_array($to, $allowed, true)) throw new InvalidArgumentException("An application cannot move from {$e->status} to {$to}.");
        return DB::transaction(function () use ($e, $to, $actor, $note) {
            $from = $e->status;
            $e->forceFill(['status' => $to] + (in_array($to, self::DECISION_STATES, true) ? ['decided_at' => now(), 'decided_by' => $actor->id, 'decision_note' => $note] : []))->save();
            $this->log($e, 'status_' . $to, 'Application status changed to ' . str_replace('_', ' ', $to), 'staff');
            $this->notify($e, 'status_changed', 'Application update', 'Your application status is now: ' . str_replace('_', ' ', $to) . '.');
            $this->audit($actor, 'enrolment.status', $e->programme_key, 'enrolment', $e->id, ['from' => $from, 'to' => $to]);
            if ($to === 'approved') {
                // A newly approved participant gets today's daily tasks straight away (no command, no waiting for tonight's run).
                \Illuminate\Support\Facades\DB::afterCommit(fn () => $this->ensureTodaysDailyTasks($e->programme_key, $e->id));
            }
            return $e->fresh();
        });
    }

    // ── tasks ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    /** Assign a PUBLISHED task of the same programme to APPROVED enrolments of that programme only. Returns the number assigned. */
    public function assignTask(ProgrammeTask $task, array $enrolmentIds, User $actor): int
    {
        if ($task->status !== 'published') throw new InvalidArgumentException('Only a published task can be assigned.');
        $n = 0;
        foreach (ProgrammeEnrolment::whereIn('id', $enrolmentIds)->where('programme_key', $task->programme_key)->where('status', 'approved')->get() as $e) {
            $a = ProgrammeTaskAssignment::firstOrCreate(['task_id' => $task->id, 'enrolment_id' => $e->id], ['status' => 'assigned']);
            if ($a->wasRecentlyCreated) {
                $n++;
                $this->log($e, 'task_assigned', 'Task assigned: ' . $task->title, 'staff');
                $this->notify($e, 'task_assigned', 'New task', $task->title);
            }
        }
        $this->audit($actor, 'task.assign', $task->programme_key, 'task', $task->id, ['count' => $n]);
        return $n;
    }

    /** Participant action. A task that does not require review is completed by the submission itself; otherwise it waits for staff. */
    public function submitTask(ProgrammeTaskAssignment $a, ?string $response): ProgrammeTaskAssignment
    {
        if (in_array($a->status, ['completed', 'submitted'], true)) throw new InvalidArgumentException('This task has already been submitted.');
        if ($a->task->status !== 'published') throw new InvalidArgumentException('This task is no longer open.');
        $direct = !$a->task->requires_review;
        $a->forceFill(['status' => $direct ? 'completed' : 'submitted', 'response' => $response, 'submitted_at' => now(), 'completed_at' => $direct ? now() : null])->save();
        $this->log($a->enrolment, $direct ? 'task_completed' : 'task_submitted', ($direct ? 'Completed: ' : 'Submitted for review: ') . $a->task->title, 'participant');
        return $a;
    }

    public function reviewTask(ProgrammeTaskAssignment $a, bool $accept, User $actor, ?string $note): ProgrammeTaskAssignment
    {
        if ($a->status !== 'submitted') throw new InvalidArgumentException('Only a submitted task can be reviewed.');
        $a->forceFill(['status' => $accept ? 'completed' : 'returned', 'completed_at' => $accept ? now() : null, 'reviewed_by' => $actor->id, 'review_note' => $note])->save();
        $this->log($a->enrolment, $accept ? 'task_completed' : 'task_returned', ($accept ? 'Task completed: ' : 'Task returned for changes: ') . $a->task->title, 'staff');
        $this->notify($a->enrolment, 'task_reviewed', $accept ? 'Task completed' : 'Task needs changes', $a->task->title);
        $this->audit($actor, 'task.review', $a->task->programme_key, 'assignment', $a->id, ['accepted' => $accept]);
        return $a;
    }

    // ── benefits (records only) ─────────────────────────────────────────────────────────────────────────────────────────────────────────
    public const BENEFIT_STATES = ['eligible', 'approved', 'issued', 'declined'];
    public const BENEFIT_MOVES = [null => ['eligible', 'declined'], 'eligible' => ['approved', 'declined'], 'approved' => ['issued', 'declined'], 'declined' => [], 'issued' => []];

    public function recordBenefitDecision(ProgrammeBenefit $b, ProgrammeEnrolment $e, string $state, User $actor, ?string $note): ProgrammeBenefitDecision
    {
        if ($b->programme_key !== $e->programme_key) throw new InvalidArgumentException('That benefit does not belong to this participant\'s programme.');
        if (!$b->rules_active) throw new InvalidArgumentException('This benefit\'s rules have not been defined and activated by Management; no decision can be recorded.');
        if (!$e->isApproved()) throw new InvalidArgumentException('Benefit decisions can only be recorded for approved participants.');
        $d = ProgrammeBenefitDecision::where('benefit_id', $b->id)->where('enrolment_id', $e->id)->first();
        $moves = self::BENEFIT_MOVES[$d?->state ?? null] ?? [];
        if (!in_array($state, $moves, true)) throw new InvalidArgumentException('That benefit decision is not an allowed next step.');
        $d = $d ?: new ProgrammeBenefitDecision(['benefit_id' => $b->id, 'enrolment_id' => $e->id]);
        $d->forceFill(['state' => $state, 'note' => $note, 'decided_by' => $actor->id])->save();
        $this->log($e, 'benefit_' . $state, $b->title . ': ' . $state, 'staff');
        $this->notify($e, 'benefit_update', 'Benefit update', $b->title . ' — ' . $state);
        $this->audit($actor, 'benefit.' . $state, $b->programme_key, 'benefit_decision', $d->id, ['benefit' => $b->benefit_key, 'enrolment' => $e->id]);
        return $d;
    }

    // ── shared helpers ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function log(ProgrammeEnrolment $e, string $action, ?string $summary, string $actorType = 'participant'): void
    {
        ProgrammeActivityLog::create(['enrolment_id' => $e->id, 'action' => $action, 'summary' => $summary, 'actor_type' => $actorType, 'created_at' => now()]);
    }

    public function notify(ProgrammeEnrolment $e, string $type, string $title, ?string $message = null): ProgrammeNotification
    {
        return ProgrammeNotification::create(['participant_id' => $e->participant_id, 'enrolment_id' => $e->id, 'type' => $type, 'title' => $title, 'message' => $message]);
    }

    public function audit(User $actor, string $action, ?string $programmeKey, ?string $entityType = null, ?int $entityId = null, array $details = []): void
    {
        ProgrammeAuditLog::create(['actor_id' => $actor->id, 'actor_role' => $actor->role, 'action' => $action, 'programme_key' => $programmeKey,
            'entity_type' => $entityType, 'entity_id' => $entityId, 'details' => $details, 'created_at' => now()]);
    }

    /** Settings row for a programme, created lazily from the catalog. Dates are DATA and are never defaulted in code. */
    public function setting(string $key): ProgrammeSetting
    {
        $c = ProgrammeCatalog::get($key);
        return ProgrammeSetting::firstOrCreate(['programme_key' => $key], ['title' => $c['title'], 'programme_label' => $c['label']]);
    }

    /**
     * Where a programme participant invests (2027 flyers: $100 – $6,000). PRESENTATION ONLY — no money, wallet or ledger is touched here.
     * Investing always happens through an SSI investor account (sign-up + KYC) and the EXISTING investment plan / deposit flow; this returns the
     * flyer range and, once Management links one in the programme settings (features.investment_plan_id), that plan's own limits.
     */
    public function investment(string $key): ?array
    {
        $c = \App\Support\Programmes\ProgrammeCatalog::get($key);
        $range = $c['investment'] ?? null;
        $planId = (int) (($this->setting($key)->features ?? [])['investment_plan_id'] ?? 0);
        $plan = $planId ? \App\Models\InvestmentPlan::where('id', $planId)->where('status', 'active')->first(['id', 'name', 'min_amount', 'max_amount']) : null;
        if (! $range && ! $plan) {
            return null;
        }

        return [
            'flyer_range' => $range,
            'plan' => $plan ? ['id' => $plan->id, 'name' => $plan->name, 'min_amount' => (float) $plan->min_amount, 'max_amount' => $plan->max_amount !== null ? (float) $plan->max_amount : null] : null,
            'requires' => ['investor_account', 'kyc'],
            'note' => 'Investing is done through an SSI investor account after KYC, using the existing plans and deposits. Your programme account cannot hold money.',
        ];
    }

    /** Default daily-task slots (2027 flyers: "tasks 4 times daily"), Africa/Lagos wall-clock times. Management may change them per programme. */
    public const DAILY_SLOTS = ['06:00', '12:00', '16:00', '20:00'];

    /**
     * Create one day's daily tasks for a programme and assign them to every approved enrolment. Configured per programme in
     * programme_settings.features.daily_tasks = {enabled, slots[], title, description}. Idempotent: a slot that already has its task for that
     * date is skipped, and assignments use firstOrCreate. Task wording comes from the settings, never from code.
     * @return array{created:int, assigned:int}
     */
    public function createDailyTasks(string $key, \Carbon\CarbonInterface $date, ?int $onlyEnrolmentId = null): array
    {
        $cfg = (array) (($this->setting($key)->features ?? [])['daily_tasks'] ?? []);
        if (empty($cfg['enabled'])) {
            return ['created' => 0, 'assigned' => 0];
        }
        $tz = 'Africa/Lagos';
        $slots = array_values(array_filter((array) ($cfg['slots'] ?? self::DAILY_SLOTS), fn ($t) => is_string($t) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)));
        $title = trim((string) ($cfg['title'] ?? '')) ?: 'Daily task';
        $day = \Carbon\Carbon::parse($date->format('Y-m-d'), $tz);
        $enrolments = ProgrammeEnrolment::where('programme_key', $key)->where('status', 'approved')
            ->when($onlyEnrolmentId !== null, fn ($q) => $q->whereKey($onlyEnrolmentId))->pluck('id');
        $created = 0; $assigned = 0; $newFor = [];

        foreach ($slots as $n => $slot) {
            $due = $day->copy()->setTimeFromTimeString($slot)->utc();
            $task = ProgrammeTask::firstOrCreate(
                ['programme_key' => $key, 'category' => 'daily', 'due_at' => $due],
                ['title' => sprintf('%s %d of %d — %s', $title, $n + 1, count($slots), $day->copy()->setTimeFromTimeString($slot)->format('D j M, g:i A')),
                 'description' => $cfg['description'] ?? null, 'status' => 'published', 'requires_review' => false]
            );
            if ($task->wasRecentlyCreated) { $created++; }
            foreach ($enrolments as $eid) {
                $a = ProgrammeTaskAssignment::firstOrCreate(['task_id' => $task->id, 'enrolment_id' => $eid], ['status' => 'assigned']);
                if ($a->wasRecentlyCreated) { $assigned++; $newFor[$eid] = ($newFor[$eid] ?? 0) + 1; }
            }
        }

        // One "tasks are ready" notification per participant per day (only when they actually received new tasks — never a duplicate).
        foreach ($newFor as $eid => $n) {
            if ($e = ProgrammeEnrolment::find($eid)) {
                $this->notify($e, 'daily_tasks', "Today's tasks are ready", $n . ' task' . ($n === 1 ? '' : 's') . ' for ' . $day->format('D j M') . ' are on your Daily Tasks tab.');
            }
        }

        return ['created' => $created, 'assigned' => $assigned];
    }

    /**
     * Make sure TODAY's daily tasks exist for one approved participant (or a whole programme). Called automatically — when a participant is
     * approved, when they open their dashboard, and every night by the scheduler — so nobody ever has to run a command. Never throws.
     */
    public function ensureTodaysDailyTasks(string $key, ?int $onlyEnrolmentId = null): array
    {
        try {
            return $this->createDailyTasks($key, now('Africa/Lagos'), $onlyEnrolmentId);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Daily task generation failed', ['programme' => $key, 'error' => class_basename($e)]);
            return ['created' => 0, 'assigned' => 0];
        }
    }
}
