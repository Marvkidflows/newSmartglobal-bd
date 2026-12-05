<?php
// LOCATION: app/Http/Controllers/Portal/PortalInvitationController.php
// Public, rate-limited: a person invited by Management sets their portal password with the one-time token from their e-mail.
//   POST /api/programme-portal/activate   (programme participants)
//   POST /api/applicant-portal/activate   (SSI Applicant Portal)
// The answer never says whether an e-mail address exists. On success the person is signed in to that portal (token returned once).

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Services\Registration\PortalInvitationService;
use App\Support\PasswordPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PortalInvitationController extends Controller
{
    public function __construct(private PortalInvitationService $invitations) {}

    public function programme(Request $request): JsonResponse { return $this->accept($request, 'programme'); }
    public function applicant(Request $request): JsonResponse { return $this->accept($request, 'applicant'); }

    private function accept(Request $request, string $portal): JsonResponse
    {
        $d = $request->validate(['token' => 'required|string|size:48', 'password' => array_merge(['required', 'confirmed'], PasswordPolicy::rules())]);
        $account = $this->invitations->accept($portal, $d['token'], $d['password']);

        // The person has just proved they hold the one-time link and chose a password: sign them in, so the confirmation page can offer
        // "Go to My … Dashboard" directly (Management, 4 Dec 2026). Same token type, ability and lifetime as the portal's normal login.
        $minutes = max(30, min((int) config('ssi_auth.investor_token_lifetime_minutes', 480) ?: 480, (int) config('ssi_auth.token_ceiling_minutes', 10080) ?: 10080));
        $token = $account->isActive()
            ? \App\Support\AuthTokens::issuePortal($account, $portal === 'programme' ? 'programme-portal' : 'applicant-portal',
                [$portal === 'programme' ? \App\Models\Programme\ProgrammeParticipant::TOKEN_ABILITY : \App\Models\Applicant\ApplicantAccount::TOKEN_ABILITY], now()->addMinutes($minutes))
            : null;

        return response()->json(['success' => true, 'message' => 'Your password is set. Your account is ready.', 'email' => $account->email, 'token' => $token, 'portal' => $portal]);
    }
}
