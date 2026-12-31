<?php

use App\Services\NotifyMasterBellIcon;
use App\Services\Utility\UtilityEnvironment;
use App\Services\Utility\UtilityOrders;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function () {
    $orders = app(UtilityOrders::class);
    if (! $orders->provider->enabled()) {
        return;
    }
    $due = DB::table('utility_transactions')
        ->whereIn('AgencyID', UtilityEnvironment::matchingAgencies())
        ->whereIn('service', UtilityOrders::services())
        ->where('updated_at', '<', now()->subMinute())
        ->oldest('updated_at')->limit(10);
    (clone $due)->where('status', 'awaiting_payment')
        ->where('created_at', '>=', now()->subDay())
        ->get()
        ->each(fn ($order) => $orders->verifyPayment($order));
    $due->where('status', 'pending')->get()
        ->each(fn ($order) => $orders->reconcile($order));
})->name('utility:reconcile')->everyMinute()->withoutOverlapping(10);

Schedule::command('vouchers:expire-pending')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->appendOutputTo(storage_path('logs/voucher-expire.log'));

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(fn () => NotifyMasterBellIcon::prune())->daily();

Schedule::command('swipes:prune')
    ->dailyAt('02:00')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(120)
    ->onOneServer()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/swipe-cleanup.log'));

Schedule::command('settlement:generate')
    ->dailyAt('02:00')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(60)      // skip if a previous run is still going
    ->onOneServer()               // needs a cache driver with locks (redis/database/memcached)
    ->appendOutputTo(storage_path('logs/settlement.log'));

// Support tickets: SLA warnings / breaches, auto-escalate to admin, auto-close resolved tickets
Schedule::command('support:monitor-sla')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)      // skip if the previous run is still going
    ->onOneServer()
    ->appendOutputTo(storage_path('logs/support-sla.log'));

// Schedule::command('scratch-cards:expire')->hourly()->withoutOverlapping();
Schedule::command('scratch-cards:expire')
    ->hourly()
    ->withoutOverlapping(50)
    ->appendOutputTo(storage_path('logs/scratch-expire.log'));
