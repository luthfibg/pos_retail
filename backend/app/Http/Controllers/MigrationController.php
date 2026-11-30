<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreMigrationCashRequest;
use App\Services\MigrationCashService;
use App\Services\MigrationService;
use App\Services\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MigrationController extends Controller
{
    public function __construct(
        private MigrationService $migration,
        private MigrationCashService $cash,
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
}
