<?php
// LOCATION: app/Services/Forms/FormNotifier.php   (NEW — Central Form Management System)
// All notifications of the form / application system, reusing the existing infrastructure:
//   * staff in-app alerts  -> RegistrationAlertNotification (database channel) via RegistrationNotificationService (de-duplicated)
//   * applicant emails     -> RegistrationApplicantMail (plain text, rendered escaped; sent synchronously so the outcome is recorded)
// Staff alerts carry the application REFERENCE only — never the applicant's contact details. A failed email never blocks the action it reports.

namespace App\Services\Forms;

use App\Mail\RegistrationApplicantMail;
use App\Models\RegistrationForm;
use App\Models\RegistrationFormSubmission;
use App\Models\RegistrationFormSubmissionEvent;
use App\Models\User;
use App\Notifications\RegistrationAlertNotification;
use App\Services\Registration\RegistrationNotificationService;
use App\Support\FrontendRedirect;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class FormNotifier
{
    public function __construct(private RegistrationNotificationService $team) {}

    // ── staff alerts ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function newApplication(RegistrationFormSubmission $s): void
    {
        $this->safely(fn () => $this->team->notifyTeam(
            "form-app:{$s->id}:submitted", 'New application received',
            "Application {$s->reference} was submitted.", 'form_application',
            ['link' => "/registration/form-applications/{$s->id}", 'form_application_id' => $s->id]
        ));
    }

    public function applicantReplied(RegistrationFormSubmission $s, int $eventId): void
    {
        $data = ['link' => "/registration/form-applications/{$s->id}", 'form_application_id' => $s->id];

        $this->safely(function () use ($s, $eventId, $data) {
            $officer = $s->assigned_to ? User::where('id', $s->assigned_to)->where('status', 'active')->first() : null;
            if ($officer) {
                $officer->notify(new RegistrationAlertNotification('Applicant replied', "The applicant of {$s->reference} responded.", 'form_application', $data));
                return;
            }
            $this->team->notifyTeam("form-app:{$s->id}:reply:{$eventId}", 'Applicant replied', "The applicant of {$s->reference} responded.", 'form_application', $data);
        });
    }

    public function assigned(RegistrationFormSubmission $s, ?User $assignee): void
    {
        if (! $assignee) {
            return;
        }
        $this->safely(fn () => $assignee->notify(new RegistrationAlertNotification(
            'Application assigned to you', "Application {$s->reference} was assigned to you.", 'form_application',
            ['link' => "/registration/form-applications/{$s->id}", 'form_application_id' => $s->id]
        )));
    }

    public function formAwaitingApproval(RegistrationForm $form): void
    {
        $this->safely(function () use ($form) {
            $note = new RegistrationAlertNotification('Form awaiting approval', "The form \"{$form->title}\" is waiting for approval.", 'form_approval', ['link' => "/registration/forms/{$form->id}", 'form_id' => $form->id]);
            $recipients = User::where('role', 'admin')->where('status', 'active')->get();
            $recipients->each(fn (User $u) => $u->notify($note));
        });
    }

    /** Management oversight of archiving: every active admin except the person who archived is told, with the reason. */
    public function formArchived(RegistrationForm $form, User $actor, string $reason): void
    {
        $this->safely(function () use ($form, $actor, $reason) {
            $note = new RegistrationAlertNotification('Form archived', "The form \"{$form->title}\" was archived by {$actor->name}. Reason: {$reason}", 'form_archived', ['link' => "/registration/forms/{$form->id}", 'form_id' => $form->id]);
            User::where('role', 'admin')->where('status', 'active')->where('id', '!=', $actor->id)->get()->each(fn (User $u) => $u->notify($note));
        });
    }

    /** Management oversight: the Registration Team published a form directly. Every active admin is told who published it. */
    public function formPublishedByTeam(RegistrationForm $form, User $actor): void
    {
        $this->safely(function () use ($form, $actor) {
            $note = new RegistrationAlertNotification('Form published by the Registration Team', "The form \"{$form->title}\" was published by {$actor->name}.", 'form_published', ['link' => "/registration/forms/{$form->id}", 'form_id' => $form->id]);
            User::where('role', 'admin')->where('status', 'active')->where('id', '!=', $actor->id)->get()->each(fn (User $u) => $u->notify($note));
        });
    }

    /** Management suspended (or lifted the suspension of) a form: every active Registration Team member is told, with the reason. */
    public function formSuspended(RegistrationForm $form, User $actor, string $reason, bool $suspended): void
    {
        $this->safely(function () use ($form, $actor, $reason, $suspended) {
            $note = new RegistrationAlertNotification(
                $suspended ? 'Form suspended by Management' : 'Form suspension lifted',
                $suspended ? "The form \"{$form->title}\" was suspended by {$actor->name}. Reason: {$reason}" : "Management lifted the suspension of \"{$form->title}\". It is still offline until it is published again.",
                'form_suspended', ['link' => "/registration/forms/{$form->id}", 'form_id' => $form->id]
            );
            User::whereIn('role', ['registration_member', 'registration_lead'])->where('status', 'active')->get()->each(fn (User $u) => $u->notify($note));
        });
    }

    public function formDecision(RegistrationForm $form, bool $approved): void
    {
        $this->safely(function () use ($form, $approved) {
            $submitter = $form->submitted_for_approval_by ? User::find($form->submitted_for_approval_by) : null;
            $submitter?->notify(new RegistrationAlertNotification(
                $approved ? 'Form published' : 'Form returned for changes',
                $approved ? "The form \"{$form->title}\" was approved and published." : "The form \"{$form->title}\" was returned to draft. See the approval note.",
                'form_approval', ['link' => "/registration/forms/{$form->id}", 'form_id' => $form->id]
            ));
        });
    }

    // ── applicant emails ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Where the applicant checks progress. The access code travels in the URL FRAGMENT (never sent to servers or logged). Null if the frontend URL is unusable. */
    public function trackingLink(RegistrationFormSubmission $s, ?string $token): ?string
    {
        $base = FrontendRedirect::target(request(), '/application-status');
        if ($base === null) {
            return null;
        }
        return $base . '#ref=' . rawurlencode($s->reference) . ($token ? '&token=' . rawurlencode($token) : '');
    }

    public function confirmation(RegistrationFormSubmission $s, string $token): bool
    {
        $link = $this->trackingLink($s, $token);
        $body = "Thank you. Your application for \"{$s->form_title}\" has been received.\n\n"
              . "Application reference: {$s->reference}\n"
              . "Access code: {$token}\n\n"
              . "Keep both: you need them to check progress or to answer a request for information. Do not share them.\n"
              . ($link ? "\nCheck progress: {$link}\n" : '');

        return $this->send($s, 'application_confirmation', "Application received — {$s->reference}", $body);
    }

    public function informationRequested(RegistrationFormSubmission $s, string $message): bool
    {
        return $this->send($s, 'information_requested', "More information needed — {$s->reference}",
            "The Registration Team needs more information for application {$s->reference}:\n\n{$message}\n\nPlease open the progress page and reply with your reference and access code.");
    }

    public function decision(RegistrationFormSubmission $s, string $status, ?string $note): bool
    {
        $label = ['approved' => 'approved', 'rejected' => 'not approved', 'closed' => 'closed'][$status] ?? $status;
        return $this->send($s, 'application_decision', "Application update — {$s->reference}",
            "There is an update on application {$s->reference}: it has been {$label}." . ($note ? "\n\n{$note}" : '') . "\n\nYou can see the status on the progress page with your reference and access code.");
    }

    /** Management granted programme / Applicant Portal access. The invitation link (if any) is in the body only; it is never stored or logged. */
    /** @param array<int,array{label:string,url:string}> $actions server-built https links shown as buttons (and as plain links under them) */
    public function portalAccess(RegistrationFormSubmission $s, string $kind, string $subject, string $body, array $actions = []): bool
    {
        return $this->send($s, $kind, $subject, $body, $actions);
    }

    /** In-app alert to the Registration Team (programme administrators work in the same workspace). Reference only, no contact details. */
    public function teamAlert(RegistrationFormSubmission $s, string $dedupe, string $title, string $message): void
    {
        $this->safely(fn () => $this->team->notifyTeam($dedupe, $title, $message, 'form_application',
            ['link' => "/registration/form-applications/{$s->id}", 'form_application_id' => $s->id]));
    }

    private function send(RegistrationFormSubmission $s, string $kind, string $subject, string $body, array $actions = []): bool
    {
        $ok = true;
        try {
            Mail::to($s->applicant_email)->send(new RegistrationApplicantMail($subject, $body, 'form_application', $s->applicant_name, $actions));
        } catch (\Throwable $e) {
            $ok = false;
            Log::warning('Form application email failed', ['application_id' => $s->id, 'kind' => $kind, 'error' => class_basename($e)]);   // no address, no message text
        }

        RegistrationFormSubmissionEvent::create([
            'submission_id' => $s->id, 'type' => $ok ? 'email_sent' : 'email_failed', 'visibility' => 'staff',
            'actor_type' => 'system', 'meta' => ['kind' => $kind],
        ]);

        return $ok;
    }

    private function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            Log::warning('Form notification failed', ['error' => class_basename($e)]);
        }
    }
}
