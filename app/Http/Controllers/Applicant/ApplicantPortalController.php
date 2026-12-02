<?php
// LOCATION: app/Http/Controllers/Applicant/ApplicantPortalController.php
//
// SSI Applicant Portal — applicant side. All {reference} routes are scoped to the signed-in applicant by the portal.applicant middleware (someone
// else's reference is a 404). Nothing staff-internal is serialised: no staff notes, no officer e-mail, no other applicants.

namespace App\Http\Controllers\Applicant;

use App\Http\Controllers\Controller;
use App\Models\Applicant\{ApplicantAccount, ApplicantApplication, ApplicantChangeRequest, ApplicantDocument, ApplicantNotification};
use App\Services\Applicant\{ApplicantDocumentService, ApplicantService, DocumentRejected, DocumentStorageFailed};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;

class ApplicantPortalController extends Controller
{
    public function __construct(private ApplicantService $svc, private ApplicantDocumentService $docs) {}

    public function login(Request $r)
    {
        $d = $r->validate(['email' => 'required|email', 'password' => 'required|string']);
        $a = ApplicantAccount::where('email', strtolower($d['email']))->first();
        if (!$a || !Hash::check($d['password'], $a->password)) return response()->json(['message' => 'Invalid email or password.'], 401);
        if (!$a->isActive()) return response()->json(['message' => 'This applicant account is not active.'], 403);
        $a->forceFill(['last_login_at' => now()])->save();
        $minutes = max(30, min((int) config('ssi_auth.investor_token_lifetime_minutes', 480) ?: 480, (int) config('ssi_auth.token_ceiling_minutes', 10080) ?: 10080));
        return response()->json(['token' => \App\Support\AuthTokens::issuePortal($a, 'applicant-portal', [ApplicantAccount::TOKEN_ABILITY], now()->addMinutes($minutes)),
            'applicant' => $this->account($a)]);
    }

    public function logout(Request $r) { $r->user()->currentAccessToken()?->delete(); return response()->json(['success' => true]); }

    public function me(Request $r) { return response()->json(['applicant' => $this->account($r->user())]); }

    public function applications(Request $r)
    {
        return response()->json(['applications' => $r->user()->applications()->orderByDesc('id')->get()->map(fn ($a) => $this->summary($a))]);
    }

    public function show(Request $r)
    {
        $a = $r->attributes->get('application');
        return response()->json([
            'application' => $this->summary($a) + ['profile' => $a->profile ?? (object) [], 'editable_sections' => array_values(array_filter(ApplicantService::SECTIONS, fn ($s) => $this->svc->canEditSection($a, $s)))],
            'timeline' => $this->svc->timeline($a),
            'attention' => $a->changeRequests()->where('status', 'open')->get(['id', 'kind', 'fields', 'message', 'created_at']),
            'department' => ['selected' => $a->opportunity, 'placement' => $a->placement_department, 'instructions' => $a->placement_instructions],
            'onboarding' => $this->onboarding($a),
        ]);
    }

    public function updateProfile(Request $r)
    {
        $d = $r->validate(['section' => 'required|in:contact,education,professional', 'values' => 'required|array|max:30', 'values.*' => 'nullable|string|max:1000']);
        $a = $r->attributes->get('application');
        try { $a = $this->svc->updateSection($a, $d['section'], $d['values'], 'applicant'); } catch (InvalidArgumentException $x) { return response()->json(['message' => $x->getMessage()], 403); }
        return response()->json(['profile' => $a->profile]);
    }

    public function history(Request $r)
    {
        // The applicant sees THEIR OWN change history (what changed, when, by whom type) - not staff notes.
        return response()->json(['revisions' => $r->attributes->get('application')->revisions()->get(['id', 'section', 'previous', 'current', 'changed_by_type', 'created_at'])]);
    }

    public function respond(Request $r)
    {
        $changeRequest = (int) $r->route('changeRequest');   // by NAME: the route also carries {reference}, so positional binding would pass the reference here
        $d = $r->validate(['response' => 'required|string|max:5000']);
        $a = $r->attributes->get('application');
        $c = ApplicantChangeRequest::where('application_id', $a->id)->findOrFail($changeRequest);
        try { $c = $this->svc->respond($c, $d['response']); } catch (InvalidArgumentException $x) { return response()->json(['message' => $x->getMessage()], 422); }
        return response()->json(['request' => $c]);
    }

    // ── messages ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function messages(Request $r)
    {
        $a = $r->attributes->get('application');
        $a->messages()->where('sender_type', 'staff')->whereNull('read_at')->update(['read_at' => now()]);
        return response()->json(['messages' => $a->messages()->get(['id', 'sender_type', 'subject', 'body', 'created_at'])]);
    }

    public function sendMessage(Request $r)
    {
        $d = $r->validate(['subject' => 'nullable|string|max:200', 'body' => 'required|string|max:5000']);
        try { $m = $this->svc->message($r->attributes->get('application'), 'applicant', null, $d['body'], $d['subject'] ?? null); } catch (InvalidArgumentException $x) { return response()->json(['message' => $x->getMessage()], 422); }
        return response()->json(['message' => $m], 201);
    }

    // ── documents ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function documents(Request $r)
    {
        $a = $r->attributes->get('application');
        return response()->json(['documents' => $a->documents()->get(['id', 'kind', 'original_name', 'size', 'review_status', 'is_current', 'created_at']),
            'open_requests' => $a->changeRequests()->where('kind', 'document')->where('status', 'open')->get(['id', 'fields', 'message', 'created_at'])]);
    }

    public function upload(Request $r)
    {
        // Type / size / content are enforced by ApplicantDocumentService::inspect (whitelist + size limit + content sniffing); this only bounds the request shape.
        $d = $r->validate(['file' => 'required|file', 'kind' => 'required|in:cv,supporting', 'request_id' => 'required|integer', 'replaces_id' => 'nullable|integer']);
        $a = $r->attributes->get('application');
        $req = ApplicantChangeRequest::where('application_id', $a->id)->find($d['request_id']);
        $replaces = !empty($d['replaces_id']) ? ApplicantDocument::where('application_id', $a->id)->find($d['replaces_id']) : null;
        try { $doc = $this->svc->storeDocument($a, $r->file('file'), $d['kind'], $req, $replaces); }
        catch (DocumentRejected $x) { return response()->json(['message' => $x->getMessage()], 422); }
        catch (DocumentStorageFailed $x) { return response()->json(['message' => $x->getMessage(), 'retryable' => true], 503); }
        catch (InvalidArgumentException $x) { return response()->json(['message' => $x->getMessage()], 403); }
        return response()->json(['document' => $doc->only(['id', 'kind', 'original_name', 'size', 'review_status'])], 201);
    }

    /** Streams verified bytes after an ownership check (the document must belong to THIS applicant's application). There is no URL. */
    public function download(Request $r)
    {
        $document = (int) $r->route('document');   // by NAME (see respond)
        $doc = ApplicantDocument::where('application_id', $r->attributes->get('application')->id)->findOrFail($document);
        try { return $this->docs->stream($this->docs->read($doc)); }
        catch (DocumentStorageFailed $x) { return response()->json(['message' => $x->getMessage()], 503); }
    }

    // ── notifications ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    public function notifications(Request $r)
    {
        return response()->json(['notifications' => ApplicantNotification::where('account_id', $r->user()->id)->orderByDesc('id')->limit(100)->get()]);
    }

    public function readNotification(Request $r, int $id)
    {
        ApplicantNotification::where('account_id', $r->user()->id)->findOrFail($id)->forceFill(['read_at' => now()])->save();
        return response()->json(['success' => true]);
    }

    // ── shapes ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    private function account(ApplicantAccount $a): array { return ['id' => $a->id, 'full_name' => $a->full_name, 'email' => $a->email, 'phone' => $a->phone]; }

    private function summary(ApplicantApplication $a): array
    {
        return ['reference' => $a->reference, 'opportunity' => $a->opportunity, 'status' => $a->status, 'submitted_at' => $a->submitted_at,
            'registration_officer' => $a->officer?->name ?? $a->officer?->full_name];   // name only
    }

    /** Four DISTINCT onboarding states, none of which is implied by approval. */
    private function onboarding(ApplicantApplication $a): array
    {
        $stage = $a->onboarding_stage;
        return ['application_approved' => $a->status === 'approved', 'department_placement' => $a->placement_department !== null,
            'staff_onboarding_initiated' => in_array($stage, ['initiated', 'approved', 'account_activated'], true),
            'staff_onboarding_approved' => in_array($stage, ['approved', 'account_activated'], true), 'staff_account_activated' => $stage === 'account_activated'];
    }
}
