<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Where a migrated Registration document came from, and what happened to its original. Never deleted. */
class RegistrationDocumentMigration extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['copied_at' => 'datetime', 'original_deleted_at' => 'datetime', 'attempts' => 'integer'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('Migration records are retained.'));
    }
}
