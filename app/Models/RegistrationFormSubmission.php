<?php
// LOCATION: app/Models/RegistrationFormSubmission.php   (NEW — Central Form Management System)
// A public / programme APPLICATION record. It is not an account: it never creates, links to or changes an investor or staff user (the optional
// user_id only records which existing investor applied from the dashboard).

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RegistrationFormSubmission extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['access_token_hash', 'ip_hash'];
    protected $casts = [
        'answers' => 'array', 'fields_snapshot' => 'array', 'form_version' => 'integer',
        'submitted_at' => 'datetime', 'last_applicant_activity_at' => 'datetime', 'last_staff_activity_at' => 'datetime', 'decided_at' => 'datetime',
        'original_answers' => 'array', 'recommended_at' => 'datetime', 'eligibility_snapshot' => 'array',
    ];

    private const REFERENCE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';   // no 0/O, 1/I

    public function form(): BelongsTo { return $this->belongsTo(RegistrationForm::class, 'form_id'); }
    public function assignee(): BelongsTo { return $this->belongsTo(User::class, 'assigned_to'); }
    public function events(): HasMany { return $this->hasMany(RegistrationFormSubmissionEvent::class, 'submission_id')->orderBy('id'); }
    public function files(): HasMany { return $this->hasMany(RegistrationFormFile::class, 'submission_id')->orderBy('id'); }
    public function revisions(): HasMany { return $this->hasMany(RegistrationFormSubmissionRevision::class, 'submission_id')->orderBy('id'); }
    public function portalLinks(): HasMany { return $this->hasMany(RegistrationPortalLink::class, 'submission_id')->orderBy('id'); }
    public function recommender(): BelongsTo { return $this->belongsTo(User::class, 'recommended_by'); }

    public static function generateReference(): string
    {
        do {
            $s = '';
            for ($i = 0; $i < 8; $i++) {
                $s .= self::REFERENCE_ALPHABET[random_int(0, strlen(self::REFERENCE_ALPHABET) - 1)];
            }
            $reference = 'SSI-APP-' . $s;
        } while (self::where('reference', $reference)->exists());

        return $reference;
    }

    public static function newAccessToken(): string
    {
        return bin2hex(random_bytes(16));   // 32 hex chars, shown to the applicant once
    }

    /**
     * Access code for a submission made with a client idempotency key. Derived (HMAC with the server secret), so a retried request can be answered
     * with the SAME code without the plaintext ever being stored. Same 32-hex format as newAccessToken().
     */
    public static function tokenForKey(string $key, int $formId): string
    {
        return substr(hash_hmac('sha256', 'form-access|' . $formId . '|' . $key, (string) config('app.key')), 0, 32);
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function tokenMatches(string $token): bool
    {
        return hash_equals((string) $this->access_token_hash, self::hashToken($token));
    }

    /** Registration records are retained for audit: they are never hard-deleted. Archive the form instead. */
    protected static function booted(): void
    {
        static::deleting(function () {
            throw new \LogicException('Registration records are retained and cannot be deleted.');
        });
    }
}
