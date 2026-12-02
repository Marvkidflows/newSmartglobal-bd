<?php
// LOCATION: app/Http/Controllers/Forms/StaffApplicationDecisionController.php
// Registration Team recommendation + corrections, and the Management-only "approve & enrol" / "grant Applicant Portal access" actions.
// All rules live in the services; this controller only validates input shape.

namespace App\Http\Controllers\Forms;

use App\Http\Controllers\Controller;
use App\Models\RegistrationFormSubmission;
use App\Services\Forms\ApplicationCorrectionService;
use App\Services\Forms\FormApplicationService;
use App\Services\Registration\RegistrationApprovalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StaffApplicationDecisionController extends Controller
{
    public function __construct(private FormApplicationService $apps, private RegistrationApprovalService $approvals, private ApplicationCorrectionService $corrections) {}

    // POST /api/registration/form-applications/{id}/recommend   (Registration Team)
    public function recommend(Request $request, RegistrationFormSubmission $application): JsonResponse
    {
        $d = $request->validate(['recommendation' => 'required|string|in:approve,reject,further_review', 'note' => 'nullable|string|max:4000']);
        $s = $this->approvals->recommend($application, $request->user(), $d['recommendation'], $d['note'] ?? null);

        return response()->json(['data' => $this->apps->staffView($s, $request->user())]);
    }

    // PATCH /api/registration/form-applications/{id}/answers   (Registration Team; reason required; original preserved)
    public function correct(Request $request, RegistrationFormSubmission $application): JsonResponse
    {
        $d = $request->validate(['answers' => 'required|array|min:1|max:60', 'reason' => 'required|string|max:2000']);
        $s = $this->corrections->correct($application, $request->user(), $d['answers'], $d['reason']);

        return response()->json(['data' => $this->apps->staffView($s, $request->user())]);
    }

    // POST /api/registration/form-applications/{id}/enrol   (Management only)
    public function enrol(Request $request, RegistrationFormSubmission $application): JsonResponse
    {
        $d = $request->validate(['programme_key' => 'nullable|string|max:40', 'note' => 'nullable|string|max:4000']);
        $r = $this->approvals->approveAndEnrol($application, $request->user(), $d['programme_key'] ?? null, $d['note'] ?? null);

        return response()->json([
            'message' => $r['duplicate'] ? 'This application is already enrolled; nothing new was created.' : 'Approved and enrolled.',
            'duplicate' => $r['duplicate'], 'enrolment_reference' => $r['enrolment_reference'], 'invitation' => $r['invitation'], 'email_delivered' => $r['email_delivered'],
            'data' => $this->apps->staffView($application->fresh(), $request->user()),
        ], $r['duplicate'] ? 200 : 201);
    }

    // POST /api/registration/form-applications/{id}/portal-access   (Management only)
    public function grantPortal(Request $request, RegistrationFormSubmission $application): JsonResponse
    {
        $d = $request->validate(['opportunity' => 'nullable|string|max:160', 'note' => 'nullable|string|max:4000']);
        $r = $this->approvals->grantApplicantPortal($application, $request->user(), $d['opportunity'] ?? null, $d['note'] ?? null);

        return response()->json([
            'message' => $r['duplicate'] ? 'Applicant Portal access already exists; nothing new was created.' : 'Approved and Applicant Portal access granted.',
            'duplicate' => $r['duplicate'], 'application_reference' => $r['application_reference'], 'invitation' => $r['invitation'], 'email_delivered' => $r['email_delivered'],
            'data' => $this->apps->staffView($application->fresh(), $request->user()),
        ], $r['duplicate'] ? 200 : 201);
    }
}
