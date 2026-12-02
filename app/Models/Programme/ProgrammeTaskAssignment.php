<?php
// LOCATION: app/Models/Programme/ProgrammeTaskAssignment.php

namespace App\Models\Programme;

use Illuminate\Database\Eloquent\Model;

class ProgrammeTaskAssignment extends Model
{
    protected $table = 'programme_task_assignments';
    protected $guarded = ['id'];   // always created from explicit arrays built by services/controllers (never raw request data)
    protected $casts = ['submitted_at'=>'datetime','completed_at'=>'datetime'];
    public function task() { return $this->belongsTo(ProgrammeTask::class, 'task_id'); }
    public function enrolment() { return $this->belongsTo(ProgrammeEnrolment::class, 'enrolment_id'); }
}
