<?php
// LOCATION: app/Models/Applicant/ApplicantAccount.php — recruitment applicant identity. NOT an investor, NOT a staff member, NOT a `users` row.

namespace App\Models\Applicant;

use App\Models\Concerns\PortalIdentity;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class ApplicantAccount extends Authenticatable
{
    use HasApiTokens, PortalIdentity;

    public const PORTAL_ROLE = 'applicant';
    public const TOKEN_ABILITY = 'applicant-portal';

    protected $table = 'applicant_accounts';
    protected $fillable = ['full_name', 'email', 'phone', 'password'];
    protected $hidden = ['password', 'remember_token'];
    protected $casts = ['password' => 'hashed', 'last_login_at' => 'datetime'];

    public function applications() { return $this->hasMany(ApplicantApplication::class, 'account_id'); }
}
