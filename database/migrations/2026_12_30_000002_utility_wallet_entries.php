<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('utility_transactions', function (Blueprint $table) {
            $table->unsignedBigInteger('wallet_topup_id')->nullable()->unique();
            $table->unsignedBigInteger('wallet_debit_id')->nullable()->unique();
            $table->unsignedBigInteger('reward_debit_id')->nullable()->unique();
            $table->timestamp('refunded_at')->nullable();
        });
    }
};
