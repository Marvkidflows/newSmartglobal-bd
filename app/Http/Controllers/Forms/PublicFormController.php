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

    private function find(string $slug): RegistrationForm
    {
        return RegistrationForm::where('slug', $slug)->where('status', 'published')->where('enabled', true)->where('visibility_public', true)
            ->with(['fields', 'flyer', 'banner'])->firstOrFail();
    }

    public function index(): JsonResponse
    {
        $states = config('forms.list_closed') ? ['open', 'opens_soon', 'closed'] : ['open', 'opens_soon'];
        $rank   = ['open' => 0, 'opens_soon' => 1, 'closed' => 2];

        $forms = RegistrationForm::where('status', 'published')->where('enabled', true)->where('visibility_public', true)->with(['flyer', 'banner'])->get()
            ->filter(fn (RegistrationForm $f) => in_array($f->availability(), $states, true))
            ->sortBy(fn (RegistrationForm $f) => $rank[$f->availability()] . '-' . str_pad((string) ($f->closes_at?->timestamp ?? 9999999999), 10, '0', STR_PAD_LEFT))
            ->map(fn (RegistrationForm $f) => FormPresenter::publicForm($f, false))
            ->values()->all();

        return response()->json(['data' => $forms]);
    }

    public function show(string $slug): JsonResponse
    {
        return response()->json(['data' => FormPresenter::publicForm($this->find($slug))]);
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
