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

    public static function assigned(int $agency, array $stores)
    {
        $ids = array_unique(array_map('intval', $stores));
        return static::where('AgencyID', $agency)->whereIn('id',
            \Illuminate\Support\Facades\DB::table('store_service_mapping')
                ->where('AgencyID', $agency)->whereIn('store_id', $ids)
                ->groupBy('service_id')->havingRaw('COUNT(DISTINCT store_id) = ?', [count($ids)])
                ->select('service_id'));
    }

    // Retiring a service must not strand previously purchased vouchers.
    public static function billOptions(Store $store)
    {
        return static::where('AgencyID', $store->AgencyID)
            ->where(fn ($q) => $q->whereIn('id', static::assigned($store->AgencyID, [$store->id])->where('status', true)->select('id'))->orWhereIn('id',
                Vouchers::where('AgencyID', $store->AgencyID)->where('store_id', $store->id)
                    ->whereNotNull('service_id')->select('service_id')
            ));
    }
}
