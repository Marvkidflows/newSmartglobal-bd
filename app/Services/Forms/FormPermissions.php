<?php
// LOCATION: app/Services/Forms/FormPermissions.php   (Central Form Management System)
// Role -> ability map (config/forms.php). ALWAYS enforced in the backend: controllers and services call authorize(); the React app only hides buttons.
// `admin` is Management and holds every form ability.
// Management decision (3 Dec 2026, confirmed): EVERY Registration Officer and Registration Lead publishes forms directly. Publishing,
// unpublishing, switching a live form on/off (close / re-open) and editing a live form's dates (extend) belong to both team roles + admin.
// This is fixed in code on purpose: there is no setting that restricts it to Leads.
// Final APPROVAL OF AN APPLICATION remains Management's (unchanged).

namespace App\Services\Forms;

use App\Models\User;

final class FormPermissions
{
    /** Abilities every Registration Officer and Lead holds (plus Management). */
    public const PUBLISHER_ABILITIES = ['publish', 'unpublish', 'toggle_enabled', 'edit_published_settings'];
    public const PUBLISHER_ROLES = ['registration_member', 'registration_lead'];

    public static function can(?User $user, string $ability): bool
    {
        if (! $user) {
            return false;
        }
        if ($user->role === 'admin') {
            return true;   // Management: full access and oversight
        }
        if ($ability === 'approve_applications') {
            return false;  // final approval of an application is Management's decision; officers RECOMMEND (RegistrationApprovalService)
        }
        if (in_array($ability, self::PUBLISHER_ABILITIES, true)) {
            return in_array($user->role, self::PUBLISHER_ROLES, true);
        }

        return in_array($user->role, (array) config("forms.abilities.$ability", []), true);
    }

    public static function authorize(?User $user, string $ability, string $message = 'You do not have permission to do this.'): void
    {
        abort_unless(self::can($user, $ability), 403, $message);
    }

    /** What the workspace may show / enable for this user (the server still re-checks every action). */
    public static function summary(?User $user): array
    {
        $out = ['approve_applications' => self::can($user, 'approve_applications')];
        foreach (array_merge(self::PUBLISHER_ABILITIES, array_keys((array) config('forms.abilities'))) as $a) {
            $out[$a] = self::can($user, $a);
        }
        return $out;
    }
}
