<?php
// LOCATION: app/Http/Controllers/Programme/InvestorProgrammeAccessController.php
//
// Investor Portal -> My Programmes (Management, 4 Dec 2026). For applications submitted while signed in to the Investor Portal:
//   GET  /api/investor-investment/my-programmes                     the investor's OWN programme enrolments (investor-linked participant only)
//   POST /api/investor-investment/my-programmes/{reference}/open   opens that dashboard from the CURRENT investor session — no second password
//
// "open" issues a short-lived programme-participant token for the investor's own investor-linked participant, so every existing programme
// dashboard route (and its server-side ownership check: enrolment.participant_id = token owner) works unchanged. The token never outlives the
// investor session that created it (capped at 2 hours), and opening again replaces the previous one.
// Ownership: an enrolment is found only through programme_participants.investor_user_id = the signed-in investor. Changing the reference in the
// URL to someone else's gives 404. Nothing about the investor account, KYC, wallet or money is read or changed here.

namespace App\Http\Controllers\Programme;

use App\Http\Controllers\Controller;
use App\Models\Programme\ProgrammeEnrolment;
use App\Models\Programme\ProgrammeParticipant;
use App\Models\Programme\ProgrammeTaskAssignment;
use App\Services\Programme\ProgrammeService;
use App\Support\AuthTokens;
use App\Support\Programmes\ProgrammeCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InvestorProgrammeAccessController extends Controller
{
    public const TOKEN_NAME = 'programme-portal-investor';

    public function __construct(private ProgrammeService $svc) {}

    public function index(Request $r): JsonResponse
    {
        $p = ProgrammeParticipant::where('investor_user_id', $r->user()->id)->first();
        if (!$p) return response()->json(['programmes' => []]);

        $rows = ProgrammeEnrolment::where('participant_id', $p->id)->orderBy('id')->get()->map(function (ProgrammeEnrolment $e) {
            $s = $this->svc->setting($e->programme_key);
            $today = $e->isApproved()
                ? ProgrammeTaskAssignment::where('enrolment_id', $e->id)->whereIn('status', ['assigned', 'in_progress', 'returned'])
                    ->whereHas('task', fn ($q) => $q->where('status', 'published')->whereDate('due_at', now()->toDateString()))->count()
                : 0;
            return ['reference' => $e->reference, 'programme_key' => $e->programme_key, 'title' => $s->title ?: (ProgrammeCatalog::get($e->programme_key)['title'] ?? $e->programme_key),
                'flyer' => ProgrammeCatalog::get($e->programme_key)['flyer'] ?? null, 'status' => $e->status, 'application_reference' => $e->external_application_ref,
                'can_open' => $e->isApproved(), 'open_tasks_today' => $today];
        })->values();

        return response()->json(['programmes' => $rows]);
    }

    public function open(Request $r, string $reference): JsonResponse
    {
        $user = $r->user();
        $p = ProgrammeParticipant::where('investor_user_id', $user->id)->first();
        $e = $p ? ProgrammeEnrolment::where('participant_id', $p->id)->where('reference', $reference)->first() : null;
        if (!$e) return response()->json(['message' => 'Programme not found.'], 404);   // someone else's reference looks exactly like a missing one
        if (!$e->isApproved()) return response()->json(['message' => 'Your programme dashboard opens once your application is approved.', 'code' => 'enrolment_not_approved'], 403);
        if (!$p->isActive()) return response()->json(['message' => 'This programme access is not active. Contact the SSI Registration Team.'], 403);

        $p->tokens()->where('name', self::TOKEN_NAME)->delete();   // one live dashboard session per investor
        $current = $user->currentAccessToken();
        $investorExpiry = $current instanceof \Laravel\Sanctum\PersonalAccessToken ? $current->expires_at : null;
        $expires = now()->addHours(2);
        if ($investorExpiry && $investorExpiry->lt($expires)) $expires = $investorExpiry;
        $token = AuthTokens::issuePortal($p, self::TOKEN_NAME, [ProgrammeParticipant::TOKEN_ABILITY], $expires);
        $this->svc->log($e, 'opened_from_investor_portal', 'Dashboard opened from the Investor Portal', 'participant');

        return response()->json(['token' => $token, 'reference' => $e->reference, 'programme_key' => $e->programme_key, 'expires_at' => $expires->toIso8601String()]);
    }

    /** Investor signs out of the programme dashboard (or the Investor Portal): end the dashboard session. */
    public function close(Request $r): JsonResponse
    {
        $p = ProgrammeParticipant::where('investor_user_id', $r->user()->id)->first();
        $p?->tokens()->where('name', self::TOKEN_NAME)->delete();
        return response()->json(['success' => true]);
    }
}
