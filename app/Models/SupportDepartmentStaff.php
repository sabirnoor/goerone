<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupportDepartmentStaff extends Model
{
    protected $table = 'support_department_staff';
    protected $guarded = ['id'];
    protected $casts = ['is_available' => 'boolean', 'is_active' => 'boolean'];

    public function department() { return $this->belongsTo(SupportDepartment::class, 'department_id'); }
    public function user() { return $this->belongsTo(User::class, 'user_id'); }
}