<?php
// LOCATION: app/Models/Programme/ProgrammeSupportRequest.php

namespace App\Models\Programme;

use Illuminate\Database\Eloquent\Model;

class ProgrammeSupportRequest extends Model
{
    protected $table = 'programme_support_requests';
    protected $guarded = ['id'];   // always created from explicit arrays built by services/controllers (never raw request data)
    protected $casts = ['replied_at'=>'datetime'];

    // Used by ProgrammeStaffController::supportRequests() / replySupport() (eager-loaded); it was missing, so staff support listing failed.
    public function enrolment() { return $this->belongsTo(ProgrammeEnrolment::class, 'enrolment_id'); }
}
