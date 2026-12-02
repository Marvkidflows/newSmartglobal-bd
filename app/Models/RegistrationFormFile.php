<?php
// LOCATION: app/Models/RegistrationFormFile.php   (NEW — Central Form Management System)
// A document attached to an application. Lives on a PRIVATE disk under a random name; there is no URL accessor on purpose.

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RegistrationFormFile extends Model
{
    public const UPDATED_AT = null;
    protected $guarded = ['id'];
    protected $hidden = ['disk', 'path', 'sha256', 'encrypted'];
    protected $casts = ['staff_only' => 'boolean', 'encrypted' => 'boolean', 'size_bytes' => 'integer'];

    /** Registration records are retained for audit: they are never hard-deleted. Archive the form instead. */
    protected static function booted(): void
    {
        static::deleting(function () {
            throw new \LogicException('Registration records are retained and cannot be deleted.');
        });
    }
}
