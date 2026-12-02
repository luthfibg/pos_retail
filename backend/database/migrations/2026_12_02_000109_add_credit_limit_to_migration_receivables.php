<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('data_migration_receivable_lines', function (Blueprint $table) {
            $table->decimal('credit_limit', 18, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('data_migration_receivable_lines', function (Blueprint $table) {
            $table->dropColumn('credit_limit');
        });
    }
};
