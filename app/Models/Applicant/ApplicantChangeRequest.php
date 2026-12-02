<?php
// LOCATION: app/Models/Applicant/ApplicantChangeRequest.php

namespace App\Models\Applicant;

use Illuminate\Database\Eloquent\Model;

class ApplicantChangeRequest extends Model
{
    protected $table = 'applicant_change_requests';
    protected $guarded = ['id'];   // always created from explicit arrays built by services/controllers (never raw request data)
    protected $casts = ['fields'=>'array','responded_at'=>'datetime'];

    public function application() { return $this->belongsTo(ApplicantApplication::class, 'application_id'); }
}
