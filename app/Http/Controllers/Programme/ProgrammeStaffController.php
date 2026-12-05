<?php
// LOCATION: app/Http/Controllers/Programme/ProgrammeStaffController.php
//
// Staff side. Mounted under the EXISTING registration.team middleware (registration_member / registration_lead / admin; financial and MarvFlow staff
// are refused), and each action additionally checks a narrower Gate (see ProgrammeServiceProvider). Every write is recorded in programme_audit_logs.

namespace App\Http\Controllers\Programme;

use App\Http\Controllers\Controller;
use App\Models\Programme\{ProgrammeAnnouncement, ProgrammeAuditLog, ProgrammeBenefit, ProgrammeEnrolment, ProgrammeResource, ProgrammeSupportRequest, ProgrammeTask, ProgrammeTaskAssignment};
use App\Services\Programme\ProgrammeService;
use App\Support\Programmes\ProgrammeCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class ProgrammeStaffController extends Controller
{
    public function __construct(private ProgrammeService $svc) {}

    private function can(string $ability): void { Gate::authorize($ability); }

    private function keyRule(): array { return ['required', Rule::in(ProgrammeCatalog::keys())]; }

    // ── participants / applications ─────────────────────────────────────────────────────────────────────────────────────────────────────
    public function summary()
    {
        $this->can('programme.view');
        $out = [];
        foreach (ProgrammeCatalog::all() as $key => $c) {
            $q = ProgrammeEnrolment::where('programme_key', $key);
            $out[] = ['programme_key' => $key, 'title' => $c['title'], 'total' => (clone $q)->count(), 'pending' => (clone $q)->whereIn('status', ['submitted', 'under_review', 'pending_information'])->count(),
                'approved' => (clone $q)->where('status', 'approved')->count()];
        }
        return response()->json(['programmes' => $out]);
    }

    public function enrolments(Request $r)
    {
        $this->can('programme.view');
        $q = ProgrammeEnrolment::with('participant:id,full_name,email,investor_user_id', 'participant.investor:id,name,email')->orderByDesc('id');
        if ($r->filled('programme_key')) $q->where('programme_key', $r->string('programme_key'));
        if ($r->filled('status')) $q->where('status', $r->string('status'));
        return response()->json(['enrolments' => $q->limit(200)->get()->map(fn ($e) => $this->enrolment($e))]);
    }

    public function showEnrolment(int $id)
    {
        $this->can('programme.view');
        $e = ProgrammeEnrolment::with('participant:id,full_name,email,phone,investor_user_id', 'participant.investor:id,name,email')->findOrFail($id);
        return response()->json(['enrolment' => $this->enrolment($e) + ['decision_note' => $e->decision_note, 'profile' => $e->profile],
            'tasks' => ProgrammeTaskAssignment::with('task:id,title')->where('enrolment_id', $e->id)->get(),
            'decisions' => $e->decisions()->with('benefit:id,title')->get(),                      // includes staff notes: staff-only
            'activity' => $e->activity()->limit(100)->get()]);
    }

    // ── tasks ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function tasks(Request $r)
    {
        $this->can('programme.view');
        $q = ProgrammeTask::withCount(['assignments', 'assignments as completed_count' => fn ($q) => $q->where('status', 'completed')])->orderByDesc('id');
        if ($r->filled('programme_key')) $q->where('programme_key', $r->string('programme_key'));
        return response()->json(['tasks' => $q->get()]);
    }

    public function storeTask(Request $r)
    {
        $this->can('programme.manage-content');
        $d = $r->validate(['programme_key' => $this->keyRule(), 'title' => 'required|string|max:200', 'description' => 'nullable|string|max:5000', 'category' => 'nullable|string|max:40',
            'status' => ['nullable', Rule::in(['draft', 'published'])], 'requires_review' => 'boolean', 'due_at' => 'nullable|date']);
        $t = ProgrammeTask::create($d + ['created_by' => $r->user()->id]);
        $this->svc->audit($r->user(), 'task.create', $t->programme_key, 'task', $t->id);
        return response()->json(['task' => $t], 201);
    }

    public function updateTask(Request $r, int $id)
    {
        $this->can('programme.manage-content');
        $d = $r->validate(['title' => 'sometimes|string|max:200', 'description' => 'nullable|string|max:5000', 'category' => 'nullable|string|max:40',
            'status' => ['sometimes', Rule::in(['draft', 'published', 'closed'])], 'requires_review' => 'sometimes|boolean', 'due_at' => 'nullable|date']);
        $t = ProgrammeTask::findOrFail($id); $t->fill($d)->save();   // programme_key is not in the validated set: a task cannot be moved between programmes
        $this->svc->audit($r->user(), 'task.update', $t->programme_key, 'task', $t->id, array_keys($d));
        return response()->json(['task' => $t]);
    }

    public function assignTask(Request $r, int $id)
    {
        $this->can('programme.manage-content');
        $d = $r->validate(['enrolment_ids' => 'nullable|array', 'enrolment_ids.*' => 'integer', 'all_approved' => 'boolean']);
        $t = ProgrammeTask::findOrFail($id);
        $ids = !empty($d['all_approved']) ? ProgrammeEnrolment::where('programme_key', $t->programme_key)->where('status', 'approved')->pluck('id')->all() : ($d['enrolment_ids'] ?? []);
        try { $n = $this->svc->assignTask($t, $ids, $r->user()); } catch (InvalidArgumentException $x) { return response()->json(['message' => $x->getMessage()], 422); }
        return response()->json(['assigned' => $n]);
    }

    public function reviewAssignment(Request $r, int $id)
    {
        $this->can('programme.review');
        $d = $r->validate(['accept' => 'required|boolean', 'note' => 'nullable|string|max:2000']);
        $a = ProgrammeTaskAssignment::with('task', 'enrolment')->findOrFail($id);
        try { $a = $this->svc->reviewTask($a, (bool) $d['accept'], $r->user(), $d['note'] ?? null); } catch (InvalidArgumentException $x) { return response()->json(['message' => $x->getMessage()], 422); }
        return response()->json(['assignment' => $a]);
    }

    // ── announcements / resources ───────────────────────────────────────────────────────────────────────────────────────────────────────
    public function storeAnnouncement(Request $r)
    {
        $this->can('programme.manage-content');
        $d = $r->validate(['programme_key' => $this->keyRule(), 'title' => 'required|string|max:200', 'body' => 'required|string|max:10000', 'publish' => 'boolean', 'expires_at' => 'nullable|date']);
        $a = ProgrammeAnnouncement::create(['programme_key' => $d['programme_key'], 'title' => $d['title'], 'body' => $d['body'], 'expires_at' => $d['expires_at'] ?? null,
            'is_published' => !empty($d['publish']), 'published_at' => !empty($d['publish']) ? now() : null, 'created_by' => $r->user()->id]);
        if ($a->is_published) {
            foreach (ProgrammeEnrolment::where('programme_key', $a->programme_key)->where('status', 'approved')->get() as $e) $this->svc->notify($e, 'announcement', $a->title, null);
        }
        $this->svc->audit($r->user(), 'announcement.create', $a->programme_key, 'announcement', $a->id, ['published' => $a->is_published]);
        return response()->json(['announcement' => $a], 201);
    }

    public function deleteAnnouncement(Request $r, int $id)
    {
        $this->can('programme.manage-content');
        $a = ProgrammeAnnouncement::findOrFail($id); $a->delete();
        $this->svc->audit($r->user(), 'announcement.delete', $a->programme_key, 'announcement', $id);
        return response()->json(['success' => true]);
    }

    public function storeResource(Request $r)
    {
        $this->can('programme.manage-content');
        $d = $r->validate(['programme_key' => $this->keyRule(), 'title' => 'required|string|max:200', 'description' => 'nullable|string|max:2000', 'kind' => ['required', Rule::in(['link', 'document', 'video'])],
            'url' => 'required|url|max:1000', 'publish' => 'boolean']);
        $x = ProgrammeResource::create(['programme_key' => $d['programme_key'], 'title' => $d['title'], 'description' => $d['description'] ?? null, 'kind' => $d['kind'], 'url' => $d['url'],
            'is_published' => !empty($d['publish']), 'created_by' => $r->user()->id]);
        $this->svc->audit($r->user(), 'resource.create', $x->programme_key, 'resource', $x->id);
        return response()->json(['resource' => $x], 201);
    }

    public function deleteResource(Request $r, int $id)
    {
        $this->can('programme.manage-content');
        $x = ProgrammeResource::findOrFail($id); $x->delete();
        $this->svc->audit($r->user(), 'resource.delete', $x->programme_key, 'resource', $id);
        return response()->json(['success' => true]);
    }

    // ── benefits (information + decision RECORDS) ───────────────────────────────────────────────────────────────────────────────────────
    public function benefits(Request $r)
    {
        $this->can('programme.view');
        $q = ProgrammeBenefit::orderBy('programme_key')->orderBy('id');
        if ($r->filled('programme_key')) $q->where('programme_key', $r->string('programme_key'));
        return response()->json(['benefits' => $q->get()]);
    }

    public function updateBenefit(Request $r, int $id)
    {
        $this->can('programme.manage-content');
        $d = $r->validate(['information' => 'nullable|string|max:5000']);
        $b = ProgrammeBenefit::findOrFail($id); $b->fill($d)->save();
        $this->svc->audit($r->user(), 'benefit.information', $b->programme_key, 'benefit', $b->id);
        return response()->json(['benefit' => $b]);
    }

    /** Management only: switch a benefit's rules on/off. Until on, no decision can be recorded and no participant sees a state. */
    public function setBenefitRules(Request $r, int $id)
    {
        $this->can('programme.manage-rules');
        $d = $r->validate(['active' => 'required|boolean']);
        $b = ProgrammeBenefit::findOrFail($id); $b->forceFill(['rules_active' => $d['active']])->save();
        $this->svc->audit($r->user(), $d['active'] ? 'benefit.rules_activated' : 'benefit.rules_deactivated', $b->programme_key, 'benefit', $b->id);
        return response()->json(['benefit' => $b]);
    }

    public function benefitDecision(Request $r, int $id)
    {
        $d = $r->validate(['enrolment_id' => 'required|integer', 'state' => ['required', Rule::in(ProgrammeService::BENEFIT_STATES)], 'note' => 'nullable|string|max:2000']);
        $this->can($d['state'] === 'issued' ? 'programme.issue-benefit' : 'programme.decide-benefit');
        $b = ProgrammeBenefit::findOrFail($id); $e = ProgrammeEnrolment::findOrFail($d['enrolment_id']);
        try { $row = $this->svc->recordBenefitDecision($b, $e, $d['state'], $r->user(), $d['note'] ?? null); } catch (InvalidArgumentException $x) { return response()->json(['message' => $x->getMessage()], 422); }
        return response()->json(['decision' => $row]);
    }

    // ── settings / support / notifications / audit ──────────────────────────────────────────────────────────────────────────────────────
    public function updateSettings(Request $r, string $key)
    {
        $this->can('programme.manage-settings');
        abort_unless(ProgrammeCatalog::exists($key), 404);
        $d = $r->validate(['registration_opens_at' => 'nullable|date', 'registration_closes_at' => 'nullable|date', 'overview' => 'nullable|string|max:5000',
            'support_contact' => 'nullable|string|max:1000', 'features' => 'nullable|array',
            'features.investment_plan_id' => 'nullable|integer|exists:investment_plans,id',   // the EXISTING plan participants invest in (via an investor account)
            'features.daily_tasks' => 'nullable|array', 'features.daily_tasks.enabled' => 'sometimes|boolean',
            'features.daily_tasks.slots' => 'sometimes|array|min:1|max:8', 'features.daily_tasks.slots.*' => ['string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'features.daily_tasks.title' => 'sometimes|nullable|string|max:120', 'features.daily_tasks.description' => 'sometimes|nullable|string|max:2000']);
        // Dates typed in the dashboard are Africa/Lagos wall-clock times (as on the flyers); store them as UTC instants. A value that carries its
        // own offset (e.g. "+01:00" or "Z") keeps it.
        foreach (['registration_opens_at', 'registration_closes_at'] as $dk) {
            if (! empty($d[$dk])) { $d[$dk] = \Carbon\Carbon::parse($d[$dk], 'Africa/Lagos')->utc(); }
        }
        $s = $this->svc->setting($key);
        // Closing must not be before opening — compared with the saved value when only one of the two dates is changed.
        $opens = $d['registration_opens_at'] ?? $s->registration_opens_at;
        $closes = $d['registration_closes_at'] ?? $s->registration_closes_at;
        if ($opens && $closes && $closes->lt($opens)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['registration_closes_at' => 'Registration must close on or after the day it opens.']);
        }
        if (array_key_exists('features', $d)) {   // merge, so saving one feature never erases another (e.g. the investment plan link)
            $d['features'] = array_replace_recursive((array) ($s->features ?? []), (array) $d['features']);
            // A list replaces the old list (array_replace_recursive would merge it index by index); only when the request sends new slots.
            if ($r->has('features.daily_tasks.slots')) { $d['features']['daily_tasks']['slots'] = array_values((array) $r->input('features.daily_tasks.slots')); }
        }
        $s->fill($d)->forceFill(['updated_by' => $r->user()->id])->save();
        $this->svc->audit($r->user(), 'settings.update', $key, 'settings', $s->id, array_keys($d));
        return response()->json(['setting' => $s]);
    }

    /** Current programme settings, with dates as Africa/Lagos wall-clock values ("Y-m-d\\TH:i") for the dashboard's date fields. */
    public function showSettings(string $key)
    {
        $this->can('programme.view');
        abort_unless(ProgrammeCatalog::exists($key), 404);
        $s = $this->svc->setting($key);
        $local = fn ($d) => $d ? $d->copy()->setTimezone('Africa/Lagos')->format('Y-m-d\\TH:i') : null;
        return response()->json(['setting' => [
            'programme_key' => $key, 'timezone' => 'Africa/Lagos',
            'registration_opens_at' => $local($s->registration_opens_at), 'registration_closes_at' => $local($s->registration_closes_at),
            'overview' => $s->overview, 'support_contact' => $s->support_contact,
            'investment_plan_id' => is_array($s->features) ? ($s->features['investment_plan_id'] ?? null) : null,
        ]]);
    }

    /**
     * Active investment plans (created by Management in Admin -> Plans), so a Registration Lead can link one to a programme BY NAME instead of
     * typing an ID. Read-only: names and amount limits only. Also returns the plan each programme is currently linked to.
     */
    public function investmentPlans()
    {
        $this->can('programme.manage-settings');
        $plans = \App\Models\InvestmentPlan::where('status', 'active')->orderBy('name')->get(['id', 'name', 'min_amount', 'max_amount'])
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'min_amount' => $p->min_amount, 'max_amount' => $p->max_amount])->values();
        $linked = [];
        foreach (\App\Models\Programme\ProgrammeSetting::all() as $st) {
            $linked[$st->programme_key] = is_array($st->features) ? ($st->features['investment_plan_id'] ?? null) : null;
        }
        return response()->json(['plans' => $plans, 'linked' => $linked]);
    }

    /** Participants' needs calendar for a programme (read-only for staff; no amounts exist in it). */
    public function needs(Request $r)
    {
        $this->can('programme.view');
        $r->validate(['programme_key' => $this->keyRule(), 'from' => 'nullable|date', 'to' => 'nullable|date']);
        $q = \App\Models\Programme\ProgrammeNeed::with('enrolment:id,reference,programme_key,participant_id', 'enrolment.participant:id,full_name')
            ->whereHas('enrolment', fn ($e) => $e->where('programme_key', $r->string('programme_key')))->orderBy('needed_on');
        if ($r->filled('from')) $q->where('needed_on', '>=', $r->date('from')->toDateString());
        if ($r->filled('to')) $q->where('needed_on', '<=', $r->date('to')->toDateString());
        return response()->json(['needs' => $q->limit(500)->get()->map(fn ($n) => ['id' => $n->id, 'title' => $n->title, 'needed_on' => $n->needed_on?->toDateString(), 'note' => $n->note,
            'reference' => $n->enrolment?->reference, 'participant' => $n->enrolment?->participant?->full_name])]);
    }

    public function supportRequests(Request $r)
    {
        $this->can('programme.view');
        $q = ProgrammeSupportRequest::with('enrolment:id,reference,programme_key')->orderByDesc('id');
        if ($r->filled('status')) $q->where('status', $r->string('status'));
        return response()->json(['requests' => $q->limit(200)->get()]);
    }

    public function replySupport(Request $r, int $id)
    {
        $this->can('programme.review');
        $d = $r->validate(['reply' => 'required|string|max:5000']);
        $s = ProgrammeSupportRequest::with('enrolment')->findOrFail($id);
        $s->forceFill(['reply' => $d['reply'], 'status' => 'answered', 'replied_by' => $r->user()->id, 'replied_at' => now()])->save();
        $this->svc->notify($s->enrolment, 'support_reply', 'Support reply', $s->subject);
        $this->svc->audit($r->user(), 'support.reply', $s->enrolment->programme_key, 'support', $s->id);
        return response()->json(['request' => $s]);
    }

    public function notify(Request $r)
    {
        $this->can('programme.manage-content');
        $d = $r->validate(['programme_key' => $this->keyRule(), 'title' => 'required|string|max:200', 'message' => 'nullable|string|max:2000']);
        $n = 0;
        foreach (ProgrammeEnrolment::where('programme_key', $d['programme_key'])->where('status', 'approved')->get() as $e) { $this->svc->notify($e, 'staff_notice', $d['title'], $d['message'] ?? null); $n++; }
        $this->svc->audit($r->user(), 'notify.programme', $d['programme_key'], null, null, ['recipients' => $n]);
        return response()->json(['sent' => $n]);
    }

    public function audit(Request $r)
    {
        $this->can('programme.view');
        $q = ProgrammeAuditLog::orderByDesc('id'); if ($r->filled('programme_key')) $q->where('programme_key', $r->string('programme_key'));
        return response()->json(['audit' => $q->limit(200)->get()]);
    }

    private function enrolment(ProgrammeEnrolment $e): array
    {
        return ['id' => $e->id, 'reference' => $e->reference, 'programme_key' => $e->programme_key, 'status' => $e->status, 'submitted_at' => $e->submitted_at,
            'access_channel' => $e->access_channel ?? 'public',   // 'investor': opened from the Investor Portal; 'public': Programme Applicant Portal login
            'participant' => $e->participant ? ['id' => $e->participant->id, 'full_name' => $e->participant->displayName(), 'email' => $e->participant->contactEmail()] : null];
    }
}
