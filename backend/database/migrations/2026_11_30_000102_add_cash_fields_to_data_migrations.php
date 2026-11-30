<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('data_migrations', function (Blueprint $table) {
            $table->decimal('cash_amount', 18, 2)->nullable();
            $table->string('cash_note', 255)->nullable();
            $table->dateTime('cash_confirmed_at', 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('data_migrations', function (Blueprint $table) {
            $table->dropColumn(['cash_amount', 'cash_note', 'cash_confirmed_at']);
        });
    }
};
