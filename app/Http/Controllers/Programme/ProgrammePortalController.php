<?php
// LOCATION: app/Http/Controllers/Programme/ProgrammePortalController.php
//
// Participant side of the five programme dashboards. Every enrolment-scoped route sits behind portal.participant + programme.enrolment, so
// the enrolment is loaded by (reference AND signed-in participant) and the programme is read from that record. Staff-only fields (decision
// notes, benefit decision notes, audit trail) are never serialised here.

namespace App\Http\Controllers\Programme;

use App\Http\Controllers\Controller;
use App\Models\Programme\{ProgrammeAnnouncement, ProgrammeBenefit, ProgrammeBenefitDecision, ProgrammeEnrolment, ProgrammeNotification, ProgrammeParticipant,
    ProgrammeResource, ProgrammeSupportRequest, ProgrammeTaskAssignment};
use App\Services\Programme\ProgrammeService;
use App\Support\Programmes\ProgrammeCatalog;
use Illuminate\Http\Request;
use InvalidArgumentException;

class ProgrammePortalController extends Controller
{
    public function __construct(private ProgrammeService $svc) {}

    // ── auth ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function login(Request $r)
    {
        $d = $r->validate(['email' => 'required|email', 'password' => 'required|string']);
        // Public applicants only. Investor-linked participants have no e-mail login (they open programmes from the Investor Portal).
        $p = ProgrammeParticipant::whereNull('investor_user_id')->where('email', strtolower($d['email']))->first();
        if (!$p || !\Illuminate\Support\Facades\Hash::check($d['password'], $p->password)) return response()->json(['message' => 'Invalid email or password.'], 401);
        if (!$p->isActive()) return response()->json(['message' => 'This participant account is not active.'], 403);
        $p->forceFill(['last_login_at' => now()])->save();
        $minutes = max(30, min((int) config('ssi_auth.investor_token_lifetime_minutes', 480) ?: 480, (int) config('ssi_auth.token_ceiling_minutes', 10080) ?: 10080));
        $token = \App\Support\AuthTokens::issuePortal($p, 'programme-portal', [ProgrammeParticipant::TOKEN_ABILITY], now()->addMinutes($minutes));
        return response()->json(['token' => $token, 'participant' => $this->participant($p)]);
    }

    public function logout(Request $r)
    {
        $r->user()->currentAccessToken()?->delete();
        return response()->json(['success' => true]);
    }

    public function me(Request $r) { return response()->json(['participant' => $this->participant($r->user())]); }

    // ── applications ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    /** Every application the signed-in participant has, one per programme, each with its own status. */
    public function enrolments(Request $r)
    {
        $rows = ProgrammeEnrolment::where('participant_id', $r->user()->id)->orderBy('id')->get()->map(fn ($e) => $this->enrolment($e));
        return response()->json(['enrolments' => $rows]);
    }

    /** Entry point for /programmes/{programme_key}: finds the signed-in participant's OWN application for that programme, or 404. */
    public function byProgramme(Request $r, string $programmeKey)
    {
        if (!ProgrammeCatalog::exists($programmeKey)) return response()->json(['message' => 'Unknown programme.'], 404);
        $e = ProgrammeEnrolment::where('participant_id', $r->user()->id)->where('programme_key', $programmeKey)->first();
        if (!$e) return response()->json(['message' => 'You have no application for this programme.'], 404);
        return response()->json(['enrolment' => $this->enrolment($e)]);
    }

    public function overview(Request $r)
    {
        $e = $r->attributes->get('enrolment');
        $full = $e->isApproved();
        if ($full) {
            $this->svc->ensureTodaysDailyTasks($e->programme_key, $e->id);   // automatic: no command needed if the nightly run was missed
        }
        $out = ['enrolment' => $this->enrolment($e), 'programme' => $this->programme($e->programme_key), 'participant' => ['full_name' => $r->user()->displayName()],
            'opened_from' => $r->user()->isInvestorLinked() ? 'investor_portal' : 'applicant_portal', 'access' => $full ? 'full' : (in_array($e->status, ['rejected', 'closed']) ? 'none' : 'application_only')];
        if ($full) {
            $a = ProgrammeTaskAssignment::where('enrolment_id', $e->id)->whereHas('task', fn ($q) => $q->where('status', 'published'));
            $out['counts'] = ['tasks_assigned' => (clone $a)->count(), 'tasks_completed' => (clone $a)->where('status', 'completed')->count(),
                'tasks_submitted' => (clone $a)->where('status', 'submitted')->count(), 'unread_notifications' => ProgrammeNotification::where('enrolment_id', $e->id)->whereNull('read_at')->count()];
            $out['progress_configured'] = !empty($this->svc->setting($e->programme_key)->progress_rule);   // thresholds are shown only once Management approves a rule
        }
        return response()->json($out);
    }

    // ── tasks ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function tasks(Request $r)
    {
        $e = $r->attributes->get('enrolment');
        if ($e->isApproved()) {
            $this->svc->ensureTodaysDailyTasks($e->programme_key, $e->id);
        }
        $rows = ProgrammeTaskAssignment::with('task')->where('enrolment_id', $e->id)->whereHas('task', fn ($q) => $q->where('status', 'published'))->orderByDesc('id')->get()
            ->map(fn ($a) => ['id' => $a->id, 'title' => $a->task->title, 'description' => $a->task->description, 'category' => $a->task->category, 'due_at' => $a->task->due_at,
                'status' => $a->status, 'response' => $a->response, 'submitted_at' => $a->submitted_at, 'completed_at' => $a->completed_at, 'review_note' => $a->review_note,
                'requires_review' => (bool) $a->task->requires_review]);
        return response()->json(['tasks' => $rows]);
    }

    public function startTask(Request $r)
    {
        $assignment = (int) $r->route('assignment');   // by NAME: the route also carries {reference}, so positional binding would pass the reference here
        $a = $this->assignment($r, $assignment);
        if ($a->status === 'assigned' || $a->status === 'returned') { $a->forceFill(['status' => 'in_progress'])->save(); $this->svc->log($a->enrolment, 'task_started', 'Started: ' . $a->task->title); }
        return response()->json(['success' => true, 'status' => $a->status]);
    }

    public function submitTask(Request $r)
    {
        $assignment = (int) $r->route('assignment');   // by NAME (see startTask)
        $d = $r->validate(['response' => 'nullable|string|max:5000']);
        $a = $this->assignment($r, $assignment);
        try { $a = $this->svc->submitTask($a, $d['response'] ?? null); } catch (InvalidArgumentException $x) { return response()->json(['message' => $x->getMessage()], 422); }
        return response()->json(['success' => true, 'status' => $a->status]);
    }

    private function assignment(Request $r, int $id): ProgrammeTaskAssignment
    {
        return ProgrammeTaskAssignment::with('task', 'enrolment')->where('enrolment_id', $r->attributes->get('enrolment')->id)->findOrFail($id);   // other people's assignments: 404
    }

    // ── announcements / resources / benefits ────────────────────────────────────────────────────────────────────────────────────────────
    public function announcements(Request $r)
    {
        $k = $r->attributes->get('enrolment')->programme_key;
        return response()->json(['announcements' => ProgrammeAnnouncement::where('programme_key', $k)->where('is_published', true)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->orderByDesc('published_at')->get(['id', 'title', 'body', 'published_at'])]);
    }

    public function resources(Request $r)
    {
        $k = $r->attributes->get('enrolment')->programme_key;
        return response()->json(['resources' => ProgrammeResource::where('programme_key', $k)->where('is_published', true)->orderBy('title')->get(['id', 'title', 'description', 'kind', 'url'])]);
    }

    /** Flyer benefits as INFORMATION, with this participant's own state only where Management has activated the benefit's rules. */
    public function benefits(Request $r)
    {
        $e = $r->attributes->get('enrolment');
        $mine = ProgrammeBenefitDecision::where('enrolment_id', $e->id)->get()->keyBy('benefit_id');
        $rows = ProgrammeBenefit::where('programme_key', $e->programme_key)->where(fn ($q) => $q->where('advertised_on_flyer', true)->orWhere('rules_active', true))
            ->orderBy('id')->get()->map(function ($b) use ($mine) {
            $d = $b->rules_active ? $mine->get($b->id) : null;
            return ['id' => $b->id, 'key' => $b->benefit_key, 'title' => $b->title, 'information' => $b->information, 'rules_active' => (bool) $b->rules_active,
                'state' => $d?->state ?? 'advertised'];   // never a staff note
        });
        return response()->json(['benefits' => $rows, 'note' => 'Benefits are programme information. Listing a benefit is not a promise of an award; eligibility and approval are decided by authorised SSI staff.']);
    }

    // ── needs calendar (2027 programmes: "plan your needs & share on calendar") ───────────────────────────────────────────────────────
    // Only a description and a date — no amounts or projected gains. Visible to the participant and to programme staff.
    public function needs(Request $r)
    {
        $e = $r->attributes->get('enrolment');
        return response()->json(['needs' => \App\Models\Programme\ProgrammeNeed::where('enrolment_id', $e->id)->orderBy('needed_on')->get(['id', 'title', 'needed_on', 'note'])]);
    }

    public function storeNeed(Request $r)
    {
        $e = $r->attributes->get('enrolment');
        $d = $r->validate(['title' => 'required|string|max:160', 'needed_on' => 'required|date|after_or_equal:today', 'note' => 'nullable|string|max:1000']);
        abort_if(\App\Models\Programme\ProgrammeNeed::where('enrolment_id', $e->id)->count() >= 100, 422, 'You can keep up to 100 needs on your calendar.');
        $n = \App\Models\Programme\ProgrammeNeed::create(['enrolment_id' => $e->id, 'title' => strip_tags($d['title']), 'needed_on' => $d['needed_on'], 'note' => isset($d['note']) ? strip_tags($d['note']) : null]);
        $this->svc->log($e, 'need_added', 'Need added: ' . $n->title);
        return response()->json(['need' => $n->only(['id', 'title', 'needed_on', 'note'])], 201);
    }

    public function deleteNeed(Request $r)
    {
        $e = $r->attributes->get('enrolment');
        $n = \App\Models\Programme\ProgrammeNeed::where('enrolment_id', $e->id)->findOrFail((int) $r->route('need'));   // by NAME (the route also carries {reference})
        $n->delete();
        $this->svc->log($e, 'need_removed', 'Need removed: ' . $n->title);
        return response()->json(['success' => true]);
    }

    // ── notifications / activity / support / profile ───────────────────────────────────────────────────────────────────────────────────
    public function notifications(Request $r)
    {
        $e = $r->attributes->get('enrolment');
        return response()->json(['notifications' => ProgrammeNotification::where('participant_id', $r->user()->id)->where('enrolment_id', $e->id)->orderByDesc('id')->limit(100)->get()]);
    }

    public function readNotification(Request $r)
    {
        $id = (int) $r->route('id');   // by NAME (see startTask)
        $n = ProgrammeNotification::where('participant_id', $r->user()->id)->where('enrolment_id', $r->attributes->get('enrolment')->id)->findOrFail($id);
        $n->forceFill(['read_at' => now()])->save();
        return response()->json(['success' => true]);
    }

    public function activity(Request $r)
    {
        return response()->json(['activity' => $r->attributes->get('enrolment')->activity()->limit(100)->get(['id', 'action', 'summary', 'created_at'])]);
    }

    public function support(Request $r)
    {
        $e = $r->attributes->get('enrolment');
        return response()->json(['requests' => ProgrammeSupportRequest::where('enrolment_id', $e->id)->orderByDesc('id')->get(['id', 'subject', 'body', 'status', 'reply', 'replied_at', 'created_at']),
            'contact' => $this->svc->setting($e->programme_key)->support_contact]);
    }

    public function createSupport(Request $r)
    {
        $d = $r->validate(['subject' => 'required|string|max:200', 'body' => 'required|string|max:5000']);
        $e = $r->attributes->get('enrolment');
        $s = ProgrammeSupportRequest::create(['enrolment_id' => $e->id, 'subject' => $d['subject'], 'body' => $d['body']]);
        $this->svc->log($e, 'support_request', 'Support request sent');
        return response()->json(['success' => true, 'id' => $s->id], 201);
    }

    public function profile(Request $r)
    {
        $e = $r->attributes->get('enrolment');
        return response()->json(['participant' => $this->participant($r->user()), 'enrolment' => $this->enrolment($e), 'profile' => $e->profile ?? (object) []]);
    }

    /** Only contact details are editable here; the programme, status and application profile are not. */
    public function updateProfile(Request $r)
    {
        $d = $r->validate(['full_name' => 'sometimes|string|max:150', 'phone' => 'sometimes|nullable|string|max:40']);
        if ($r->user()->isInvestorLinked()) unset($d['full_name']);   // the name comes from the investor account and is changed there
        $r->user()->fill($d)->save();
        $this->svc->log($r->attributes->get('enrolment'), 'profile_updated', 'Contact details updated');
        return response()->json(['participant' => $this->participant($r->user()->fresh())]);
    }

    // ── shapes ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    private function participant(ProgrammeParticipant $p): array
    {
        return ['id' => $p->id, 'full_name' => $p->displayName(), 'email' => $p->contactEmail(), 'phone' => $p->phone, 'opened_from' => $p->isInvestorLinked() ? 'investor_portal' : 'applicant_portal'];
    }

    private function enrolment(ProgrammeEnrolment $e): array
    {
        return ['reference' => $e->reference, 'programme_key' => $e->programme_key, 'status' => $e->status, 'submitted_at' => $e->submitted_at, 'decided_at' => $e->decided_at,
            'access' => $e->isApproved() ? 'full' : (in_array($e->status, ['rejected', 'closed']) ? 'none' : 'application_only')];
    }

    private function programme(string $key): array
    {
        $c = ProgrammeCatalog::get($key); $s = $this->svc->setting($key);
        return ['key' => $key, 'title' => $s->title ?: $c['title'], 'label' => $s->programme_label ?: $c['label'], 'flyer' => $c['flyer'], 'overview' => $s->overview,
            'registration_opens_at' => $s->registration_opens_at, 'registration_closes_at' => $s->registration_closes_at, 'features' => $s->features ?? (object) [], 'support_contact' => $s->support_contact,
            'investment' => $this->svc->investment($key)];
    }
}
