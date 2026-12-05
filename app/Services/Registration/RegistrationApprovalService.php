<?php
// LOCATION: app/Services/Registration/RegistrationApprovalService.php
//
// The Management-controlled bridge from the Central Registration Form Management System to the two SEPARATE downstream experiences:
//
//   programme application   --(Management: approve & enrol)-->      ProgrammeService::createEnrolment()   -> programme dashboard
//   recruitment application --(Management: grant portal access)-->  ApplicantService::createApplication() -> SSI Applicant Portal
//
// Rules enforced here (server side, whatever the UI shows):
//   * Registration Team officers can only RECOMMEND (approve / reject / further review). Final approval and every enrol / grant action is Management
//     (the existing `admin` role, with an active account). Nothing is created automatically on approval.
//   * One link per (application, target): repeating the action returns the existing link — never a second enrolment, account or invitation.
//   * A programme application is enrolled ONLY in the programme its form belongs to. A recruitment applicant is NEVER given a `users` row, investor
//     account, wallet, KYC or financial record: the Applicant Portal has its own account table.
//   * Every outcome (success, re-use, failure) is written to the application's history and to the downstream audit log with actor and time.
//   * Failures leave no half-made enrolment: the enrolment/application work runs in one transaction; the link row records the failure code.

namespace App\Services\Registration;

use App\Models\Applicant\ApplicantAccount;
use App\Models\Applicant\ApplicantApplication;
use App\Models\Programme\ProgrammeEnrolment;
use App\Models\Programme\ProgrammeParticipant;
use App\Models\RegistrationFormSubmission;
use App\Models\RegistrationFormSubmissionEvent;
use App\Models\RegistrationPortalLink;
use App\Models\User;
use App\Notifications\RegistrationAlertNotification;
use App\Services\Applicant\ApplicantService;
use App\Services\Forms\FormApplicationService;
use App\Services\Forms\FormNotifier;
use App\Services\Forms\FormPermissions;
use App\Services\Programme\ProgrammeService;
use App\Support\FrontendRedirect;
use App\Support\Programmes\ProgrammeCatalog;
use App\Support\StaffAccountGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class RegistrationApprovalService
{
    public const RECOMMENDATIONS = ['approve', 'reject', 'further_review'];
    private const FINAL = ['approved', 'rejected', 'closed'];

    public function __construct(
        private FormApplicationService $apps,
        private ProgrammeService $programmes,
        private ApplicantService $applicants,
        private PortalInvitationService $invitations,
        private FormNotifier $notifier,
    ) {}

    // ── Registration Team: recommendation ───────────────────────────────────────────────────────────────────────────────────────────────

    public function recommend(RegistrationFormSubmission $s, User $actor, string $recommendation, ?string $note): RegistrationFormSubmission
    {
        $this->apps->authorizeAccess($s, $actor);
        FormPermissions::authorize($actor, 'review_applications');
        if (!in_array($recommendation, self::RECOMMENDATIONS, true)) {
            throw ValidationException::withMessages(['recommendation' => 'Choose approve, reject or further_review.']);
        }
        if (in_array($s->status, self::FINAL, true)) {
            abort(409, 'A decision has already been made on this application.');
        }
        $note = $this->clean($note);
        if ($recommendation !== 'approve' && mb_strlen((string) $note) < (int) config('forms.limits.min_reason_length', 5)) {
            throw ValidationException::withMessages(['note' => 'Explain the recommendation (at least ' . config('forms.limits.min_reason_length', 5) . ' characters).']);
        }

        DB::transaction(function () use ($s, $actor, $recommendation, $note) {
            $s->update(['recommendation' => $recommendation, 'recommended_by' => $actor->id, 'recommended_at' => now(), 'recommendation_note' => $note,
                'last_staff_activity_at' => now()]);
            $this->event($s, 'recommendation', $actor, $note, ['recommendation' => $recommendation]);
        });

        $this->notifyManagement($s, 'Recommendation awaiting Management decision',
            "Application {$s->reference}: the Registration Team recommends " . str_replace('_', ' ', $recommendation) . '.');

        return $s->fresh();
    }

    // ── Management: approve & enrol into the programme ─────────────────────────────────────────────────────────────────────────────

    /** @return array{link: RegistrationPortalLink, duplicate: bool, enrolment_reference: ?string, invitation: string, email_delivered: ?bool} */
    public function approveAndEnrol(RegistrationFormSubmission $s, User $actor, ?string $programmeKey, ?string $note): array
    {
        $this->assertManagement($actor);
        $this->apps->authorizeAccess($s, $actor);
        if ($s->category !== 'programme') {
            throw ValidationException::withMessages(['application' => 'Only programme applications can be enrolled into a programme. Use "Grant Applicant Portal access" for recruitment applications.']);
        }
        $expected = $this->programmeKeyFor($s);
        $key = $programmeKey ?: $expected;
        if (!ProgrammeCatalog::exists($key)) {
            throw ValidationException::withMessages(['programme_key' => 'Choose the programme this application belongs to.']);
        }
        if ($expected !== null && $key !== $expected) {
            throw ValidationException::withMessages(['programme_key' => 'This application was made for ' . (ProgrammeCatalog::get($expected)['title'] ?? $expected) . '. An applicant is only enrolled in the programme they applied for.']);
        }

        if ($existing = $this->linked($s, RegistrationPortalLink::TARGET_PROGRAMME)) {
            return ['link' => $existing, 'duplicate' => true, 'enrolment_reference' => $existing->target_reference, 'invitation' => 'unchanged', 'email_delivered' => null];
        }
        $email = $this->requireEmail($s);
        // ACCESS PATH comes from how the application was SUBMITTED (Management, 4 Dec 2026), never from the e-mail address:
        //   submitted while signed in to the Investor Portal (channel 'investor' + user_id) -> the investor's own Investor Portal, no new password;
        //   submitted on the public form                                                    -> Programme Applicant Portal (set-password e-mail + login).
        $investor = $this->investorFor($s);
        $this->approveIfNeeded($s, $actor, $note);

        $link = $this->claimLink($s, RegistrationPortalLink::TARGET_PROGRAMME, $actor, ['programme_key' => $key]);
        try {
            [$enrolment, $outcome] = DB::transaction(function () use ($s, $actor, $key, $email, $link, $investor) {
                $link = RegistrationPortalLink::whereKey($link->id)->lockForUpdate()->first();
                if ($link->status === 'linked') {
                    return [ProgrammeEnrolment::find($link->target_id), 'linked_existing'];
                }
                $identity = ['email' => $email, 'full_name' => $s->applicant_name ?: $email, 'phone' => $s->applicant_phone];
                $outcome = 'created';
                try {
                    $e = $investor
                        ? $this->programmes->createInvestorEnrolment($investor, $key, $s->reference, $this->flatProfile($s))
                        : $this->programmes->createEnrolment($identity, $key, $s->reference, $this->flatProfile($s));
                } catch (InvalidArgumentException $ex) {
                    // Already enrolled in THIS programme (one enrolment per participant per programme): link to it instead of duplicating.
                    $participant = $investor
                        ? ProgrammeParticipant::where('investor_user_id', $investor->id)->first()
                        : ProgrammeParticipant::whereNull('investor_user_id')->where('email', $email)->first();
                    $e = $participant ? ProgrammeEnrolment::where('participant_id', $participant->id)->where('programme_key', $key)->first() : null;
                    if (!$e) throw $ex;
                    $outcome = 'linked_existing';
                }
                if (in_array($e->status, ['rejected', 'closed'], true)) {
                    throw new InvalidArgumentException("This applicant already has a {$e->status} enrolment for this programme. Review it in Programme administration.");
                }
                if ($e->status === 'pending_information') $e = $this->programmes->transition($e, 'under_review', $actor, 'Approved by Management through Central Registration');
                if ($e->status === 'submitted')           $e = $this->programmes->transition($e, 'under_review', $actor, 'Approved by Management through Central Registration');
                if ($e->status === 'under_review')        $e = $this->programmes->transition($e, 'approved', $actor, 'Approved by Management through Central Registration ' . $s->reference);

                $link->forceFill(['status' => 'linked', 'outcome' => $outcome, 'target_id' => $e->id, 'target_reference' => $e->reference,
                    'account_type' => $investor ? 'investor_portal' : 'programme_participant', 'account_id' => $e->participant_id, 'actor_id' => $actor->id, 'linked_at' => now()])->save();
                $this->programmes->audit($actor, 'enrolment.approved_from_registration', $key, 'enrolment', $e->id,
                    ['application_reference' => $s->reference, 'outcome' => $outcome, 'access_channel' => $investor ? 'investor' : 'public']);
                $this->event($s, 'programme_enrolled', $actor, null, ['programme_key' => $key, 'enrolment_reference' => $e->reference, 'outcome' => $outcome,
                    'access_path' => $investor ? 'investor_portal' : 'programme_applicant_portal']);

                return [$e, $outcome];
            });
        } catch (\Throwable $ex) {
            $this->fail($s, $link, $actor, 'programme_enrolment_failed', $ex);
            throw ValidationException::withMessages(['enrolment' => 'The applicant could not be enrolled: ' . $this->safeMessage($ex) . ' Nothing was created; you can try again.']);
        }

        // After commit: invitation + messages (a mail failure never undoes the enrolment; it is recorded on the application history).
        $title = ProgrammeCatalog::get($key)['title'] ?? $key;
        if ($investor) {
            // No separate credentials, no set-password e-mail: the investor opens the dashboard from their existing Investor Portal session.
            $inviteState = 'investor_portal';
            $portal = FrontendRedirect::target(request(), '/login');
            $actions = $portal ? [['label' => 'Open My Programmes in the Investor Portal', 'url' => $portal . '?next=' . rawurlencode('/investor/my-programmes')]] : [];
            $delivered = $this->notifier->portalAccess($s, 'programme_enrolment', "Welcome to the {$title} — {$s->reference}",
                "Your application {$s->reference} has been approved and you have been enrolled in the {$title}.\n\n"
                . "Programme reference: {$enrolment->reference}\n\n"
                . "You applied from your SSI Investor Portal, so your programme dashboard is opened from there. You do not need another password.\n\n"
                . "Sign in to your Investor Portal as usual, then open My Programmes and choose Open Programme Dashboard.", $actions);
        } else {
            [$inviteState, $inviteLine, $actions] = $this->invite('programme', (int) $enrolment->participant_id, $email, $actor, $s, '/programmes/activate', '/programmes/login', 'Log in to Your Programme Dashboard');
            $delivered = $this->notifier->portalAccess($s, 'programme_enrolment', "Welcome to the {$title} — {$s->reference}",
                "Your application {$s->reference} has been approved and you have been enrolled in the {$title}.\n\n"
                . "Programme reference: {$enrolment->reference}\n\n{$inviteLine}\n\nThis programme dashboard is separate from an SSI Investor Account.", $actions);
        }
        $this->notifier->teamAlert($s, "form-app:{$s->id}:enrolled", 'Applicant enrolled in a programme', "Application {$s->reference} was enrolled in {$title} ({$enrolment->reference}).");

        return ['link' => $link->fresh(), 'duplicate' => false, 'enrolment_reference' => $enrolment->reference, 'invitation' => $inviteState, 'email_delivered' => $delivered];
    }

    // ── Management: grant SSI Applicant Portal access (recruitment) ────────────────────────────────────────────────────────────────

    /** @return array{link: RegistrationPortalLink, duplicate: bool, application_reference: ?string, invitation: string, email_delivered: ?bool} */
    public function grantApplicantPortal(RegistrationFormSubmission $s, User $actor, ?string $opportunity, ?string $note): array
    {
        $this->assertManagement($actor);
        $this->apps->authorizeAccess($s, $actor);
        if ($s->category !== 'recruitment') {
            throw ValidationException::withMessages(['application' => 'Applicant Portal access is only for Public Profile / Recruitment applications.']);
        }
        if ($existing = $this->linked($s, RegistrationPortalLink::TARGET_APPLICANT_PORTAL)) {
            return ['link' => $existing, 'duplicate' => true, 'application_reference' => $existing->target_reference, 'invitation' => 'unchanged', 'email_delivered' => null];
        }
        $email = $this->requireEmail($s);
        $this->approveIfNeeded($s, $actor, $note);
        $opportunity = $this->clean($opportunity) ?: ($s->department ?: ($s->programme_name ?: $s->form_title));

        $link = $this->claimLink($s, RegistrationPortalLink::TARGET_APPLICANT_PORTAL, $actor);
        try {
            [$application, $outcome] = DB::transaction(function () use ($s, $actor, $email, $opportunity, $link) {
                $link = RegistrationPortalLink::whereKey($link->id)->lockForUpdate()->first();
                if ($link->status === 'linked') {
                    return [ApplicantApplication::find($link->target_id), 'linked_existing'];
                }
                $outcome = 'created';
                $app = ApplicantApplication::where('external_application_ref', $s->reference)->first();
                if ($app) {
                    $outcome = 'linked_existing';
                } else {
                    $identity = ['email' => $email, 'full_name' => $s->applicant_name ?: $email, 'phone' => $s->applicant_phone];
                    $profile = ['personal' => ['full_name' => (string) $s->applicant_name], 'contact' => ['email' => $email, 'phone' => (string) $s->applicant_phone],
                        'registration_answers' => $this->flatProfile($s)];
                    // Registration documents stay in the Registration system (encrypted, private); they are not copied. Staff see them there.
                    $app = $this->applicants->createApplication($identity, mb_substr((string) $opportunity, 0, 160), $s->reference, $profile, []);
                }
                $this->applicants->audit($app, $actor, 'application.linked_from_registration', ['application_reference' => $s->reference, 'outcome' => $outcome]);
                $link->forceFill(['status' => 'linked', 'outcome' => $outcome, 'target_id' => $app->id, 'target_reference' => $app->reference,
                    'account_type' => 'applicant_account', 'account_id' => $app->account_id, 'actor_id' => $actor->id, 'linked_at' => now()])->save();
                $this->event($s, 'applicant_portal_granted', $actor, null, ['portal_reference' => $app->reference, 'outcome' => $outcome]);

                return [$app, $outcome];
            });
        } catch (\Throwable $ex) {
            $this->fail($s, $link, $actor, 'applicant_portal_failed', $ex);
            throw ValidationException::withMessages(['portal' => 'Applicant Portal access could not be created: ' . $this->safeMessage($ex) . ' Nothing was created; you can try again.']);
        }

        [$inviteState, $inviteLine, $actions] = $this->invite('applicant', (int) $application->account_id, $email, $actor, $s, '/applicant/activate', '/applicant/login', 'Log in to Your Applicant Portal');
        $delivered = $this->notifier->portalAccess($s, 'applicant_portal_access', "Your SSI Applicant Portal access — {$s->reference}",
            "Your application {$s->reference} has been approved by SSI Management and you now have access to the SSI Applicant Portal.\n\n"
            . "Applicant Portal reference: {$application->reference}\n\n{$inviteLine}\n\nThe Applicant Portal is separate from an SSI Investor Account.", $actions);
        $this->notifier->teamAlert($s, "form-app:{$s->id}:portal", 'Applicant Portal access granted', "Application {$s->reference} was given Applicant Portal access ({$application->reference}).");

        return ['link' => $link->fresh(), 'duplicate' => false, 'application_reference' => $application->reference, 'invitation' => $inviteState, 'email_delivered' => $delivered];
    }

    // ── Presentation helpers ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function programmeKeyFor(RegistrationFormSubmission $s): ?string
    {
        $norm = fn (?string $v) => trim(preg_replace('/[^a-z0-9]+/', ' ', str_replace('&', ' and ', strtolower((string) $v))));
        foreach ([$s->programme_name, $s->form_title] as $candidate) {
            if (!$candidate) continue;
            foreach (ProgrammeCatalog::all() as $key => $p) {
                if ($norm($candidate) === $norm($p['title'])) return $key;
            }
        }
        return null;
    }

    public function staffSummary(RegistrationFormSubmission $s, User $viewer): array
    {
        $isManagement = $viewer->role === 'admin';
        return [
            'recommendation' => $s->recommendation, 'recommendation_note' => $s->recommendation_note,
            'recommended_by' => $s->recommender?->name, 'recommended_at' => optional($s->recommended_at)->toIso8601String(),
            'links' => $s->portalLinks()->with('actor:id,name')->get()->map->present()->values()->all(),
            'programme_key' => $s->category === 'programme' ? $this->programmeKeyFor($s) : null,
            'programmes' => collect(ProgrammeCatalog::all())->map(fn ($p, $k) => ['key' => $k, 'title' => $p['title']])->values()->all(),
            'can_recommend' => FormPermissions::can($viewer, 'review_applications') && !in_array($s->status, self::FINAL, true),
            'access_path' => $s->channel === 'investor' && $s->user_id ? 'investor_portal' : ($s->category === 'recruitment' ? 'applicant_portal' : 'programme_applicant_portal'),
            'can_enrol' => $isManagement && $s->category === 'programme' && !in_array($s->status, ['rejected', 'closed'], true),
            'can_grant_portal' => $isManagement && $s->category === 'recruitment' && !in_array($s->status, ['rejected', 'closed'], true),
        ];
    }

    // ── internals ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function assertManagement(User $actor): void
    {
        abort_unless(StaffAccountGuard::isActiveStaffWithRole($actor, ['admin']), 403, 'Only Management can approve and grant programme or Applicant Portal access.');
    }

    private function approveIfNeeded(RegistrationFormSubmission $s, User $actor, ?string $note): void
    {
        if ($s->status === 'approved') return;
        if (in_array($s->status, ['rejected', 'closed'], true)) {
            abort(409, 'This application was ' . $s->status . '. Reopen it before approving.');
        }
        $this->apps->changeStatus($s, $actor, 'approved', null, $this->clean($note));
        $s->refresh();
    }

    private function linked(RegistrationFormSubmission $s, string $target): ?RegistrationPortalLink
    {
        return RegistrationPortalLink::where('submission_id', $s->id)->where('target', $target)->where('status', 'linked')->first();
    }

    private function claimLink(RegistrationFormSubmission $s, string $target, User $actor, array $extra = []): RegistrationPortalLink
    {
        try {
            return RegistrationPortalLink::firstOrCreate(['submission_id' => $s->id, 'target' => $target], ['status' => 'pending', 'actor_id' => $actor->id] + $extra);
        } catch (\Illuminate\Database\QueryException $e) {
            // Two clicks raced: the unique key kept one row; use it.
            return RegistrationPortalLink::where('submission_id', $s->id)->where('target', $target)->firstOrFail();
        }
    }

    /**
     * @return array{0:string,1:string,2:array} [state, text for the e-mail, buttons]. Public applicants get BOTH "Set Your Password" and a login link
     * straight to the applicant login page (Management, 4 Dec 2026), so nobody has to search the website for where to sign in.
     */
    private function invite(string $portal, int $accountId, string $email, User $actor, RegistrationFormSubmission $s, string $activatePath, string $loginPath, string $loginLabel): array
    {
        $login = FrontendRedirect::target(request(), $loginPath);
        $loginAction = $login ? [['label' => $loginLabel, 'url' => $login]] : [];
        if ($this->invitations->hasAccepted($portal, $accountId)) {
            return ['existing_account', 'You already have a password. Sign in with it using the link below.', $loginAction];
        }
        $r = $this->invitations->issue($portal, $accountId, $email, $actor, $s->id);
        $this->event($s, 'portal_invitation', $actor, null, ['portal' => $portal, 'created' => $r['created'], 'expires_at' => $r['invitation']->expires_at->toIso8601String()]);
        if (!$r['created']) {
            return ['pending', 'An invitation to set your password was already sent and is still valid. Please use the link in that e-mail, then sign in with the link below.', $loginAction];
        }
        $base = FrontendRedirect::target(request(), $activatePath);
        $link = $base ? $base . '#token=' . rawurlencode($r['token']) : null;
        if (!$link) {
            return ['sent', 'The SSI Registration Team will send you a link to set your password.', $loginAction];
        }
        return ['sent', "Your application has been approved. Set your password using the secure link below (valid for {$this->invitations->ttlHours()} hours, one use only). "
            . 'Once your password is created, you can access your dashboard using the login link provided.',
            array_merge([['label' => 'Set Your Password', 'url' => $link]], $loginAction)];
    }

    /** The investor who submitted the application from the Investor Portal (authenticated channel), or null for a public application. */
    private function investorFor(RegistrationFormSubmission $s): ?User
    {
        if ($s->channel !== 'investor' || !$s->user_id) return null;
        $u = User::find($s->user_id);
        if (!$u || $u->role !== 'investor') {
            throw ValidationException::withMessages(['application' => 'This application was submitted from an investor account that no longer exists. Contact the developer before approving it.']);
        }
        return $u;
    }

    private function fail(RegistrationFormSubmission $s, RegistrationPortalLink $link, User $actor, string $type, \Throwable $ex): void
    {
        try {
            $link->forceFill(['status' => 'failed', 'outcome' => 'failed:' . class_basename($ex), 'actor_id' => $actor->id])->save();
            $this->event($s, $type, $actor, null, ['error' => class_basename($ex)]);
        } catch (\Throwable) { /* never mask the original failure */ }
        Log::warning('Registration approval link failed', ['submission_id' => $s->id, 'type' => $type, 'error' => class_basename($ex)]);
    }

    private function safeMessage(\Throwable $ex): string
    {
        return $ex instanceof InvalidArgumentException || $ex instanceof ValidationException
            ? rtrim($ex->getMessage(), '.') . '.'
            : 'an unexpected error occurred (it has been logged).';
    }

    private function requireEmail(RegistrationFormSubmission $s): string
    {
        $email = strtolower(trim((string) $s->applicant_email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['applicant_email' => 'The application has no valid e-mail address. Correct it before granting access.']);
        }
        return $email;
    }

    /** label => string value, from the answers as they are now (corrections included). Files are listed by name only. */
    private function flatProfile(RegistrationFormSubmission $s): array
    {
        $out = [];
        foreach ((array) $s->fields_snapshot as $f) {
            if (in_array($f['type'] ?? '', ['info', 'file'], true)) continue;
            $v = $s->answers[$f['key']] ?? null;
            if ($v === null || $v === '' || $v === []) continue;
            $out[mb_substr((string) ($f['label'] ?? $f['key']), 0, 120)] = mb_substr(is_array($v) ? implode(', ', array_map('strval', $v)) : (is_bool($v) ? ($v ? 'Yes' : 'No') : (string) $v), 0, 2000);
        }
        return $out;
    }

    private function notifyManagement(RegistrationFormSubmission $s, string $title, string $message): void
    {
        try {
            $n = new RegistrationAlertNotification($title, $message, 'form_application', ['link' => "/registration/form-applications/{$s->id}", 'form_application_id' => $s->id]);
            User::where('role', 'admin')->where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))->get()->each(fn (User $u) => $u->notify($n));
        } catch (\Throwable $e) {
            Log::warning('Management notification failed', ['error' => class_basename($e)]);
        }
    }

    private function event(RegistrationFormSubmission $s, string $type, User $actor, ?string $note, array $meta): void
    {
        RegistrationFormSubmissionEvent::create([
            'submission_id' => $s->id, 'type' => $type, 'visibility' => 'staff', 'actor_type' => 'staff', 'actor_id' => $actor->id,
            'actor_name' => $actor->name ?? $actor->full_name, 'note' => $note, 'meta' => $meta,
        ]);
    }

    private function clean(?string $v): ?string
    {
        $v = $v === null ? null : trim(strip_tags($v));
        return $v === '' ? null : ($v === null ? null : mb_substr($v, 0, (int) config('forms.limits.message_max', 4000)));
    }
}
