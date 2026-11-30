<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only audit trail. */
class SupportTicketHistory extends Model
{
    public $timestamps = false;
    protected $table = 'support_ticket_history';
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Ticket history is append-only.'));
        static::deleting(fn () => throw new \LogicException('Ticket history is append-only.'));
    }
}