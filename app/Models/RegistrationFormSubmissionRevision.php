<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only record of a staff correction to an application answer. The as-submitted values stay in submissions.original_answers. */
class RegistrationFormSubmissionRevision extends Model
{
    public const UPDATED_AT = null;
    protected $guarded = ['id'];
    protected $casts = ['old_value' => 'array', 'new_value' => 'array', 'created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Revision history is append-only.'));
        static::deleting(fn () => throw new \LogicException('Revision history is append-only.'));
    }
}
