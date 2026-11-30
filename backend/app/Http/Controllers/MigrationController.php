<?php

namespace App\Http\Controllers;

use App\Http\Requests\ConfirmMigrationStockRequest;
use App\Http\Requests\DeleteMigrationStockLinesRequest;
use App\Http\Requests\ImportMigrationStockRequest;
use App\Http\Requests\StoreMigrationCashRequest;
use App\Http\Requests\StoreMigrationStockLinesRequest;
use App\Http\Requests\UpdateMigrationStockLineRequest;
use App\Services\MigrationCashService;
use App\Services\MigrationService;
use App\Services\MigrationStockService;
use App\Services\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MigrationController extends Controller
{
    public function __construct(
        private MigrationService $migration,
        private MigrationCashService $cash,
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
}
