<?php
// LOCATION: app/Services/Forms/FormPermissions.php   (NEW — Central Form Management System)
// Role -> ability map (config/forms.php). ALWAYS enforced in the backend: controllers and services call authorize(); the React app only hides buttons.
// `admin` is Management. Publication authority: Management (admin) ONLY — hard-coded below, not configurable by any environment variable or setting.

namespace App\Services\Forms;

use App\Models\User;

final class FormPermissions
{
    public static function can(?User $user, string $ability): bool
    {
        if (! $user) {
            return false;
        }

        if ($ability === 'publish') {
            return $user->role === 'admin';   // Management only — by design not configurable
        }
        if ($ability === 'approve_applications') {
            // Final approval of an application is Management's decision. Registration Team officers RECOMMEND (see RegistrationApprovalService).
            return $user->role === 'admin';   // Management only — by design not configurable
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
        $out = ['publish' => self::can($user, 'publish'), 'approve_applications' => self::can($user, 'approve_applications')];
        foreach (array_keys((array) config('forms.abilities')) as $a) {
            $out[$a] = self::can($user, $a);
        }
        return $out;
    }
}
