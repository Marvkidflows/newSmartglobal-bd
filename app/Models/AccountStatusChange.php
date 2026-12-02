<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only history of account-status changes (investor and staff). Never updated or deleted by application code. */
class AccountStatusChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'actor_id', 'actor_role', 'previous_status', 'new_status', 'action', 'reason', 'source', 'ip'];

    protected $casts = ['created_at' => 'datetime'];

    public function user()  { return $this->belongsTo(User::class); }
    public function actor() { return $this->belongsTo(User::class, 'actor_id'); }

    public static function record(User $user, ?string $previous, string $new, string $action, ?User $actor, ?string $reason = null, string $source = 'admin.users', ?string $ip = null): self
    {
        return static::create([
            'user_id' => $user->id, 'actor_id' => $actor?->id, 'actor_role' => $actor?->role,
            'previous_status' => $previous ?: 'active', 'new_status' => $new, 'action' => $action,
            'reason' => $reason !== null ? mb_substr(trim($reason), 0, 2000) : null, 'source' => $source, 'ip' => $ip,
        ]);
    }

    public function present(): array
    {
        return [
            'id' => $this->id, 'action' => $this->action, 'previous_status' => $this->previous_status, 'new_status' => $this->new_status,
            'reason' => $this->reason, 'source' => $this->source, 'created_at' => $this->created_at?->toIso8601String(),
            'actor' => $this->actor ? ['id' => $this->actor->id, 'name' => $this->actor->name, 'role' => $this->actor->role] : null,
        ];
    }
}
