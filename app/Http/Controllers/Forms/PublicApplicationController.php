<?php
// LOCATION: app/Http/Controllers/Forms/PublicApplicationController.php   (NEW — Central Form Management System)
// An applicant tracks, answers and downloads their OWN documents with the reference + access code they were given — no investor registration, no login.
// POST (not GET) so the access code never appears in a URL or a server log. A wrong reference and a wrong code are indistinguishable, and failures are
// rate-limited per reference + connection. Responses are built ONLY by FormApplicationService::applicantView (whitelist): internal notes, staff
// identities, assignments, staff-only documents and other applicants' records cannot be reached from here.

namespace App\Http\Controllers\Forms;

use App\Http\Controllers\Controller;
use App\Models\RegistrationFormSubmission;
use App\Services\Forms\FormApplicationService;
use App\Services\Forms\FormFileStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class PublicApplicationController extends Controller
{
    use ParsesFormRequests;

    public function __construct(private FormApplicationService $apps, private FormFileStore $files) {}

    /** @return RegistrationFormSubmission|JsonResponse */
    private function resolve(Request $request)
    {
        $data = $request->validate(['reference' => 'required|string|max:40', 'token' => 'required|string|max:64']);
        $key  = 'form-status:' . sha1(strtoupper($data['reference']) . '|' . $request->ip());

        if (RateLimiter::tooManyAttempts($key, 8)) {
            return response()->json(['message' => 'Too many attempts. Please wait a few minutes and try again.'], 429);
        }

        $s = $this->apps->findForApplicant($data['reference'], $data['token']);
        if (! $s) {
            RateLimiter::hit($key, 900);
            return response()->json(['message' => 'We could not find an application with those details.'], 404);
        }

        RateLimiter::clear($key);
        return $s;
    }

    public function status(Request $request): JsonResponse
    {
        $s = $this->resolve($request);

        return $s instanceof JsonResponse ? $s : response()->json(['data' => $this->apps->applicantView($s)]);
    }

    public function reply(Request $request): JsonResponse
    {
        $s = $this->resolve($request);
        if ($s instanceof JsonResponse) {
            return $s;
        }

        $s = $this->apps->applicantReply($s, (string) $request->input('message', ''), $this->flatFiles($request));

        return response()->json(['data' => $this->apps->applicantView($s), 'message' => 'Thank you. Your response has been sent to the Registration Team.']);
    }

    public function file(Request $request, int $file)
    {
        $s = $this->resolve($request);
        if ($s instanceof JsonResponse) {
            return $s;
        }

        return $this->files->stream($this->apps->applicantFile($s, $file));
    }
}
