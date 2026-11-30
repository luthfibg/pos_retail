<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_migrations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->unique();
            $table->enum('status', ['in_progress', 'completed', 'removed']);
            $table->unsignedBigInteger('started_by')->nullable();
            $table->dateTime('started_at', 3)->nullable();
            $table->unsignedBigInteger('completed_by')->nullable();
            $table->dateTime('completed_at', 3)->nullable();
            $table->date('cutover_date')->nullable();
            $table->unsignedBigInteger('removed_by')->nullable();
            $table->dateTime('removed_at', 3)->nullable();
            $table->json('summary')->nullable();
            $table->dateTime('created_at', 3)->useCurrent();

            $table->foreign('store_id', 'fk_data_migration_store')->references('id')->on('stores')->cascadeOnDelete();
            $table->foreign('started_by', 'fk_data_migration_started_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('completed_by', 'fk_data_migration_completed_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('removed_by', 'fk_data_migration_removed_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_migrations');
    }
};
