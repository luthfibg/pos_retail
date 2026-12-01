<?php

namespace App\Services;

use App\Models\User;
use App\Support\Decimal;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class FinancialService
{
    public function __construct(
        private AuditLogger $audit,
        private ReportService $reports,
    ) {}

    /** @param array{date_from: string, date_to: string} $filters
     * @return array<string, mixed>
     */
    public function report(int $storeId, array $filters): array
    {
        [$start, $end] = $this->boundaries($filters);
        $fund = $this->mainCash($storeId);
        $fundId = (int) $fund->id;

        $openingBalance = $this->ledgerBalance($fundId, '<', $start);
        $closingBalance = $this->ledgerBalance($fundId, '<=', $end);

        $cashTotals = DB::table('fund_ledger_entries')
            ->where('fund_account_id', $fundId)
            ->where('entry_type', '!=', 'opening_balance')
            ->whereBetween('occurred_at', [$start, $end])
            ->selectRaw('coalesce(sum(case when amount > 0 then amount else 0 end), 0) as cash_in')
            ->selectRaw('coalesce(sum(case when amount < 0 then -amount else 0 end), 0) as cash_out')
            ->first();
        $cashIn = Decimal::money((string) $cashTotals->cash_in);
        $cashOut = Decimal::money((string) $cashTotals->cash_out);

        $expenseRows = DB::table('financial_expenses')
            ->where('store_id', $storeId)
            ->whereBetween('paid_at', [$start, $end])
            ->selectRaw('category, coalesce(sum(amount), 0) as total')
            ->groupBy('category')
            ->pluck('total', 'category');
        $operatingExpenses = Decimal::money((string) ($expenseRows->get('operational') ?? '0'));
        $payrollExpenses = Decimal::money((string) ($expenseRows->get('payroll') ?? '0'));

        $returnLosses = Decimal::money((string) DB::table('supplier_returns')
            ->where('store_id', $storeId)
            ->where('status', 'written_off')
            ->whereBetween('approved_at', [$start, $end])
            ->selectRaw('coalesce(sum(loss_amount), 0) as total')
            ->value('total'));
        $supplierPayments = Decimal::money((string) DB::table('purchase_order_payments')
            ->where('store_id', $storeId)
            ->whereBetween('paid_at', [$start, $end])
            ->selectRaw('coalesce(sum(amount), 0) as total')
            ->value('total'));

        $profit = $this->reports->profit($storeId, $filters);
        $grossProfit = Decimal::money((string) $profit['total_gross_profit']);
        $netProfit = $operatingExpenses === 0 && $payrollExpenses === 0
            ? 0
            : $grossProfit - $operatingExpenses - $payrollExpenses - $returnLosses;

        return [
            'period' => $filters,
            'cash' => [
                'account_name' => $fund->name,
                'opening_balance' => Decimal::moneyString($openingBalance),
                'cash_in' => Decimal::moneyString($cashIn),
                'cash_out' => Decimal::moneyString($cashOut),
                'closing_balance' => Decimal::moneyString($closingBalance),
            ],
            'profit' => [
                'gross_profit' => Decimal::moneyString($grossProfit),
                'operating_expenses' => Decimal::moneyString($operatingExpenses),
                'payroll_expenses' => Decimal::moneyString($payrollExpenses),
                'approved_return_losses' => Decimal::moneyString($returnLosses),
                'net_profit' => Decimal::moneyString($netProfit),
            ],
            'supplier_payments' => Decimal::moneyString($supplierPayments),
        ];
    }

    public function postOpeningCash(
        User $actor,
        int $storeId,
        string $amount,
        string $cutoverDate,
        int $migrationId,
        ?string $note,
    ): ?int {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Opening cash must be posted inside the caller transaction.');
        }

        $amountCents = Decimal::money($amount);
        $maxAmountCents = Decimal::money('999999999999');
        if ($amountCents < 0 || $amountCents > $maxAmountCents) {
            throw ValidationException::withMessages([
                'amount' => ['Nominal harus antara Rp0 dan Rp999.999.999.999,00.'],
            ]);
        }

        $migration = DB::table('data_migrations')
            ->where('id', $migrationId)
            ->where('store_id', $storeId)
            ->lockForUpdate()
            ->first();
        if ($migration === null) {
            throw ValidationException::withMessages([
                'status' => ['Catatan migrasi toko tidak ditemukan.'],
            ])->status(409);
        }

        $funds = DB::table('fund_accounts')
            ->where('store_id', $storeId)
            ->where('type', 'main_cash')
            ->where('is_active', true)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
        if ($funds->count() !== 1) {
            throw ValidationException::withMessages([
                'fund_account' => ['Toko harus memiliki tepat satu akun Kas Besar aktif.'],
            ])->status(409);
        }

        $alreadyPosted = DB::table('fund_ledger_entries as ledger')
            ->join('fund_accounts as fund', 'fund.id', '=', 'ledger.fund_account_id')
            ->where('fund.store_id', $storeId)
            ->where('fund.type', 'main_cash')
            ->where('ledger.entry_type', 'opening_balance')
            ->where(function ($query) use ($migrationId): void {
                $query->where('ledger.ref_type', '<>', 'data_migration')
                    ->orWhere('ledger.ref_id', '<>', $migrationId);
            })
            ->where(function ($query) use ($migrationId): void {
                $query->where('ledger.ref_type', '<>', 'migration_reset')
                    ->orWhere('ledger.ref_id', '<>', $migrationId);
            })
            ->exists();
        if ($alreadyPosted || $this->hasUnreversedMigrationOpeningBalance((int) $funds->first()->id, $migrationId)) {
            throw ValidationException::withMessages([
                'status' => ['Saldo awal Kas Besar toko ini sudah pernah diposting.'],
            ])->status(409);
        }

        if ($amountCents === 0) {
            return null;
        }

        $cutover = Carbon::createFromFormat('!Y-m-d', $cutoverDate, 'Asia/Jakarta');
        if ($cutover === false || $cutover->format('Y-m-d') !== $cutoverDate) {
            throw ValidationException::withMessages([
                'cutover_date' => ['Tanggal cutover tidak valid.'],
            ]);
        }
        $occurredAt = $cutover->startOfDay()->subSecond()->utc()->format('Y-m-d H:i:s.v');

        return (int) DB::table('fund_ledger_entries')->insertGetId([
            'fund_account_id' => $funds->first()->id,
            'entry_type' => 'opening_balance',
            'amount' => Decimal::moneyString($amountCents),
            'ref_type' => 'data_migration',
            'ref_id' => $migrationId,
            'occurred_at' => $occurredAt,
            'created_by' => (int) $actor->getKey(),
            'note' => $note,
        ]);
    }

    public function postOpeningRegisterCash(
        User $actor,
        int $storeId,
        int $registerId,
        string $amount,
        string $cutoverDate,
        int $migrationId,
    ): ?int {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Opening register cash must be posted inside the caller transaction.');
        }

        $amountCents = Decimal::money($amount);
        $maxAmountCents = Decimal::money('999999999999');
        if ($amountCents < 0 || $amountCents > $maxAmountCents) {
            throw ValidationException::withMessages([
                'cash_registers' => ['Nominal saldo kasir harus antara Rp0 dan Rp999.999.999.999,00.'],
            ]);
        }

        $migration = DB::table('data_migrations')
            ->where('id', $migrationId)
            ->where('store_id', $storeId)
            ->lockForUpdate()
            ->first();
        if ($migration === null) {
            throw ValidationException::withMessages([
                'status' => ['Catatan migrasi toko tidak ditemukan.'],
            ])->status(409);
        }

        $funds = DB::table('fund_accounts')
            ->where('store_id', $storeId)
            ->where('register_id', $registerId)
            ->where('type', 'petty_cash')
            ->where('is_active', true)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
        if ($funds->count() !== 1) {
            throw ValidationException::withMessages([
                'cash_registers' => ['Mesin kasir harus memiliki tepat satu akun Kas Kecil aktif.'],
            ])->status(409);
        }

        $fundAccountId = (int) $funds->first()->id;
        $alreadyPosted = DB::table('fund_ledger_entries')
            ->where('fund_account_id', $fundAccountId)
            ->where('entry_type', 'opening_balance')
            ->where(function ($query) use ($migrationId): void {
                $query->where('ref_type', '<>', 'data_migration')
                    ->orWhere('ref_id', '<>', $migrationId);
            })
            ->where(function ($query) use ($migrationId): void {
                $query->where('ref_type', '<>', 'migration_reset')
                    ->orWhere('ref_id', '<>', $migrationId);
            })
            ->exists();
        if ($alreadyPosted || $this->hasUnreversedMigrationOpeningBalance($fundAccountId, $migrationId)) {
            throw ValidationException::withMessages([
                'cash_registers' => ['Saldo awal untuk mesin kasir ini sudah pernah diposting.'],
            ])->status(409);
        }

        $cutover = Carbon::createFromFormat('!Y-m-d', $cutoverDate, 'Asia/Jakarta');
        if ($cutover === false || $cutover->format('Y-m-d') !== $cutoverDate) {
            throw ValidationException::withMessages([
                'cutover_date' => ['Tanggal cutover tidak valid.'],
            ]);
        }
        $occurredAt = $cutover->startOfDay()->subSecond()->utc()->format('Y-m-d H:i:s.v');

        return (int) DB::table('fund_ledger_entries')->insertGetId([
            'fund_account_id' => $fundAccountId,
            'entry_type' => 'opening_balance',
            'amount' => Decimal::moneyString($amountCents),
            'ref_type' => 'data_migration',
            'ref_id' => $migrationId,
            'occurred_at' => $occurredAt,
            'created_by' => (int) $actor->getKey(),
            'note' => null,
        ]);
    }

    public function reverseMigrationOpeningCash(User $actor, int $storeId, int $migrationId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Opening cash must be reversed inside the caller transaction.');
        }

        $entries = DB::table('fund_ledger_entries as ledger')
            ->join('fund_accounts as fund', 'fund.id', '=', 'ledger.fund_account_id')
            ->where('fund.store_id', $storeId)
            ->where('ledger.entry_type', 'opening_balance')
            ->where(function ($query) use ($migrationId): void {
                $query->where(function ($own) use ($migrationId): void {
                    $own->where('ledger.ref_type', 'data_migration')->where('ledger.ref_id', $migrationId);
                })->orWhere(function ($own) use ($migrationId): void {
                    $own->where('ledger.ref_type', 'migration_reset')->where('ledger.ref_id', $migrationId);
                });
            })
            ->orderBy('ledger.id')
            ->lockForUpdate()
            ->get(['ledger.fund_account_id', 'ledger.amount']);

        $netByAccount = [];
        foreach ($entries as $entry) {
            $fundId = (int) $entry->fund_account_id;
            $netByAccount[$fundId] = ($netByAccount[$fundId] ?? 0) + Decimal::money((string) $entry->amount);
        }

        if ($netByAccount === []) {
            return;
        }

        DB::table('fund_accounts')
            ->where('store_id', $storeId)
            ->whereIn('id', array_keys($netByAccount))
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);

        $occurredAt = now('UTC')->format('Y-m-d H:i:s.v');
        foreach ($netByAccount as $fundId => $amount) {
            if ($amount === 0) {
                continue;
            }

            DB::table('fund_ledger_entries')->insert([
                'fund_account_id' => $fundId,
                'entry_type' => 'opening_balance',
                'amount' => Decimal::moneyString(-$amount),
                'ref_type' => 'migration_reset',
                'ref_id' => $migrationId,
                'occurred_at' => $occurredAt,
                'created_by' => (int) $actor->getKey(),
                'note' => 'Pembalikan saldo migrasi',
            ]);
        }
    }

    /** @return LengthAwarePaginator<array<string, mixed>> */
    public function purchaseOrders(int $storeId, int $perPage): LengthAwarePaginator
    {
        return DB::table('purchase_orders as po')
            ->join('suppliers as s', 's.id', '=', 'po.supplier_id')
            ->where('po.store_id', $storeId)
            ->whereIn('po.status', ['approved', 'sent', 'partially_received', 'received'])
            ->whereIn('po.payment_status', ['unpaid', 'partial'])
            ->orderByDesc('po.id')
            ->paginate($perPage, [
                'po.id', 'po.doc_number', 'po.status', 'po.payment_terms', 'po.payment_term_days', 'po.total',
                'po.amount_paid', 'po.payment_status', 's.name as supplier_name',
            ])
            ->through(fn ($po) => [
                'id' => (int) $po->id,
                'doc_number' => $po->doc_number,
                'status' => $po->status,
                'payment_terms' => $po->payment_terms,
                'payment_term_days' => $po->payment_term_days === null ? null : (int) $po->payment_term_days,
                'payment_status' => $po->payment_status,
                'supplier_name' => $po->supplier_name,
                'total' => $po->total,
                'amount_paid' => $po->amount_paid,
                'amount_remaining' => Decimal::moneyString(Decimal::money((string) $po->total) - Decimal::money((string) $po->amount_paid)),
            ]);
    }

    /** @param array{amount: string, paid_on: ?string, reference: ?string, note: ?string} $data
     * @return array<string, mixed>
     */
    public function recordPurchaseOrderPayment(User $actor, int $storeId, int $poId, array $data): array
    {
        return DB::transaction(function () use ($actor, $storeId, $poId, $data) {
            $po = DB::table('purchase_orders')
                ->where('store_id', $storeId)
                ->where('id', $poId)
                ->lockForUpdate()
                ->first();
            abort_if($po === null, 404, 'PO tidak ditemukan.');

            if (! in_array($po->status, ['approved', 'sent', 'partially_received', 'received'], true)) {
                throw ValidationException::withMessages(['po_id' => ['PO ini belum dapat dibayar atau sudah dibatalkan.']]);
            }

            $amount = Decimal::money((string) $data['amount']);
            $paid = Decimal::money((string) $po->amount_paid);
            $remaining = Decimal::money((string) $po->total) - $paid;
            if ($amount <= 0 || $amount > $remaining) {
                throw ValidationException::withMessages(['amount' => ['Pembayaran harus lebih dari nol dan tidak melebihi sisa PO ('.Decimal::moneyString($remaining).').']]);
            }

            $paidAt = $this->paidAt($data['paid_on'] ?? null);
            $fund = $this->lockedMainCash($storeId);
            $balance = $this->ledgerBalance((int) $fund->id);
            if ($amount > $balance) {
                throw ValidationException::withMessages(['amount' => ['Saldo Kas Besar tidak cukup.']]);
            }

            return $this->createPurchaseOrderPayment(
                $actor,
                $storeId,
                $po,
                $fund,
                $amount,
                $paidAt,
                $data['reference'] ?? null,
                $data['note'] ?? null,
            );
        });
    }

    /** @param array{category: string, description: string, amount: string, paid_on: ?string} $data
     * @return array<string, mixed>
     */
    public function recordExpense(User $actor, int $storeId, array $data): array
    {
        return DB::transaction(function () use ($actor, $storeId, $data) {
            $description = trim($data['description']);
            if ($description === '') {
                throw ValidationException::withMessages(['description' => ['Keterangan wajib diisi.']]);
            }

            $amount = Decimal::money((string) $data['amount']);
            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => ['Jumlah harus lebih dari nol.']]);
            }

            $paidAt = $this->paidAt($data['paid_on'] ?? null);
            $fund = $this->lockedMainCash($storeId);
            $balance = $this->ledgerBalance((int) $fund->id);
            if ($amount > $balance) {
                throw ValidationException::withMessages(['amount' => ['Saldo Kas Besar tidak cukup.']]);
            }

            $expenseId = DB::table('financial_expenses')->insertGetId([
                'store_id' => $storeId,
                'category' => $data['category'],
                'description' => $description,
                'amount' => Decimal::moneyString($amount),
                'paid_at' => $paidAt,
                'recorded_by' => $actor->id,
            ]);
            DB::table('fund_ledger_entries')->insert([
                'fund_account_id' => $fund->id,
                'entry_type' => $data['category'] === 'payroll' ? 'payroll_expense' : 'operating_expense',
                'amount' => Decimal::moneyString(-$amount),
                'ref_type' => 'financial_expense',
                'ref_id' => $expenseId,
                'occurred_at' => $paidAt,
                'created_by' => $actor->id,
                'note' => $description,
            ]);
            $this->audit->log(
                'financial.expense.create',
                'financial_expense',
                $expenseId,
                after: [
                    'category' => $data['category'],
                    'description' => $description,
                    'amount' => Decimal::moneyString($amount),
                    'paid_at' => $paidAt,
                ],
                actorId: $actor->id,
                storeId: $storeId,
            );

            return [
                'id' => $expenseId,
                'category' => $data['category'],
                'description' => $description,
                'amount' => Decimal::moneyString($amount),
                'paid_at' => $paidAt,
            ];
        });
    }

    private function mainCash(int $storeId): object
    {
        $fund = DB::table('fund_accounts')
            ->where('store_id', $storeId)
            ->where('type', 'main_cash')
            ->where('is_active', true)
            ->orderBy('id')
            ->first(['id', 'name']);
        if ($fund === null) {
            throw ValidationException::withMessages(['fund_account' => ['Akun Kas Besar aktif belum tersedia.']]);
        }

        return $fund;
    }

    private function lockedMainCash(int $storeId): object
    {
        $fund = DB::table('fund_accounts')
            ->where('store_id', $storeId)
            ->where('type', 'main_cash')
            ->where('is_active', true)
            ->orderBy('id')
            ->lockForUpdate()
            ->first(['id', 'name']);
        if ($fund === null) {
            throw ValidationException::withMessages(['fund_account' => ['Akun Kas Besar aktif belum tersedia.']]);
        }

        return $fund;
    }

    /** @return array<string, mixed> */
    private function createPurchaseOrderPayment(
        User $actor,
        int $storeId,
        object $po,
        object $fund,
        int $amount,
        string $paidAt,
        ?string $reference,
        ?string $note,
    ): array {
        $paid = Decimal::money((string) $po->amount_paid);
        $newPaid = $paid + $amount;
        $status = $newPaid >= Decimal::money((string) $po->total) ? 'paid' : 'partial';
        $paymentId = DB::table('purchase_order_payments')->insertGetId([
            'store_id' => $storeId,
            'po_id' => $po->id,
            'amount' => Decimal::moneyString($amount),
            'paid_at' => $paidAt,
            'reference' => $reference,
            'note' => $note,
            'recorded_by' => $actor->id,
        ]);
        DB::table('purchase_orders')->where('id', $po->id)->update([
            'amount_paid' => Decimal::moneyString($newPaid),
            'payment_status' => $status,
        ]);
        DB::table('fund_ledger_entries')->insert([
            'fund_account_id' => $fund->id,
            'entry_type' => 'purchase_order_payment',
            'amount' => Decimal::moneyString(-$amount),
            'ref_type' => 'purchase_order_payment',
            'ref_id' => $paymentId,
            'occurred_at' => $paidAt,
            'created_by' => $actor->id,
            'note' => $note ?: 'Pembayaran PO '.$po->doc_number,
        ]);
        $this->audit->log(
            'financial.purchase_order_payment',
            'purchase_order',
            (int) $po->id,
            before: ['amount_paid' => Decimal::moneyString($paid), 'payment_status' => $po->payment_status],
            after: ['amount_paid' => Decimal::moneyString($newPaid), 'payment_status' => $status, 'payment_id' => $paymentId],
            reason: $note,
            actorId: $actor->id,
            storeId: $storeId,
        );

        return [
            'id' => $paymentId,
            'po_id' => (int) $po->id,
            'amount' => Decimal::moneyString($amount),
            'amount_paid' => Decimal::moneyString($newPaid),
            'amount_remaining' => Decimal::moneyString(Decimal::money((string) $po->total) - $newPaid),
            'payment_status' => $status,
        ];
    }

    private function ledgerBalance(int $fundId, ?string $operator = null, ?string $date = null): int
    {
        return Decimal::money((string) DB::table('fund_ledger_entries')
            ->where('fund_account_id', $fundId)
            ->when($operator !== null && $date !== null, fn ($query) => $query->where('occurred_at', $operator, $date))
            ->selectRaw('coalesce(sum(amount), 0) as balance')
            ->value('balance'));
    }

    private function hasUnreversedMigrationOpeningBalance(int $fundAccountId, int $migrationId): bool
    {
        $latestMigrationEntry = DB::table('fund_ledger_entries')
            ->where('fund_account_id', $fundAccountId)
            ->where('entry_type', 'opening_balance')
            ->whereIn('ref_type', ['data_migration', 'migration_reset'])
            ->where('ref_id', $migrationId)
            ->orderByDesc('id')
            ->value('ref_type');

        return $latestMigrationEntry === 'data_migration';
    }

    private function paidAt(?string $date): string
    {
        $today = now('Asia/Jakarta')->toDateString();
        $paidOn = $date ?? $today;
        if ($paidOn > $today) {
            throw ValidationException::withMessages(['paid_on' => ['Tanggal pembayaran tidak boleh di masa depan.']]);
        }

        return Carbon::parse($paidOn, 'Asia/Jakarta')->startOfDay()->utc()->format('Y-m-d H:i:s.v');
    }

    /** @param array{date_from: string, date_to: string} $filters
     * @return array{0: string, 1: string}
     */
    private function boundaries(array $filters): array
    {
        $start = Carbon::parse($filters['date_from'], 'Asia/Jakarta')->startOfDay()->utc()->format('Y-m-d H:i:s.u');
        $end = Carbon::parse($filters['date_to'], 'Asia/Jakarta')->endOfDay()->utc()->format('Y-m-d H:i:s.u');

        return [$start, $end];
    }
}
