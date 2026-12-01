<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('data_migrations', function (Blueprint $table) {
            $table->dateTime('receivables_confirmed_at', 3)->nullable();
        });

        Schema::create('data_migration_receivable_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('migration_id');
            $table->unsignedBigInteger('customer_id');
            $table->decimal('amount', 18, 2);
            $table->dateTime('created_at', 3)->useCurrent();

            $table->unique(['migration_id', 'customer_id'], 'uq_migration_receivable_customer');
            $table->foreign('migration_id', 'fk_migration_receivable_migration')
                ->references('id')->on('data_migrations')->cascadeOnDelete();
            $table->foreign('customer_id', 'fk_migration_receivable_customer')
                ->references('id')->on('customers');
        });

        Schema::create('customer_opening_receivables', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('migration_id');
            $table->unsignedBigInteger('customer_id');
            $table->decimal('amount', 18, 2);
            $table->date('cutover_date');
            $table->unsignedBigInteger('billing_period_id')->nullable();
            $table->dateTime('created_at', 3)->useCurrent();

            $table->unique(['migration_id', 'customer_id'], 'uq_opening_receivable_migration_customer');
            $table->index(['store_id', 'billing_period_id'], 'idx_opening_receivable_period');
            $table->foreign('store_id', 'fk_opening_receivable_store')->references('id')->on('stores')->cascadeOnDelete();
            $table->foreign('migration_id', 'fk_opening_receivable_migration')->references('id')->on('data_migrations');
            $table->foreign('customer_id', 'fk_opening_receivable_customer')->references('id')->on('customers');
            $table->foreign('billing_period_id', 'fk_opening_receivable_period')
                ->references('id')->on('billing_periods')->nullOnDelete();
        });

        Schema::create('receivable_invoice_opening_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('opening_receivable_id');
            $table->decimal('amount', 18, 2);

            $table->unique(['opening_receivable_id'], 'uq_invoice_opening_receivable');
            $table->index(['invoice_id', 'customer_id'], 'idx_invoice_opening_customer');
            $table->foreign('invoice_id', 'fk_invoice_opening_invoice')
                ->references('id')->on('receivable_invoices');
            $table->foreign('customer_id', 'fk_invoice_opening_customer')
                ->references('id')->on('customers');
            $table->foreign('opening_receivable_id', 'fk_invoice_opening_source')
                ->references('id')->on('customer_opening_receivables');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receivable_invoice_opening_lines');
        Schema::dropIfExists('customer_opening_receivables');
        Schema::dropIfExists('data_migration_receivable_lines');

        Schema::table('data_migrations', function (Blueprint $table) {
            $table->dropColumn('receivables_confirmed_at');
        });
    }
};
