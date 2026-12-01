<?php

namespace Tests\Feature;

use App\Services\FinancialService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsPurchasing;
use Tests\SeededTestCase;

class MigrationCashTest extends SeededTestCase
{
    use BuildsPurchasing;

    public function test_admin_can_save_confirm_and_reopen_cash_stage(): void
    {
        $admin = $this->signIn('Admin');
        $migrationId = $this->startMigration();

        $this->putJson('/api/migration/cash', ['amount' => '0.00', 'note' => null])
            ->assertOk()
            ->assertJsonPath('data.key', 'cash')
            ->assertJsonPath('data.amount', '0.00')
            ->assertJsonPath('data.state', 'draft')
            ->assertJsonPath('data.confirmed_at', null);

        $this->postJson('/api/migration/cash/confirm')
            ->assertOk()
            ->assertJsonPath('data.amount', '0.00')
            ->assertJsonPath('data.state', 'confirmed');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'migration.stage_confirm',
            'entity_type' => 'data_migration',
            'entity_id' => $migrationId,
            'actor_id' => (int) $admin->getKey(),
            'store_id' => $this->storeId(),
        ]);

        $this->putJson('/api/migration/cash', ['amount' => '1250.5', 'note' => 'Saldo kas lama'])
            ->assertOk()
            ->assertJsonPath('data.amount', '1250.50')
            ->assertJsonPath('data.note', 'Saldo kas lama')
            ->assertJsonPath('data.state', 'draft')
            ->assertJsonPath('data.confirmed_at', null);

        $this->getJson('/api/migration/status')
            ->assertOk()
            ->assertJsonPath('data.stages.0.state', 'draft')
            ->assertJsonPath('data.stages.0.amount', '1250.50');
    }

    public function test_cash_stage_requires_an_amount_before_confirmation(): void
    {
        $this->signIn('Admin');
        $this->startMigration();

        $this->postJson('/api/migration/cash/confirm')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount']);
    }

    public function test_cash_stage_saves_optional_balances_for_each_register(): void
    {
        $this->signIn('Admin');
        $this->startMigration();
        $registerId = (int) DB::table('registers')->where('store_id', $this->storeId())->value('id');

        $this->putJson('/api/migration/cash', [
            'amount' => '0.00',
            'note' => null,
            'cash_registers' => [
                ['register_id' => $registerId, 'amount' => '450.50'],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.cash_registers.0.register_id', $registerId)
            ->assertJsonPath('data.cash_registers.0.amount', '450.50');

        $this->putJson('/api/migration/cash', [
            'amount' => '0.00',
            'note' => null,
            'cash_registers' => [
                ['register_id' => $registerId, 'amount' => null],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.cash_registers.0.amount', null);

        $this->putJson('/api/migration/cash', [
            'amount' => '0.00',
            'cash_registers' => [
                ['register_id' => $registerId],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.cash_registers.0.amount', null);

        $this->assertNull(DB::table('data_migrations')->where('store_id', $this->storeId())->value('cash_register_amounts'));
    }

    public function test_cash_register_amount_validates_precision_and_register_store_scope(): void
    {
        $this->signIn('Admin');
        $this->startMigration();
        $registerId = (int) DB::table('registers')->where('store_id', $this->storeId())->value('id');

        $this->putJson('/api/migration/cash', [
            'amount' => '0',
            'cash_registers' => [
                ['register_id' => $registerId, 'amount' => '1.001'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['cash_registers.0.amount']);

        $this->putJson('/api/migration/cash', [
            'amount' => '0',
            'cash_registers' => [
                ['register_id' => 999999, 'amount' => '1.00'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['cash_registers']);
    }

    public function test_cash_stage_is_writable_only_while_migration_is_in_progress(): void
    {
        $this->signIn('Admin');

        $this->putJson('/api/migration/cash', ['amount' => '0', 'note' => null])
            ->assertStatus(409)
            ->assertJsonValidationErrors(['status']);

        $this->startMigration();
        DB::table('data_migrations')->where('store_id', $this->storeId())->update(['status' => 'completed']);

        $this->putJson('/api/migration/cash', ['amount' => '0', 'note' => null])
            ->assertStatus(409)
            ->assertJsonValidationErrors(['status']);
    }

    public function test_cash_amount_requires_at_most_two_decimals_and_respects_the_financial_limit(): void
    {
        $this->signIn('Admin');
        $this->startMigration();

        foreach (['1.001', '1000000000000', '-1'] as $amount) {
            $this->putJson('/api/migration/cash', ['amount' => $amount, 'note' => null])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['amount']);
        }
    }

    public function test_post_opening_cash_is_excluded_from_period_cash_in_and_sets_opening_balance(): void
    {
        $admin = $this->signIn('Admin');
        $storeId = $this->storeId();
        $migrationId = $this->startMigration();
        $cutoverDate = '2026-11-30';
        $financial = app(FinancialService::class);

        $entryId = DB::transaction(fn () => $financial->postOpeningCash(
            $admin,
            $storeId,
            '1000.00',
            $cutoverDate,
            $migrationId,
            'Saldo awal kas',
        ));

        $entry = DB::table('fund_ledger_entries')->where('id', $entryId)->first();
        $expectedAt = Carbon::parse($cutoverDate, 'Asia/Jakarta')->startOfDay()->subSecond()->utc()->format('Y-m-d H:i:s.v');
        $this->assertSame('opening_balance', $entry->entry_type);
        $this->assertSame('1000.00', $entry->amount);
        $this->assertSame('data_migration', $entry->ref_type);
        $this->assertSame($migrationId, (int) $entry->ref_id);
        $this->assertSame($expectedAt, $entry->occurred_at);
        $this->assertSame('Saldo awal kas', $entry->note);

        DB::table('fund_ledger_entries')->insert([
            'fund_account_id' => $entry->fund_account_id,
            'entry_type' => 'operating_expense',
            'amount' => '-100.00',
            'ref_type' => 'test',
            'ref_id' => 999,
            'occurred_at' => Carbon::parse($cutoverDate, 'Asia/Jakarta')->startOfDay()->utc()->format('Y-m-d H:i:s.v'),
            'created_by' => (int) $admin->getKey(),
        ]);

        $beforeCutover = $financial->report($storeId, ['date_from' => '2026-11-29', 'date_to' => $cutoverDate]);
        $this->assertSame('0.00', $beforeCutover['cash']['opening_balance']);
        $this->assertSame('0.00', $beforeCutover['cash']['cash_in']);
        $this->assertSame('100.00', $beforeCutover['cash']['cash_out']);
        $this->assertSame('900.00', $beforeCutover['cash']['closing_balance']);

        $fromCutover = $financial->report($storeId, ['date_from' => $cutoverDate, 'date_to' => $cutoverDate]);
        $this->assertSame('1000.00', $fromCutover['cash']['opening_balance']);
        $this->assertSame('0.00', $fromCutover['cash']['cash_in']);
        $this->assertSame('100.00', $fromCutover['cash']['cash_out']);
        $this->assertSame('900.00', $fromCutover['cash']['closing_balance']);

        try {
            DB::transaction(fn () => $financial->postOpeningCash(
                $admin,
                $storeId,
                '1000.00',
                $cutoverDate,
                $migrationId,
                null,
            ));
            $this->fail('A second opening balance must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertSame(409, $exception->status);
            $this->assertArrayHasKey('status', $exception->errors());
        }
    }

    public function test_zero_opening_cash_returns_null_inside_a_transaction(): void
    {
        $admin = $this->signIn('Admin');
        $storeId = $this->storeId();
        $migrationId = $this->startMigration();
        $financial = app(FinancialService::class);

        $entryId = DB::transaction(fn () => $financial->postOpeningCash(
            $admin,
            $storeId,
            '0',
            '2026-11-30',
            $migrationId,
            null,
        ));

        $this->assertNull($entryId);
        $this->assertSame(0, DB::table('fund_ledger_entries')->where('entry_type', 'opening_balance')->count());
    }

    public function test_posting_requires_exactly_one_active_main_cash_account(): void
    {
        $admin = $this->signIn('Admin');
        $storeId = $this->storeId();
        $migrationId = $this->startMigration();
        DB::table('fund_accounts')->insert([
            'store_id' => $storeId,
            'type' => 'main_cash',
            'name' => 'Kas Besar duplikat',
            'is_active' => 1,
        ]);

        try {
            DB::transaction(fn () => app(FinancialService::class)->postOpeningCash(
                $admin,
                $storeId,
                '1.00',
                '2026-11-30',
                $migrationId,
                null,
            ));
            $this->fail('Posting must reject duplicate active main cash accounts.');
        } catch (ValidationException $exception) {
            $this->assertSame(409, $exception->status);
            $this->assertArrayHasKey('fund_account', $exception->errors());
        }
    }

    public function test_purchase_order_payment_succeeds_after_opening_cash_is_posted(): void
    {
        $admin = $this->actAsAdmin();
        $storeId = $this->storeId();
        $cashier = $this->makeUser('Kasir', 'migration-cashier');
        $productId = $this->product();
        $supplierId = $this->supplier();
        $requisitionId = $this->pr($cashier->id, [$productId => ['1', '500.00']]);
        $purchaseOrderId = $this->po($requisitionId, $supplierId, [$productId => ['1', '500.00']], 'approved');
        $migrationId = $this->startMigration();

        $finance = $this->signIn('Finance', 'migration-cash-finance');
        $this->postJson("/api/financial/purchase-orders/{$purchaseOrderId}/payments", ['amount' => '500.00'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount']);

        DB::transaction(fn () => app(FinancialService::class)->postOpeningCash(
            $admin,
            $storeId,
            '500.00',
            '2026-11-30',
            $migrationId,
            null,
        ));

        Sanctum::actingAs($finance, ['*']);
        $this->postJson("/api/financial/purchase-orders/{$purchaseOrderId}/payments", ['amount' => '500.00'])
            ->assertCreated()
            ->assertJsonPath('data.payment_status', 'paid');
    }

    private function startMigration(): int
    {
        $this->postJson('/api/migration/start')->assertCreated();

        return (int) DB::table('data_migrations')->where('store_id', $this->storeId())->value('id');
    }
}
