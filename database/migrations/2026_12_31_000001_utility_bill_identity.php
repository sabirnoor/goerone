<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('utility_transactions', function (Blueprint $table) {
            $table->char('bill_key', 64)->nullable()->unique();
            $table->text('bill_details')->nullable();
            $table->dateTime('bill_expires_at')->nullable();
        });
    }
};
