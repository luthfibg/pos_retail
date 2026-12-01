<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->unsignedBigInteger('data_migration_id')->nullable()->after('ref_id');
            $table->index('data_migration_id', 'idx_mov_data_migration');
            $table->foreign('data_migration_id', 'fk_mov_data_migration')
                ->references('id')->on('data_migrations')->nullOnDelete();
        });

        Schema::table('data_migration_receivable_lines', function (Blueprint $table) {
            $table->boolean('customer_created_by_migration')->default(false)->after('customer_id');
        });
    }

    public function down(): void
    {
        Schema::table('data_migration_receivable_lines', function (Blueprint $table) {
            $table->dropColumn('customer_created_by_migration');
        });

        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->dropForeign('fk_mov_data_migration');
            $table->dropIndex('idx_mov_data_migration');
            $table->dropColumn('data_migration_id');
        });
    }
};
