<?php

namespace App\Services;

use App\Models\User;
use App\Support\Decimal;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MigrationFinalizer
{
    public function __construct(
        private MigrationService $migration,
        private MigrationCatalogService $catalog,
        private MigrationProductDraftService $productDrafts,
        private MigrationStockService $stock,
        private MigrationReceivableService $receivables,
        private FinancialService $financial,
        private MigrationResetService $resetService,
        private PurchaseRequisitionService $requisitions,
        private PurchaseOrderOwnerSettingService $ownerSettings,
        private ReauthService $reauth,
        private PermissionResolver $permissions,
        private AuditLogger $audit,
    ) {}

    /** @return array<string, mixed> */
    public function summary(User $actor, int $storeId): array
    {
        $status = $this->migration->status($actor, $storeId);
        $migration = DB::table('data_migrations')->where('store_id', $storeId)->first();
        $stages = collect($status['stages'])->keyBy('key');
        $cash = $stages['cash'];
        $catalogStage = $stages['catalog'];
        $stockStage = $stages['stock'];
        $receivableStage = $stages['receivables'];
        $stock = $this->stock->summary($storeId);
        $receivables = $this->receivables->summary($storeId);
        $catalog = $this->catalog->list($storeId);
        $snapshot = $migration?->summary === null
            ? null
            : json_decode((string) $migration->summary, true, 512, JSON_THROW_ON_ERROR);

        return [
            'status' => $status['status'],
            'reset_available' => $migration?->status === 'completed'
                && ($snapshot['reset_tracking_version'] ?? null) === 1,
            'cash' => [
                'state' => $cash['state'],
                'amount' => $cash['amount'],
                'registers' => $cash['cash_registers'],
            ],
            'catalog' => [
                'state' => $catalogStage['state'],
                'suppliers' => count($catalog['suppliers']),
                'categories' => count($catalog['categories']),
            ],
            'stock' => [
                'state' => $stockStage['state'],
                'lines' => $stock['line_count'],
                'products' => $stock['product_count'],
                'inventory_value' => $stock['inventory_value'],
                'active_products_without_stock' => $stock['active_products_without_lines'],
            ],
            'receivables' => [
                'state' => $receivableStage['state'],
                'lines' => $receivables['line_count'],
                'customers' => $receivables['line_count'],
                'total' => $receivables['total'],
            ],
            'blockers' => $status['blockers'],
            'warnings' => $this->warnings($storeId),
            'can_complete' => $status['can_complete'],
            'snapshot' => $snapshot,
        ];
    }

    /** @param array<string, mixed> $credentials
     * @return array<string, mixed>
     */
    public function complete(User $actor, int $storeId, array $credentials): array
    {
        abort_unless($this->permissions->allows($actor, 'migration.manage', $storeId), 403);
        $approver = $this->authorizeOwner($actor, $storeId, $credentials);

        return DB::transaction(function () use ($actor, $approver, $storeId): array {
            $migration = DB::table('data_migrations')
                ->where('store_id', $storeId)
                ->lockForUpdate()
                ->first();

            if ($migration === null || $migration->status !== 'in_progress') {
                throw ValidationException::withMessages([
                    'status' => ['Migrasi tidak sedang berjalan atau sudah diselesaikan.'],
                ])->status(409);
            }

            $blockers = $this->migration->completionBlockers($storeId, $migration);
            if ($blockers !== []) {
                throw ValidationException::withMessages([
                    'migration' => array_column($blockers, 'message'),
                ]);
            }

            $cutoverDate = Carbon::now('Asia/Jakarta')->toDateString();
            $catalogDraftIds = $this->catalog->postDrafts($actor, $storeId, (int) $migration->id);
            $productIds = $this->productDrafts->postDrafts($actor, $storeId, (int) $migration->id);
            $previousProductCosts = $this->migrationProductCosts((int) $migration->id);
            $stock = $this->stock->postStock($actor, $storeId, (int) $migration->id);
            $postedProductCosts = $this->productCosts(array_keys($previousProductCosts));
            $cashAmount = Decimal::moneyString(Decimal::money((string) $migration->cash_amount));
            $cashLedgerEntryId = $this->financial->postOpeningCash(
                $actor,
                $storeId,
                $cashAmount,
                $cutoverDate,
                (int) $migration->id,
                $migration->cash_note,
            );
            $registerAmounts = $migration->cash_register_amounts === null
                ? []
                : json_decode((string) $migration->cash_register_amounts, true, 512, JSON_THROW_ON_ERROR);
            $registerCashSummary = [];
            foreach ($registerAmounts as $registerId => $amount) {
                $register = DB::table('registers')
                    ->where('store_id', $storeId)
                    ->where('id', (int) $registerId)
                    ->first(['name']);
                if ($register === null) {
                    throw ValidationException::withMessages([
                        'cash_registers' => ['Mesin kasir untuk saldo awal tidak lagi tersedia.'],
                    ])->status(409);
                }

                $normalizedAmount = Decimal::moneyString(Decimal::money((string) $amount));
                $registerCashSummary[] = [
                    'register_id' => (int) $registerId,
                    'name' => (string) $register->name,
                    'amount' => $normalizedAmount,
                    'ledger_entry_id' => $this->financial->postOpeningRegisterCash(
                        $actor,
                        $storeId,
                        (int) $registerId,
                        $normalizedAmount,
                        $cutoverDate,
                        (int) $migration->id,
                    ),
                ];
            }
            $receivables = $this->receivables->postReceivables(
                $actor,
                $storeId,
                (int) $migration->id,
                $cutoverDate,
            );

            $summary = [
                'reset_tracking_version' => 1,
                'cutover_date' => $cutoverDate,
                'catalog' => [
                    'supplier_count' => count($catalogDraftIds['supplier_ids']),
                    'category_count' => count($catalogDraftIds['category_ids']),
                    'new_product_count' => count($productIds),
                ],
                'cash' => [
                    'amount' => $cashAmount,
                    'ledger_entry_id' => $cashLedgerEntryId,
                    'registers' => $registerCashSummary,
                ],
                'stock' => [
                    'documents' => $stock['documents'],
                    'document_numbers' => $stock['document_numbers'],
                    'line_count' => $stock['line_count'],
                    'product_count' => $this->stock->summary($storeId)['product_count'],
                    'inventory_value' => $stock['inventory_value'],
                    'movement_max_id' => (int) (DB::table('inventory_movements')
                        ->where('data_migration_id', $migration->id)
                        ->max('id') ?? 0),
                    'previous_product_costs' => $previousProductCosts,
                    'posted_product_costs' => $postedProductCosts,
                ],
                'receivables' => [
                    'line_count' => $receivables['line_count'],
                    'customer_count' => $receivables['customer_count'],
                    'total' => $receivables['total'],
                    'credit_limits' => $receivables['credit_limits'],
                ],
            ];
            $completedAt = now();
            DB::table('data_migrations')->where('id', $migration->id)->update([
                'status' => 'completed',
                'completed_by' => (int) $approver->getKey(),
                'completed_at' => $completedAt,
                'cutover_date' => $cutoverDate,
                'summary' => json_encode($summary, JSON_THROW_ON_ERROR),
            ]);

            $this->requisitions->synchronizeAutomatic($actor, $storeId, null);
            $completedAt = now();
            DB::table('data_migrations')->where('id', $migration->id)->update([
                'completed_at' => $completedAt,
            ]);
            $this->audit->log(
                'migration.complete',
                'data_migration',
                (int) $migration->id,
                before: ['status' => 'in_progress'],
                after: [
                    'status' => 'completed',
                    'cutover_date' => $cutoverDate,
                    'summary' => $summary,
                    'approved_by' => (int) $approver->getKey(),
                ],
                selfApproval: (int) $actor->getKey() === (int) $approver->getKey(),
                actorId: (int) $actor->getKey(),
                storeId: $storeId,
            );

            return [
                'status' => 'completed',
                'completed_at' => $completedAt->toISOString(),
                'summary' => $summary,
            ];
        });
    }

    /** @param array<string, mixed> $credentials
     * @return array{status: string}
     */
    public function reset(User $actor, int $storeId, array $credentials): array
    {
        abort_unless($this->permissions->allows($actor, 'migration.manage', $storeId), 403);
        $approver = $this->authorizeOwnerPassword($actor, $storeId, $credentials);

        return $this->resetService->reset($actor, $approver, $storeId);
    }

    /** @param array<string, mixed> $credentials */
    private function authorizeOwner(User $actor, int $storeId, array $credentials): User
    {
        $owner = $this->ownerSettings->get($storeId)['owner'];
        if ($owner === null) {
            throw ValidationException::withMessages([
                'approver_username' => ['Pilih akun Owner di Pengaturan sebelum melanjutkan.'],
            ]);
        }
        if (isset($credentials['approver_user_id']) && (int) $credentials['approver_user_id'] !== $owner['id']) {
            throw ValidationException::withMessages([
                'approver_user_id' => ['Akun Owner tidak sesuai dengan pengaturan toko.'],
            ]);
        }
        if (($credentials['approver_username'] ?? null) !== $owner['username']) {
            throw ValidationException::withMessages([
                'approver_username' => ['Gunakan username Owner yang ditetapkan pada Pengaturan toko.'],
            ]);
        }

        $this->reauth->assertProvided($credentials, $actor);

        return $this->reauth->confirm(
            $owner['username'],
            (string) ($credentials['approver_password'] ?? ''),
            'migration.authorize',
            $actor,
            $credentials['approver_key'] ?? null,
        );
    }

    /** @param array<string, mixed> $credentials */
    private function authorizeOwnerPassword(User $actor, int $storeId, array $credentials): User
    {
        $owner = $this->ownerSettings->get($storeId)['owner'];
        if ($owner === null) {
            throw ValidationException::withMessages([
                'approver_username' => ['Pilih akun Owner di Pengaturan sebelum melanjutkan.'],
            ]);
        }
        if (isset($credentials['approver_user_id']) && (int) $credentials['approver_user_id'] !== $owner['id']) {
            throw ValidationException::withMessages([
                'approver_user_id' => ['Akun Owner tidak sesuai dengan pengaturan toko.'],
            ]);
        }
        if (($credentials['approver_username'] ?? null) !== $owner['username']) {
            throw ValidationException::withMessages([
                'approver_username' => ['Gunakan username Owner yang ditetapkan pada Pengaturan toko.'],
            ]);
        }

        return $this->reauth->confirmPassword(
            $owner['username'],
            (string) $credentials['approver_password'],
            'migration.authorize',
            $actor,
        );
    }

    /** @return array<string, string> */
    private function migrationProductCosts(int $migrationId): array
    {
        return DB::table('data_migration_stock_lines as lines')
            ->join('products', 'products.id', '=', 'lines.product_id')
            ->where('lines.migration_id', $migrationId)
            ->whereNotNull('lines.unit_cost')
            ->select(['products.id', 'products.unit_cost'])
            ->distinct()
            ->orderBy('products.id')
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) $row->id => (string) $row->unit_cost])
            ->all();
    }

    /**
     * @param  list<string>  $productIds
     * @return array<string, string>
     */
    private function productCosts(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return DB::table('products')
            ->whereIn('id', array_map('intval', $productIds))
            ->orderBy('id')
            ->get(['id', 'unit_cost'])
            ->mapWithKeys(fn (object $row): array => [(string) $row->id => (string) $row->unit_cost])
            ->all();
    }

    /** @return list<array{code: string, message: string}> */
    private function warnings(int $storeId): array
    {
        $checks = [
            ['sales', 'sales', 'Sudah ada transaksi penjualan di toko ini.'],
            ['shifts', 'cash_shifts', 'Sudah ada shift kasir di toko ini.'],
            ['goods_receipts', 'goods_receipts', 'Sudah ada penerimaan barang di toko ini.'],
            ['purchase_orders', 'purchase_orders', 'Sudah ada PO di toko ini.'],
        ];
        $warnings = [];
        foreach ($checks as [$code, $table, $message]) {
            if (DB::table($table)->where('store_id', $storeId)->exists()) {
                $warnings[] = ['code' => "{$code}_exist", 'message' => $message];
            }
        }

        return $warnings;
    }
}
