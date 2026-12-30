<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = 'utility_transactions';
        // The original preview schema stored a constant deployment label.
        if (Schema::hasColumn($table, 'environment')) {
            if (DB::table($table)->where('environment', '!=', 'UAT')->exists()) {
                throw new RuntimeException('Separate utility deployment data before upgrading.');
            }
            Schema::table($table, function (Blueprint $t) {
                $t->dropIndex('utility_pending');
                $t->dropColumn('environment');
                $t->index(['status', 'updated_at'], 'utility_pending');
            });
        }
        if (Schema::hasColumn($table, 'test_cashback_paise')) {
            Schema::table($table, fn (Blueprint $t) => $t->renameColumn('test_cashback_paise', 'cashback_paise'));
        }
    }

    public function down(): void
    {
        // The baseline migration also uses the normalized schema.
    }
};
