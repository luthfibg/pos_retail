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
        ['key' => 'stock', 'label' => 'Stok Awal'],
        ['key' => 'receivables', 'label' => 'Piutang Debitur'],
        ['key' => 'summary', 'label' => 'Resume'],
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
        $migration = $storeId === null
            ? null
            : DB::table('data_migrations')->where('store_id', $storeId)->first();
        $stockLineCount = $migration === null
            ? 0
            : (int) DB::table('data_migration_stock_lines')->where('migration_id', $migration->id)->count();
        $receivableLineCount = $migration === null
            ? 0
            : (int) DB::table('data_migration_receivable_lines')->where('migration_id', $migration->id)->count();
        $status = $migration->status ?? 'not_started';
        $accessible = $storeId !== null
            && $status !== 'removed'
            && $this->permissions->allows($user, 'migration.manage', $storeId);
        $blockers = $status === 'removed' || $status === 'completed' || $storeId === null
            ? []
            : $this->completionBlockers($storeId, $migration);

        return [
            'status' => $status,
            'accessible' => $accessible,
            'started_at' => $accessible ? $migration?->started_at : null,
            'completed_at' => $accessible ? $migration?->completed_at : null,
            'stages' => array_map(static function (array $stage) use ($migration, $stockLineCount, $receivableLineCount): array {
                if ($stage['key'] !== 'cash') {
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
                    'confirmed_at' => $migration?->cash_confirmed_at,
                ];
            }, self::STAGES),
            'can_complete' => $status === 'in_progress' && $blockers === [],
            'blockers' => $blockers,
        ];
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
        if ($migration === null || $migration->stock_confirmed_at === null) {
            $blockers[] = ['code' => 'stage_stock_unconfirmed', 'message' => 'Konfirmasi tahap Stok Awal.'];
        }
        if ($migration === null || $migration->receivables_confirmed_at === null) {
            $blockers[] = ['code' => 'stage_receivables_unconfirmed', 'message' => 'Konfirmasi tahap Piutang Debitur.'];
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

            if (DB::table('data_migrations')->where('store_id', $storeId)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages([
                    'status' => ['Migrasi sudah dimulai atau telah ditutup.'],
                ])->status(409);
            }

            $startedAt = now();
            $migrationId = (int) DB::table('data_migrations')->insertGetId([
                'store_id' => $storeId,
                'status' => 'in_progress',
                'started_by' => (int) $actor->getKey(),
                'started_at' => $startedAt,
                'created_at' => $startedAt,
            ]);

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
