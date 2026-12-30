<?php

namespace App\Services\Utility;

use Illuminate\Support\Facades\DB;

final class UtilityEnvironment
{
    public static function live(): bool
    {
        return config('utility.environment') === 'LIVE';
    }

    public static function enabled(): bool
    {
        return config('utility.enabled') === true
            && is_string(config('utility.token')) && filled(config('utility.token'))
            && match (config('utility.environment')) {
                'LIVE' => app()->environment('production'),
                'UAT' => app()->environment('local', 'testing', 'staging', 'uat'),
                default => false,
            };
    }

    public static function allows(int $agency): bool
    {
        if (! self::enabled()) {
            return false;
        }

        $flags = DB::table('incorporation_details')->where('UserSysId', $agency)
            ->limit(2)->pluck('IsProd');

        return $flags->count() === 1 && (string) $flags->first() === (self::live() ? '1' : '0');
    }

    public static function matchingAgencies(): \Illuminate\Database\Query\Builder
    {
        return DB::table('incorporation_details')->select('UserSysId')
            ->groupBy('UserSysId')
            ->havingRaw('COUNT(*) = 1 AND MAX(IsProd) = ?', [self::live() ? 1 : 0]);
    }

    public static function quoteKey(string $reference): string
    {
        return 'utility:'.config('utility.environment').':'.$reference;
    }
}
