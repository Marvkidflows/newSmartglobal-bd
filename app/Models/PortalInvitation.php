<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One-time set-password invitation for a programme participant or Applicant Portal account. Only the SHA-256 of the token is stored. */
class PortalInvitation extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['token_hash'];
    protected $casts = ['expires_at' => 'datetime', 'accepted_at' => 'datetime', 'revoked_at' => 'datetime'];

    public function isUsable(): bool
    {
        return $this->accepted_at === null && $this->revoked_at === null && $this->expires_at->isFuture();
    }
}
