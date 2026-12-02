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
    public function notifications() { return $this->hasMany(ProgrammeNotification::class, 'participant_id'); }
}
