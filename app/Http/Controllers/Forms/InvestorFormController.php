<?php
// LOCATION: app/Http/Controllers/Forms/InvestorFormController.php   (NEW — Central Form Management System)
// Forms whose visibility includes the INVESTOR DASHBOARD. An existing, signed-in investor may apply; the application is still just an application record
// (it is linked to the investor's user id for convenience and changes nothing about the investor: no status, KYC, balance or ledger). Public
// applications are never linked to investors by email or otherwise. Own applications only.

namespace App\Http\Controllers\Forms;

use App\Http\Controllers\Controller;
use App\Models\RegistrationForm;
use App\Models\RegistrationFormSubmission;
use App\Services\Forms\FormApplicationService;
use App\Services\Forms\FormFileStore;
use App\Services\Forms\FormPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InvestorFormController extends Controller
{
    use ParsesFormRequests;

    public function __construct(private FormApplicationService $apps, private FormFileStore $files) {}

    private function find(string $slug): RegistrationForm
    {
        return RegistrationForm::where('slug', $slug)->where('status', 'published')->where('enabled', true)->where('visibility_investor', true)
            ->with(['fields', 'flyer', 'banner'])->firstOrFail();
    }

    private function own(Request $request, string $reference): RegistrationFormSubmission
    {
        return RegistrationFormSubmission::where('reference', strtoupper($reference))->where('user_id', $request->user()->id)->where('channel', 'investor')->firstOrFail();
    }

    /** Active investor account + approved KYC, plus the rank rule for "ranked investors only" — see RegistrationForm::investorEligibility(). */
    private function eligibility(RegistrationForm $form, $user): array
    {
        return $form->investorEligibility($user);
    }

    public function index(Request $request): JsonResponse
    {
        $states = config('forms.list_closed') ? ['open', 'opens_soon', 'closed'] : ['open', 'opens_soon'];

        $forms = RegistrationForm::where('status', 'published')->where('enabled', true)->where('visibility_investor', true)->with(['flyer', 'banner'])->get()
            ->filter(fn (RegistrationForm $f) => in_array($f->availability(), $states, true))
            ->map(fn (RegistrationForm $f) => FormPresenter::publicForm($f, false) + $this->eligibility($f, $request->user()))->values()->all();

        return response()->json(['data' => $forms]);
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $form = $this->find($slug);
        return response()->json(['data' => FormPresenter::publicForm($form) + $this->eligibility($form, $request->user())]);
    }

    public function submit(Request $request, string $slug): JsonResponse
    {
        $form = $this->find($slug);

        $elig = $this->eligibility($form, $request->user());
        if (! $elig['investor_eligible']) { return response()->json(['message' => $elig['ineligible_reason'], 'code' => $elig['ineligible_code'] ?? 'not_eligible'], 403); }

        $availability = $form->availability();
        if ($availability === 'closed')     { return response()->json(['message' => 'This form has closed and is no longer accepting applications.', 'code' => 'closed'], 422); }
        if ($availability === 'opens_soon') { return response()->json(['message' => 'This form is not open yet.', 'code' => 'not_open'], 422); }

        $result = $this->apps->submit($form, $this->answers($request), $this->uploads($request), 'investor', $request->user(), $request->ip());

        return response()->json($this->receipt($form, $result), 201);
    }

    public function mine(Request $request): JsonResponse
    {
        $user = $request->user();
        $subs = RegistrationFormSubmission::where('user_id', $user->id)->where('channel', 'investor')->orderByDesc('submitted_at')->limit(100)->get();
        // The programme dashboard for an approved application, ONLY when the enrolment belongs to this investor's own investor-linked participant.
        $mine = \App\Models\Programme\ProgrammeEnrolment::whereHas('participant', fn ($q) => $q->where('investor_user_id', $user->id))
            ->whereIn('external_application_ref', $subs->pluck('reference'))->get()->keyBy('external_application_ref');
        $rows = $subs->map(fn ($s) => ['reference' => $s->reference, 'form_title' => $s->form_title, 'status' => $s->status, 'status_label' => FormApplicationService::STATUS_LABELS[$s->status] ?? $s->status, 'submitted_at' => optional($s->submitted_at)->toIso8601String(),
                'programme_reference' => $mine->get($s->reference)?->reference,
                'can_open_programme' => (bool) $mine->get($s->reference)?->isApproved()])
            ->values()->all();

        return response()->json(['data' => $rows]);
    }

    public function application(Request $request, string $reference): JsonResponse
    {
        return response()->json(['data' => $this->apps->applicantView($this->own($request, $reference))]);
    }

    public function reply(Request $request, string $reference): JsonResponse
    {
        $s = $this->apps->applicantReply($this->own($request, $reference), (string) $request->input('message', ''), $this->flatFiles($request));

        return response()->json(['data' => $this->apps->applicantView($s), 'message' => 'Thank you. Your response has been sent to the Registration Team.']);
    }

    public function file(Request $request, string $reference, int $file)
    {
        return $this->files->stream($this->apps->applicantFile($this->own($request, $reference), $file));
    }
}
