<?php

namespace App\Services;

use App\Models\User;
use App\Support\Decimal;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class RegisterService
{
    public function __construct(private AuditLogger $audit, private CashDepositService $deposits) {}

    /** @return list<array<string, mixed>> */
    public function list(int $storeId): array
    {
        return DB::table('registers as r')
            ->leftJoin('fund_accounts as f', function ($join) {
                $join->on('f.register_id', '=', 'r.id')
                    ->where('f.type', '=', 'petty_cash');
            })
            ->where('r.store_id', $storeId)
            ->orderBy('r.id')
            ->get([
                'r.id', 'r.name', 'r.is_active', 'f.id as fund_account_id',
                'f.name as fund_account_name',
            ])
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'name' => $row->name,
                'is_active' => (bool) $row->is_active,
                'fund_account_id' => $row->fund_account_id === null ? null : (int) $row->fund_account_id,
                'fund_account_name' => $row->fund_account_name,
                'active_shift' => $this->activeShift((int) $row->id),
            ])->all();
    }

    /** @return list<array<string, mixed>> */
    public function available(int $storeId): array
    {
        return DB::table('registers as r')
            ->where('r.store_id', $storeId)
            ->where('r.is_active', true)
            ->orderBy('r.id')
            ->get(['r.id', 'r.name'])
            ->map(function ($row) use ($storeId) {
                $shift = $this->activeShift((int) $row->id);
                $pendingDeposit = DB::table('cash_deposits as d')
                    ->join('cash_shifts as s', 's.id', '=', 'd.shift_id')
                    ->where('s.register_id', $row->id)
                    ->where('d.status', 'draft')
                    ->exists();
                $reason = $shift !== null
                    ? "Sedang digunakan oleh {$shift['cashier_name']}."
                    : ($pendingDeposit ? 'Setoran akhir kasir jaga sebelumnya belum diserahkan.' : null);

                return [
                    'id' => (int) $row->id,
                    'name' => $row->name,
                    'opening_balance' => $this->openingBalance($storeId, (int) $row->id),
                    'is_available' => $reason === null,
                    'unavailable_reason' => $reason,
                ];
            })->all();
    }

    public function openingBalance(int $storeId, int $registerId): string
    {
        $previousShift = DB::table('cash_shifts')
            ->where('store_id', $storeId)
            ->where('register_id', $registerId)
            ->whereIn('status', ['closed', 'reviewed'])
            ->orderByDesc('id')
            ->first(['float_kept', 'closed_at']);

        $migratedOpening = DB::table('fund_ledger_entries as ledger')
            ->join('fund_accounts as fund', 'fund.id', '=', 'ledger.fund_account_id')
            ->join('data_migrations as migration', function ($join): void {
                $join->on('migration.id', '=', 'ledger.ref_id')
                    ->where('migration.status', '=', 'completed');
            })
            ->where('fund.store_id', $storeId)
            ->where('fund.register_id', $registerId)
            ->where('fund.type', 'petty_cash')
            ->where('ledger.entry_type', 'opening_balance')
            ->where('ledger.ref_type', 'data_migration')
            ->orderByDesc('ledger.id')
            ->first(['ledger.amount', 'ledger.occurred_at']);

        $registerOpening = DB::table('fund_ledger_entries as ledger')
            ->join('fund_accounts as fund', 'fund.id', '=', 'ledger.fund_account_id')
            ->where('fund.store_id', $storeId)
            ->where('fund.register_id', $registerId)
            ->where('fund.type', 'petty_cash')
            ->where('ledger.entry_type', 'opening_balance')
            ->where('ledger.ref_type', 'register_initialization')
            ->orderByDesc('ledger.id')
            ->first(['ledger.amount', 'ledger.occurred_at']);
        $opening = $migratedOpening;
        if ($registerOpening !== null && (
            $opening === null
            || strcmp((string) $registerOpening->occurred_at, (string) $opening->occurred_at) >= 0
        )) {
            $opening = $registerOpening;
        }

        if ($previousShift !== null && (
            $opening === null
            || strcmp((string) $previousShift->closed_at, (string) $opening->occurred_at) >= 0
        )) {
            return Decimal::moneyString(Decimal::money((string) $previousShift->float_kept));
        }
        if ($opening !== null) {
            return Decimal::moneyString(Decimal::money((string) $opening->amount));
        }

        $hasShiftHistory = DB::table('cash_shifts')
            ->where('store_id', $storeId)->where('register_id', $registerId)->exists();
        $hasOpeningLedger = DB::table('fund_ledger_entries as ledger')
            ->join('fund_accounts as fund', 'fund.id', '=', 'ledger.fund_account_id')
            ->where('fund.store_id', $storeId)->where('fund.register_id', $registerId)
            ->where('fund.type', 'petty_cash')->where('ledger.entry_type', 'opening_balance')->exists();
        if (! $hasShiftHistory && ! $hasOpeningLedger && $this->migrationIsCompleted($storeId)) {
            return $this->deposits->fixedPettyCashFloat($storeId) ?? '0.00';
        }

        return '0.00';
    }

    public function initializeOpeningBalanceFromPolicy(User $actor, int $storeId, int $registerId): void
    {
        $amount = $this->initialFloatFromPolicy($storeId);
        if ($amount === null) {
            return;
        }

        $fund = DB::table('fund_accounts')
            ->where('store_id', $storeId)->where('register_id', $registerId)
            ->where('type', 'petty_cash')->where('is_active', true)
            ->lockForUpdate()->first(['id']);
        if ($fund === null) {
            throw new LogicException('Akun Kas Kecil untuk mesin kasir belum tersedia.');
        }

        $hasShiftHistory = DB::table('cash_shifts')
            ->where('store_id', $storeId)->where('register_id', $registerId)->exists();
        $hasOpeningLedger = DB::table('fund_ledger_entries')
            ->where('fund_account_id', $fund->id)->where('entry_type', 'opening_balance')->exists();
        if ($hasShiftHistory || $hasOpeningLedger) {
            return;
        }

        DB::table('fund_ledger_entries')->insert([
            'fund_account_id' => $fund->id,
            'entry_type' => 'opening_balance',
            'amount' => $amount,
            'ref_type' => 'register_initialization',
            'ref_id' => $registerId,
            'occurred_at' => Carbon::now('UTC')->format('Y-m-d H:i:s.v'),
            'created_by' => $actor->id,
            'note' => 'Saldo awal mesin kasir dari kebijakan jumlah tetap Kas Kecil.',
        ]);
        $this->audit->log('register.initial_balance', 'register', $registerId,
            after: ['fund_account_id' => (int) $fund->id, 'amount' => $amount, 'source' => 'fixed_petty_cash_policy'],
            storeId: $storeId, actorId: $actor->id);
    }

    /** @return array<string, mixed>|null */
    public function find(int $storeId, int $id): ?array
    {
        foreach ($this->list($storeId) as $register) {
            if ($register['id'] === $id) {
                return $register;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function create(User $actor, int $storeId, string $name): array
    {
        try {
            $id = DB::transaction(function () use ($actor, $storeId, $name) {
                $name = trim($name);
                $this->assertNameAvailable($storeId, $name);
                $id = DB::table('registers')->insertGetId([
                    'store_id' => $storeId,
                    'name' => $name,
                    'is_active' => true,
                ]);
                $fundId = $this->createPettyCashAccount($storeId, $id, $name);
                $this->audit->log('register.create', 'register', $id,
                    after: ['name' => $name, 'fund_account_id' => $fundId],
                    storeId: $storeId, actorId: $actor->id);

                return $id;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => ['Nama mesin kasir sudah digunakan di toko ini.']]);
        }

        return $this->find($storeId, $id) ?? throw new LogicException('Mesin kasir yang baru dibuat tidak ditemukan.');
    }

    /** @param array{name?: string, is_active?: bool, reason?: string} $data
     * @return array<string, mixed>
     */
    public function update(User $actor, int $storeId, int $id, array $data): array
    {
        try {
            DB::transaction(function () use ($actor, $storeId, $id, $data) {
                $register = DB::table('registers')->where('store_id', $storeId)->where('id', $id)
                    ->lockForUpdate()->first();
                abort_if($register === null, 404, 'Mesin kasir tidak ditemukan.');
                $changes = [];

                if (array_key_exists('name', $data)) {
                    $name = trim($data['name']);
                    $this->assertNameAvailable($storeId, $name, $id);
                    $changes['name'] = $name;
                    DB::table('fund_accounts')->where('store_id', $storeId)->where('register_id', $id)
                        ->where('type', 'petty_cash')->update(['name' => 'Kas Kecil - '.$name]);
                }

                if (array_key_exists('is_active', $data) && (bool) $data['is_active'] !== (bool) $register->is_active) {
                    if (! $data['is_active']) {
                        if ($this->activeShift($id) !== null) {
                            throw ValidationException::withMessages(['is_active' => ['Mesin kasir tidak dapat dinonaktifkan selama masih ada shift berjalan.']]);
                        }
                        $this->audit->log('register.deactivate', 'register', $id,
                            before: ['is_active' => true],
                            after: ['is_active' => false],
                            reason: $data['reason'] ?? null,
                            storeId: $storeId, actorId: $actor->id);
                    } else {
                        $this->audit->log('register.activate', 'register', $id,
                            before: ['is_active' => false],
                            after: ['is_active' => true],
                            reason: $data['reason'] ?? null,
                            storeId: $storeId, actorId: $actor->id);
                    }
                    $changes['is_active'] = (bool) $data['is_active'];
                }

                if ($changes !== []) {
                    DB::table('registers')->where('id', $id)->update($changes);
                    if (isset($changes['name'])) {
                        $this->audit->log('register.rename', 'register', $id,
                            before: ['name' => $register->name],
                            after: ['name' => $changes['name']],
                            storeId: $storeId, actorId: $actor->id);
                    }
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => ['Nama mesin kasir sudah digunakan di toko ini.']]);
        }

        return $this->find($storeId, $id) ?? throw new LogicException('Mesin kasir yang diperbarui tidak ditemukan.');
    }

    public function deactivate(User $actor, int $storeId, int $id, string $reason): array
    {
        $register = DB::table('registers')->where('store_id', $storeId)->where('id', $id)->first();
        abort_if($register === null, 404, 'Mesin kasir tidak ditemukan.');

        return $this->update($actor, $storeId, $id, [
            'is_active' => false,
            'reason' => $reason,
        ]);
    }

    /** @return array<string, mixed>|null */
    private function activeShift(int $registerId): ?array
    {
        $shift = DB::table('cash_shifts as s')
            ->join('users as u', 'u.id', '=', 's.cashier_id')
            ->where('s.register_id', $registerId)
            ->whereIn('s.status', ['open', 'counting'])
            ->first(['s.id', 's.status', 's.cashier_id', 'u.name as cashier_name', 'u.cashier_number']);

        return $shift === null ? null : [
            'id' => (int) $shift->id,
            'status' => $shift->status,
            'cashier_id' => (int) $shift->cashier_id,
            'cashier_name' => $shift->cashier_name,
            'cashier_number' => $shift->cashier_number,
        ];
    }

    private function assertNameAvailable(int $storeId, string $name, ?int $exceptId = null): void
    {
        $query = DB::table('registers')->where('store_id', $storeId)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)]);
        if ($exceptId !== null) {
            $query->where('id', '<>', $exceptId);
        }
        if ($query->exists()) {
            throw ValidationException::withMessages(['name' => ['Nama mesin kasir sudah digunakan di toko ini.']]);
        }
    }

    private function createPettyCashAccount(int $storeId, int $registerId, string $registerName): int
    {
        return (int) DB::table('fund_accounts')->insertGetId([
            'store_id' => $storeId,
            'type' => 'petty_cash',
            'name' => 'Kas Kecil - '.$registerName,
            'register_id' => $registerId,
            'is_active' => true,
        ]);
    }

    private function initialFloatFromPolicy(int $storeId): ?string
    {
        return $this->migrationIsCompleted($storeId)
            ? $this->deposits->fixedPettyCashFloat($storeId)
            : null;
    }

    private function migrationIsCompleted(int $storeId): bool
    {
        return DB::table('data_migrations')->where('store_id', $storeId)->value('status') === 'completed';
    }
}
