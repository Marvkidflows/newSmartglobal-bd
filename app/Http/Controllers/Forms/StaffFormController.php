<?php
// LOCATION: app/Http/Controllers/Forms/StaffFormController.php   (NEW — Central Form Management System)
// Registration Team workspace: form definitions. Mounted under /api/registration (middleware `registration.team`: registration_member, registration_lead,
// admin only). Every action is ALSO authorised per ability in the service layer (FormPermissions) — hiding a button in React is never the control.

namespace App\Http\Controllers\Forms;

use App\Http\Controllers\Controller;
use App\Models\RegistrationForm;
use App\Services\Forms\FormDefinitionService;
use App\Services\Forms\FormPermissions;
use App\Services\Forms\FormPresenter;
use App\Services\Forms\FormRuntime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StaffFormController extends Controller
{
    public function __construct(private FormDefinitionService $forms) {}

    private function detail(Request $request, RegistrationForm $form): array
    {
        return FormPresenter::staffForm($form, [
            'readiness' => $this->forms->readiness($form),
            'team_review' => $this->forms->teamReviewSummary($form),
            'public_path' => '/apply/' . $form->slug,
            'permissions' => FormPermissions::summary($request->user()),
            'application_counts' => $form->submissions()->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status')->all(),
        ]);
    }

    public function meta(Request $request): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_forms');

        return response()->json([
            'categories' => config('forms.categories'), 'form_statuses' => config('forms.form_statuses'), 'field_types' => config('forms.field_types'),
            'operators' => FormRuntime::OPERATORS, 'file_types' => array_keys((array) config('forms.files.types')),
            'limits' => config('forms.limits') + ['file_max_kb' => app(\App\Services\Forms\FormFileStore::class)->effectiveMaxKb(), 'max_files_per_field' => config('forms.files.max_files_per_field')],
            'permissions' => FormPermissions::summary($request->user()),
            'timezones' => \DateTimeZone::listIdentifiers(), 'default_timezone' => config('forms.default_timezone'),
            // Per-form requirements vocabulary + who can receive automatic assignments.
            'configuration' => [
                'text_keys' => config('forms.configuration.text_keys'), 'assignment_rules' => config('forms.configuration.assignment_rules'),
                'defaults' => config('forms.configuration.defaults'), 'max_scoring_criteria' => config('forms.configuration.max_scoring_criteria'),
            ],
            'assignable_staff' => \App\Models\User::whereIn('role', ['registration_member', 'registration_lead', 'admin'])->where('status', 'active')
                ->orderBy('name')->get(['id', 'name', 'role'])->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'role' => $u->role])->values()->all(),
            'team_review' => ['required_for' => config('forms.team_review.required_for'), 'items' => config('forms.team_review.items')],
            'ranks' => \App\Models\InvestorRank::orderBy('level')->get(['level', 'name'])->map(fn ($r) => ['level' => $r->level, 'name' => $r->name])->values()->all(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_forms');

        $q = RegistrationForm::query()->withCount('submissions')->with('flyer');
        $str = fn (string $k): string => is_string($request->query($k)) ? trim($request->query($k)) : '';   // array / odd input is ignored, never a 500
        if ($str('status') !== '')   { $q->where('status', $str('status')); }
        elseif (! $request->boolean('include_archived')) { $q->where('status', '!=', 'archived'); }   // archived forms are kept, just tucked away
        if ($str('category') !== '') { $q->where('category', $str('category')); }
        if (($t = $str('q')) !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $t) . '%';
            $q->where(fn ($w) => $w->where('title', 'like', $like)->orWhere('programme_name', 'like', $like)->orWhere('slug', 'like', $like));
        }

        $rows = $q->orderByDesc('updated_at')->limit(300)->get()->map(fn (RegistrationForm $f) => [
            'id' => $f->id, 'slug' => $f->slug, 'title' => $f->title, 'category' => $f->category, 'category_label' => config('forms.categories.' . $f->category, $f->category),
            'programme_name' => $f->programme_name, 'status' => $f->status, 'enabled' => $f->enabled, 'availability' => $f->availability(), 'version' => $f->version,
            'visibility_public' => $f->visibility_public, 'visibility_investor' => $f->visibility_investor,
            'opens_at' => optional($f->opens_at)->toIso8601String(), 'closes_at' => optional($f->closes_at)->toIso8601String(), 'timezone' => $f->timezone, 'archived_at' => optional($f->archived_at)->toIso8601String(),
            'applications_count' => $f->submissions_count, 'flyer_url' => $f->flyer?->url(), 'updated_at' => optional($f->updated_at)->toIso8601String(),
            'suspended' => $f->suspended_at !== null,
        ])->values()->all();

        return response()->json(['data' => $rows, 'permissions' => FormPermissions::summary($request->user())]);
    }

    public function show(Request $request, RegistrationForm $form): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_forms');

        return response()->json(['data' => $this->detail($request, $form)]);
    }

    public function store(Request $request): JsonResponse
    {
        $form = $this->forms->create($request->user(), $request->all());

        return response()->json(['data' => $this->detail($request, $form)], 201);
    }

    public function update(Request $request, RegistrationForm $form): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_forms');
        $form = $this->forms->updateSettings($form, $request->user(), $request->all());

        return response()->json(['data' => $this->detail($request, $form)]);
    }

    public function fields(Request $request, RegistrationForm $form): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_forms');
        $request->validate(['fields' => 'present|array']);
        $form = $this->forms->replaceFields($form, $request->user(), (array) $request->input('fields'));

        return response()->json(['data' => $this->detail($request, $form)]);
    }

    public function duplicate(Request $request, RegistrationForm $form): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_forms');

        return response()->json(['data' => $this->detail($request, $this->forms->duplicate($form, $request->user()))], 201);
    }

    public function archive(Request $request, RegistrationForm $form): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_forms');

        return response()->json(['data' => $this->detail($request, $this->forms->archive($form, $request->user(), (string) $request->input('reason', '')))]);
    }

    public function restore(Request $request, RegistrationForm $form): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_forms');

        return response()->json(['data' => $this->detail($request, $this->forms->restore($form, $request->user(), $request->input('reason')))]);
    }

    /** Storage health for the workspace banner. Cached 5 minutes; a Lead/Management can force a live round trip with ?refresh=1. */
    public function storageHealth(Request $request): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_forms');
        $refresh = $request->boolean('refresh') && FormPermissions::can($request->user(), 'archive_forms');
        if ($refresh) {
            \Illuminate\Support\Facades\Cache::forget('forms.storage_health');
        }
        $report = \Illuminate\Support\Facades\Cache::remember('forms.storage_health', 300, fn () => \App\Services\Forms\StorageHealth::report(true, true, ! app()->environment('production')));

        return response()->json(['data' => $report]);
    }

    public function submitForApproval(Request $request, RegistrationForm $form): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_forms');

        $request->validate(['review' => 'nullable|array', 'review.confirmations' => 'nullable|array', 'review.notes' => 'nullable|string|max:2000']);

        return response()->json(['data' => $this->detail($request, $this->forms->submitForApproval($form, $request->user(), $request->input('review')))]);
    }

    public function publish(Request $request, RegistrationForm $form): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_forms');

        $request->validate(['note' => 'nullable|string|max:1000', 'review' => 'nullable|array', 'review.confirmations' => 'nullable|array', 'review.notes' => 'nullable|string|max:2000']);

        return response()->json(['data' => $this->detail($request, $this->forms->publish($form, $request->user(), $request->input('note'), $request->input('review')))]);
    }

    /** Management override: suspend (offline + locked) / lift. */
    public function suspend(Request $request, RegistrationForm $form): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_forms');

        return response()->json(['data' => $this->detail($request, $this->forms->suspend($form, $request->user(), (string) $request->input('reason', '')))]);
    }

    public function liftSuspension(Request $request, RegistrationForm $form): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_forms');

        return response()->json(['data' => $this->detail($request, $this->forms->liftSuspension($form, $request->user(), $request->input('reason')))]);
    }

    public function reject(Request $request, RegistrationForm $form): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_forms');

        return response()->json(['data' => $this->detail($request, $this->forms->rejectPublication($form, $request->user(), (string) $request->input('reason', '')))]);
    }

    public function returnToDraft(Request $request, RegistrationForm $form): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_forms');

        return response()->json(['data' => $this->detail($request, $this->forms->returnToDraft($form, $request->user()))]);
    }

    public function unpublish(Request $request, RegistrationForm $form): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_forms');

        return response()->json(['data' => $this->detail($request, $this->forms->unpublish($form, $request->user(), (string) $request->input('reason', '')))]);
    }

    public function enabled(Request $request, RegistrationForm $form): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_forms');
        $request->validate(['enabled' => 'required|boolean']);

        return response()->json(['data' => $this->detail($request, $this->forms->setEnabled($form, $request->user(), $request->boolean('enabled'), $request->input('reason')))]);
    }

    /** What the public form will look like, available to staff in ANY status (including draft). */
    public function preview(Request $request, RegistrationForm $form): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_forms');

        return response()->json(['data' => FormPresenter::publicForm($form->load(['fields', 'flyer', 'banner'])), 'preview' => true]);
    }

    public function events(Request $request, RegistrationForm $form): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_forms');

        return response()->json(['data' => $form->events()->get()->map(fn ($e) => [
            'id' => $e->id, 'type' => $e->type, 'actor_name' => $e->actor_name, 'actor_role' => $e->actor_role, 'reason' => $e->reason, 'meta' => $e->meta,
            'at' => optional($e->created_at)->toIso8601String(),
        ])->values()->all()]);
    }

    public function versions(Request $request, RegistrationForm $form): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_forms');

        return response()->json(['data' => $form->versions()->get()->map(fn ($v) => [
            'version' => $v->version, 'published_at' => optional($v->published_at)->toIso8601String(), 'field_count' => count($v->snapshot['fields'] ?? []),
        ])->values()->all()]);
    }
}
