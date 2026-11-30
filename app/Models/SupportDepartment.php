<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupportDepartment extends Model
{
    protected $table = 'support_departments';
    protected $guarded = ['id'];
    protected $casts = ['is_active' => 'boolean'];

    public function staff() { return $this->hasMany(SupportDepartmentStaff::class, 'department_id'); }
}