<?php
// LOCATION: app/Http/Middleware/EnsureProgrammeEnrolmentAccess.php  (alias: programme.enrolment)
//
// Resolves {reference} to an enrolment that BELONGS TO THE SIGNED-IN PARTICIPANT (a reference belonging to someone else is a 404, indistinguishable from
// "does not exist"). The programme is read from the stored record, never from the URL. With the "approved" parameter the enrolment must also be approved:
//   pending / under review / pending information -> 403 enrolment_not_approved (application-status view only)
//   rejected / closed                              -> 403 enrolment_closed

namespace App\Http\Middleware;

use App\Models\Programme\ProgrammeEnrolment;
use Closure;
use Illuminate\Http\Request;

class EnsureProgrammeEnrolmentAccess
{
    public function handle(Request $request, Closure $next, string $level = 'owner')
    {
        $enrolment = ProgrammeEnrolment::where('reference', (string) $request->route('reference'))
            ->where('participant_id', $request->user()->getKey())->first();
        if (!$enrolment) {
            return response()->json(['success' => false, 'message' => 'Application not found.'], 404);
        }
        if ($level === 'approved' && !$enrolment->isApproved()) {
            $closed = in_array($enrolment->status, ['rejected', 'closed'], true);
            return response()->json([
                'success' => false,
                'code'    => $closed ? 'enrolment_closed' : 'enrolment_not_approved',
                'status'  => $enrolment->status,
                'message' => $closed ? 'This application is no longer open.' : 'Full programme access starts once your application is approved.',
            ], 403);
        }
        $request->attributes->set('enrolment', $enrolment);
        return $next($request);
    }
}
