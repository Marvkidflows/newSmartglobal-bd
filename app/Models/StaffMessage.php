<?php
// LOCATION: app/Models/StaffMessage.php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class StaffMessage extends Model
{
    use HasFactory;

    // channel: 'financial' (default — the original Admin <-> Financial channel) | 'registration' (Admin <-> Registration Team, Dec 2026).
    protected $fillable = ['sender_id', 'subject', 'body', 'body_html', 'channel', 'conversation_id', 'recipient_scope', 'recipient_id', 'kind', 'context_type', 'context_id'];

    public function sender()
    {
        return $this->belongsTo(User::class, 'sender_id');
    }
}
