<?php
// LOCATION: app/Http/Controllers/Portal/PublicPortalLoginController.php
//
// ONE sign-in page for PUBLIC applicants (Management, 4 Dec 2026): Public Profile / Recruitment applicants (SSI Applicant Portal accounts) and public
// programme applicants (programme participants). POST /api/public-portal/login
//
// Each account type keeps its own table, password and token (nothing is merged or linked). The e-mail and password are checked against EACH
// account type separately; a token is issued only for an account whose OWN password matches. So two accounts are never joined because their
// e-mail addresses match: the person proves each one with its password.
// Never an investor: investor-linked programme participants have no e-mail login, and `users` (investors/staff) are not looked at here.

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Applicant\ApplicantAccount;
use App\Models\Programme\ProgrammeEnrolment;
use App\Models\Programme\ProgrammeParticipant;
use App\Support\AuthTokens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class PublicPortalLoginController extends Controller
{
    public function __invoke(Request $r): JsonResponse
    {
        $d = $r->validate(['email' => 'required|email|max:190', 'password' => 'required|string|max:200']);
        $email = strtolower(trim($d['email']));
        $minutes = max(30, min((int) config('ssi_auth.investor_token_lifetime_minutes', 480) ?: 480, (int) config('ssi_auth.token_ceiling_minutes', 10080) ?: 10080));
        $out = ['applicant_token' => null, 'programme_token' => null, 'applications' => 0, 'programmes' => []];
        $inactive = false;

        $a = ApplicantAccount::where('email', $email)->first();
        if ($a && Hash::check($d['password'], $a->password)) {
            if ($a->isActive()) {
                $a->forceFill(['last_login_at' => now()])->save();
                $out['applicant_token'] = AuthTokens::issuePortal($a, 'applicant-portal', [ApplicantAccount::TOKEN_ABILITY], now()->addMinutes($minutes));
                $out['applications'] = $a->applications()->count();
            } else {
                $inactive = true;
            }
        }

        $p = ProgrammeParticipant::whereNull('investor_user_id')->where('email', $email)->first();
        if ($p && Hash::check($d['password'], $p->password)) {
            if ($p->isActive()) {
                $p->forceFill(['last_login_at' => now()])->save();
                $out['programme_token'] = AuthTokens::issuePortal($p, 'programme-portal', [ProgrammeParticipant::TOKEN_ABILITY], now()->addMinutes($minutes));
                $out['programmes'] = ProgrammeEnrolment::where('participant_id', $p->id)->orderBy('id')->get(['reference', 'programme_key', 'status'])
                    ->map(fn ($e) => ['reference' => $e->reference, 'programme_key' => $e->programme_key, 'status' => $e->status])->values()->all();
            } else {
                $inactive = true;
            }
        }

        if (!$out['applicant_token'] && !$out['programme_token']) {
            return $inactive
                ? response()->json(['message' => 'This account is not active. Contact the SSI Registration Team.'], 403)
                : response()->json(['message' => 'Invalid email or password.'], 401);
        }
        return response()->json($out);
    }
}
