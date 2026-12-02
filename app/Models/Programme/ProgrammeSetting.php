<?php
// LOCATION: app/Models/Programme/ProgrammeSetting.php

namespace App\Models\Programme;

use Illuminate\Database\Eloquent\Model;

class ProgrammeSetting extends Model
{
    protected $table = 'programme_settings';
    protected $guarded = ['id'];   // always created from explicit arrays built by services/controllers (never raw request data)
    protected $casts = ['registration_opens_at'=>'datetime','registration_closes_at'=>'datetime','progress_rule'=>'array','features'=>'array'];
}
