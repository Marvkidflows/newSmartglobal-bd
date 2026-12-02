<?php
// LOCATION: app/Http/Controllers/Portal/PortalInvitationController.php
// Public, rate-limited: a person invited by Management sets their portal password with the one-time token from their e-mail.
//   POST /api/programme-portal/activate   (programme participants)
//   POST /api/applicant-portal/activate   (SSI Applicant Portal)
// The answer never says whether an e-mail address exists. After this the person signs in through the portal's normal login.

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

        return response()->json(['success' => true, 'message' => 'Your password is set. You can now sign in.', 'email' => $account->email]);
    }
}
