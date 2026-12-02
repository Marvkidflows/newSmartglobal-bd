<?php
// LOCATION: app/Models/Applicant/ApplicantMessage.php

namespace App\Models\Applicant;

use Illuminate\Database\Eloquent\Model;

class ApplicantMessage extends Model
{
    protected $table = 'applicant_messages';
    protected $guarded = ['id'];   // always created from explicit arrays built by services/controllers (never raw request data)
    protected $casts = ['read_at'=>'datetime'];
}
