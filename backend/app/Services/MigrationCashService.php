<?php

namespace App\Services;

use App\Models\User;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class MigrationCashService
{
    public function __construct(
        private MigrationService $migration,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  list<array{register_id: int, amount?: ?string}>  $cashRegisters
     * @return array<string, mixed>
     */
    public function save(User $actor, int $storeId, string $amount, ?string $note, array $cashRegisters = []): array
    {
        return DB::transaction(function () use ($actor, $storeId, $amount, $note, $cashRegisters): array {
            $migration = DB::table('data_migrations')
                ->where('store_id', $storeId)
                ->lockForUpdate()
                ->first();
            $this->migration->assertInProgress($storeId);

            if ($migration === null) {
                throw new LogicException('Migration status row disappeared while locked.');
            }

            $amountCents = Decimal::money($amount);
            if ($amountCents < 0 || $amountCents > Decimal::money('999999999999')) {
                throw ValidationException::withMessages([
                    'amount' => ['Nominal harus antara Rp0 dan Rp999.999.999.999,00.'],
                ]);
            }

            $normalizedAmount = Decimal::moneyString($amountCents);
            $normalizedNote = trim((string) $note);
            $normalizedNote = $normalizedNote === '' ? null : $normalizedNote;
            $normalizedRegisterAmounts = [];
            $registerIds = [];
            foreach ($cashRegisters as $cashRegister) {
                $registerId = (int) $cashRegister['register_id'];
                $registerIds[] = $registerId;
                $registerAmount = $cashRegister['amount'] ?? null;
                if ($registerAmount !== null) {
                    $normalizedRegisterAmounts[(string) $registerId] = Decimal::moneyString(
                        Decimal::money($registerAmount),
                    );
                }
            }

            if ($registerIds !== []) {
                $knownRegisters = DB::table('registers')
                    ->where('store_id', $storeId)
                    ->whereIn('id', $registerIds)
                    ->lockForUpdate()
                    ->count();
                if ($knownRegisters !== \count(array_unique($registerIds))) {
                    throw ValidationException::withMessages([
                        'cash_registers' => ['Pilih mesin kasir yang terdaftar di toko ini.'],
                    ]);
                }
            }

            $registerIdsWithAmounts = array_map('intval', array_keys($normalizedRegisterAmounts));
            if ($registerIdsWithAmounts !== []) {
                $fundAccounts = DB::table('fund_accounts')
                    ->where('store_id', $storeId)
                    ->where('type', 'petty_cash')
                    ->where('is_active', true)
                    ->whereIn('register_id', $registerIdsWithAmounts)
                    ->lockForUpdate()
                    ->get(['register_id']);
                if (
                    $fundAccounts->count() !== \count($registerIdsWithAmounts)
                    || $fundAccounts->pluck('register_id')->unique()->count() !== \count($registerIdsWithAmounts)
                ) {
                    throw ValidationException::withMessages([
                        'cash_registers' => ['Akun Kas Kecil aktif untuk setiap mesin kasir yang diisi harus tersedia.'],
                    ]);
                }
            }

            DB::table('data_migrations')->where('id', $migration->id)->update([
                'cash_amount' => $normalizedAmount,
                'cash_note' => $normalizedNote,
                'cash_confirmed_at' => null,
                'cash_register_amounts' => $normalizedRegisterAmounts === []
                    ? null
                    : json_encode($normalizedRegisterAmounts, JSON_THROW_ON_ERROR),
            ]);

            $this->audit->log(
                'migration.stage_save',
                'data_migration',
                (int) $migration->id,
                before: [
                    'stage' => 'cash',
                    'state' => $migration->cash_confirmed_at === null ? 'draft' : 'confirmed',
                    'amount' => $migration->cash_amount,
                    'cash_register_amounts' => $migration->cash_register_amounts,
                ],
                after: [
                    'stage' => 'cash',
                    'state' => 'draft',
                    'amount' => $normalizedAmount,
                    'cash_register_amounts' => $normalizedRegisterAmounts,
                ],
                actorId: (int) $actor->getKey(),
                storeId: $storeId,
            );

            return $this->cashStage($actor, $storeId);
        });
    }

    /** @return array<string, mixed> */
    public function confirm(User $actor, int $storeId): array
    {
        return DB::transaction(function () use ($actor, $storeId): array {
            $migration = DB::table('data_migrations')
                ->where('store_id', $storeId)
                ->lockForUpdate()
                ->first();
            $this->migration->assertInProgress($storeId);

            if ($migration === null) {
                throw new LogicException('Migration status row disappeared while locked.');
            }
            if ($migration->cash_amount === null) {
                throw ValidationException::withMessages([
                    'amount' => ['Isi saldo awal Kas Besar sebelum menandai tahap selesai.'],
                ]);
            }

            if ($migration->cash_confirmed_at === null) {
                $confirmedAt = now();
                DB::table('data_migrations')->where('id', $migration->id)->update([
                    'cash_confirmed_at' => $confirmedAt,
                ]);

                $this->audit->log(
                    'migration.stage_confirm',
                    'data_migration',
                    (int) $migration->id,
                    after: [
                        'stage' => 'cash',
                        'state' => 'confirmed',
                        'amount' => Decimal::moneyString(Decimal::money((string) $migration->cash_amount)),
                    ],
                    actorId: (int) $actor->getKey(),
                    storeId: $storeId,
                );
            }

            return $this->cashStage($actor, $storeId);
        });
    }

    /** @return array<string, mixed> */
    private function cashStage(User $actor, int $storeId): array
    {
        $status = $this->migration->status($actor, $storeId);
        foreach ($status['stages'] as $stage) {
            if ($stage['key'] === 'cash') {
                return $stage;
            }
        }

        throw new LogicException('Cash migration stage is missing.');
    }
}
