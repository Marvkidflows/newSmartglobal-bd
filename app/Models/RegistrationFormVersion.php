<?php
// LOCATION: app/Models/RegistrationFormVersion.php   (NEW — Central Form Management System)
// Immutable copy of a form as it was published.

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RegistrationFormVersion extends Model
{
    public const UPDATED_AT = null;
    protected $guarded = ['id'];
    protected $casts = ['snapshot' => 'array', 'published_at' => 'datetime', 'version' => 'integer'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Published form versions are immutable.'));
        static::deleting(fn () => throw new \LogicException('Published form versions cannot be deleted.'));
    }
}
