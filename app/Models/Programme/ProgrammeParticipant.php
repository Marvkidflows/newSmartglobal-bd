<?php
// LOCATION: app/Models/Programme/ProgrammeParticipant.php — separate identity; NOT an investor and NOT a `users` row.

namespace App\Models\Programme;

use App\Models\Concerns\PortalIdentity;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class ProgrammeParticipant extends Authenticatable
{
    use HasApiTokens, PortalIdentity;

    public const PORTAL_ROLE = 'programme_participant';
    public const TOKEN_ABILITY = 'programme-participant';

    protected $table = 'programme_participants';
    protected $fillable = ['full_name', 'email', 'phone', 'password'];   // status is set only by server code (forceFill)
    protected $hidden = ['password', 'remember_token'];
    protected $casts = ['password' => 'hashed', 'last_login_at' => 'datetime'];

    public function enrolments() { return $this->hasMany(ProgrammeEnrolment::class, 'participant_id'); }

    /**
     * Investor-linked participant (Dec 2026): created for an application submitted while signed in to the Investor Portal. It has NO e-mail login and
     * NO usable password; it is opened only through that investor's own Investor Portal session (InvestorProgrammeAccessController).
     * investor_user_id is set by server code only (forceFill), from the submission's authenticated channel — never from an e-mail match.
     */
    public function investor() { return $this->belongsTo(\App\Models\User::class, 'investor_user_id'); }
    public function isInvestorLinked(): bool { return $this->investor_user_id !== null; }
    /** Display name: an investor-linked participant shows the investor's current name. */
    public function displayName(): string { return (string) ($this->isInvestorLinked() ? ($this->investor?->name ?: $this->full_name) : $this->full_name); }
    public function contactEmail(): ?string { return $this->isInvestorLinked() ? $this->investor?->email : $this->email; }
    public function notifications() { return $this->hasMany(ProgrammeNotification::class, 'participant_id'); }
}
