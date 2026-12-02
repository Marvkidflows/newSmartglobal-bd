<?php
// LOCATION: app/Models/Programme/ProgrammeTask.php

namespace App\Models\Programme;

use Illuminate\Database\Eloquent\Model;

class ProgrammeTask extends Model
{
    protected $table = 'programme_tasks';
    protected $guarded = ['id'];   // always created from explicit arrays built by services/controllers (never raw request data)
    protected $casts = ['due_at'=>'datetime','requires_review'=>'boolean'];
    public function assignments() { return $this->hasMany(ProgrammeTaskAssignment::class, 'task_id'); }
}
