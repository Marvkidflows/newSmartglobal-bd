<?php
// LOCATION: app/Services/Forms/FormPresenter.php   (NEW — Central Form Management System)
// The ONLY place that decides which parts of a form are public and which are staff-only. The requirements-review pack (purpose, target audience,
// eligibility notes, review criteria, responsible department), approval notes, creator data and field->contact mappings are never public.

namespace App\Services\Forms;

use App\Models\RegistrationForm;

final class FormPresenter
{
    /** Public / applicant-facing representation (also used for the staff preview). */
    public static function publicForm(RegistrationForm $form, bool $withFields = true): array
    {
        $form->loadMissing('flyer', 'banner');
        $media = fn ($m) => ($m && ! $m->archived_at) ? ['url' => $m->url(), 'alt' => $m->alt_text ?: $form->title] : null;

        $out = [
            'slug' => $form->slug, 'title' => $form->title, 'description' => $form->description,
            'category' => $form->category, 'category_label' => config('forms.categories.' . $form->category, $form->category),
            'programme_name' => $form->programme_name, 'instructions' => $form->instructions,
            'who_can_apply' => $form->eligibility_notes,   // the editor's "Eligibility" text, shown publicly as "Who can apply"
            'flyer' => $media($form->flyer), 'banner' => $media($form->banner),
            'opens_at' => optional($form->opens_at)->toIso8601String(), 'closes_at' => optional($form->closes_at)->toIso8601String(),
            'timezone' => $form->timezone, 'availability' => $form->availability(),
        ];

        // Requirements the Registration Team marked as public (config forms.configuration.text_keys.*.public) + who applies where.
        $cfg = $form->requirementConfig();
        foreach ((array) config('forms.configuration.text_keys', []) as $k => $meta) {
            if (! empty($meta['public'])) {
                $out[$k] = $cfg[$k] ?? null;
            }
        }
        $out['investor_rank_required'] = (bool) $cfg['investor_rank_required'];
        $out['minimum_rank'] = ($cfg['investor_rank_required'] && ! empty($cfg['minimum_rank_level']))
            ? \App\Models\InvestorRank::where('level', (int) $cfg['minimum_rank_level'])->value('name') : null;
        // 'public' = anyone applies on the website; 'investor_dashboard' = shown publicly, but applications are made after logging in.
        $out['apply_via'] = $form->acceptsPublicApplications() ? 'public' : ($form->visibility_investor ? 'investor_dashboard' : 'none');
        $out['listed_publicly'] = $form->listedPublicly();
        $out['audience'] = $form->audience();
        $out['investor_apply_path'] = $form->visibility_investor ? '/investor/apply/' . $form->slug : null;

        if ($withFields) {
            $out['fields'] = $form->fields->map(fn ($f) => self::publicField($f->definition()))->values()->all();
        }

        return $out;
    }

    /** A field as the renderer needs it — without the contact mapping. */
    public static function publicField(array $def): array
    {
        unset($def['maps_to']);
        return $def;
    }

    /** Full staff representation. */
    public static function staffForm(RegistrationForm $form, array $extra = []): array
    {
        $form->loadMissing('flyer', 'banner', 'fields');

        return array_merge($form->only([
            'id', 'slug', 'title', 'description', 'category', 'programme_name', 'purpose', 'target_audience', 'eligibility_notes', 'responsible_department',
            'review_criteria', 'instructions', 'confirmation_message', 'status', 'enabled', 'visibility_public', 'visibility_investor', 'version',
            'approval_note', 'timezone', 'archived_at', 'archived_by', 'archive_reason', 'status_before_archive', 'window_start_date', 'window_end_date', 'window_note', 'flyer_media_id', 'banner_media_id', 'created_by', 'submitted_for_approval_by',
        ]), [
            'category_label' => config('forms.categories.' . $form->category, $form->category),
            'opens_at' => optional($form->opens_at)->toIso8601String(), 'closes_at' => optional($form->closes_at)->toIso8601String(),
            'availability' => $form->availability(),
            'submitted_for_approval_at' => optional($form->submitted_for_approval_at)->toIso8601String(),
            'approved_at' => optional($form->approved_at)->toIso8601String(), 'published_at' => optional($form->published_at)->toIso8601String(),
            'unpublished_at' => optional($form->unpublished_at)->toIso8601String(), 'updated_at' => optional($form->updated_at)->toIso8601String(),
            'flyer' => $form->flyer?->present(), 'banner' => $form->banner?->present(),
            'fields' => $form->fields->map(fn ($f) => $f->definition())->values()->all(),
            'configuration' => $form->requirementConfig(),
            'audience' => $form->audience(), 'audience_locked' => $form->category === 'recruitment',
            'suspended' => $form->isSuspended(), 'suspended_at' => optional($form->suspended_at)->toIso8601String(), 'suspension_reason' => $form->suspension_reason,
        ], $extra);
    }
}
