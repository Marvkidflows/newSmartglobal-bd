<?php
// LOCATION: app/Models/Programme/ProgrammeActivityLog.php

namespace App\Models\Programme;

use Illuminate\Database\Eloquent\Model;

class ProgrammeActivityLog extends Model
{
    protected $table = 'programme_activity_logs';
    protected $guarded = ['id'];   // always created from explicit arrays built by services/controllers (never raw request data)
    public $timestamps = false;
    protected $casts = ['created_at'=>'datetime'];
}
