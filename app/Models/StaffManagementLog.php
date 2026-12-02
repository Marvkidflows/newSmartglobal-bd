<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only Management audit of staff-management actions. */
class StaffManagementLog extends Model
{
    public const UPDATED_AT = null;
    protected $guarded = ['id'];
    protected $casts = ['details' => 'array', 'created_at' => 'datetime'];

    public function actor() { return $this->belongsTo(User::class, 'actor_id'); }
    public function target() { return $this->belongsTo(User::class, 'target_user_id'); }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Staff management history is append-only.'));
        static::deleting(fn () => throw new \LogicException('Staff management history is append-only.'));
    }
}
