<?php

namespace App\Services;

use App\Models\User;
use App\Support\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MigrationResetService
{
    public function __construct(
        private InventoryService $inventory,
        private FinancialService $financial,
        private PurchaseRequisitionService $requisitions,
        private AuditLogger $audit,
    ) {}

    /** @return array{status: string} */
    public function reset(User $actor, User $approver, int $storeId): array
    {
        return DB::transaction(function () use ($actor, $approver, $storeId): array {
            $migration = DB::table('data_migrations')
                ->where('store_id', $storeId)
                ->lockForUpdate()
                ->first();

            if ($migration === null || $migration->status !== 'completed') {
                throw ValidationException::withMessages([
                    'status' => ['Reset hanya tersedia setelah migrasi berhasil diselesaikan.'],
                ])->status(409);
            }

            if ($migration->summary === null) {
                throw ValidationException::withMessages([
                    'migration' => ['Ringkasan migrasi tidak tersedia; reset ditolak demi menjaga data.'],
                ])->status(409);
            }
            $summary = json_decode((string) $migration->summary, true, 512, JSON_THROW_ON_ERROR);
            if (($summary['reset_tracking_version'] ?? null) !== 1) {
                throw ValidationException::withMessages([
                    'migration' => ['Migrasi ini diselesaikan sebelum dukungan reset aman tersedia, sehingga tidak dapat direset otomatis.'],
                ])->status(409);
            }

            $stockLines = DB::table('data_migration_stock_lines')
                ->where('migration_id', $migration->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['product_id', 'unit_cost']);
            $productIds = $stockLines->pluck('product_id')->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all();
            $costedProductIds = $stockLines
                ->filter(fn (object $line): bool => $line->unit_cost !== null)
                ->pluck('product_id')
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();
            $trackedCostIds = array_map('intval', array_keys($summary['stock']['previous_product_costs'] ?? []));
            $postedCostIds = array_map('intval', array_keys($summary['stock']['posted_product_costs'] ?? []));
            sort($trackedCostIds);
            sort($postedCostIds);
            if ($trackedCostIds !== $costedProductIds || $postedCostIds !== $costedProductIds) {
                throw ValidationException::withMessages([
                    'migration' => ['Snapshot harga modal migrasi tidak lengkap; reset ditolak demi menjaga data produk.'],
                ])->status(409);
            }
            $products = DB::table('products')
                ->where('store_id', $storeId)
                ->whereIn('id', $productIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'unit_cost'])
                ->keyBy('id');

            $customerLines = DB::table('data_migration_receivable_lines')
                ->where('migration_id', $migration->id)
                ->where('customer_created_by_migration', true)
                ->whereNotNull('customer_id')
                ->orderBy('customer_id')
                ->lockForUpdate()
                ->get(['id', 'customer_id']);
            $customerIds = $customerLines->pluck('customer_id')->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all();
            if ($customerIds !== []) {
                DB::table('customers')
                    ->where('store_id', $storeId)
                    ->whereIn('id', $customerIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get(['id']);
            }

            $this->lockMigrationFundAccounts($storeId, (int) $migration->id);
            $restoredCreditLimitCustomerIds = $this->restoreMigrationCreditLimits(
                $storeId,
                $summary['receivables']['credit_limits'] ?? [],
            );
            $this->assertNoDownstreamUsage($storeId, $migration, $summary, $productIds, $customerIds, $products);
            $catalogDrafts = $this->assertNoDownstreamCatalogUsage($storeId, (int) $migration->id, $productIds);

            $openingReceivableIds = DB::table('customer_opening_receivables')
                ->where('migration_id', $migration->id)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            $this->financial->reverseMigrationOpeningCash($actor, $storeId, (int) $migration->id);
            $this->inventory->reverseMigrationOpeningBalances($actor, $storeId, (int) $migration->id);
            DB::table('customer_opening_receivables')->where('migration_id', $migration->id)->delete();

            $deletedCustomerIds = [];
            $retainedCustomerIds = [];
            foreach ($customerLines as $line) {
                $customerId = (int) $line->customer_id;
                $customer = DB::table('customers')
                    ->where('store_id', $storeId)
                    ->where('id', $customerId)
                    ->first(['id', 'created_at', 'updated_at']);
                if ($customer === null) {
                    DB::table('data_migration_receivable_lines')->where('id', $line->id)->update([
                        'customer_id' => null,
                        'customer_created_by_migration' => false,
                    ]);

                    continue;
                }

                if ((string) $customer->updated_at > (string) $customer->created_at) {
                    DB::table('data_migration_receivable_lines')->where('id', $line->id)->update([
                        'customer_created_by_migration' => false,
                    ]);
                    $retainedCustomerIds[] = $customerId;

                    continue;
                }

                DB::table('data_migration_receivable_lines')->where('id', $line->id)->update([
                    'customer_id' => null,
                    'customer_created_by_migration' => false,
                ]);
                DB::table('customers')->where('id', $customerId)->delete();
                $this->audit->log(
                    'customer.delete',
                    'customer',
                    $customerId,
                    before: ['source' => 'migration_reset', 'migration_id' => (int) $migration->id],
                    actorId: (int) $actor->getKey(),
                    storeId: $storeId,
                );
                $deletedCustomerIds[] = $customerId;
            }

            foreach (($summary['stock']['previous_product_costs'] ?? []) as $productId => $previousCost) {
                if ($products->has((int) $productId)) {
                    DB::update(
                        'UPDATE products SET unit_cost = ROUND(CAST(? AS DECIMAL(18,4)), 4) WHERE id = ?',
                        [$previousCost, (int) $productId],
                    );
                }
            }

            $migrationProductIds = DB::table('data_migration_products')
                ->where('migration_id', $migration->id)
                ->whereNotNull('product_id')
                ->pluck('product_id')
                ->map(fn ($id): int => (int) $id)
                ->all();
            if ($migrationProductIds !== []) {
                DB::table('product_suppliers')->whereIn('product_id', $migrationProductIds)->delete();
                DB::table('products')
                    ->where('store_id', $storeId)
                    ->whereIn('id', $migrationProductIds)
                    ->update(['status' => 'inactive', 'category_id' => null]);
            }
            if ($catalogDrafts['supplier_ids'] !== []) {
                DB::table('suppliers')->where('store_id', $storeId)->whereIn('id', $catalogDrafts['supplier_ids'])->delete();
            }
            if ($catalogDrafts['category_ids'] !== []) {
                DB::table('categories')->where('store_id', $storeId)->whereIn('id', $catalogDrafts['category_ids'])->delete();
            }

            if ($productIds !== []) {
                $this->requisitions->synchronizeAutomatic($actor, $storeId, $productIds);
            }

            DB::table('data_migrations')->where('id', $migration->id)->update([
                'status' => 'in_progress',
                'completed_by' => null,
                'completed_at' => null,
                'cutover_date' => null,
                'summary' => null,
                'cash_confirmed_at' => null,
                'catalog_confirmed_at' => null,
                'stock_confirmed_at' => null,
                'receivables_confirmed_at' => null,
            ]);

            $this->audit->log(
                'migration.reset',
                'data_migration',
                (int) $migration->id,
                before: [
                    'status' => 'completed',
                    'summary' => $summary,
                    'opening_receivables' => \count($openingReceivableIds),
                ],
                after: [
                    'status' => 'in_progress',
                    'deleted_customer_ids' => $deletedCustomerIds,
                    'retained_customer_ids' => $retainedCustomerIds,
                    'restored_credit_limit_customer_ids' => $restoredCreditLimitCustomerIds,
                    'retained_inactive_product_ids' => $migrationProductIds,
                    'deleted_supplier_ids' => $catalogDrafts['supplier_ids'],
                    'deleted_category_ids' => $catalogDrafts['category_ids'],
                ],
                selfApproval: (int) $actor->getKey() === (int) $approver->getKey(),
                actorId: (int) $actor->getKey(),
                storeId: $storeId,
            );

            return ['status' => 'in_progress'];
        });
    }

    /**
     * @param  list<array{customer_id: int, previous_record_id: int|null, migration_record_id: int, migration_limit: string}>  $snapshots
     * @return list<int>
     */
    private function restoreMigrationCreditLimits(int $storeId, array $snapshots): array
    {
        $restored = [];
        foreach ($snapshots as $snapshot) {
            $customerId = (int) $snapshot['customer_id'];
            $migrationRecordId = (int) $snapshot['migration_record_id'];
            $previousRecordId = $snapshot['previous_record_id'] === null
                ? null
                : (int) $snapshot['previous_record_id'];

            if ($migrationRecordId === $previousRecordId) {
                continue;
            }

            $customerExists = DB::table('customers')
                ->where('store_id', $storeId)
                ->where('id', $customerId)
                ->exists();
            if (! $customerExists) {
                throw ValidationException::withMessages([
                    'migration' => ['Debitur batas kredit migrasi tidak ditemukan; reset ditolak demi menjaga data.'],
                ])->status(409);
            }

            $record = DB::table('customer_credit_limits')
                ->where('customer_id', $customerId)
                ->where('id', $migrationRecordId)
                ->lockForUpdate()
                ->first(['id', 'limit_amount']);
            $current = DB::table('customer_credit_limits')
                ->where('customer_id', $customerId)
                ->orderByDesc('effective_from')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first(['id']);
            if ($record === null || $current === null || (int) $current->id !== $migrationRecordId
                || Decimal::money((string) $record->limit_amount) !== Decimal::money((string) $snapshot['migration_limit'])) {
                throw ValidationException::withMessages([
                    'migration' => ['Batas kredit debitur berubah setelah cutover; reset ditolak demi menjaga perubahan operasional.'],
                ])->status(409);
            }

            if ($previousRecordId !== null) {
                $previous = DB::table('customer_credit_limits')
                    ->where('customer_id', $customerId)
                    ->where('id', $previousRecordId)
                    ->exists();
                if (! $previous) {
                    throw ValidationException::withMessages([
                        'migration' => ['Riwayat batas kredit sebelum migrasi tidak ditemukan; reset ditolak demi menjaga data.'],
                    ])->status(409);
                }
            }

            DB::table('customer_credit_limits')->where('id', $migrationRecordId)->delete();
            $restoredCurrentId = DB::table('customer_credit_limits')
                ->where('customer_id', $customerId)
                ->orderByDesc('effective_from')
                ->orderByDesc('id')
                ->value('id');
            if (($restoredCurrentId === null ? null : (int) $restoredCurrentId) !== $previousRecordId) {
                throw ValidationException::withMessages([
                    'migration' => ['Riwayat batas kredit tidak dapat dipulihkan dengan aman; reset ditolak.'],
                ])->status(409);
            }
            $restored[] = $customerId;
        }

        return $restored;
    }

    /**
     * @param  list<int>  $productIds
     * @return array{supplier_ids: list<int>, category_ids: list<int>}
     */
    private function assertNoDownstreamCatalogUsage(int $storeId, int $migrationId, array $productIds): array
    {
        $supplierIds = DB::table('data_migration_suppliers')
            ->where('migration_id', $migrationId)
            ->whereNotNull('supplier_id')
            ->pluck('supplier_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $categoryIds = DB::table('data_migration_categories')
            ->where('migration_id', $migrationId)
            ->whereNotNull('category_id')
            ->pluck('category_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($supplierIds !== []) {
            $supplierUsedByOtherProduct = DB::table('product_suppliers')
                ->whereIn('supplier_id', $supplierIds)
                ->when($productIds !== [], fn ($query) => $query->whereNotIn('product_id', $productIds))
                ->exists();
            $supplierUsedByPurchasing = DB::table('purchase_orders')->whereIn('supplier_id', $supplierIds)->exists()
                || DB::table('goods_receipts')->whereIn('supplier_id', $supplierIds)->exists()
                || DB::table('supplier_returns')->whereIn('supplier_id', $supplierIds)->exists();
            if ($supplierUsedByOtherProduct || $supplierUsedByPurchasing) {
                throw ValidationException::withMessages([
                    'migration' => ['Supplier yang dibuat oleh migrasi sudah dipakai proses lain; reset ditolak.'],
                ])->status(409);
            }
        }

        if ($categoryIds !== []) {
            $categoryUsedByOtherProduct = DB::table('products')
                ->where('store_id', $storeId)
                ->whereIn('category_id', $categoryIds)
                ->when($productIds !== [], fn ($query) => $query->whereNotIn('id', $productIds))
                ->exists();
            $categoryHasChildren = DB::table('categories')->whereIn('parent_id', $categoryIds)->exists();
            $categoryUsedByShelf = DB::table('shelves')->whereIn('category_id', $categoryIds)->exists();
            $categoryUsedByOpname = DB::table('stock_opname_session_categories')->whereIn('category_id', $categoryIds)->exists()
                || DB::table('stock_opname_items')->whereIn('category_id', $categoryIds)->exists();
            if ($categoryUsedByOtherProduct || $categoryHasChildren || $categoryUsedByShelf || $categoryUsedByOpname) {
                throw ValidationException::withMessages([
                    'migration' => ['Kategori yang dibuat oleh migrasi sudah dipakai data lain; reset ditolak.'],
                ])->status(409);
            }
        }

        return ['supplier_ids' => $supplierIds, 'category_ids' => $categoryIds];
    }

    private function lockMigrationFundAccounts(int $storeId, int $migrationId): void
    {
        $fundIds = DB::table('fund_ledger_entries as ledger')
            ->join('fund_accounts as fund', 'fund.id', '=', 'ledger.fund_account_id')
            ->where('fund.store_id', $storeId)
            ->where('ledger.ref_id', $migrationId)
            ->whereIn('ledger.ref_type', ['data_migration', 'migration_reset'])
            ->orderBy('fund.id')
            ->pluck('fund.id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($fundIds !== []) {
            DB::table('fund_accounts')
                ->where('store_id', $storeId)
                ->whereIn('id', $fundIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);
        }
    }

    /**
     * @param  list<int>  $productIds
     * @param  list<int>  $customerIds
     * @param  Collection<int, object>  $products
     */
    private function assertNoDownstreamUsage(
        int $storeId,
        object $migration,
        array $summary,
        array $productIds,
        array $customerIds,
        $products,
    ): void {
        $movementMaxId = (int) ($summary['stock']['movement_max_id'] ?? 0);
        $stockLineCount = (int) ($summary['stock']['line_count'] ?? 0);
        $trackedMovements = DB::table('inventory_movements')
            ->where('store_id', $storeId)
            ->where('data_migration_id', $migration->id)
            ->where('ref_type', 'opening_balance')
            ->where('id', '<=', $movementMaxId)
            ->count();
        if ($stockLineCount > 0 && ($movementMaxId < 1 || $trackedMovements < $stockLineCount)) {
            throw ValidationException::withMessages([
                'migration' => ['Pergerakan stok migrasi tidak dapat ditelusuri lengkap; reset ditolak demi menjaga saldo stok.'],
            ])->status(409);
        }

        if ($productIds !== []) {
            if (DB::table('inventory_movements')
                ->where('store_id', $storeId)
                ->whereIn('product_id', $productIds)
                ->where('id', '>', $movementMaxId)
                ->exists()) {
                throw ValidationException::withMessages([
                    'migration' => ['Stok salah satu produk migrasi sudah berubah setelah migrasi selesai. Selesaikan koreksi operasionalnya sebelum reset.'],
                ])->status(409);
            }

            foreach (($summary['stock']['posted_product_costs'] ?? []) as $productId => $postedCost) {
                if (! $products->has((int) $productId)) {
                    throw ValidationException::withMessages([
                        'migration' => ['Produk stok migrasi tidak lagi tersedia; reset ditolak.'],
                    ])->status(409);
                }
                $changed = DB::table('products')
                    ->where('id', (int) $productId)
                    ->whereRaw('unit_cost <> CAST(? AS DECIMAL(18,4))', [$postedCost])
                    ->exists();
                if ($changed) {
                    throw ValidationException::withMessages([
                        'migration' => ['Harga modal produk migrasi sudah diubah setelah migrasi selesai. Pulihkan nilai tersebut sebelum reset.'],
                    ])->status(409);
                }
            }

            $submittedRequisition = DB::table('purchase_requisition_items as item')
                ->join('purchase_requisitions as requisition', 'requisition.id', '=', 'item.pr_id')
                ->where('requisition.store_id', $storeId)
                ->whereIn('item.product_id', $productIds)
                ->whereNotIn('requisition.status', ['draft', 'cancelled'])
                ->where(function ($query) use ($migration): void {
                    $query->where('requisition.created_at', '>', $migration->completed_at)
                        ->orWhere('requisition.submitted_at', '>', $migration->completed_at);
                })
                ->exists();
            if ($submittedRequisition) {
                throw ValidationException::withMessages([
                    'migration' => ['Permintaan pembelian untuk produk migrasi sudah diajukan setelah migrasi selesai. Selesaikan permintaan tersebut sebelum reset.'],
                ])->status(409);
            }

            $createdPurchaseOrder = DB::table('purchase_order_items as item')
                ->join('purchase_orders as purchase_order', 'purchase_order.id', '=', 'item.po_id')
                ->where('purchase_order.store_id', $storeId)
                ->whereIn('item.product_id', $productIds)
                ->where('purchase_order.status', '<>', 'cancelled')
                ->where('purchase_order.created_at', '>', $migration->completed_at)
                ->exists();
            if ($createdPurchaseOrder) {
                throw ValidationException::withMessages([
                    'migration' => ['Pesanan pembelian untuk produk migrasi dibuat setelah migrasi selesai. Selesaikan pesanan tersebut sebelum reset.'],
                ])->status(409);
            }
        }

        $openingReceivables = DB::table('customer_opening_receivables')
            ->where('migration_id', $migration->id);
        if ((clone $openingReceivables)->whereNotNull('billing_period_id')->exists()) {
            throw ValidationException::withMessages([
                'migration' => ['Saldo piutang migrasi sudah terikat ke periode penagihan dan tidak dapat direset.'],
            ])->status(409);
        }

        $openingReceivableIds = (clone $openingReceivables)->pluck('id')->all();
        if ($openingReceivableIds !== [] && DB::table('receivable_invoice_opening_lines')
            ->whereIn('opening_receivable_id', $openingReceivableIds)
            ->exists()) {
            throw ValidationException::withMessages([
                'migration' => ['Saldo piutang migrasi sudah digunakan pada invoice dan tidak dapat direset.'],
            ])->status(409);
        }

        foreach ($customerIds as $customerId) {
            $hasCustomerActivity = DB::table('sales')->where('customer_id', $customerId)->exists()
                || DB::table('receivable_invoice_lines')->where('customer_id', $customerId)->exists()
                || DB::table('receivable_invoice_opening_lines')->where('customer_id', $customerId)->exists()
                || DB::table('customer_credit_limits')->where('customer_id', $customerId)->exists()
                || DB::table('customer_opening_receivables')
                    ->where('customer_id', $customerId)
                    ->where('migration_id', '<>', $migration->id)
                    ->exists()
                || DB::table('data_migration_receivable_lines')
                    ->where('customer_id', $customerId)
                    ->where('migration_id', '<>', $migration->id)
                    ->exists();
            if ($hasCustomerActivity) {
                throw ValidationException::withMessages([
                    'migration' => ['Profil debitur yang dibuat migrasi sudah digunakan di data lain dan tidak dapat dihapus otomatis.'],
                ])->status(409);
            }
        }

        $netFunds = $this->migrationFundNet($storeId, (int) $migration->id);
        foreach ($netFunds as $fundId => $balance) {
            if ($balance === 0) {
                continue;
            }
            $fund = DB::table('fund_accounts')
                ->where('store_id', $storeId)
                ->where('id', $fundId)
                ->first(['type', 'register_id']);
            if ($fund !== null && $fund->type === 'petty_cash' && $fund->register_id !== null
                && DB::table('cash_shifts')
                    ->where('store_id', $storeId)
                    ->where('register_id', $fund->register_id)
                    ->where('opened_at', '>', $migration->completed_at)
                    ->exists()) {
                throw ValidationException::withMessages([
                    'migration' => ['Kas hasil migrasi sudah digunakan oleh shift kasir setelah migrasi selesai. Tutup dan selesaikan shift tersebut sebelum reset.'],
                ])->status(409);
            }
            $lastMigrationEntryId = DB::table('fund_ledger_entries')
                ->where('fund_account_id', $fundId)
                ->where('ref_type', 'data_migration')
                ->where('ref_id', $migration->id)
                ->max('id');
            if ($lastMigrationEntryId !== null && DB::table('fund_ledger_entries')
                ->where('fund_account_id', $fundId)
                ->where('id', '>', $lastMigrationEntryId)
                ->exists()) {
                throw ValidationException::withMessages([
                    'migration' => ['Saldo kas hasil migrasi sudah digunakan setelah migrasi selesai. Selesaikan transaksi kas terlebih dahulu.'],
                ])->status(409);
            }
        }
    }

    /** @return array<int, int> */
    private function migrationFundNet(int $storeId, int $migrationId): array
    {
        $entries = DB::table('fund_ledger_entries as ledger')
            ->join('fund_accounts as fund', 'fund.id', '=', 'ledger.fund_account_id')
            ->where('fund.store_id', $storeId)
            ->where('ledger.entry_type', 'opening_balance')
            ->where('ledger.ref_id', $migrationId)
            ->whereIn('ledger.ref_type', ['data_migration', 'migration_reset'])
            ->get(['ledger.fund_account_id', 'ledger.amount', 'ledger.ref_type']);

        $net = [];
        foreach ($entries as $entry) {
            $fundId = (int) $entry->fund_account_id;
            $net[$fundId] = ($net[$fundId] ?? 0) + Decimal::money((string) $entry->amount);
        }

        return $net;
    }
}
