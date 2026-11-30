<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('data_migrations', function (Blueprint $table) {
            $table->dateTime('stock_confirmed_at', 3)->nullable();
        });

        Schema::create('data_migration_stock_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('migration_id');
            $table->unsignedBigInteger('product_id');
            $table->decimal('qty', 18, 3);
            $table->decimal('unit_cost', 18, 4)->nullable();
            $table->date('expiry_date')->nullable();
            $table->unsignedBigInteger('shelf_position_id')->nullable();
            $table->dateTime('created_at', 3)->useCurrent();

            $table->index(['migration_id', 'product_id'], 'idx_migration_stock_product');
            $table->foreign('migration_id', 'fk_migration_stock_migration')
                ->references('id')->on('data_migrations')->cascadeOnDelete();
            $table->foreign('product_id', 'fk_migration_stock_product')
                ->references('id')->on('products');
            $table->foreign('shelf_position_id', 'fk_migration_stock_position')
                ->references('id')->on('shelf_positions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_migration_stock_lines');

        Schema::table('data_migrations', function (Blueprint $table) {
            $table->dropColumn('stock_confirmed_at');
        });
    }
};
