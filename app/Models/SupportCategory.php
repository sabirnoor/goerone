<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupportCategory extends Model
{
    protected $table = 'support_categories';
    protected $guarded = ['id'];
    protected $casts = ['is_active' => 'boolean', 'requires_admin_approval' => 'boolean'];

    public function parent() { return $this->belongsTo(self::class, 'parent_id'); }
    public function children() { return $this->hasMany(self::class, 'parent_id')->orderBy('sort_order'); }
    public function department() { return $this->belongsTo(SupportDepartment::class, 'department_id'); }
}