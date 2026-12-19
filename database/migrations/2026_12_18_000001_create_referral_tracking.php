<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $codes = DB::table('incorporation_details')->whereRaw("TRIM(referral_code) <> ''");
        if ((clone $codes)->groupByRaw('UPPER(TRIM(referral_code))')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Resolve duplicate personal referral codes before migrating.');
        }
        Schema::create('referral_codes', function (Blueprint $t) {
            $t->string('code', 64)->primary();
            $t->unsignedBigInteger('agency');
            $t->unsignedBigInteger('owner')->nullable();
        });
        DB::table('referral_codes')->insertUsing(['code', 'agency', 'owner'],
            $codes->selectRaw('UPPER(TRIM(referral_code)), AgencyID, UserSysId'));

        Schema::create('referral_influencers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('agency');
            $t->string('name');
            $t->string('mobile', 15);
            $t->unique(['agency', 'mobile']);
            $t->unsignedBigInteger('created_by');
            $t->timestamp('created_at');
        });
        Schema::create('referral_campaigns', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('agency')->index();
            $t->string('name');
            $t->string('code', 64)->unique();
            $t->foreign('code')->references('code')->on('referral_codes');
            $t->unsignedBigInteger('inviter')->nullable();
            $t->foreignId('influencer_id')->nullable()->constrained('referral_influencers');
            $t->unsignedInteger('inviter_points');
            $t->unsignedInteger('friend_points');
            $t->unsignedBigInteger('commission_paise');
            $t->unsignedInteger('max_rewards')->nullable();
            $t->unsignedInteger('rewarded')->default(0);
            $t->json('programs')->nullable();
            $t->date('starts');
            $t->date('ends')->nullable();
            $t->boolean('active')->default(true);
            $t->unsignedBigInteger('created_by');
            $t->timestamps();
        });
        Schema::create('referral_campaign_changes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('campaign_id')->constrained('referral_campaigns');
            $t->unsignedBigInteger('actor');
            $t->json('before_values');
            $t->json('after_values');
            $t->timestamp('created_at');
        });
        Schema::create('referral_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('agency');
            $t->unsignedBigInteger('buyer');
            $t->unique(['agency', 'buyer']);
            $t->foreignId('campaign_id')->nullable()->constrained('referral_campaigns');
            $t->unsignedBigInteger('inviter')->nullable();
            $t->unsignedInteger('inviter_points')->default(0);
            $t->unsignedInteger('friend_points')->default(0);
            $t->unsignedBigInteger('commission_paise')->default(0);
            $t->unsignedInteger('max_rewards')->nullable();
            $t->unsignedBigInteger('program')->nullable();
            $t->string('state')->default('membership');
            $t->timestamp('activated_at', 6)->nullable();
            $t->string('kind')->nullable();
            $t->string('reference', 100)->nullable();
            $t->decimal('amount', 16, 2)->nullable();
            $t->timestamp('qualified_at', 6)->nullable();
            $t->unsignedBigInteger('operator')->nullable();
            $t->unique(['agency', 'kind', 'reference']);
            $t->timestamps();
        });
        Schema::create('referral_payments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('agency');
            $t->foreignId('influencer_id')->constrained('referral_influencers');
            $t->unsignedBigInteger('amount_paise');
            $t->string('reference', 80);
            $t->unique(['agency', 'reference']);
            $t->string('method');
            $t->date('paid_on');
            $t->unsignedBigInteger('created_by');
            $t->timestamp('created_at');
        });
    }
};
