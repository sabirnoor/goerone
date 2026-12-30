<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('utility_benefits', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('AgencyID');
            $t->string('name', 120);
            $t->string('eligibility', 16)->default('every');
            $t->unsignedInteger('occurrences')->default(1);
            $t->string('reset_period', 16)->default('monthly');
            $t->unsignedBigInteger('period_limit')->nullable();
            $t->date('starts_on')->nullable();
            $t->date('ends_on')->nullable();
            $t->unsignedBigInteger('previous_id')->nullable()->unique();
            $t->unsignedBigInteger('created_by');
            $t->timestamp('created_at');
            $t->timestamp('superseded_at')->nullable();
            $t->index(['AgencyID', 'superseded_at', 'id'], 'utility_benefit_list');
        });
        Schema::table('membership_utility_benefits', function (Blueprint $t) {
            $t->unsignedBigInteger('benefit_id')->nullable()->index();
            $t->boolean('reserved')->nullable();
            $t->unique(['AgencyID', 'program_id', 'service', 'reserved'], 'utility_active_pair');
        });
        Schema::table('utility_cashbacks', function (Blueprint $t) {
            $t->unsignedInteger('transaction_sequence')->nullable();
        });

        // Preserve prior rule IDs and the existing cashback ledger.
        $latest = DB::table('membership_utility_benefits')
            ->selectRaw('MAX(id)')->groupBy('AgencyID', 'program_id', 'service');
        DB::table('membership_utility_benefits')->whereIn('id', $latest)->chunkById(200, function ($rules) {
            foreach ($rules as $rule) {
                DB::table('utility_benefits')->insert([
                    'id' => $rule->id, 'AgencyID' => $rule->AgencyID, 'name' => 'Recharge benefit #'.$rule->id,
                    'created_by' => $rule->created_by, 'created_at' => $rule->created_at,
                ]);
                DB::table('membership_utility_benefits')->where('id', $rule->id)
                    ->update(['benefit_id' => $rule->id, 'reserved' => $rule->enabled ? 1 : null]);
            }
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Grouped benefit history cannot safely be flattened. Restore the pre-upgrade backup if rollback is required.');
    }
};
