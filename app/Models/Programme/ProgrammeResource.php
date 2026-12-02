<?php
// LOCATION: app/Models/Programme/ProgrammeResource.php

namespace App\Models\Programme;

use Illuminate\Database\Eloquent\Model;

class ProgrammeResource extends Model
{
    protected $table = 'programme_resources';
    protected $guarded = ['id'];   // always created from explicit arrays built by services/controllers (never raw request data)
    protected $casts = ['is_published'=>'boolean'];
}
