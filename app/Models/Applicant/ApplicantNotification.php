<?php
// LOCATION: app/Models/Applicant/ApplicantNotification.php

namespace App\Models\Applicant;

use Illuminate\Database\Eloquent\Model;

class ApplicantNotification extends Model
{
    protected $table = 'applicant_notifications';
    protected $guarded = ['id'];   // always created from explicit arrays built by services/controllers (never raw request data)
    protected $casts = ['read_at'=>'datetime'];
}
