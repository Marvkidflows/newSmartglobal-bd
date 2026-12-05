<?php
// LOCATION: app/Console/Commands/ProgrammesReconcileAccess.php
//
//   php artisan programmes:reconcile-access              DRY RUN (default): lists what would change. Changes nothing.
//   php artisan programmes:reconcile-access --apply      moves the listed enrolments to the Investor Portal access path
//   php artisan programmes:reconcile-access --apply --notify   ... and e-mails each applicant the correct sign-in instructions
//
// For approvals made BEFORE the Dec 2026 access correction. An application SUBMITTED WHILE SIGNED IN to the Investor Portal (submission channel
// 'investor' + user_id — the authenticated channel, never an e-mail match) was enrolled under a public, e-mail/password programme participant and
// sent a set-password e-mail. Those enrolments now belong on the investor's own investor-linked participant, opened from Investor Portal ->
// My Programmes. Nothing is deleted:
//   * the enrolment (tasks, needs, history, notifications) keeps its reference and moves to the investor-linked participant;
//   * the old public participant row stays. If it has no other programme left, its UNUSED set-password links are revoked and its sessions end,
//     so an old link cannot create a login for an empty account. A password the person already set keeps working; that login simply shows
//     no programme and tells them to use the Investor Portal. If it still has OTHER (public) enrolments, it is left exactly as it is.
// Public applications are never touched. Each move is written to the programme audit log and the application's history.

namespace App\Console\Commands;

use App\Models\PortalInvitation;
use App\Models\Programme\ProgrammeAuditLog;
use App\Models\Programme\ProgrammeEnrolment;
use App\Models\Programme\ProgrammeNotification;
use App\Models\Programme\ProgrammeParticipant;
use App\Models\RegistrationFormSubmission;
use App\Models\RegistrationFormSubmissionEvent;
use App\Models\RegistrationPortalLink;
use App\Models\User;
use App\Services\Forms\FormNotifier;
use App\Services\Programme\ProgrammeService;
use App\Support\FrontendRedirect;
use App\Support\Programmes\ProgrammeCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ProgrammesReconcileAccess extends Command
{
    protected $signature = 'programmes:reconcile-access {--apply : Make the changes (default is a dry run)} {--notify : With --apply, e-mail each applicant the correct sign-in instructions}';
    protected $description = 'Move programme enrolments of applications submitted from the Investor Portal to the Investor Portal access path (dry run by default).';

    public function handle(ProgrammeService $svc, FormNotifier $notifier): int
    {
        $apply = (bool) $this->option('apply');
        $rows = [];
        $links = RegistrationPortalLink::where('target', RegistrationPortalLink::TARGET_PROGRAMME)->where('status', 'linked')->orderBy('id')->get();
        foreach ($links as $link) {
            $s = RegistrationFormSubmission::find($link->submission_id);
            if (!$s || $s->channel !== 'investor' || !$s->user_id) continue;                      // public applications are never touched
            $e = ProgrammeEnrolment::with('participant')->find($link->target_id);
            if (!$e || !$e->participant) continue;
            if ((int) $e->participant->investor_user_id === (int) $s->user_id) continue;          // already on the investor path
            $rows[] = [$link, $s, $e];
        }

        if ($rows === []) {
            $this->info('Nothing to change: every approved Investor Portal application already opens from the Investor Portal.');
            return self::SUCCESS;
        }

        $this->table(['Application', 'Programme ref', 'Programme', 'Status', 'Current login', 'Pending set-password links', 'Password already set', 'Other programmes on old login'],
            array_map(function ($r) {
                [, $s, $e] = $r;
                $p = $e->participant;
                return [$s->reference, $e->reference, ProgrammeCatalog::get($e->programme_key)['title'] ?? $e->programme_key, $e->status, 'programme e-mail login (participant #' . $p->id . ')',
                    PortalInvitation::where('portal', 'programme')->where('account_id', $p->id)->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->count(),
                    PortalInvitation::where('portal', 'programme')->where('account_id', $p->id)->whereNotNull('accepted_at')->exists() ? 'yes' : 'no',
                    ProgrammeEnrolment::where('participant_id', $p->id)->where('id', '!=', $e->id)->count()];
            }, $rows));

        if (!$apply) {
            $this->warn('DRY RUN — nothing was changed. Re-run with --apply (and --notify to e-mail the applicants).');
            return self::SUCCESS;
        }

        $moved = 0;
        foreach ($rows as [$link, $s, $e]) {
            $investor = User::find($s->user_id);
            if (!$investor || $investor->role !== 'investor') { $this->error("{$s->reference}: the investor account no longer exists — skipped."); continue; }

            $result = DB::transaction(function () use ($svc, $link, $s, $e, $investor) {
                $target = $svc->investorParticipant($investor);
                if (ProgrammeEnrolment::where('participant_id', $target->id)->where('programme_key', $e->programme_key)->where('id', '!=', $e->id)->exists()) {
                    return 'conflict';
                }
                $old = $e->participant;
                $e->forceFill(['participant_id' => $target->id, 'access_channel' => 'investor'])->save();
                ProgrammeNotification::where('enrolment_id', $e->id)->update(['participant_id' => $target->id]);
                $link->forceFill(['account_type' => 'investor_portal', 'account_id' => $target->id])->save();

                $emptied = !ProgrammeEnrolment::where('participant_id', $old->id)->exists();
                $revoked = 0;
                if ($emptied) {
                    $revoked = PortalInvitation::where('portal', 'programme')->where('account_id', $old->id)->whereNull('accepted_at')->whereNull('revoked_at')
                        ->update(['revoked_at' => now(), 'updated_at' => now()]);
                    $old->tokens()->delete();
                }
                $details = ['application_reference' => $s->reference, 'from_participant_id' => $old->id, 'to_participant_id' => $target->id,
                    'old_login_emptied' => $emptied, 'unused_links_revoked' => $revoked];
                ProgrammeAuditLog::create(['actor_id' => null, 'actor_role' => 'system', 'action' => 'enrolment.access_moved_to_investor_portal', 'programme_key' => $e->programme_key,
                    'entity_type' => 'enrolment', 'entity_id' => $e->id, 'details' => $details, 'created_at' => now()]);
                RegistrationFormSubmissionEvent::create(['submission_id' => $s->id, 'type' => 'programme_access_moved', 'visibility' => 'staff', 'actor_type' => 'system',
                    'meta' => ['enrolment_reference' => $e->reference, 'access_path' => 'investor_portal'] + $details]);
                $svc->log($e, 'access_moved', 'Programme dashboard now opens from the Investor Portal', 'system');
                return 'moved';
            });

            if ($result === 'conflict') { $this->error("{$s->reference}: the investor already has another {$e->programme_key} enrolment — skipped, review manually."); continue; }
            $moved++;
            $this->line("{$s->reference} -> {$e->reference}: now opens from Investor Portal -> My Programmes.");

            if ($this->option('notify')) {
                $title = ProgrammeCatalog::get($e->programme_key)['title'] ?? $e->programme_key;
                $login = FrontendRedirect::target(request(), '/login');
                $ok = $notifier->portalAccess($s, 'programme_access_moved', "How to open your {$title} dashboard — {$s->reference}",
                    "Your {$title} dashboard (programme reference {$e->reference}) now opens from your SSI Investor Portal, because you applied while signed in there.\n\n"
                    . "You do not need a separate programme password. Sign in to your Investor Portal as usual, open My Programmes and choose Open Programme Dashboard.\n\n"
                    . "If you received an earlier e-mail with a \"set your password\" link for this programme, you no longer need it.",
                    $login ? [['label' => 'Open My Programmes in the Investor Portal', 'url' => $login . '?next=' . rawurlencode('/investor/my-programmes')]] : []);
                $this->line($ok ? '   instructions e-mailed' : '   e-mail FAILED (recorded on the application history)');
            }
        }
        $this->info("Moved {$moved} of " . count($rows) . '.');
        return self::SUCCESS;
    }
}
