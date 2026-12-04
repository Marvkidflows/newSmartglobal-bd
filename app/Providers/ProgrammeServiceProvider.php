<?php
// LOCATION: app/Providers/ProgrammeServiceProvider.php
//
// Abilities for programme DASHBOARD administration (not application approval, which belongs to the Central Registration system). They sit INSIDE the existing Registration Team gate (registration.team admits registration_member,
// registration_lead and admin); they narrow it, they never widen it. Financial and MarvFlow staff are not in any list, so they are denied by default.

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class ProgrammeServiceProvider extends ServiceProvider
{
    // Management decision (4 Dec 2026): Registration Officers and Leads have the SAME programme permissions. Management keeps its own
    // Management-only abilities (issue benefits, activate benefit rules), plus plans and final approvals elsewhere.
    public const ABILITIES = [
        'programme.view'             => ['registration_member', 'registration_lead', 'admin'],   // participants, applications, activity, support
        'programme.review'           => ['registration_member', 'registration_lead', 'admin'],   // move an application to under_review / pending_information, review tasks, answer support
        'programme.manage-content'   => ['registration_member', 'registration_lead', 'admin'],                         // tasks, announcements, resources, programme information, notifications
        'programme.decide-benefit'   => ['registration_member', 'registration_lead', 'admin'],                         // record eligible / approved / declined (only when the benefit's rules are active)
        'programme.issue-benefit'    => ['admin'],                                              // record "issued" — Management only
        'programme.manage-settings'  => ['registration_member', 'registration_lead', 'admin'],                         // registration window, support contact, feature switches
        'programme.manage-rules'     => ['admin'],                                              // activate a benefit's rules / set the progress rule — Management only
    ];

    public function register(): void
    {
        // Applicant document storage: Cloudinary transport is bound here so tests can swap it; nothing else in SSI uses these bindings.
        $this->app->bind(\App\Services\Applicant\Storage\CloudinaryRawClient::class, \App\Services\Applicant\Storage\SdkCloudinaryRawClient::class);
    }

    public function boot(): void
    {
        foreach (self::ABILITIES as $ability => $roles) {
            Gate::define($ability, fn ($user) => $user instanceof User && in_array($user->role, $roles, true));
        }
    }
}
