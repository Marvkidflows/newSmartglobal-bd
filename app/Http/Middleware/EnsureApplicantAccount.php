<?php
// LOCATION: app/Http/Middleware/EnsureApplicantAccount.php  (alias: portal.applicant)

namespace App\Http\Middleware;

use App\Models\Applicant\ApplicantAccount;
use App\Models\Applicant\ApplicantApplication;
use Closure;
use Illuminate\Http\Request;

class EnsureApplicantAccount
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (!$user instanceof ApplicantAccount || !$user->tokenCan(ApplicantAccount::TOKEN_ABILITY)) {
            return response()->json(['success' => false, 'message' => 'Applicant access required.'], 403);
        }
        if (!$user->isActive()) {
            return response()->json(['success' => false, 'message' => 'This applicant account is not active.'], 403);
        }
        // Route-bound applications are always scoped to the signed-in applicant: someone else's reference is a 404.
        if ($ref = $request->route('reference')) {
            $app = ApplicantApplication::where('reference', (string) $ref)->where('account_id', $user->getKey())->first();
            if (!$app) return response()->json(['success' => false, 'message' => 'Application not found.'], 404);
            $request->attributes->set('application', $app);
        }
        return $next($request);
    }
}
