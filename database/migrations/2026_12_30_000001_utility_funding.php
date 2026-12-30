<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('utility_transactions', function (Blueprint $table) {
            $table->unsignedInteger('wallet_paise')->default(0);
            $table->unsignedInteger('reward_paise')->default(0);
            $table->timestamp('funded_at')->nullable();
        });
    }
};
