<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('data_migration_receivable_lines', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_id')->nullable()->change();
            $table->string('customer_no', 40)->nullable();
            $table->string('ktp_no', 16)->nullable();
            $table->string('name', 150)->nullable();
            $table->string('phone', 30)->nullable();
            $table->text('address')->nullable();
            $table->text('domicile')->nullable();
            $table->string('company_name', 190)->nullable();
            $table->string('position', 100)->nullable();
            $table->string('department', 100)->nullable();
            $table->enum('employment_type', ['permanent', 'contract'])->nullable();
            $table->date('employment_start_date')->nullable();
            $table->string('hrd_name', 150)->nullable();
            $table->string('hrd_phone', 30)->nullable();
            $table->string('supervisor_name', 150)->nullable();
            $table->string('supervisor_phone', 30)->nullable();
            $table->unique(['migration_id', 'customer_no'], 'uq_migration_receivable_customer_no');
            $table->unique(['migration_id', 'ktp_no'], 'uq_migration_receivable_ktp');
        });
    }

    public function down(): void
    {
        Schema::table('data_migration_receivable_lines', function (Blueprint $table) {
            $table->dropUnique('uq_migration_receivable_customer_no');
            $table->dropUnique('uq_migration_receivable_ktp');
            $table->dropColumn([
                'customer_no',
                'ktp_no',
                'name',
                'phone',
                'address',
                'domicile',
                'company_name',
                'position',
                'department',
                'employment_type',
                'employment_start_date',
                'hrd_name',
                'hrd_phone',
                'supervisor_name',
                'supervisor_phone',
            ]);
            $table->unsignedBigInteger('customer_id')->nullable(false)->change();
        });
    }
};
