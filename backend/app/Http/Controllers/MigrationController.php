<?php

namespace App\Http\Controllers;

use App\Http\Requests\ConfirmMigrationReceivablesRequest;
use App\Http\Requests\ConfirmMigrationStockRequest;
use App\Http\Requests\DeleteMigrationReceivableLinesRequest;
use App\Http\Requests\DeleteMigrationStockLinesRequest;
use App\Http\Requests\ImportMigrationReceivablesRequest;
use App\Http\Requests\ImportMigrationProductDraftsRequest;
use App\Http\Requests\ImportMigrationStockRequest;
use App\Http\Requests\MigrationOwnerAuthorizationRequest;
use App\Http\Requests\ResetMigrationRequest;
use App\Http\Requests\StoreMigrationCashRequest;
use App\Http\Requests\StoreMigrationCategoryDraftRequest;
use App\Http\Requests\StoreMigrationProductDraftRequest;
use App\Http\Requests\StoreMigrationReceivableLinesRequest;
use App\Http\Requests\StoreMigrationStockLinesRequest;
use App\Http\Requests\StoreMigrationSupplierDraftRequest;
use App\Http\Requests\UpdateMigrationReceivableLineRequest;
use App\Http\Requests\UpdateMigrationStockLineRequest;
use App\Services\MigrationCashService;
use App\Services\MigrationCatalogService;
use App\Services\MigrationFinalizer;
use App\Services\MigrationProductDraftService;
use App\Services\MigrationReceivableService;
use App\Services\MigrationService;
use App\Services\MigrationStockService;
use App\Services\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MigrationController extends Controller
{
    public function __construct(
        private MigrationService $migration,
        private MigrationFinalizer $finalizer,
        private MigrationCashService $cash,
        private MigrationCatalogService $catalog,
        private MigrationProductDraftService $productDrafts,
        private MigrationReceivableService $receivables,
        private MigrationStockService $stock,
        private StoreContext $stores,
    ) {}

    public function status(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => $this->migration->status(
            $user,
            $this->stores->idFor($user),
        )]);
    }

    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => $this->finalizer->summary(
            $user,
            $this->stores->requireIdFor($user),
        )]);
    }

    public function complete(MigrationOwnerAuthorizationRequest $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => $this->finalizer->complete(
            $user,
            $this->stores->requireIdFor($user),
            $request->validated(),
        )]);
    }

    public function reset(ResetMigrationRequest $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => $this->finalizer->reset(
            $user,
            $this->stores->requireIdFor($user),
            $request->validated(),
        )]);
    }

    public function start(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => $this->migration->start(
            $user,
            $this->stores->requireIdFor($user),
        )], 201);
    }

    public function saveCash(StoreMigrationCashRequest $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validated();

        return response()->json(['data' => $this->cash->save(
            $user,
            $this->stores->requireIdFor($user),
            $data['amount'],
            $data['note'] ?? null,
            $data['cash_registers'] ?? [],
        )]);
    }

    public function confirmCash(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => $this->cash->confirm(
            $user,
            $this->stores->requireIdFor($user),
        )]);
    }

    public function catalogDrafts(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->catalog->list(
            $this->stores->requireIdFor($request->user()),
        )]);
    }

    public function storeCatalogSupplier(StoreMigrationSupplierDraftRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->catalog->saveSupplier(
            $request->user(),
            $this->stores->requireIdFor($request->user()),
            $request->validated(),
        )], 201);
    }

    public function updateCatalogSupplier(StoreMigrationSupplierDraftRequest $request, int $draft): JsonResponse
    {
        return response()->json(['data' => $this->catalog->saveSupplier(
            $request->user(),
            $this->stores->requireIdFor($request->user()),
            $request->validated(),
            $draft,
        )]);
    }

    public function deleteCatalogSupplier(Request $request, int $draft): JsonResponse
    {
        $this->catalog->deleteSupplier($request->user(), $this->stores->requireIdFor($request->user()), $draft);

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function storeCatalogCategory(StoreMigrationCategoryDraftRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->catalog->saveCategory(
            $request->user(),
            $this->stores->requireIdFor($request->user()),
            $request->validated(),
        )], 201);
    }

    public function updateCatalogCategory(StoreMigrationCategoryDraftRequest $request, int $draft): JsonResponse
    {
        return response()->json(['data' => $this->catalog->saveCategory(
            $request->user(),
            $this->stores->requireIdFor($request->user()),
            $request->validated(),
            $draft,
        )]);
    }

    public function deleteCatalogCategory(Request $request, int $draft): JsonResponse
    {
        $this->catalog->deleteCategory($request->user(), $this->stores->requireIdFor($request->user()), $draft);

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function confirmCatalog(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->catalog->confirm(
            $request->user(),
            $this->stores->requireIdFor($request->user()),
        )]);
    }

    public function productDrafts(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->productDrafts->list(
            $this->stores->requireIdFor($request->user()),
        )]);
    }

    public function storeProductDraft(StoreMigrationProductDraftRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->productDrafts->save(
            $request->user(),
            $this->stores->requireIdFor($request->user()),
            $request->validated(),
        )], 201);
    }

    public function previewProductDraftImport(ImportMigrationProductDraftsRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->productDrafts->importPreview(
            $this->stores->requireIdFor($request->user()),
            $request->validated('products'),
        )]);
    }

    public function importProductDrafts(ImportMigrationProductDraftsRequest $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => $this->productDrafts->import(
            $user,
            $this->stores->requireIdFor($user),
            $request->validated('products'),
        )], 201);
    }

    public function updateProductDraft(StoreMigrationProductDraftRequest $request, int $draft): JsonResponse
    {
        return response()->json(['data' => $this->productDrafts->save(
            $request->user(),
            $this->stores->requireIdFor($request->user()),
            $request->validated(),
            $draft,
        )]);
    }

    public function deleteProductDraft(Request $request, int $draft): JsonResponse
    {
        $this->productDrafts->delete($request->user(), $this->stores->requireIdFor($request->user()), $draft);

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function stockLines(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $user = $request->user();

        return response()->json($this->stock->list(
            $this->stores->requireIdFor($user),
            $filters,
            (int) ($filters['per_page'] ?? 25),
        ));
    }

    public function stockSummary(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->stock->summary(
            $this->stores->requireIdFor($request->user()),
        )]);
    }

    public function storeStockLines(StoreMigrationStockLinesRequest $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validated();
        $items = $data['items'] ?? [[
            'product_id' => $data['product_id'],
            'qty' => $data['qty'],
            'unit_cost' => $data['unit_cost'] ?? null,
            'expiry_date' => $data['expiry_date'] ?? null,
        ]];

        return response()->json(['data' => $this->stock->create(
            $user,
            $this->stores->requireIdFor($user),
            $items,
        )], 201);
    }

    public function updateStockLine(UpdateMigrationStockLineRequest $request, int $line): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => $this->stock->update(
            $user,
            $this->stores->requireIdFor($user),
            $line,
            $request->validated(),
        )]);
    }

    public function deleteStockLine(Request $request, int $line): JsonResponse
    {
        $this->stock->delete($request->user(), $this->stores->requireIdFor($request->user()), $line);

        return response()->json(['data' => ['deleted' => 1]]);
    }

    public function deleteStockLines(DeleteMigrationStockLinesRequest $request): JsonResponse
    {
        $this->stock->deleteMany(
            $request->user(),
            $this->stores->requireIdFor($request->user()),
            array_map('intval', $request->validated('ids')),
        );

        return response()->json(['data' => ['deleted' => count($request->validated('ids'))]]);
    }

    public function previewStockImport(ImportMigrationStockRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->stock->importPreview(
            $this->stores->requireIdFor($request->user()),
            $request->validated('rows'),
        )]);
    }

    public function importStock(ImportMigrationStockRequest $request): JsonResponse
    {
        $user = $request->user();
        $items = $this->stock->import(
            $user,
            $this->stores->requireIdFor($user),
            $request->validated('rows'),
        );

        return response()->json(['data' => [
            'items' => $items,
            'summary' => $this->stock->summary($this->stores->requireIdFor($user)),
        ]], 201);
    }

    public function confirmStock(ConfirmMigrationStockRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->stock->confirm(
            $request->user(),
            $this->stores->requireIdFor($request->user()),
            (bool) ($request->validated('empty') ?? false),
        )]);
    }

    public function receivableCustomers(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['required', 'string', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        return response()->json($this->receivables->customers(
            $this->stores->requireIdFor($request->user()),
            $filters,
            (int) ($filters['per_page'] ?? 8),
        ));
    }

    public function receivableLines(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json($this->receivables->list(
            $this->stores->requireIdFor($request->user()),
            $filters,
            (int) ($filters['per_page'] ?? 25),
        ));
    }

    public function receivableSummary(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->receivables->summary(
            $this->stores->requireIdFor($request->user()),
        )]);
    }

    public function storeReceivableLines(StoreMigrationReceivableLinesRequest $request): JsonResponse
    {
        $data = $request->validated();
        $items = $data['items'] ?? [$data];

        return response()->json(['data' => $this->receivables->create(
            $request->user(),
            $this->stores->requireIdFor($request->user()),
            $items,
        )], 201);
    }

    public function updateReceivableLine(UpdateMigrationReceivableLineRequest $request, int $line): JsonResponse
    {
        return response()->json(['data' => $this->receivables->update(
            $request->user(),
            $this->stores->requireIdFor($request->user()),
            $line,
            $request->validated(),
        )]);
    }

    public function deleteReceivableLine(Request $request, int $line): JsonResponse
    {
        $this->receivables->delete($request->user(), $this->stores->requireIdFor($request->user()), $line);

        return response()->json(['data' => ['deleted' => 1]]);
    }

    public function deleteReceivableLines(DeleteMigrationReceivableLinesRequest $request): JsonResponse
    {
        $ids = array_map('intval', $request->validated('ids'));
        $this->receivables->deleteMany($request->user(), $this->stores->requireIdFor($request->user()), $ids);

        return response()->json(['data' => ['deleted' => count($ids)]]);
    }

    public function previewReceivablesImport(ImportMigrationReceivablesRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->receivables->importPreview(
            $this->stores->requireIdFor($request->user()),
            $request->validated('rows'),
        )]);
    }

    public function importReceivables(ImportMigrationReceivablesRequest $request): JsonResponse
    {
        $user = $request->user();
        $items = $this->receivables->import(
            $user,
            $this->stores->requireIdFor($user),
            $request->validated('rows'),
        );

        return response()->json(['data' => [
            'items' => $items,
            'summary' => $this->receivables->summary($this->stores->requireIdFor($user)),
        ]], 201);
    }

    public function confirmReceivables(ConfirmMigrationReceivablesRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->receivables->confirm(
            $request->user(),
            $this->stores->requireIdFor($request->user()),
            (bool) ($request->validated('empty') ?? false),
        )]);
    }
}
