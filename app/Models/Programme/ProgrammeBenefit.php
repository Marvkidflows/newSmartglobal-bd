<?php
// LOCATION: app/Models/Programme/ProgrammeBenefit.php

namespace App\Models\Programme;

use Illuminate\Database\Eloquent\Model;

class ProgrammeBenefit extends Model
{
    protected $table = 'programme_benefits';
    protected $guarded = ['id'];   // always created from explicit arrays built by services/controllers (never raw request data)
    protected $casts = ['advertised_on_flyer'=>'boolean','rules_active'=>'boolean'];
    public function decisions() { return $this->hasMany(ProgrammeBenefitDecision::class, 'benefit_id'); }
}
