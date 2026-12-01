<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('data_migrations', function (Blueprint $table) {
            $table->dateTime('catalog_confirmed_at', 3)->nullable();
        });

        Schema::create('data_migration_suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('migration_id');
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->string('code', 30);
            $table->string('name', 150);
            $table->string('contact_name', 120)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('address', 255)->nullable();
            $table->dateTime('created_at', 3)->useCurrent();
            $table->dateTime('updated_at', 3)->useCurrent()->useCurrentOnUpdate();

            $table->unique(['migration_id', 'code'], 'uq_migration_suppliers_code');
            $table->unique(['migration_id', 'supplier_id'], 'uq_migration_suppliers_supplier');
            $table->foreign('migration_id', 'fk_migration_supplier_migration')
                ->references('id')->on('data_migrations')->cascadeOnDelete();
            $table->foreign('supplier_id', 'fk_migration_supplier_supplier')
                ->references('id')->on('suppliers')->nullOnDelete();
        });

        Schema::create('data_migration_categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('migration_id');
            $table->unsignedBigInteger('category_id')->nullable();
            $table->unsignedBigInteger('parent_category_id')->nullable();
            $table->unsignedBigInteger('parent_draft_category_id')->nullable();
            $table->string('name', 120);
            $table->dateTime('created_at', 3)->useCurrent();

            $table->unique(['migration_id', 'category_id'], 'uq_migration_categories_category');
            $table->foreign('migration_id', 'fk_migration_category_migration')
                ->references('id')->on('data_migrations')->cascadeOnDelete();
            $table->foreign('category_id', 'fk_migration_category_category')
                ->references('id')->on('categories')->nullOnDelete();
            $table->foreign('parent_category_id', 'fk_migration_category_parent_category')
                ->references('id')->on('categories')->nullOnDelete();
            $table->foreign('parent_draft_category_id', 'fk_migration_category_parent_draft')
                ->references('id')->on('data_migration_categories')->nullOnDelete();
        });

        Schema::create('data_migration_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('migration_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('sku', 40)->nullable();
            $table->string('barcode', 64)->nullable();
            $table->string('name', 200);
            $table->unsignedBigInteger('category_id')->nullable();
            $table->unsignedBigInteger('draft_category_id')->nullable();
            $table->string('unit_name', 20)->default('pcs');
            $table->boolean('track_expiry')->default(false);
            $table->decimal('sell_price', 18, 2);
            $table->decimal('unit_cost', 18, 4);
            $table->decimal('min_stock', 18, 3)->default(0);
            $table->decimal('critical_stock', 18, 3)->default(0);
            $table->decimal('restock_quantity', 18, 3)->default(0);
            $table->dateTime('created_at', 3)->useCurrent();
            $table->dateTime('updated_at', 3)->useCurrent()->useCurrentOnUpdate();

            $table->unique(['migration_id', 'product_id'], 'uq_migration_products_product');
            $table->unique(['migration_id', 'sku'], 'uq_migration_products_sku');
            $table->unique(['migration_id', 'barcode'], 'uq_migration_products_barcode');
            $table->index(['migration_id', 'name'], 'idx_migration_products_name');
            $table->foreign('migration_id', 'fk_migration_product_migration')
                ->references('id')->on('data_migrations')->cascadeOnDelete();
            $table->foreign('product_id', 'fk_migration_product_product')
                ->references('id')->on('products')->nullOnDelete();
            $table->foreign('category_id', 'fk_migration_product_category')
                ->references('id')->on('categories')->nullOnDelete();
            $table->foreign('draft_category_id', 'fk_migration_product_draft_category')
                ->references('id')->on('data_migration_categories')->nullOnDelete();
        });

        Schema::create('data_migration_product_suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('migration_product_id');
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->unsignedBigInteger('draft_supplier_id')->nullable();

            $table->index(['migration_product_id', 'supplier_id'], 'idx_migration_product_supplier');
            $table->index(['migration_product_id', 'draft_supplier_id'], 'idx_migration_product_draft_supplier');
            $table->foreign('migration_product_id', 'fk_migration_product_supplier_product')
                ->references('id')->on('data_migration_products')->cascadeOnDelete();
            $table->foreign('supplier_id', 'fk_migration_product_supplier_supplier')
                ->references('id')->on('suppliers')->cascadeOnDelete();
            $table->foreign('draft_supplier_id', 'fk_migration_product_supplier_draft')
                ->references('id')->on('data_migration_suppliers')->cascadeOnDelete();
        });

        Schema::table('data_migration_stock_lines', function (Blueprint $table) {
            $table->dropForeign('fk_migration_stock_product');
            $table->unsignedBigInteger('product_id')->nullable()->change();
            $table->unsignedBigInteger('draft_product_id')->nullable()->after('product_id');
            $table->index(['migration_id', 'draft_product_id'], 'idx_migration_stock_draft_product');
            $table->foreign('product_id', 'fk_migration_stock_product')
                ->references('id')->on('products');
            $table->foreign('draft_product_id', 'fk_migration_stock_draft_product')
                ->references('id')->on('data_migration_products')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('data_migration_stock_lines', function (Blueprint $table) {
            $table->dropForeign('fk_migration_stock_product');
            $table->dropForeign('fk_migration_stock_draft_product');
            $table->dropIndex('idx_migration_stock_draft_product');
            $table->dropColumn('draft_product_id');
            $table->unsignedBigInteger('product_id')->nullable(false)->change();
            $table->foreign('product_id', 'fk_migration_stock_product')
                ->references('id')->on('products');
        });

        Schema::dropIfExists('data_migration_product_suppliers');
        Schema::dropIfExists('data_migration_products');
        Schema::dropIfExists('data_migration_categories');
        Schema::dropIfExists('data_migration_suppliers');

        Schema::table('data_migrations', function (Blueprint $table) {
            $table->dropColumn('catalog_confirmed_at');
        });
    }
};
