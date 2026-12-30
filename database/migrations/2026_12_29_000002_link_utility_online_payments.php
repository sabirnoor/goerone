<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('utility_transactions', function (Blueprint $t) {
            $t->string('gateway_txnid', 32)->nullable()->unique();
            $t->unsignedTinyInteger('gateway')->nullable();
            $t->unsignedBigInteger('payment_transaction_id')->nullable()->unique();
            $t->string('gateway_payment_id')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('utility_transactions', function (Blueprint $t) {
            $t->dropUnique(['gateway_txnid']);
            $t->dropUnique(['payment_transaction_id']);
            $t->dropUnique(['gateway_payment_id']);
            $t->dropColumn(['gateway', 'gateway_txnid', 'payment_transaction_id', 'gateway_payment_id']);
        });
    }
};
