<?php
// LOCATION: app/Models/Applicant/ApplicantDocument.php

namespace App\Models\Applicant;

use Illuminate\Database\Eloquent\Model;

class ApplicantDocument extends Model
{
    protected $table = 'applicant_documents';
    protected $guarded = ['id'];   // always created from explicit arrays built by services/controllers (never raw request data)
    protected $casts = ['is_current' => 'boolean', 'reviewed_at' => 'datetime'];
    /** Storage location and integrity data never leave the server in ANY JSON (applicant or staff): documents are only reachable through authorised download routes. */
    protected $hidden = ['path', 'storage_driver', 'sha256'];

    public function application() { return $this->belongsTo(ApplicantApplication::class, 'application_id'); }
}
