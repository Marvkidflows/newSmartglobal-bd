<?php
// LOCATION: app/Models/RegistrationFormEvent.php   (NEW — Central Form Management System)
// Append-only audit of form lifecycle actions (create, edit, duplicate, submit for approval, approve/publish, reject, unpublish, enable/disable ...).

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RegistrationFormEvent extends Model
{
    public const UPDATED_AT = null;
    protected $guarded = ['id'];
    protected $casts = ['meta' => 'array'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Form audit events are append-only.'));
        static::deleting(fn () => throw new \LogicException('Form audit events cannot be deleted.'));
    }
}
