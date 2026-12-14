<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FCM device tokens for push notifications (GoerOne customer app + partner app).
 * One row per device token; the owner moves with the token when another
 * account logs in on the same phone.
 *
 * Run only this file:
 *   php artisan migrate --path=database/migrations/2026_12_14_000001_create_push_device_tokens_table.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('push_device_tokens')) {
            return;
        }

        Schema::create('push_device_tokens', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('AgencyID')->nullable();
            $table->string('owner_type', 20);            // customer | store
            $table->unsignedBigInteger('owner_id');
            $table->string('app', 20);                   // customer | partner
            $table->string('platform', 20)->nullable();  // android | ios
            $table->string('token', 255)->unique();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index(['owner_type', 'owner_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_device_tokens');
    }
};
