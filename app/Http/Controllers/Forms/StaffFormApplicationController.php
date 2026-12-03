<?php
// LOCATION: app/Http/Controllers/Forms/StaffFormApplicationController.php   (NEW — Central Form Management System)
// Registration Team workspace: public / programme APPLICATIONS (never investor registration applications — those stay under /registration/applications).
// Scope and permissions are enforced in FormApplicationService: a member sees the unassigned pool and their own; leads and Management see all.

namespace App\Http\Controllers\Forms;

use App\Http\Controllers\Controller;
use App\Models\RegistrationForm;
use App\Models\RegistrationFormSubmission;
use App\Models\User;
use App\Services\Forms\FormApplicationService;
use App\Services\Forms\ApplicationExporter;
use App\Services\Forms\FormFileStore;
use App\Services\Forms\FormPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StaffFormApplicationController extends Controller
{
    public function __construct(private FormApplicationService $apps, private FormFileStore $files) {}

    public function meta(Request $request): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_applications');

        return response()->json([
            'forms' => RegistrationForm::orderBy('title')->get(['id', 'title', 'category', 'programme_name'])->all(),
            'categories' => config('forms.categories'),
            'statuses' => collect(FormApplicationService::STATUS_LABELS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()->all(),
            'departments' => RegistrationFormSubmission::query()->whereNotNull('department')->distinct()->orderBy('department')->pluck('department')->all(),
            'officers' => User::whereIn('role', ['registration_member', 'registration_lead', 'admin'])->where('status', 'active')->orderBy('name')->get(['id', 'name', 'role'])->all(),
            'permissions' => FormPermissions::summary($request->user()),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $page = $this->apps->listQuery($request->user(), $request->query())->with('assignee')->paginate(25)->withQueryString();

        return response()->json([
            'data' => collect($page->items())->map(fn ($s) => $this->apps->rowFor($s))->values()->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function export(Request $request, ApplicationExporter $exporter)
    {
        return $exporter->download($request->user(), $request->query());
    }

    public function show(Request $request, RegistrationFormSubmission $application): JsonResponse
    {
        $this->apps->authorizeAccess($application, $request->user());

        return response()->json(['data' => $this->apps->staffView($application, $request->user())]);
    }

    public function status(Request $request, RegistrationFormSubmission $application): JsonResponse
    {
        $request->validate(['status' => 'required|string|max:24', 'reason' => 'nullable|string|max:4000', 'public_note' => 'nullable|string|max:4000']);
        $s = $this->apps->changeStatus($application, $request->user(), (string) $request->input('status'), $request->input('reason'), $request->input('public_note'));

        return response()->json(['data' => $this->apps->staffView($s, $request->user())]);
    }

    public function requestInfo(Request $request, RegistrationFormSubmission $application): JsonResponse
    {
        $request->validate(['message' => 'required|string|max:4000']);
        $s = $this->apps->requestInformation($application, $request->user(), (string) $request->input('message'));

        return response()->json(['data' => $this->apps->staffView($s, $request->user())]);
    }

    public function verifyInvestor(Request $request, RegistrationFormSubmission $application): JsonResponse
    {
        $request->validate(['decision' => 'required|string|in:verified,not_verified', 'user_id' => 'nullable|integer', 'note' => 'nullable|string|max:2000']);
        $this->apps->verifyInvestor($application, $request->user(), (string) $request->input('decision'), $request->integer('user_id') ?: null, $request->input('note'));

        return response()->json(['data' => $this->apps->staffView($application->fresh(), $request->user())]);
    }

    public function note(Request $request, RegistrationFormSubmission $application): JsonResponse
    {
        $request->validate(['note' => 'required|string|max:4000']);
        $this->apps->addNote($application, $request->user(), (string) $request->input('note'));

        return response()->json(['data' => $this->apps->staffView($application->fresh(), $request->user())], 201);
    }

    public function assign(Request $request, RegistrationFormSubmission $application): JsonResponse
    {
        $request->validate(['assigned_to' => 'nullable|integer', 'department' => 'nullable|string|max:160']);
        $s = $this->apps->assign($application, $request->user(), $request->input('assigned_to') !== null ? (int) $request->input('assigned_to') : null,
            $request->input('department'), $request->has('department'));

        return response()->json(['data' => $this->apps->staffView($s, $request->user())]);
    }

    public function attachFile(Request $request, RegistrationFormSubmission $application): JsonResponse
    {
        $request->validate(['file' => 'required|file']);
        $this->apps->attachStaffFile($application, $request->user(), $request->file('file'));

        return response()->json(['data' => $this->apps->staffView($application->fresh(), $request->user())], 201);
    }

    public function file(Request $request, RegistrationFormSubmission $application, int $file)
    {
        return $this->files->stream($this->apps->staffFile($application, $request->user(), $file));
    }
}
