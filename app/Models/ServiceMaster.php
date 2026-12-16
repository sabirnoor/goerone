<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ServiceMaster extends Model
{
    protected $fillable = ['AgencyID', 'service_name', 'service_code', 'status', 'created_by', 'updated_by'];

    protected $casts = ['status' => 'boolean'];

    public static function generateCode(int $agency, string $name): string
    {
        $base = strtoupper(Str::slug($name, '_'));
        $base = $base === '' ? 'SERVICE' : substr($base, 0, 40);
        $code = $base;
        for ($i = 2; static::where('AgencyID', $agency)->where('service_code', $code)->exists(); $i++) {
            $suffix = '_'.$i;
            $code = substr($base, 0, 40 - strlen($suffix)).$suffix;
        }

        return $code;
    }

    // Retiring a service must not strand previously purchased vouchers.
    public static function billOptions(Store $store)
    {
        return static::where('AgencyID', $store->AgencyID)
            ->where(fn ($q) => $q->where('status', true)->orWhereIn('id',
                Vouchers::where('AgencyID', $store->AgencyID)->where('store_id', $store->id)
                    ->whereNotNull('service_id')->select('service_id')
            ));
    }
}
