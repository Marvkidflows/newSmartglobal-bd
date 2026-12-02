<?php
// LOCATION: app/Models/Programme/ProgrammeAuditLog.php

namespace App\Models\Programme;

use Illuminate\Database\Eloquent\Model;

class ProgrammeAuditLog extends Model
{
    protected $table = 'programme_audit_logs';
    protected $guarded = ['id'];   // always created from explicit arrays built by services/controllers (never raw request data)
    public $timestamps = false;
    protected $casts = ['details'=>'array','created_at'=>'datetime'];
}
