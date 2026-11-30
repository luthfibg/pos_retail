<?php

use App\Http\Controllers\MigrationController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    Route::get('migration/status', [MigrationController::class, 'status']);
    Route::post('migration/start', [MigrationController::class, 'start'])->middleware('can:migration.manage');
    Route::put('migration/cash', [MigrationController::class, 'saveCash'])->middleware('can:migration.manage');
    Route::post('migration/cash/confirm', [MigrationController::class, 'confirmCash'])->middleware('can:migration.manage');
});
