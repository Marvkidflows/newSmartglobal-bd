<?php
// LOCATION: app/Models/Applicant/ApplicantApplication.php

namespace App\Models\Applicant;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class ApplicantApplication extends Model
{
    protected $table = 'applicant_applications';
    protected $guarded = ['id'];
    protected $casts = ['profile' => 'array', 'submitted_at' => 'datetime'];

    /** The ONLY statuses and the ONLY moves between them. The timeline never invents a stage outside this map. */
    public const STATUSES = ['application_submitted', 'under_review', 'pending_information', 'profile_verification', 'department_assignment', 'approved', 'rejected', 'closed'];
    public const TRANSITIONS = [
        'application_submitted' => ['under_review'],
        'under_review'          => ['pending_information', 'profile_verification', 'rejected'],
        'pending_information'   => ['under_review'],
        'profile_verification'  => ['pending_information', 'department_assignment', 'rejected'],
        'department_assignment' => ['pending_information', 'approved', 'rejected'],
        'approved'              => ['closed'],
        'rejected'              => ['closed'],
        'closed'                => [],
    ];
    public const ONBOARDING_STAGES = ['none', 'initiated', 'approved', 'account_activated'];

    protected static function booted(): void
    {
        // Deleting/archiving an application never touches its audit history; the deletion itself is recorded (reference + id snapshot).
        static::deleting(function (self $a) {
            ApplicantAuditLog::create(['application_id' => $a->id, 'application_reference' => $a->reference, 'actor_type' => 'system', 'action' => 'application.deleted',
                'details' => ['opportunity' => $a->opportunity, 'status' => $a->status], 'created_at' => now()]);
        });
    }

    public function account() { return $this->belongsTo(ApplicantAccount::class, 'account_id'); }
    public function officer() { return $this->belongsTo(User::class, 'assigned_officer_id'); }
    public function history() { return $this->hasMany(ApplicantStatusHistory::class, 'application_id')->orderBy('id'); }
    public function revisions() { return $this->hasMany(ApplicantProfileRevision::class, 'application_id')->orderBy('id'); }
    public function changeRequests() { return $this->hasMany(ApplicantChangeRequest::class, 'application_id')->orderByDesc('id'); }
    public function messages() { return $this->hasMany(ApplicantMessage::class, 'application_id')->orderBy('id'); }
    public function documents() { return $this->hasMany(ApplicantDocument::class, 'application_id')->orderByDesc('id'); }
    public function isFinal(): bool { return in_array($this->status, ['rejected', 'closed'], true); }
}
