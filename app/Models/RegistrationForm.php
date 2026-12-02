<?php
// LOCATION: app/Models/RegistrationForm.php   (NEW — Central Form Management System)
// One configurable public / investor-dashboard form (recruitment profile, programme, opportunity ...). Created and managed by the Registration
// Team; nothing about any programme is hardcoded.

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RegistrationForm extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'opens_at' => 'datetime', 'closes_at' => 'datetime', 'archived_at' => 'datetime', 'window_start_date' => 'date:Y-m-d', 'window_end_date' => 'date:Y-m-d',
        'enabled' => 'boolean', 'visibility_public' => 'boolean', 'visibility_investor' => 'boolean',
        'version' => 'integer',
        'submitted_for_approval_at' => 'datetime', 'approved_at' => 'datetime', 'published_at' => 'datetime', 'unpublished_at' => 'datetime',
    ];

    public function fields(): HasMany { return $this->hasMany(RegistrationFormField::class, 'form_id')->orderBy('sort_order')->orderBy('id'); }
    public function events(): HasMany { return $this->hasMany(RegistrationFormEvent::class, 'form_id')->orderBy('id'); }
    public function versions(): HasMany { return $this->hasMany(RegistrationFormVersion::class, 'form_id')->orderBy('version'); }
    public function submissions(): HasMany { return $this->hasMany(RegistrationFormSubmission::class, 'form_id'); }
    public function flyer(): BelongsTo { return $this->belongsTo(RegistrationFormMedia::class, 'flyer_media_id'); }
    public function banner(): BelongsTo { return $this->belongsTo(RegistrationFormMedia::class, 'banner_media_id'); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }

    /**
     * open | opens_soon | closed | unavailable (not published, or switched off).
     * `closes_at` is exclusive: at exactly closes_at the form is closed; at exactly opens_at it is open.
     */
    public function isArchived(): bool { return $this->status === 'archived'; }

    public function availability(?CarbonInterface $now = null): string
    {
        if ($this->status !== 'published' || ! $this->enabled) {
            return 'unavailable';
        }
        $now ??= now();
        if ($this->opens_at && $now->lt($this->opens_at)) {
            return 'opens_soon';
        }
        if ($this->closes_at && $now->gte($this->closes_at)) {
            return 'closed';
        }
        return 'open';
    }

    /** The single rule every submission path uses. $audience: 'public' | 'investor'. */
    public function acceptsApplications(string $audience = 'public', ?CarbonInterface $now = null): bool
    {
        if ($this->availability($now) !== 'open') {
            return false;
        }
        return $audience === 'investor' ? (bool) $this->visibility_investor : (bool) $this->visibility_public;
    }

    /** Registration records are retained for audit: they are never hard-deleted. Archive the form instead. */
    protected static function booted(): void
    {
        static::deleting(function () {
            throw new \LogicException('Registration records are retained and cannot be deleted.');
        });
    }
}
