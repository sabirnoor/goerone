<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupportTicket extends Model
{
    protected $table = 'support_tickets';
    protected $guarded = ['id'];

    public const NEW = 'new';
    public const ASSIGNED = 'assigned';
    public const IN_PROGRESS = 'in_progress';
    public const AWAITING_CUSTOMER = 'awaiting_customer';
    public const AWAITING_VENDOR = 'awaiting_vendor';
    public const ESCALATED = 'escalated';
    public const RESOLUTION_PROPOSED = 'resolution_proposed';
    public const RESOLVED = 'resolved';
    public const CLOSED = 'closed';
    public const REOPENED = 'reopened';

    /** not counted as workload, not watched by SLA */
    public const FINISHED = [self::RESOLVED, self::CLOSED];

    protected $casts = [
        'requires_admin_approval' => 'boolean',
        'first_response_due_at' => 'datetime', 'resolution_due_at' => 'datetime', 'escalation_due_at' => 'datetime',
        'first_response_at' => 'datetime', 'sla_warned_at' => 'datetime', 'sla_breached_at' => 'datetime',
        'escalated_at' => 'datetime', 'resolved_at' => 'datetime', 'closed_at' => 'datetime',
    ];

    public function category() { return $this->belongsTo(SupportCategory::class, 'category_id'); }
    public function subcategory() { return $this->belongsTo(SupportCategory::class, 'subcategory_id'); }
    public function department() { return $this->belongsTo(SupportDepartment::class, 'department_id'); }
    public function store() { return $this->belongsTo(Store::class, 'store_id'); }
    public function customer() { return $this->belongsTo(User::class, 'customer_id'); }
    public function assignee() { return $this->belongsTo(User::class, 'assigned_to'); }
    public function relationshipManager() { return $this->belongsTo(User::class, 'relation_manager_id'); }
    public function messages() { return $this->hasMany(SupportTicketMessage::class, 'ticket_id'); }
    public function history() { return $this->hasMany(SupportTicketHistory::class, 'ticket_id'); }

    public function isFinished(): bool { return in_array($this->status, self::FINISHED, true); }
}