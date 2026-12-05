<?php
// LOCATION: app/Http/Middleware/EnsureProgrammeParticipant.php  (alias: portal.participant)
//
// Admits ONLY an active ProgrammeParticipant holding a token with the programme-participant ability. Investor, staff and applicant tokens are refused.

namespace App\Http\Middleware;

use App\Models\Programme\ProgrammeParticipant;
use Closure;
use Illuminate\Http\Request;

class EnsureProgrammeParticipant
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (!$user instanceof ProgrammeParticipant || !$user->tokenCan(ProgrammeParticipant::TOKEN_ABILITY)) {
            return response()->json(['success' => false, 'message' => 'Programme participant access required.'], 403);
        }
        if (!$user->isActive()) {
            return response()->json(['success' => false, 'message' => 'This participant account is not active.'], 403);
        }
        // Investor-linked (opened from the Investor Portal): the investor account itself must still be an active investor.
        if ($user->isInvestorLinked()) {
            $investor = $user->investor;
            if (!$investor || $investor->role !== 'investor' || ($investor->status ?? 'active') !== 'active') {
                return response()->json(['success' => false, 'message' => 'Open your programme from your SSI Investor Portal.'], 401);
            }
        }
        return $next($request);
    }
}
