<?php
// LOCATION: app/Models/Programme/ProgrammeNeed.php   (NEW — needs calendar)
namespace App\Models\Programme;

use Illuminate\Database\Eloquent\Model;

class ProgrammeNeed extends Model
{
    protected $fillable = ['enrolment_id', 'title', 'needed_on', 'note'];
    protected $casts = ['needed_on' => 'date:Y-m-d'];

    public function enrolment() { return $this->belongsTo(ProgrammeEnrolment::class, 'enrolment_id'); }
}
