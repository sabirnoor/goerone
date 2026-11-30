<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupportSlaRule extends Model
{
    public const PRIORITIES = ['low', 'medium', 'high', 'critical'];

    protected $table = 'support_sla_rules';
    protected $guarded = ['id'];
    protected $casts = ['is_active' => 'boolean'];
}