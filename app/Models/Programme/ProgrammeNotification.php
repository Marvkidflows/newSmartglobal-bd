<?php
// LOCATION: app/Models/Programme/ProgrammeNotification.php

namespace App\Models\Programme;

use Illuminate\Database\Eloquent\Model;

class ProgrammeNotification extends Model
{
    protected $table = 'programme_notifications';
    protected $guarded = ['id'];   // always created from explicit arrays built by services/controllers (never raw request data)
    protected $casts = ['read_at'=>'datetime'];
}
