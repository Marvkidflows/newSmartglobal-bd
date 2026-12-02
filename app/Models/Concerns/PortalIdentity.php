<?php
// LOCATION: app/Models/Concerns/PortalIdentity.php
//
// Shared by ProgrammeParticipant and ApplicantAccount. Sanctum can authenticate ANY tokenable model, so a portal token would otherwise reach code
// that calls $user->isInvestor() / ->role on the existing authenticated routes. These answers make every existing role gate (admin, financial,
// marvflow, registration.team, investor) refuse a portal identity by default, even before the abilities check.

namespace App\Models\Concerns;

trait PortalIdentity
{
    public function getRoleAttribute(): string { return static::PORTAL_ROLE; }
    public function isAdmin(): bool { return false; }
    public function isInvestor(): bool { return false; }
    public function isFinancial(): bool { return false; }
    public function isMarvflowMember(): bool { return false; }
    public function isMarvflowLead(): bool { return false; }
    public function isMarvflow(): bool { return false; }
    public function isRegistrationTeam(): bool { return false; }
    public function isActive(): bool { return ($this->attributes['status'] ?? 'active') === 'active'; }
    public function isSuspended(): bool { return ($this->attributes['status'] ?? '') === 'suspended'; }
}
