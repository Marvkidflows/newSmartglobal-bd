<?php
// LOCATION: app/Models/Applicant/ApplicantStatusHistory.php

namespace App\Models\Applicant;

use Illuminate\Database\Eloquent\Model;

class ApplicantStatusHistory extends Model
{
    protected $table = 'applicant_status_history';
    protected $guarded = ['id'];   // always created from explicit arrays built by services/controllers (never raw request data)
    public $timestamps = false;
    protected $casts = ['created_at'=>'datetime'];
}
