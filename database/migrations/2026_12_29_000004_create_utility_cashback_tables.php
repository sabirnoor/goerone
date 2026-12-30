<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('membership_utility_benefits', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('AgencyID');
            $t->unsignedBigInteger('program_id');
            $t->string('service', 32);
            $t->boolean('enabled');
            $t->string('period', 16);
            $t->string('kind', 16);
            $t->unsignedBigInteger('threshold');
            $t->unsignedBigInteger('value');
            $t->unsignedBigInteger('cap');
            $t->unsignedBigInteger('created_by');
            $t->timestamp('created_at');
            $t->index(['AgencyID', 'program_id', 'service', 'id'], 'utility_rule_lookup');
        });
        Schema::create('utility_cashbacks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('AgencyID');
            $t->unsignedBigInteger('customer_id');
            $t->unsignedBigInteger('program_id');
            $t->string('service', 32);
            $t->unsignedBigInteger('benefit_id');
            $t->unsignedBigInteger('utility_transaction_id')->unique();
            $t->string('period_key', 32);
            $t->string('claim_key', 32)->nullable();
            $t->unsignedBigInteger('spend_paise');
            $t->unsignedBigInteger('cashback_paise');
            $t->unsignedBigInteger('reward_wallet_id')->nullable()->unique();
            $t->timestamp('created_at');
            $scope = ['AgencyID', 'customer_id', 'program_id', 'service'];
            $t->unique([...$scope, 'claim_key'], 'utility_claim_once');
            $t->index([...$scope, 'period_key'], 'utility_period_spend');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('utility_cashbacks');
        Schema::dropIfExists('membership_utility_benefits');
    }
};
