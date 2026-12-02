<?php
// LOCATION: app/Models/Applicant/ApplicantProfileRevision.php

namespace App\Models\Applicant;

use Illuminate\Database\Eloquent\Model;

class ApplicantProfileRevision extends Model
{
    protected $table = 'applicant_profile_revisions';
    protected $guarded = ['id'];   // always created from explicit arrays built by services/controllers (never raw request data)
    public $timestamps = false;
    protected $casts = ['previous'=>'array','current'=>'array','created_at'=>'datetime'];
}
