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

    /** @return array<string, mixed> */
    public function save(User $actor, int $storeId, string $amount, ?string $note): array
    {
        return DB::transaction(function () use ($actor, $storeId, $amount, $note): array {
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

            DB::table('data_migrations')->where('id', $migration->id)->update([
                'cash_amount' => $normalizedAmount,
                'cash_note' => $normalizedNote,
                'cash_confirmed_at' => null,
            ]);

            $this->audit->log(
                'migration.stage_save',
                'data_migration',
                (int) $migration->id,
                before: [
                    'stage' => 'cash',
                    'state' => $migration->cash_confirmed_at === null ? 'draft' : 'confirmed',
                    'amount' => $migration->cash_amount,
                ],
                after: ['stage' => 'cash', 'state' => 'draft', 'amount' => $normalizedAmount],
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
