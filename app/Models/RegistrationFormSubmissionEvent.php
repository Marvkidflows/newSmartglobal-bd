<?php
// LOCATION: app/Models/RegistrationFormSubmissionEvent.php   (NEW — Central Form Management System)
// Append-only activity / decision history of an application. visibility 'staff' = internal (notes, assignments, document views ...);
// 'applicant' = also shown to the applicant. Internal notes are events with visibility 'staff' and are never returned by applicant endpoints.

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RegistrationFormSubmissionEvent extends Model
{
    public const UPDATED_AT = null;
    protected $guarded = ['id'];
    protected $casts = ['meta' => 'array'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Application history is append-only.'));
        static::deleting(fn () => throw new \LogicException('Application history cannot be deleted.'));
    }
}
