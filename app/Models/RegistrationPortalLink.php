<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Management-controlled link: Registration application -> programme enrolment | Applicant Portal application. One per (submission, target). */
class RegistrationPortalLink extends Model
{
    public const TARGET_PROGRAMME = 'programme';
    public const TARGET_APPLICANT_PORTAL = 'applicant_portal';

    protected $guarded = ['id'];
    protected $casts = ['linked_at' => 'datetime'];

    public function submission() { return $this->belongsTo(RegistrationFormSubmission::class, 'submission_id'); }
    public function actor() { return $this->belongsTo(User::class, 'actor_id'); }

    public function present(): array
    {
        return [
            'id' => $this->id, 'target' => $this->target, 'programme_key' => $this->programme_key, 'target_reference' => $this->target_reference,
            'account_type' => $this->account_type, 'status' => $this->status, 'outcome' => $this->outcome,
            'actor' => $this->actor?->name, 'linked_at' => $this->linked_at?->toIso8601String(), 'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
