<?php
// LOCATION: app/Models/Programme/ProgrammeEnrolment.php — one application for ONE programme. programme_key is server-set and immutable after creation.

namespace App\Models\Programme;

use Illuminate\Database\Eloquent\Model;

class ProgrammeEnrolment extends Model
{
    protected $table = 'programme_enrolments';
    protected $guarded = ['id'];   // created/updated only by ProgrammeEnrolmentService with explicit arrays; request data is never passed in directly
    protected $casts = ['profile' => 'array', 'submitted_at' => 'datetime', 'decided_at' => 'datetime'];

    public const STATUSES = ['submitted', 'under_review', 'pending_information', 'approved', 'rejected', 'closed'];

    protected static function booted(): void
    {
        static::updating(function (self $e) {
            if ($e->isDirty('programme_key')) {
                throw new \LogicException('An application cannot be moved to another programme; create a new application instead.');
            }
        });
    }

    public function participant() { return $this->belongsTo(ProgrammeParticipant::class, 'participant_id'); }
    public function assignments() { return $this->hasMany(ProgrammeTaskAssignment::class, 'enrolment_id'); }
    public function decisions() { return $this->hasMany(ProgrammeBenefitDecision::class, 'enrolment_id'); }
    public function activity() { return $this->hasMany(ProgrammeActivityLog::class, 'enrolment_id')->orderByDesc('id'); }
    public function isApproved(): bool { return $this->status === 'approved'; }
}
