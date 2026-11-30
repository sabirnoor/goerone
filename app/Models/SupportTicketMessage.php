<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupportTicketMessage extends Model
{
    protected $table = 'support_ticket_messages';
    protected $guarded = ['id'];
    protected $casts = ['is_internal' => 'boolean'];

    public function ticket() { return $this->belongsTo(SupportTicket::class, 'ticket_id'); }
}