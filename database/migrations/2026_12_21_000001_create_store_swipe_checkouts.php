<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_swipe_checkouts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agency_id');
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('customer_id');
            $table->string('reference', 100);
            $table->unsignedBigInteger('reward_id')->nullable();
            $table->decimal('bill_amount', 15, 2);
            $table->decimal('discount', 15, 2);
            $table->string('reason_code', 32);
            $table->dateTime('expires_at');
            $table->unsignedBigInteger('redemption_id')->nullable();
            $table->boolean('reward_applied')->nullable();
            $table->timestamps();
            $table->unique(['agency_id', 'store_id', 'reference'], 'swipe_reference');
            $table->index(['agency_id', 'store_id', 'customer_id', 'expires_at'], 'swipe_holds');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_swipe_checkouts');
    }
};
