<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('utility_transactions', function (Blueprint $t) {
            $t->id();
            $t->string('client_id', 32)->unique();
            $t->unsignedBigInteger('AgencyID');
            $t->unsignedBigInteger('customer_id');
            $t->unsignedBigInteger('program_id');
            $t->string('service', 32);
            $t->text('subscriber');
            $t->unsignedInteger('provider_id');
            $t->string('operator');
            $t->unsignedBigInteger('amount_paise');
            $t->string('status', 20);
            $t->string('payid')->nullable();
            $t->string('operator_ref')->nullable();
            $t->decimal('provider_profit', 14, 2)->nullable();
            $t->json('benefit')->nullable();
            $t->unsignedBigInteger('cashback_paise')->default(0);
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamps();
            $t->index(['AgencyID', 'customer_id', 'service', 'status'], 'utility_customer_status');
            $t->index(['status', 'updated_at'], 'utility_pending');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('utility_transactions');
    }
};
