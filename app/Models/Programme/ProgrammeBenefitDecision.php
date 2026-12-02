<?php
// LOCATION: app/Models/Programme/ProgrammeBenefitDecision.php

namespace App\Models\Programme;

use Illuminate\Database\Eloquent\Model;

class ProgrammeBenefitDecision extends Model
{
    protected $table = 'programme_benefit_decisions';
    protected $guarded = ['id'];   // always created from explicit arrays built by services/controllers (never raw request data)
    public function benefit() { return $this->belongsTo(ProgrammeBenefit::class, 'benefit_id'); }
}
