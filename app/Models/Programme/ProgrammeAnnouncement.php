<?php
// LOCATION: app/Models/Programme/ProgrammeAnnouncement.php

namespace App\Models\Programme;

use Illuminate\Database\Eloquent\Model;

class ProgrammeAnnouncement extends Model
{
    protected $table = 'programme_announcements';
    protected $guarded = ['id'];   // always created from explicit arrays built by services/controllers (never raw request data)
    protected $casts = ['is_published'=>'boolean','published_at'=>'datetime','expires_at'=>'datetime'];
}
