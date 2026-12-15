<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Payment sound chosen on a partner-app phone (chime | cash | coins | bell | default; null = chime). */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('push_device_tokens') || Schema::hasColumn('push_device_tokens', 'sound')) return;
        Schema::table('push_device_tokens', function (Blueprint $t) {
            $t->string('sound', 20)->nullable()->after('platform');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('push_device_tokens', 'sound')) {
            Schema::table('push_device_tokens', fn (Blueprint $t) => $t->dropColumn('sound'));
        }
    }
};
