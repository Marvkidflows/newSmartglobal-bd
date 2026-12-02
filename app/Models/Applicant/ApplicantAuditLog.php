<?php
// LOCATION: app/Models/Applicant/ApplicantAuditLog.php — append-only audit record. No foreign key to the application (retention-safe); keeps the application reference and the actor snapshot.

namespace App\Models\Applicant;

use Illuminate\Database\Eloquent\Model;

class ApplicantAuditLog extends Model
{
    protected $table = 'applicant_audit_logs';
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = ['details' => 'array', 'created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Audit records are append-only.'));
        static::deleting(fn () => throw new \LogicException('Audit records are append-only.'));
    }

    public function newEloquentBuilder($query): AppendOnlyBuilder { return new AppendOnlyBuilder($query); }

    /** Application may no longer exist (retention): callers must tolerate null and use application_reference. */
    public function application() { return $this->belongsTo(ApplicantApplication::class, 'application_id'); }
}
