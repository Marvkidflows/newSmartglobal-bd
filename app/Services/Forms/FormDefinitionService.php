<?php
// LOCATION: app/Services/Forms/FormDefinitionService.php   (NEW — Central Form Management System)
//
// Lifecycle of a form definition. Rules (all enforced here, in the backend):
//   draft ──submit for approval──▶ pending_approval ──approve/publish──▶ published ──unpublish──▶ unpublished
//     ▲                                  │ reject / return                                            │
//     └──────────────────────────────────┘◀──────────────── edit again, resubmit ───────────────────┘
//   * Structure (fields, category, title, slug, review pack ...) is editable only in draft / unpublished.
//   * A LIVE form can only have its operational settings changed (dates, flyer/banner, instructions, confirmation message, visibility), by a lead/admin.
//   * Publication needs approval authority (FormPermissions 'publish': Management by default). Nothing is published silently.
//   * Every publication stores an immutable version snapshot; applications keep their own field snapshot, so later edits never corrupt old applications.
//   * Every action is written to registration_form_events with actor and (where relevant) a mandatory reason.

namespace App\Services\Forms;

use App\Models\RegistrationForm;
use App\Models\RegistrationFormEvent;
use App\Models\RegistrationFormField;
use App\Models\RegistrationFormMedia;
use App\Models\RegistrationFormVersion;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FormDefinitionService
{
    public const TEXT_SETTINGS = ['title', 'description', 'programme_name', 'purpose', 'target_audience', 'eligibility_notes', 'responsible_department', 'review_criteria', 'instructions', 'confirmation_message', 'window_note'];
    private const MULTILINE = ['description', 'purpose', 'target_audience', 'eligibility_notes', 'review_criteria', 'instructions', 'confirmation_message'];
    private const MAXLEN = ['window_note' => 255, 'title' => 160, 'programme_name' => 160, 'responsible_department' => 160];
    /** What a lead/admin may change on a form that is LIVE. Everything else needs the form to be unpublished first. */
    public const PUBLISHED_EDITABLE = ['description', 'instructions', 'confirmation_message', 'opens_at', 'closes_at', 'timezone', 'flyer_media_id', 'banner_media_id', 'visibility_public', 'visibility_investor',
        'eligibility_notes', 'responsible_department', 'review_criteria', 'window_note', 'configuration'];

    public function __construct(private FormNotifier $notifier) {}

    // ── create / edit ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function create(User $actor, array $data): RegistrationForm
    {
        FormPermissions::authorize($actor, 'edit_forms');
        $data = $this->expandAudience($data);
        $settings = $this->normaliseSettings($data, true, null);
        if (array_key_exists('configuration', $data)) {
            $settings['configuration'] = $this->normaliseConfiguration($data['configuration']);
        }

        $title = $settings['title'] ?? '';
        if ($title === '') {
            throw ValidationException::withMessages(['title' => 'A title is required.']);
        }
        if (empty($settings['category'])) {
            throw ValidationException::withMessages(['category' => 'Choose a category.']);
        }

        return DB::transaction(function () use ($actor, $settings, $data) {
            $form = RegistrationForm::create($settings + [
                'slug' => $this->uniqueSlug((string) ($data['slug'] ?? $settings['title'])),
                'status' => 'draft', 'version' => 0, 'enabled' => true,
                'created_by' => $actor->id, 'updated_by' => $actor->id,
            ]);
            $this->audit($form, 'created', $actor);

            return $form->fresh(['fields', 'flyer', 'banner']);
        });
    }

    public function updateSettings(RegistrationForm $form, User $actor, array $data): RegistrationForm
    {
        $data = $this->expandAudience($data);
        $settings = $this->normaliseSettings($data, false, $form->timezone);
        if (array_key_exists('configuration', $data)) {
            $settings['configuration'] = $this->normaliseConfiguration($data['configuration'], is_array($form->configuration) ? $form->configuration : []);
        }

        $this->assertNotArchived($form);
        if ($form->status === 'pending_approval') {
            abort(409, 'This form is waiting for approval. Return it to draft to edit it.');
        }

        $live = $form->status === 'published';
        FormPermissions::authorize($actor, $live ? 'edit_published_settings' : 'edit_forms');

        if (array_key_exists('slug', $data) && (string) $data['slug'] !== $form->slug) {
            if ($form->version > 0) {
                abort(409, 'The public address of a form that has been published cannot change.');
            }
            $settings['slug'] = $this->uniqueSlug((string) $data['slug'], $form->id);
        }

        $changed = [];
        foreach ($settings as $k => $v) {
            $current = $form->{$k};
            $same = $current instanceof \DateTimeInterface ? ($v !== null && $current->getTimestamp() === Carbon::parse($v)->getTimestamp())
                : (is_array($v) || is_array($current) ? json_encode($current) === json_encode($v) : $current === $v);
            if (! $same) {
                $changed[] = $k;
            }
        }

        if ($live) {
            $blocked = array_values(array_diff($changed, self::PUBLISHED_EDITABLE));
            if ($blocked !== []) {
                abort(409, 'This form is live. To change ' . implode(', ', $blocked) . ' unpublish it first.');
            }
        }
        if ($live && array_intersect($changed, ['visibility_public', 'visibility_investor', 'configuration']) !== [] && ! FormPermissions::can($actor, 'publish')) {
            abort(403, 'Who can apply to a live form is changed by someone who can publish forms.');
        }
        if ($changed === []) {
            return $form->fresh(['fields', 'flyer', 'banner']);
        }
        $this->assertRecruitmentStaysPublic($form, $settings);

        $opens  = array_key_exists('opens_at', $settings) ? $settings['opens_at'] : $form->opens_at;
        $closes = array_key_exists('closes_at', $settings) ? $settings['closes_at'] : $form->closes_at;
        $this->assertDates($opens, $closes);

        return DB::transaction(function () use ($form, $actor, $settings, $changed) {
            $before = $this->eligibilityState($form);
            $form->update($settings + ['updated_by' => $actor->id]);
            $this->audit($form, 'settings_updated', $actor, null, ['changed' => $changed, 'live' => $form->status === 'published']);
            $after = $this->eligibilityState($form->fresh());
            if ($before !== $after) {
                // Applies to FUTURE submissions only: existing applications keep their channel and the eligibility_snapshot taken when they were sent.
                $this->audit($form, 'eligibility_changed', $actor, null, ['previous' => $before, 'new' => $after, 'live' => $form->status === 'published']);
            }

            return $form->fresh(['fields', 'flyer', 'banner']);
        });
    }

    /** Replace the whole field list atomically (add / edit / remove / reorder in one save). */
    public function replaceFields(RegistrationForm $form, User $actor, array $fields): RegistrationForm
    {
        FormPermissions::authorize($actor, 'edit_forms');
        $this->assertStructureEditable($form);

        [$normalised, $errors] = FieldDefinitionValidator::normalise($fields);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($form, $actor, $normalised) {
            $form->fields()->delete();
            foreach ($normalised as $f) {
                $form->fields()->create($f);
            }
            $form->update(['updated_by' => $actor->id]);
            $this->audit($form, 'fields_updated', $actor, null, ['count' => count($normalised)]);

            return $form->fresh(['fields', 'flyer', 'banner']);
        });
    }

    public function duplicate(RegistrationForm $source, User $actor): RegistrationForm
    {
        FormPermissions::authorize($actor, 'edit_forms');

        return DB::transaction(function () use ($source, $actor) {
            $copy = RegistrationForm::create([
                'slug' => $this->uniqueSlug($source->slug . '-copy'),
                'title' => mb_substr('Copy of ' . $source->title, 0, 160),
                'description' => $source->description, 'category' => $source->category, 'programme_name' => $source->programme_name,
                'purpose' => $source->purpose, 'target_audience' => $source->target_audience, 'eligibility_notes' => $source->eligibility_notes,
                'responsible_department' => $source->responsible_department, 'review_criteria' => $source->review_criteria,
                'instructions' => $source->instructions, 'confirmation_message' => $source->confirmation_message,
                'flyer_media_id' => $source->flyer_media_id, 'banner_media_id' => $source->banner_media_id,
                'visibility_public' => $source->visibility_public, 'visibility_investor' => $source->visibility_investor,
                'status' => 'draft', 'version' => 0, 'enabled' => true, 'opens_at' => null, 'closes_at' => null, 'timezone' => $source->timezone,
                'window_start_date' => $source->window_start_date, 'window_end_date' => $source->window_end_date, 'window_note' => $source->window_note,
                'configuration' => $source->configuration,
                'created_by' => $actor->id, 'updated_by' => $actor->id,
            ]);
            foreach ($source->fields as $f) {
                $copy->fields()->create($f->only(['key', 'label', 'type', 'help_text', 'placeholder', 'required', 'options', 'validation', 'show_if', 'maps_to', 'section', 'sort_order']));
            }
            $this->audit($copy, 'duplicated', $actor, null, ['source_form_id' => $source->id]);

            return $copy->fresh(['fields', 'flyer', 'banner']);
        });
    }

    // ── approval and publication ─────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{problems: array<int,string>, warnings: array<int,string>} problems block approval; warnings are shown to the approver. */
    public function readiness(RegistrationForm $form): array
    {
        $form->loadMissing('fields');
        $problems = []; $warnings = [];

        foreach (['title' => 'title', 'purpose' => 'purpose', 'target_audience' => 'target audience', 'eligibility_notes' => 'eligibility notes (write "none stated" if Management set no rule)',
                  'responsible_department' => 'responsible department', 'review_criteria' => 'review criteria'] as $col => $label) {
            if (trim((string) $form->{$col}) === '') {
                $problems[] = "The $label must be filled in before this form can be published.";
            }
        }
        if ($form->requirementConfig()['investor_rank_required'] && ! $form->visibility_investor) {
            $problems[] = 'This form is for ranked SSI investors only: under "Who can apply" choose "Ranked SSI investors only" and save the settings.';
        }
        if (! $form->visibility_public && ! $form->visibility_investor) {
            $problems[] = 'Choose where the form is shown: pick one option under "Who can apply" and save the settings.';
        }
        if (($form->window_start_date || $form->window_end_date) && (! $form->opens_at || ! $form->closes_at)) {
            $problems[] = 'A registration window is recorded from the flyer, but its exact opening and closing time and timezone are not set. Management must approve them, then enter them as the opening and closing date.';
        }
        if ($form->opens_at && $form->closes_at && $form->closes_at->lte($form->opens_at)) {
            $problems[] = 'The closing date must be after the opening date.';
        }

        $defs = $form->fields->map(fn ($f) => $f->definition())->values()->all();
        if (collect($defs)->where('type', '!=', 'info')->isEmpty()) {
            $problems[] = 'Add at least one question.';
        }
        [, $errors] = FieldDefinitionValidator::normalise($defs);
        foreach ($errors as $path => $msgs) {
            foreach ($msgs as $m) { $problems[] = "Field problem ($path): $m"; }
        }
        $maps = collect($defs)->pluck('maps_to')->filter()->all();
        if (! in_array('applicant_name', $maps, true)) { $problems[] = 'One text question must be set as the applicant\'s name.'; }
        if (! in_array('applicant_email', $maps, true)) { $problems[] = 'One email question must be set as the applicant\'s email (needed for the confirmation and progress tracking).'; }

        if (! $form->opens_at && ! $form->closes_at) { $warnings[] = 'No opening or closing date: the form will accept applications until it is unpublished or switched off.'; }
        if (! $form->flyer_media_id && ! $form->banner_media_id) { $warnings[] = 'No flyer or banner is attached.'; }
        if (collect($defs)->where('type', 'file')->isEmpty()) { $warnings[] = 'No document upload is requested.'; }

        return ['problems' => array_values(array_unique($problems)), 'warnings' => $warnings];
    }

    public function submitForApproval(RegistrationForm $form, User $actor, ?array $review = null): RegistrationForm
    {
        FormPermissions::authorize($actor, 'submit_for_approval');
        $this->assertNotSuspendedFor($form, $actor);
        if (! in_array($form->status, ['draft', 'unpublished'], true)) {
            abort(409, 'Only a draft or unpublished form can be submitted for approval.');
        }
        $this->assertReady($form);
        $meta = $this->requiresTeamReview($form) ? ['team_review' => $this->validatedTeamReview($actor, $review)] : [];

        $form->update(['status' => 'pending_approval', 'submitted_for_approval_at' => now(), 'submitted_for_approval_by' => $actor->id, 'approval_note' => null, 'updated_by' => $actor->id]);
        $this->audit($form, 'submitted_for_approval', $actor, null, $meta);
        $this->notifier->formAwaitingApproval($form);

        return $form->fresh(['fields', 'flyer', 'banner']);
    }

    /**
     * Publish a form (Management directive, Dec 2026: the Registration Team publishes directly; no separate Management approval is required).
     * Allowed from draft, unpublished or pending_approval (the optional "ask Management first" route) by anyone with the publish ability
     * (every Registration Officer and Lead + Management). For forms that need the Registration Team review (config forms.team_review), a Registration
     * Team publisher confirms the checklist in the same step ($review), or it was recorded when the form was sent to Management. Management
     * may publish without it: recorded as an override in the audit trail. A form suspended by Management cannot be published by the team.
     */
    public function publish(RegistrationForm $form, User $actor, ?string $note = null, ?array $review = null): RegistrationForm
    {
        FormPermissions::authorize($actor, 'publish', 'You do not have permission to publish forms.');
        $this->assertNotArchived($form);
        $this->assertNotSuspendedFor($form, $actor);
        if (! in_array($form->status, ['draft', 'unpublished', 'pending_approval'], true)) {
            abort(409, $form->status === 'published' ? 'This form is already published.' : 'This form cannot be published from its current state.');
        }
        $this->assertReady($form);

        $management = $actor->role === 'admin';
        $meta = ['direct' => $form->status !== 'pending_approval'];
        if ($this->requiresTeamReview($form)) {
            if (! $management && $review !== null) {
                $meta['team_review'] = $this->validatedTeamReview($actor, $review);
            } elseif ($form->status === 'pending_approval' && $this->teamReview($form) !== null) {
                $meta['team_review_recorded_at_submission'] = true;
            } elseif ($management) {
                $meta['management_override'] = true;   // published by Management without a Registration Team review
            } else {
                throw ValidationException::withMessages(['review' => 'Complete the Registration Team review checklist to publish this form.']);
            }
        }
        $wasPending = $form->status === 'pending_approval';

        return DB::transaction(function () use ($form, $actor, $note, $meta, $management, $wasPending) {
            $version = $form->version + 1;
            $form->update([
                'status' => 'published', 'version' => $version, 'enabled' => true, 'published_at' => now(), 'unpublished_at' => null,
                'approved_at' => now(), 'approved_by' => $actor->id, 'approval_note' => $this->cleanReason($note), 'updated_by' => $actor->id,
            ]);
            $form->load('fields');
            RegistrationFormVersion::create([
                'form_id' => $form->id, 'version' => $version, 'published_by' => $actor->id, 'published_at' => now(), 'created_at' => now(),
                'snapshot' => $this->snapshot($form),
            ]);
            $this->audit($form, 'published', $actor, $this->cleanReason($note), ['version' => $version] + $meta);
            if ($wasPending) {
                $this->notifier->formDecision($form, true);
            }
            if (! $management) {
                $this->notifier->formPublishedByTeam($form, $actor);   // Management oversight: every active admin is told
            }

            return $form->fresh(['fields', 'flyer', 'banner']);
        });
    }

    // ── Management suspension / override ───────────────────────────────────────────────────────────────────────────────────────────

    /** Management only. Takes the form offline at once (a live form becomes unpublished) and locks publishing until Management lifts it. */
    public function suspend(RegistrationForm $form, User $actor, string $reason): RegistrationForm
    {
        FormPermissions::authorize($actor, 'suspend_forms', 'Only Management can suspend a form.');
        $this->assertNotArchived($form);
        if ($form->isSuspended()) {
            abort(409, 'This form is already suspended.');
        }
        $reason = $this->requireReason($reason);

        return DB::transaction(function () use ($form, $actor, $reason) {
            $was = $form->status;
            $update = ['suspended_at' => now(), 'suspended_by' => $actor->id, 'suspension_reason' => $reason, 'updated_by' => $actor->id];
            if ($was === 'published') {
                $update += ['status' => 'unpublished', 'unpublished_at' => now()];
            } elseif ($was === 'pending_approval') {
                $update += ['status' => 'draft'];
            }
            $form->update($update);
            $this->audit($form, 'suspended', $actor, $reason, ['was' => $was]);
            $this->notifier->formSuspended($form, $actor, $reason, true);

            return $form->fresh(['fields', 'flyer', 'banner']);
        });
    }

    /** Management only. The form stays offline (unpublished/draft); the Registration Team may publish it again afterwards. */
    public function liftSuspension(RegistrationForm $form, User $actor, ?string $reason = null): RegistrationForm
    {
        FormPermissions::authorize($actor, 'suspend_forms', 'Only Management can lift a suspension.');
        if (! $form->isSuspended()) {
            abort(409, 'This form is not suspended.');
        }
        $form->update(['suspended_at' => null, 'suspended_by' => null, 'suspension_reason' => null, 'updated_by' => $actor->id]);
        $this->audit($form, 'suspension_lifted', $actor, $this->cleanReason($reason));
        $this->notifier->formSuspended($form, $actor, (string) $this->cleanReason($reason), false);

        return $form->fresh(['fields', 'flyer', 'banner']);
    }

    private function assertNotSuspendedFor(RegistrationForm $form, User $actor): void
    {
        if ($form->isSuspended() && $actor->role !== 'admin') {
            abort(409, 'Management has suspended this form' . ($form->suspension_reason ? ' (' . $form->suspension_reason . ')' : '') . '. Only Management can lift the suspension.');
        }
    }

    public function rejectPublication(RegistrationForm $form, User $actor, string $reason): RegistrationForm
    {
        FormPermissions::authorize($actor, 'publish', 'Reviewing a publication request needs approval authority.');
        if ($form->status !== 'pending_approval') {
            abort(409, 'This form is not waiting for approval.');
        }
        $reason = $this->requireReason($reason);

        $form->update(['status' => 'draft', 'approval_note' => $reason, 'updated_by' => $actor->id]);
        $this->audit($form, 'publication_rejected', $actor, $reason);
        $this->notifier->formDecision($form, false);

        return $form->fresh(['fields', 'flyer', 'banner']);
    }

    public function returnToDraft(RegistrationForm $form, User $actor): RegistrationForm
    {
        if ($form->status !== 'pending_approval') {
            abort(409, 'Only a form waiting for approval can be returned to draft.');
        }
        abort_unless($form->submitted_for_approval_by === $actor->id || FormPermissions::can($actor, 'unpublish'), 403, 'Only the person who submitted it, a lead or an admin can return it to draft.');

        $form->update(['status' => 'draft', 'updated_by' => $actor->id]);
        $this->audit($form, 'returned_to_draft', $actor);

        return $form->fresh(['fields', 'flyer', 'banner']);
    }

    public function unpublish(RegistrationForm $form, User $actor, string $reason): RegistrationForm
    {
        FormPermissions::authorize($actor, 'unpublish');
        if ($form->status !== 'published') {
            abort(409, 'Only a published form can be unpublished.');
        }
        $reason = $this->requireReason($reason);

        $form->update(['status' => 'unpublished', 'unpublished_at' => now(), 'updated_by' => $actor->id]);
        $this->audit($form, 'unpublished', $actor, $reason);

        return $form->fresh(['fields', 'flyer', 'banner']);
    }

    public function setEnabled(RegistrationForm $form, User $actor, bool $enabled, ?string $reason = null): RegistrationForm
    {
        FormPermissions::authorize($actor, 'toggle_enabled');
        $this->assertNotArchived($form);
        if ($enabled) {
            $this->assertNotSuspendedFor($form, $actor);
        }
        $reason = $enabled ? $this->cleanReason($reason) : $this->requireReason((string) $reason);

        if ((bool) $form->enabled === $enabled) {
            return $form->fresh(['fields', 'flyer', 'banner']);
        }
        $form->update(['enabled' => $enabled, 'updated_by' => $actor->id]);
        $this->audit($form, $enabled ? 'enabled' : 'disabled', $actor, $reason);

        return $form->fresh(['fields', 'flyer', 'banner']);
    }

    // ── archiving (never deletes anything) ──────────────────────────────────────────────────────────────────────────────────────

    /**
     * Take a form out of service for good. A Registration Lead or Management may do it, with a reason; every active admin is notified.
     * Submissions, applicant documents, published versions and all audit records are untouched, applicants can still track their applications,
     * and staff can still work them. A live form goes offline at once.
     */
    public function archive(RegistrationForm $form, User $actor, string $reason): RegistrationForm
    {
        FormPermissions::authorize($actor, 'archive_forms', 'Only a Registration Lead or Management can archive a form.');
        if ($form->status === 'archived') {
            abort(409, 'This form is already archived.');
        }
        $reason = $this->requireReason($reason);

        return DB::transaction(function () use ($form, $actor, $reason) {
            $was = $form->status;
            $form->update([
                'status' => 'archived', 'status_before_archive' => $was, 'archived_at' => now(), 'archived_by' => $actor->id, 'archive_reason' => $reason, 'updated_by' => $actor->id,
            ]);
            $this->audit($form, 'archived', $actor, $reason, ['was' => $was, 'submissions' => $form->submissions()->count()]);
            $this->notifier->formArchived($form, $actor, $reason);

            return $form->fresh(['fields', 'flyer', 'banner']);
        });
    }

    /** Management only. The form returns UNPUBLISHED (or draft if it was never published): going live again still needs Management's approval. */
    public function restore(RegistrationForm $form, User $actor, ?string $reason = null): RegistrationForm
    {
        FormPermissions::authorize($actor, 'restore_forms', 'Only Management can restore an archived form.');
        if ($form->status !== 'archived') {
            abort(409, 'Only an archived form can be restored.');
        }

        return DB::transaction(function () use ($form, $actor, $reason) {
            $form->update([
                'status' => $form->version > 0 ? 'unpublished' : 'draft', 'archived_at' => null, 'archived_by' => null, 'archive_reason' => null,
                'unpublished_at' => $form->version > 0 ? now() : $form->unpublished_at, 'updated_by' => $actor->id,
            ]);
            $this->audit($form, 'restored', $actor, $this->cleanReason($reason));

            return $form->fresh(['fields', 'flyer', 'banner']);
        });
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    // ── Registration Team review (config forms.team_review) ──────────────────────────────────────────────────────────────────────────────
    public function requiresTeamReview(RegistrationForm $form): bool
    {
        return in_array($form->slug, (array) config('forms.team_review.required_for', []), true);
    }

    /** The review recorded with the CURRENT approval request (null when none, or when the form is not awaiting/through approval). */
    public function teamReview(RegistrationForm $form): ?array
    {
        if (! in_array($form->status, ['pending_approval', 'published'], true)) {
            return null;
        }
        // The review is recorded either when the team publishes directly ('published') or when it asks Management first ('submitted_for_approval').
        // Only the CURRENT cycle counts: nothing before the most recent return to draft / unpublish / rejection / question change.
        $cycleStart = (int) RegistrationFormEvent::where('form_id', $form->id)
            ->whereIn('type', ['returned_to_draft', 'unpublished', 'publication_rejected', 'fields_updated', 'suspended'])->max('id');
        $events = RegistrationFormEvent::where('form_id', $form->id)->where('id', '>', $cycleStart)
            ->whereIn('type', ['submitted_for_approval', 'published'])->orderByDesc('id')->get();
        foreach ($events as $e) {
            if ($r = ($e->meta['team_review'] ?? null)) {
                return $r + ['by' => $e->actor_name, 'role' => $e->actor_role, 'at' => optional($e->created_at)->toIso8601String()];
            }
        }
        return null;
    }

    /** Staff payload: what the review asks, and what was confirmed. */
    public function teamReviewSummary(RegistrationForm $form): array
    {
        return ['required' => $this->requiresTeamReview($form), 'items' => (array) config('forms.team_review.items', []), 'recorded' => $this->teamReview($form)];
    }

    private function validatedTeamReview(User $actor, ?array $review): array
    {
        if (! in_array($actor->role, (array) config('forms.team_review.reviewer_roles', []), true)) {
            abort(403, 'The Registration Team review checklist is completed by a Registration Team member. Management can publish without it (recorded as an override).');
        }
        $items = array_keys((array) config('forms.team_review.items', []));
        $confirmed = array_values(array_filter($items, fn ($k) => filter_var($review['confirmations'][$k] ?? false, FILTER_VALIDATE_BOOLEAN)));
        $missing = array_values(array_diff($items, $confirmed));
        if ($missing) {
            throw \Illuminate\Validation\ValidationException::withMessages(['review' => 'Confirm every Registration Team review item before submitting: ' . implode(', ', $missing) . '.']);
        }
        $notes = trim((string) ($review['notes'] ?? ''));

        return ['confirmed' => $confirmed, 'notes' => $notes !== '' ? mb_substr($notes, 0, 2000) : null];
    }

    public function audit(RegistrationForm $form, string $type, ?User $actor, ?string $reason = null, array $meta = []): void
    {
        RegistrationFormEvent::create([
            'form_id' => $form->id, 'type' => $type, 'actor_id' => $actor?->id, 'actor_name' => $actor?->name ?? $actor?->full_name,
            'actor_role' => $actor?->role, 'reason' => $reason, 'meta' => $meta ?: null,
        ]);
    }

    /** Immutable description of the form as published. */
    public function snapshot(RegistrationForm $form): array
    {
        return [
            'title' => $form->title, 'slug' => $form->slug, 'category' => $form->category, 'programme_name' => $form->programme_name,
            'description' => $form->description, 'instructions' => $form->instructions,
            'opens_at' => optional($form->opens_at)->toIso8601String(), 'closes_at' => optional($form->closes_at)->toIso8601String(), 'timezone' => $form->timezone,
            'visibility_public' => (bool) $form->visibility_public, 'visibility_investor' => (bool) $form->visibility_investor,
            'review' => $form->only(['purpose', 'target_audience', 'eligibility_notes', 'responsible_department', 'review_criteria']),
            'configuration' => $form->requirementConfig(),
            'fields' => $form->fields->map(fn (RegistrationFormField $f) => $f->definition())->values()->all(),
        ];
    }

    private function assertReady(RegistrationForm $form): void
    {
        $r = $this->readiness($form);
        if ($r['problems'] !== []) {
            throw ValidationException::withMessages(['form' => $r['problems']]);
        }
    }

    private function assertStructureEditable(RegistrationForm $form): void
    {
        $this->assertNotArchived($form);
        if ($form->status === 'pending_approval') {
            abort(409, 'This form is waiting for approval. Return it to draft to edit it.');
        }
        if ($form->status === 'published') {
            abort(409, 'This form is live. Unpublish it before changing its questions.');
        }
    }

    private function assertDates($opens, $closes): void
    {
        if ($opens && $closes && Carbon::parse($closes)->lte(Carbon::parse($opens))) {
            throw ValidationException::withMessages(['closes_at' => 'The closing date must be after the opening date.']);
        }
    }

    private function requireReason(string $reason): string
    {
        $reason = FormRuntime::text($reason, true);
        if (mb_strlen($reason) < (int) config('forms.limits.min_reason_length', 5)) {
            throw ValidationException::withMessages(['reason' => 'A reason of at least ' . config('forms.limits.min_reason_length', 5) . ' characters is required.']);
        }
        return mb_substr($reason, 0, 1000);
    }

    private function cleanReason(?string $reason): ?string
    {
        $reason = FormRuntime::text((string) $reason, true);
        return $reason === '' ? null : mb_substr($reason, 0, 1000);
    }

    /** Only keys present in $data are returned (so a partial update never blanks other settings). */
    /**
     * A value with an explicit offset ("2026-12-16T00:00:00+01:00", "...Z") is an absolute instant. A value WITHOUT one ("2026-12-16T00:00" — what the workspace sends)
     * is a wall-clock time in the form's own timezone. Either way the stored instant is UTC.
     */
    private function parseInstant(mixed $v, string $tz, string $key): ?Carbon
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            $str = trim((string) $v);

            return preg_match('/(Z|[+\-]\d{2}:?\d{2})$/i', $str) === 1 ? Carbon::parse($str)->utc() : Carbon::parse($str, $tz)->utc();
        } catch (\Throwable) {
            throw ValidationException::withMessages([$key => 'Invalid date or time.']);
        }
    }

    private function assertNotArchived(RegistrationForm $form): void
    {
        if ($form->status === 'archived') {
            abort(409, 'This form is archived and cannot be changed. Management can restore it first.');
        }
    }

    private function normaliseSettings(array $data, bool $creating, ?string $currentTz = null): array
    {
        $out = [];

        foreach (self::TEXT_SETTINGS as $k) {
            if (array_key_exists($k, $data)) {
                $s = FormRuntime::text((string) ($data[$k] ?? ''), in_array($k, self::MULTILINE, true));
                $out[$k] = $s === '' ? null : mb_substr($s, 0, self::MAXLEN[$k] ?? 5000);
            }
        }
        if (array_key_exists('category', $data)) {
            $c = (string) $data['category'];
            if (! array_key_exists($c, (array) config('forms.categories'))) {
                throw ValidationException::withMessages(['category' => 'Unknown category.']);
            }
            $out['category'] = $c;
        }
        $tz = $currentTz ?: (string) config('forms.default_timezone', 'Africa/Lagos');
        if (array_key_exists('timezone', $data)) {
            $tz = trim((string) $data['timezone']);
            if (! in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
                throw ValidationException::withMessages(['timezone' => 'Choose a valid timezone, for example Africa/Lagos.']);
            }
            $out['timezone'] = $tz;
        }
        foreach (['opens_at', 'closes_at'] as $k) {
            if (array_key_exists($k, $data)) {
                $out[$k] = $this->parseInstant($data[$k], $tz, $k);
            }
        }
        foreach (['window_start_date', 'window_end_date'] as $k) {
            if (array_key_exists($k, $data)) {
                try {
                    $out[$k] = ($data[$k] === null || $data[$k] === '') ? null : Carbon::parse((string) $data[$k])->toDateString();
                } catch (\Throwable) {
                    throw ValidationException::withMessages([$k => 'Invalid date.']);
                }
            }
        }
        foreach (['visibility_public', 'visibility_investor'] as $k) {
            if (array_key_exists($k, $data)) {
                $out[$k] = (bool) filter_var($data[$k], FILTER_VALIDATE_BOOLEAN);
            }
        }
        foreach (['flyer_media_id', 'banner_media_id'] as $k) {
            if (array_key_exists($k, $data)) {
                $id = $data[$k] === null || $data[$k] === '' ? null : (int) $data[$k];
                if ($id !== null && ! RegistrationFormMedia::whereKey($id)->whereNull('archived_at')->exists()) {
                    throw ValidationException::withMessages([$k => 'That image does not exist or is archived.']);
                }
                $out[$k] = $id;
            }
        }
        if ($creating) {
            $out += ['visibility_public' => true, 'visibility_investor' => false, 'timezone' => $tz];
        }
        if (isset($out['opens_at'], $out['closes_at'])) {
            $this->assertDates($out['opens_at'], $out['closes_at']);
        }

        return $out;
    }

    /** "Who can apply" as one choice (RegistrationForm::AUDIENCES) -> the existing switches. Explicit switches in the same request are overridden. */
    private function expandAudience(array $data): array
    {
        if (! array_key_exists('audience', $data)) {
            return $data;
        }
        $a = (string) $data['audience'];
        if (! in_array($a, RegistrationForm::AUDIENCES, true)) {
            throw ValidationException::withMessages(['audience' => 'Choose who can apply: ranked SSI investors only, all eligible SSI investors, general public applicants, or both eligible investors and the public.']);
        }
        $sw = RegistrationForm::audienceSwitches($a);
        $cfg = is_array($data['configuration'] ?? null) ? $data['configuration'] : [];
        $data['visibility_public'] = $sw['visibility_public'];
        $data['visibility_investor'] = $sw['visibility_investor'];
        $data['configuration'] = ['investor_rank_required' => $sw['investor_rank_required']] + $cfg;
        unset($data['audience']);
        return $data;
    }

    /** The Public Profile / Recruitment Registration is for the general public (Management, 4 Dec 2026): its audience cannot be changed. */
    private function assertRecruitmentStaysPublic(RegistrationForm $form, array $settings): void
    {
        if ($form->category !== 'recruitment') {
            return;
        }
        $public = $settings['visibility_public'] ?? $form->visibility_public;
        $investor = $settings['visibility_investor'] ?? $form->visibility_investor;
        $rank = isset($settings['configuration']) ? (bool) ($settings['configuration']['investor_rank_required'] ?? false) : $form->requirementConfig()['investor_rank_required'];
        $touched = array_key_exists('visibility_public', $settings) || array_key_exists('visibility_investor', $settings) || isset($settings['configuration']['investor_rank_required']);
        if ($touched && (! $public || $investor || $rank)) {
            throw ValidationException::withMessages(['audience' => 'The Public Profile / Recruitment Registration is for general public applicants. Its audience cannot be changed.']);
        }
    }

    /** What decides who may apply — compared before/after every settings save for the audit log. */
    public function eligibilityState(RegistrationForm $form): array
    {
        $cfg = $form->requirementConfig();
        return ['audience' => $form->audience(), 'minimum_rank_level' => $cfg['minimum_rank_level'] ?? null, 'public_listing' => (bool) ($cfg['public_listing'] ?? true)];
    }

    /** Validate the per-form requirements configuration (config forms.configuration). Unknown keys are dropped; merged over $current. */
    public function normaliseConfiguration(mixed $in, array $current = []): array
    {
        if (! is_array($in)) {
            throw ValidationException::withMessages(['configuration' => 'Invalid configuration.']);
        }
        $cfg = (array) config('forms.configuration');
        $out = $current;

        foreach (array_keys((array) ($cfg['text_keys'] ?? [])) as $k) {
            if (array_key_exists($k, $in)) {
                $t = FormRuntime::text((string) ($in[$k] ?? ''), true);
                $out[$k] = $t === '' ? null : mb_substr($t, 0, 5000);
            }
        }
        if (array_key_exists('public_listing', $in)) {
            $out['public_listing'] = (bool) filter_var($in['public_listing'], FILTER_VALIDATE_BOOLEAN);
        }
        if (array_key_exists('investor_rank_required', $in)) {
            $out['investor_rank_required'] = (bool) filter_var($in['investor_rank_required'], FILTER_VALIDATE_BOOLEAN);
        }
        if (array_key_exists('minimum_rank_level', $in)) {
            $lvl = ($in['minimum_rank_level'] === null || $in['minimum_rank_level'] === '') ? null : (int) $in['minimum_rank_level'];
            if ($lvl !== null && ! \App\Models\InvestorRank::where('level', $lvl)->exists()) {
                throw ValidationException::withMessages(['configuration.minimum_rank_level' => 'Choose one of the SSI ranks.']);
            }
            $out['minimum_rank_level'] = $lvl;
        }
        if (array_key_exists('assignment_rule', $in)) {
            $rule = (string) $in['assignment_rule'];
            if (! array_key_exists($rule, (array) ($cfg['assignment_rules'] ?? []))) {
                throw ValidationException::withMessages(['configuration.assignment_rule' => 'Choose a valid assignment rule.']);
            }
            $out['assignment_rule'] = $rule;
        }
        if (array_key_exists('assign_to_user_id', $in)) {
            $out['assign_to_user_id'] = ($in['assign_to_user_id'] === null || $in['assign_to_user_id'] === '') ? null : (int) $in['assign_to_user_id'];
        }
        if (($out['assignment_rule'] ?? 'manual') === 'specific') {
            $ok = ! empty($out['assign_to_user_id']) && User::whereKey($out['assign_to_user_id'])
                ->whereIn('role', ['registration_member', 'registration_lead', 'admin'])->where('status', 'active')->exists();
            if (! $ok) {
                throw ValidationException::withMessages(['configuration.assign_to_user_id' => 'Choose an active Registration Team officer to receive every new application.']);
            }
        }
        if (array_key_exists('scoring', $in)) {
            $rows = [];
            foreach ((array) $in['scoring'] as $i => $row) {
                $name = FormRuntime::text((string) ($row['criterion'] ?? ''), false);
                if ($name === '') { continue; }
                $max = (int) ($row['max_points'] ?? 0);
                if ($max < 1 || $max > 100) {
                    throw ValidationException::withMessages(["configuration.scoring.$i.max_points" => 'Points must be between 1 and 100.']);
                }
                $rows[] = ['criterion' => mb_substr($name, 0, 200), 'max_points' => $max];
            }
            if (count($rows) > (int) ($cfg['max_scoring_criteria'] ?? 20)) {
                throw ValidationException::withMessages(['configuration.scoring' => 'Too many scoring criteria.']);
            }
            $out['scoring'] = $rows;
        }
        if (array_key_exists('notifications', $in) && is_array($in['notifications'])) {
            foreach (array_keys((array) ($cfg['defaults']['notifications'] ?? [])) as $k) {
                if (array_key_exists($k, $in['notifications'])) {
                    $out['notifications'][$k] = (bool) filter_var($in['notifications'][$k], FILTER_VALIDATE_BOOLEAN);
                }
            }
        }

        return $out;
    }

    private function uniqueSlug(string $base, ?int $ignoreId = null): string
    {
        $slug = Str::slug(mb_substr($base, 0, 100)) ?: 'form';
        $candidate = $slug; $n = 2;
        while (RegistrationForm::where('slug', $candidate)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $candidate = substr($slug, 0, 110) . '-' . $n++;
        }
        return $candidate;
    }
}
