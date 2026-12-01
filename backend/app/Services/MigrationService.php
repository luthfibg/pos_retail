<?php

namespace App\Services;

use App\Models\User;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MigrationService
{
    public const STAGES = [
        ['key' => 'cash', 'label' => 'Saldo Awal'],
        ['key' => 'catalog', 'label' => 'Supplier & Kategori'],
        ['key' => 'stock', 'label' => 'Produk & Stok Awal'],
        ['key' => 'receivables', 'label' => 'Piutang Debitur'],
        ['key' => 'summary', 'label' => 'Kesimpulan'],
    ];

    public function __construct(
        private AuditLogger $audit,
        private MigrationGate $gate,
        private PermissionResolver $permissions,
        private PurchaseOrderOwnerSettingService $ownerSettings,
    ) {}

    /** @return array<string, mixed> */
    public function status(User $user, ?int $storeId): array
    {
        $hasPermission = $storeId !== null
            && $this->permissions->allows($user, 'migration.manage', $storeId);
        if (! $hasPermission) {
            $status = $storeId === null
                ? 'not_started'
                : (string) (DB::table('data_migrations')->where('store_id', $storeId)->value('status') ?? 'not_started');

            return [
                'status' => $status,
                'accessible' => false,
                'started_at' => null,
                'completed_at' => null,
                'stages' => [],
                'can_complete' => false,
                'blockers' => [],
            ];
        }

        $migration = $storeId === null
            ? null
            : DB::table('data_migrations')->where('store_id', $storeId)->first();
        $stockLineCount = $migration === null
            ? 0
            : (int) DB::table('data_migration_stock_lines')->where('migration_id', $migration->id)->count();
        $catalogDraftCount = $migration === null
            ? 0
            : (int) DB::table('data_migration_suppliers')->where('migration_id', $migration->id)->count()
                + (int) DB::table('data_migration_categories')->where('migration_id', $migration->id)->count();
        $receivableLineCount = $migration === null
            ? 0
            : (int) DB::table('data_migration_receivable_lines')->where('migration_id', $migration->id)->count();
        $cashRegisters = $storeId === null ? [] : $this->cashRegisters($storeId, $migration);
        $legacyRemovedBeforeStart = $migration !== null
            && $migration->status === 'removed'
            && $migration->completed_at === null
            && $migration->summary === null;
        $status = $legacyRemovedBeforeStart ? 'not_started' : ($migration->status ?? 'not_started');
        $accessible = ! in_array($status, ['completed', 'removed'], true);
        $blockers = $status === 'removed' || $status === 'completed' || $storeId === null
            ? []
            : $this->completionBlockers($storeId, $migration);

        return [
            'status' => $status,
            'accessible' => $accessible,
            'started_at' => $accessible ? $migration?->started_at : null,
            'completed_at' => $accessible ? $migration?->completed_at : null,
            'stages' => array_map(static function (array $stage) use ($migration, $stockLineCount, $catalogDraftCount, $receivableLineCount, $cashRegisters): array {
                if ($stage['key'] !== 'cash') {
                    if ($stage['key'] === 'catalog') {
                        return $stage + [
                            'state' => $migration?->catalog_confirmed_at !== null
                                ? 'confirmed'
                                : ($catalogDraftCount > 0 ? 'draft' : 'empty'),
                        ];
                    }
                    if ($stage['key'] === 'stock') {
                        return $stage + [
                            'state' => $migration?->stock_confirmed_at !== null
                                ? 'confirmed'
                                : ($stockLineCount > 0 ? 'draft' : 'empty'),
                        ];
                    }
                    if ($stage['key'] === 'receivables') {
                        return $stage + [
                            'state' => $migration?->receivables_confirmed_at !== null
                                ? 'confirmed'
                                : ($receivableLineCount > 0 ? 'draft' : 'empty'),
                        ];
                    }

                    return $stage + ['state' => 'empty'];
                }

                $amount = $migration?->cash_amount;

                return $stage + [
                    'state' => $amount === null
                        ? 'empty'
                        : ($migration->cash_confirmed_at === null ? 'draft' : 'confirmed'),
                    'amount' => $amount === null ? null : Decimal::moneyString(Decimal::money((string) $amount)),
                    'note' => $migration?->cash_note,
                    'cash_registers' => $cashRegisters,
                    'confirmed_at' => $migration?->cash_confirmed_at,
                ];
            }, self::STAGES),
            'can_complete' => $status === 'in_progress' && $blockers === [],
            'blockers' => $blockers,
        ];
    }

    /**
     * @return list<array{register_id: int, name: string, is_active: bool, amount: ?string}>
     */
    private function cashRegisters(int $storeId, ?object $migration): array
    {
        $amounts = $migration?->cash_register_amounts === null
            ? []
            : json_decode((string) $migration->cash_register_amounts, true, 512, JSON_THROW_ON_ERROR);
        $savedRegisterIds = array_map('intval', array_keys($amounts));
        $query = DB::table('registers')
            ->where('store_id', $storeId)
            ->orderBy('id');
        if ($savedRegisterIds === []) {
            $query->where('is_active', true);
        } else {
            $query->where(function ($builder) use ($savedRegisterIds): void {
                $builder->where('is_active', true)->orWhereIn('id', $savedRegisterIds);
            });
        }

        return $query->get(['id', 'name', 'is_active'])
            ->map(static function ($register) use ($amounts): array {
                $savedAmount = $amounts[(string) $register->id] ?? $amounts[(int) $register->id] ?? null;

                return [
                    'register_id' => (int) $register->id,
                    'name' => (string) $register->name,
                    'is_active' => (bool) $register->is_active,
                    'amount' => $savedAmount === null
                        ? null
                        : Decimal::moneyString(Decimal::money((string) $savedAmount)),
                ];
            })->all();
    }

    /**
     * @return list<array{code: string, message: string}>
     */
    public function completionBlockers(int $storeId, ?object $migration = null): array
    {
        $migration ??= DB::table('data_migrations')->where('store_id', $storeId)->first();
        $blockers = [];

        if ($migration === null || $migration->cash_confirmed_at === null) {
            $blockers[] = ['code' => 'stage_cash_unconfirmed', 'message' => 'Konfirmasi tahap Saldo Awal Kas Besar.'];
        }
        if ($migration === null || $migration->catalog_confirmed_at === null) {
            $blockers[] = ['code' => 'stage_catalog_unconfirmed', 'message' => 'Konfirmasi tahap Supplier & Kategori.'];
        }
        if ($migration === null || $migration->stock_confirmed_at === null) {
            $blockers[] = ['code' => 'stage_stock_unconfirmed', 'message' => 'Konfirmasi tahap Stok Awal.'];
        }
        if ($migration === null || $migration->receivables_confirmed_at === null) {
            $blockers[] = ['code' => 'stage_receivables_unconfirmed', 'message' => 'Konfirmasi tahap Piutang Debitur.'];
        }
        $registerAmounts = $migration?->cash_register_amounts === null
            ? []
            : json_decode((string) $migration->cash_register_amounts, true, 512, JSON_THROW_ON_ERROR);
        $registerIdsWithAmounts = array_map('intval', array_keys($registerAmounts));
        if ($registerIdsWithAmounts !== []) {
            $activePettyCashAccounts = DB::table('fund_accounts')
                ->where('store_id', $storeId)
                ->where('type', 'petty_cash')
                ->where('is_active', true)
                ->whereIn('register_id', $registerIdsWithAmounts)
                ->get(['register_id']);
            if (
                $activePettyCashAccounts->count() !== \count($registerIdsWithAmounts)
                || $activePettyCashAccounts->pluck('register_id')->unique()->count() !== \count($registerIdsWithAmounts)
            ) {
                $blockers[] = [
                    'code' => 'register_cash_account_missing',
                    'message' => 'Pastikan setiap mesin kasir yang memiliki saldo awal mempunyai satu akun Kas Kecil aktif.',
                ];
            }
        }

        if ($registerIdsWithAmounts !== []) {
            if (DB::table('cash_shifts')
                ->where('store_id', $storeId)
                ->whereIn('register_id', $registerIdsWithAmounts)
                ->whereIn('status', ['open', 'counting'])
                ->exists()) {
                $blockers[] = [
                    'code' => 'cash_register_shift_open',
                    'message' => 'Tutup shift berjalan pada mesin kasir yang saldo awalnya akan dimigrasikan.',
                ];
            }
        }
        if ($this->ownerSettings->get($storeId)['owner'] === null) {
            $blockers[] = ['code' => 'owner_not_set', 'message' => 'Atur akun Owner di Pengaturan toko.'];
        }

        $activeMainCashAccounts = DB::table('fund_accounts')
            ->where('store_id', $storeId)
            ->where('type', 'main_cash')
            ->where('is_active', true)
            ->count();
        if ($activeMainCashAccounts !== 1) {
            $blockers[] = ['code' => 'main_cash_missing', 'message' => 'Toko harus memiliki tepat satu akun Kas Besar aktif.'];
        }

        $hasStoreFloor = DB::table('locations')
            ->where('store_id', $storeId)
            ->where('type', 'store_floor')
            ->where('is_active', true)
            ->exists();
        if (! $hasStoreFloor) {
            $blockers[] = ['code' => 'store_location_missing', 'message' => 'Aktifkan lokasi lantai toko sebelum menyelesaikan migrasi.'];
        }

        return $blockers;
    }

    /** @return array<string, mixed> */
    public function start(User $actor, int $storeId): array
    {
        abort_unless($this->permissions->allows($actor, 'migration.manage', $storeId), 403);

        DB::transaction(function () use ($actor, $storeId): void {
            abort_if(
                DB::table('stores')->where('id', $storeId)->lockForUpdate()->first() === null,
                404,
            );

            $startedAt = now();
            $existing = DB::table('data_migrations')
                ->where('store_id', $storeId)
                ->lockForUpdate()
                ->first();

            if ($existing === null) {
                $migrationId = (int) DB::table('data_migrations')->insertGetId([
                    'store_id' => $storeId,
                    'status' => 'in_progress',
                    'started_by' => (int) $actor->getKey(),
                    'started_at' => $startedAt,
                    'created_at' => $startedAt,
                ]);
            } elseif (
                $existing->status === 'removed'
                && $existing->completed_at === null
                && $existing->summary === null
                && ! DB::table('fund_ledger_entries')
                    ->where('ref_type', 'data_migration')
                    ->where('ref_id', $existing->id)
                    ->exists()
                && ! DB::table('customer_opening_receivables')
                    ->where('migration_id', $existing->id)
                    ->exists()
                && ! DB::table('inventory_movements')
                    ->where('data_migration_id', $existing->id)
                    ->exists()
            ) {
                $migrationId = (int) $existing->id;
                DB::table('data_migrations')->where('id', $migrationId)->update([
                    'status' => 'in_progress',
                    'started_by' => (int) $actor->getKey(),
                    'started_at' => $startedAt,
                    'completed_by' => null,
                    'completed_at' => null,
                    'cutover_date' => null,
                    'removed_by' => null,
                    'removed_at' => null,
                    'summary' => null,
                    'cash_amount' => null,
                    'cash_note' => null,
                    'cash_confirmed_at' => null,
                    'cash_register_amounts' => null,
                    'catalog_confirmed_at' => null,
                    'stock_confirmed_at' => null,
                    'receivables_confirmed_at' => null,
                ]);
            } else {
                throw ValidationException::withMessages([
                    'status' => ['Migrasi sudah dimulai atau telah ditutup.'],
                ])->status(409);
            }

            $this->audit->log(
                'migration.start',
                'data_migration',
                $migrationId,
                after: ['status' => 'in_progress'],
                actorId: (int) $actor->getKey(),
                storeId: $storeId,
            );
        });

        return $this->status($actor, $storeId);
    }

    public function assertInProgress(int $storeId): void
    {
        if (! $this->gate->isInProgress($storeId)) {
            throw ValidationException::withMessages([
                'status' => ['Migrasi tidak sedang berjalan.'],
            ])->status(409);
        }
    }

    public function assertWritable(int $storeId): void
    {
        $this->assertInProgress($storeId);
    }
}
