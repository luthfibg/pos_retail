<?php

use App\Http\Controllers\MigrationController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    Route::get('migration/status', [MigrationController::class, 'status']);
    Route::post('migration/start', [MigrationController::class, 'start'])->middleware('can:migration.manage');
    Route::middleware('can:migration.manage')->group(function () {
        Route::get('migration/summary', [MigrationController::class, 'summary']);
        Route::post('migration/complete', [MigrationController::class, 'complete']);
        Route::post('migration/reset', [MigrationController::class, 'reset']);
    });
    Route::put('migration/cash', [MigrationController::class, 'saveCash'])->middleware('can:migration.manage');
    Route::post('migration/cash/confirm', [MigrationController::class, 'confirmCash'])->middleware('can:migration.manage');

    Route::middleware('can:migration.manage')->group(function () {
        Route::get('migration/catalog', [MigrationController::class, 'catalogDrafts']);
        Route::post('migration/catalog/suppliers', [MigrationController::class, 'storeCatalogSupplier']);
        Route::patch('migration/catalog/suppliers/{draft}', [MigrationController::class, 'updateCatalogSupplier'])->whereNumber('draft');
        Route::delete('migration/catalog/suppliers/{draft}', [MigrationController::class, 'deleteCatalogSupplier'])->whereNumber('draft');
        Route::post('migration/catalog/categories', [MigrationController::class, 'storeCatalogCategory']);
        Route::patch('migration/catalog/categories/{draft}', [MigrationController::class, 'updateCatalogCategory'])->whereNumber('draft');
        Route::delete('migration/catalog/categories/{draft}', [MigrationController::class, 'deleteCatalogCategory'])->whereNumber('draft');
        Route::post('migration/catalog/confirm', [MigrationController::class, 'confirmCatalog']);
        Route::get('migration/product-drafts', [MigrationController::class, 'productDrafts']);
        Route::post('migration/product-drafts/import-preview', [MigrationController::class, 'previewProductDraftImport']);
        Route::post('migration/product-drafts/import', [MigrationController::class, 'importProductDrafts']);
        Route::post('migration/product-drafts', [MigrationController::class, 'storeProductDraft']);
        Route::patch('migration/product-drafts/{draft}', [MigrationController::class, 'updateProductDraft'])->whereNumber('draft');
        Route::delete('migration/product-drafts/{draft}', [MigrationController::class, 'deleteProductDraft'])->whereNumber('draft');
        Route::get('migration/receivable-customers', [MigrationController::class, 'receivableCustomers']);
        Route::get('migration/receivable-lines', [MigrationController::class, 'receivableLines']);
        Route::post('migration/receivable-lines', [MigrationController::class, 'storeReceivableLines']);
        Route::post('migration/receivable-lines/delete', [MigrationController::class, 'deleteReceivableLines']);
        Route::post('migration/receivable-lines/import-preview', [MigrationController::class, 'previewReceivablesImport']);
        Route::post('migration/receivable-lines/import', [MigrationController::class, 'importReceivables']);
        Route::patch('migration/receivable-lines/{line}', [MigrationController::class, 'updateReceivableLine'])->whereNumber('line');
        Route::delete('migration/receivable-lines/{line}', [MigrationController::class, 'deleteReceivableLine'])->whereNumber('line');
        Route::get('migration/receivables/summary', [MigrationController::class, 'receivableSummary']);
        Route::post('migration/receivables/confirm', [MigrationController::class, 'confirmReceivables']);
        Route::get('migration/stock-lines', [MigrationController::class, 'stockLines']);
        Route::post('migration/stock-lines', [MigrationController::class, 'storeStockLines']);
        Route::post('migration/stock-lines/delete', [MigrationController::class, 'deleteStockLines']);
        Route::post('migration/stock-lines/import-preview', [MigrationController::class, 'previewStockImport']);
        Route::post('migration/stock-lines/import', [MigrationController::class, 'importStock']);
        Route::patch('migration/stock-lines/{line}', [MigrationController::class, 'updateStockLine']);
        Route::delete('migration/stock-lines/{line}', [MigrationController::class, 'deleteStockLine']);
        Route::get('migration/stock/summary', [MigrationController::class, 'stockSummary']);
        Route::post('migration/stock/confirm', [MigrationController::class, 'confirmStock']);
    });
});
