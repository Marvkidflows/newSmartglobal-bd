<?php
// LOCATION: app/Http/Controllers/Forms/PublicFormController.php   (NEW — Central Form Management System)
// PUBLIC (no login). Lists published forms and accepts applications. An application is NOT an account: nothing here can create a user.
// An unpublished or switched-off form (or one that is not public) answers 404 as if it did not exist; a form that has CLOSED explains that it closed
// and refuses submissions, so an old direct URL can never accept an application.

namespace App\Http\Controllers\Forms;

use App\Http\Controllers\Controller;
use App\Models\RegistrationForm;
use App\Services\Forms\FormApplicationService;
use App\Services\Forms\FormPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class PublicFormController extends Controller
{
    use ParsesFormRequests;

    public function __construct(private FormApplicationService $apps) {}

    /** A form that takes PUBLIC applications (never a "Ranked SSI investors only" form, whatever its checkboxes say). */
    private function find(string $slug): RegistrationForm
    {
        $form = RegistrationForm::where('slug', $slug)->where('status', 'published')->where('enabled', true)->where('visibility_public', true)->whereNull('suspended_at')
            ->with(['fields', 'flyer', 'banner'])->firstOrFail();
        abort_unless($form->acceptsPublicApplications(), 404);

        return $form;
    }

    /**
     * Published forms the public can SEE: every public form, plus investor-dashboard-only forms (e.g. "ranked investors" programmes) so visitors
     * can read the flyer, benefits and requirements. Those carry apply_via = investor_dashboard and are never submittable here (find() above).
     */
    private function visibleToVisitors()
    {
        return RegistrationForm::where('status', 'published')->where('enabled', true)->whereNull('suspended_at')
            ->where(fn ($q) => $q->where('visibility_public', true)->orWhere('visibility_investor', true));
    }

    public function index(): JsonResponse
    {
        $states = config('forms.list_closed') ? ['open', 'opens_soon', 'closed'] : ['open', 'opens_soon'];
        $rank   = ['open' => 0, 'opens_soon' => 1, 'closed' => 2];

        $forms = $this->visibleToVisitors()->with(['flyer', 'banner'])->get()
            ->filter(fn (RegistrationForm $f) => $f->listedPublicly())
            ->filter(fn (RegistrationForm $f) => in_array($f->availability(), $states, true))
            ->sortBy(fn (RegistrationForm $f) => $rank[$f->availability()] . '-' . str_pad((string) ($f->closes_at?->timestamp ?? 9999999999), 10, '0', STR_PAD_LEFT))
            ->map(fn (RegistrationForm $f) => FormPresenter::publicForm($f, false))
            ->values()->all();

        return response()->json(['data' => $forms]);
    }

    public function show(string $slug): JsonResponse
    {
        $form = $this->visibleToVisitors()->where('slug', $slug)->with(['fields', 'flyer', 'banner'])->firstOrFail();
        abort_unless($form->listedPublicly() || $form->acceptsPublicApplications(), 404);   // hidden from the website and not a public form

        // An investor-dashboard-only form is described publicly but its questions are only served on the Investor Dashboard.
        // Its questions are served only where the public may actually apply; otherwise the page explains how to apply (Investor Dashboard).
        return response()->json(['data' => FormPresenter::publicForm($form, $form->acceptsPublicApplications())]);
    }

    public function submit(Request $request, string $slug): JsonResponse
    {
        $form = $this->find($slug);

        if ($request->filled('website')) {   // honeypot: real people never see or fill this field
            return response()->json($this->fakeReceipt($form), 201);
        }

        // A retry of a submission we already accepted (lost response, double tap) gets the same receipt: never a second application.
        $submissionKey = $this->submissionKey($request);
        if ($dup = $this->apps->existingReceipt($form, $submissionKey)) {
            return response()->json($this->receipt($form, $dup), 200);
        }

        $availability = $form->availability();
        if ($availability === 'closed') {
            return response()->json(['message' => 'This form has closed and is no longer accepting applications.', 'code' => 'closed'], 422);
        }
        if ($availability === 'opens_soon') {
            return response()->json(['message' => 'This form is not open yet.', 'code' => 'not_open'], 422);
        }

        $key = 'form-daily:' . sha1((string) $request->ip());
        if (RateLimiter::tooManyAttempts($key, (int) config('forms.throttle.daily_submissions_per_ip'))) {
            return response()->json(['message' => 'Too many applications from this connection today. Please try again tomorrow.'], 429);
        }

        $result = $this->apps->submit($form, $this->answers($request), $this->uploads($request), 'public', null, $request->ip(), $submissionKey);
        if (empty($result['duplicate'])) {
            RateLimiter::hit($key, 86400);   // counted only for an application that was really saved, so failed uploads / retries never lock an applicant out
        }

        return response()->json($this->receipt($form, $result), empty($result['duplicate']) ? 201 : 200);
    }
}
