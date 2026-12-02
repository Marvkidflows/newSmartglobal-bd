<?php
// LOCATION: app/Http/Controllers/Admin/AdminRegistrationTeamController.php
//
// Management (the existing `admin` role — no new role) manages Registration Team staff from the website:
//   GET    /api/admin/registration-team                      officers, status, workload (open applications), last login
//   POST   /api/admin/registration-team                      create + invite an officer (password set through the existing reset-link flow)
//   PATCH  /api/admin/registration-team/{user}/role          registration_member <-> registration_lead
//   POST   /api/admin/registration-team/{user}/status        active | suspended | deactivated   (reason required)
//   POST   /api/admin/registration-team/{user}/reassign      move this officer's open applications to another active officer (or back to the pool)
//   GET    /api/admin/registration-team/{user}/activity      assigned applications + the officer's recent actions
//   GET    /api/admin/registration-team-audit                staff-management audit history
// Only registration_member / registration_lead accounts can be managed here, so these endpoints can never grant financial, wallet, investor or
// other Management privileges. Every change is written to staff_management_logs (and status changes also to account_status_changes).

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccountStatusChange;
use App\Models\RegistrationFormSubmission;
use App\Models\RegistrationFormSubmissionEvent;
use App\Models\StaffManagementLog;
use App\Models\User;
use App\Services\Forms\FormApplicationService;
use App\Support\AuthTokens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminRegistrationTeamController extends Controller
{
    public const ROLES = ['registration_member', 'registration_lead'];
    private const OPEN = ['submitted', 'under_review', 'pending_information'];

    public function index(): JsonResponse
    {
        $open = RegistrationFormSubmission::whereIn('status', self::OPEN)->whereNotNull('assigned_to')
            ->select('assigned_to', DB::raw('count(*) as n'))->groupBy('assigned_to')->pluck('n', 'assigned_to');
        $rows = User::whereIn('role', self::ROLES)->orderBy('name')->get(['id', 'name', 'email', 'role', 'status', 'last_login_at', 'created_at'])
            ->map(fn (User $u) => [
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->role, 'status' => $u->status ?: 'active',
                'open_applications' => (int) ($open[$u->id] ?? 0),
                'last_login_at' => optional($u->last_login_at)->toIso8601String(), 'created_at' => optional($u->created_at)->toIso8601String(),
            ])->values();

        return response()->json([
            'team' => $rows,
            'unassigned_open_applications' => RegistrationFormSubmission::whereIn('status', self::OPEN)->whereNull('assigned_to')->count(),
            'roles' => [['key' => 'registration_member', 'label' => 'Registration Officer'], ['key' => 'registration_lead', 'label' => 'Registration Lead']],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'name' => 'required|string|max:120', 'email' => 'required|email|max:255|unique:users,email',
            'role' => ['required', Rule::in(self::ROLES)], 'reason' => 'nullable|string|max:2000',
        ]);

        $user = DB::transaction(function () use ($d, $request) {
            $u = new User();
            $u->forceFill([
                'name' => $d['name'], 'full_name' => $d['name'], 'email' => strtolower($d['email']),
                'password' => Hash::make(Str::random(64)),            // unusable until the officer sets their own through the invitation link
                'role' => $d['role'], 'status' => 'active', 'email_verified_at' => now(),
                'registration_stage' => 4, 'registration_completed' => true, 'balance' => 0,
            ])->save();
            $this->log($request, $u, 'created', ['role' => $d['role']], $d['reason'] ?? null);
            return $u;
        });

        $invited = $this->sendInvitation($request, $user);

        return response()->json([
            'message' => $invited ? 'Officer created and invited to set a password.' : 'Officer created, but the invitation e-mail could not be sent. Use "Resend invitation".',
            'invited' => $invited, 'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $user->role, 'status' => $user->status],
        ], 201);
    }

    public function resendInvitation(Request $request, User $user): JsonResponse
    {
        $this->assertTeam($user);
        $invited = $this->sendInvitation($request, $user);
        return response()->json(['message' => $invited ? 'Invitation sent.' : 'The invitation e-mail could not be sent.', 'invited' => $invited], $invited ? 200 : 502);
    }

    public function role(Request $request, User $user): JsonResponse
    {
        $this->assertTeam($user);
        $d = $request->validate(['role' => ['required', Rule::in(self::ROLES)], 'reason' => 'required|string|min:3|max:2000']);
        $from = $user->role;
        if ($from !== $d['role']) {
            $user->forceFill(['role' => $d['role']])->save();
            $this->log($request, $user, 'role_changed', ['from' => $from, 'to' => $d['role']], $d['reason']);
        }
        return response()->json(['message' => 'Role updated.', 'role' => $user->role]);
    }

    public function status(Request $request, User $user): JsonResponse
    {
        $this->assertTeam($user);
        $d = $request->validate(['status' => ['required', Rule::in(['active', 'suspended', 'deactivated'])], 'reason' => 'required|string|min:3|max:2000']);
        $from = $user->status ?: 'active';
        if ($from !== $d['status']) {
            $user->forceFill(['status' => $d['status']])->save();
            if ($d['status'] !== 'active') AuthTokens::revokeAll($user);   // staff access ends immediately (StaffAccountGuard also refuses it)
            AccountStatusChange::record($user, $from, $d['status'], 'staff.' . $d['status'], $request->user(), $d['reason'], 'admin.registration_team', $request->ip());
            $this->log($request, $user, 'status_changed', ['from' => $from, 'to' => $d['status']], $d['reason']);
        }
        $open = RegistrationFormSubmission::whereIn('status', self::OPEN)->where('assigned_to', $user->id)->count();
        return response()->json(['message' => 'Status updated.', 'status' => $user->status,
            'open_applications' => $open, 'hint' => $d['status'] !== 'active' && $open > 0 ? 'This officer still has open applications. Reassign them.' : null]);
    }

    public function reassign(Request $request, User $user, FormApplicationService $apps): JsonResponse
    {
        $this->assertTeam($user);
        $d = $request->validate(['to_user_id' => 'nullable|integer|different:' . $user->id, 'reason' => 'required|string|min:3|max:2000']);
        $to = $d['to_user_id'] ?? null;
        $moved = 0;
        RegistrationFormSubmission::whereIn('status', self::OPEN)->where('assigned_to', $user->id)->orderBy('id')
            ->each(function (RegistrationFormSubmission $s) use ($apps, $request, $to, &$moved) {
                $apps->assign($s, $request->user(), $to);   // validates the target is an active officer and writes the application's own history
                $moved++;
            });
        $this->log($request, $user, 'applications_reassigned', ['to_user_id' => $to, 'count' => $moved], $d['reason']);
        return response()->json(['message' => "{$moved} application(s) reassigned.", 'moved' => $moved]);
    }

    public function activity(User $user): JsonResponse
    {
        $this->assertTeam($user);
        $assigned = RegistrationFormSubmission::where('assigned_to', $user->id)->orderByDesc('submitted_at')->limit(100)
            ->get(['id', 'reference', 'form_title', 'category', 'status', 'submitted_at', 'last_staff_activity_at']);
        $actions = RegistrationFormSubmissionEvent::where('actor_type', 'staff')->where('actor_id', $user->id)->latest('id')->limit(200)
            ->get(['id', 'submission_id', 'type', 'from_status', 'to_status', 'created_at']);
        $history = StaffManagementLog::with('actor:id,name')->where('target_user_id', $user->id)->latest('id')->limit(100)->get();

        return response()->json([
            'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $user->role, 'status' => $user->status ?: 'active'],
            'assigned' => $assigned, 'actions' => $actions,
            'management_history' => $history->map(fn ($h) => ['action' => $h->action, 'details' => $h->details, 'reason' => $h->reason,
                'actor' => $h->actor?->name, 'at' => optional($h->created_at)->toIso8601String()])->values(),
        ]);
    }

    public function audit(): JsonResponse
    {
        $rows = StaffManagementLog::with(['actor:id,name', 'target:id,name,email'])->where('team', 'registration')->latest('id')->limit(300)->get()
            ->map(fn ($h) => ['id' => $h->id, 'action' => $h->action, 'details' => $h->details, 'reason' => $h->reason, 'actor' => $h->actor?->name,
                'target' => $h->target ? ['id' => $h->target->id, 'name' => $h->target->name, 'email' => $h->target->email] : null,
                'at' => optional($h->created_at)->toIso8601String()]);
        return response()->json(['audit' => $rows]);
    }

    // ── internals ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function assertTeam(User $user): void
    {
        abort_unless(in_array($user->role, self::ROLES, true), 404, 'Not a Registration Team account.');
    }

    private function sendInvitation(Request $request, User $user): bool
    {
        try {
            $status = Password::sendResetLink(['email' => $user->email]);   // existing reset flow + ResetPasswordNotification (frontend link)
            $ok = $status === Password::RESET_LINK_SENT;
        } catch (\Throwable $e) {
            Log::warning('Registration officer invitation could not be sent', ['user_id' => $user->id, 'error' => class_basename($e)]);
            $ok = false;
        }
        $this->log($request, $user, 'invited', ['delivered' => $ok], null);
        return $ok;
    }

    private function log(Request $request, User $target, string $action, array $details, ?string $reason): void
    {
        StaffManagementLog::create(['actor_id' => $request->user()?->id, 'target_user_id' => $target->id, 'team' => 'registration',
            'action' => $action, 'details' => $details, 'reason' => $reason !== null ? mb_substr(trim($reason), 0, 2000) : null]);
    }
}
