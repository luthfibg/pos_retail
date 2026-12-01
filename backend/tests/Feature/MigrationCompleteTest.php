<?php

namespace Tests\Feature;

use App\Services\PurchaseRequisitionService;
use App\Services\RegisterService;
use Illuminate\Support\Facades\DB;
use Tests\SeededTestCase;

class MigrationCompleteTest extends SeededTestCase
{
    /** @return array{owner_id: int, owner_username: string, product_id: int, customer_id: int, register_id: ?int} */
    private function prepareConfirmedMigration(?string $registerAmount = null): array
    {
        $admin = $this->signIn('Admin', 'migration-admin');
        $owner = $this->makeUser('Owner', 'migration-owner', 'owner-secret-123');
        $storeId = $this->storeId();

        DB::table('settings')->insert([
            'store_id' => $storeId,
            'setting_key' => 'purchase_order_owner_user_id',
            'setting_value' => json_encode((int) $owner->getKey()),
        ]);
        DB::table('locations')->insert([
            'store_id' => $storeId,
            'type' => 'store_floor',
            'name' => 'Lantai Toko',
            'is_active' => true,
        ]);

        $productId = (int) DB::table('products')->insertGetId([
            'store_id' => $storeId,
            'sku' => 'MIG-COMPLETE-1',
            'barcode' => 'MIG-COMPLETE-1',
            'name' => 'Produk Migrasi',
            'unit_name' => 'pcs',
            'track_expiry' => false,
            'sell_price' => '5000.00',
            'unit_cost' => '1000.0000',
            'restock_quantity' => '0.000',
            'status' => 'active',
        ]);
        $customerId = (int) DB::table('customers')->insertGetId([
            'store_id' => $storeId,
            'customer_no' => 'MIG-COMPLETE-CUSTOMER',
            'name' => 'Debitur Migrasi',
            'created_by' => (int) $admin->getKey(),
        ]);

        $this->postJson('/api/migration/start')->assertCreated();
        $cashInput = ['amount' => '1250.00', 'note' => null];
        $registerId = null;
        if ($registerAmount !== null) {
            $registerId = (int) DB::table('registers')->where('store_id', $storeId)->value('id');
            $cashInput['cash_registers'] = [
                ['register_id' => $registerId, 'amount' => $registerAmount],
            ];
        }
        $this->putJson('/api/migration/cash', $cashInput)->assertOk();
        $this->postJson('/api/migration/cash/confirm')->assertOk();
        $this->postJson('/api/migration/stock-lines', ['items' => [[
            'product_id' => $productId,
            'qty' => '3',
            'unit_cost' => '1000.0000',
        ]]])->assertCreated();
        $this->postJson('/api/migration/stock/confirm', ['empty' => false])->assertOk();
        $this->postJson('/api/migration/receivable-lines', ['items' => [[
            'customer_id' => $customerId,
            'amount' => '325.00',
        ]]])->assertCreated();
        $this->postJson('/api/migration/receivables/confirm', ['empty' => false])->assertOk();

        return [
            'owner_id' => (int) $owner->getKey(),
            'owner_username' => (string) $owner->getAttribute('username'),
            'product_id' => $productId,
            'customer_id' => $customerId,
            'register_id' => $registerId,
        ];
    }

    /** @param array{owner_id: int, owner_username: string} $owner */
    private function ownerCredentials(array $owner): array
    {
        return [
            'approver_user_id' => $owner['owner_id'],
            'approver_username' => $owner['owner_username'],
            'approver_password' => 'owner-secret-123',
        ];
    }

    public function test_summary_reports_blockers_and_warnings_before_completion(): void
    {
        $this->signIn('Admin');
        $this->postJson('/api/migration/start')->assertCreated();
        DB::table('fund_accounts')->where('store_id', $this->storeId())->update(['is_active' => false]);
        DB::table('locations')->where('store_id', $this->storeId())->update(['is_active' => false]);

        $this->getJson('/api/migration/summary')
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.can_complete', false)
            ->assertJsonFragment(['code' => 'stage_cash_unconfirmed'])
            ->assertJsonFragment(['code' => 'stage_stock_unconfirmed'])
            ->assertJsonFragment(['code' => 'stage_receivables_unconfirmed'])
            ->assertJsonFragment(['code' => 'owner_not_set'])
            ->assertJsonFragment(['code' => 'main_cash_missing'])
            ->assertJsonFragment(['code' => 'store_location_missing']);
    }

    public function test_completion_posts_cash_stock_and_receivables_and_locks_migration(): void
    {
        $owner = $this->prepareConfirmedMigration();

        $this->postJson('/api/migration/complete', $this->ownerCredentials($owner))
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.summary.cash.amount', '1250.00')
            ->assertJsonPath('data.summary.stock.line_count', 1)
            ->assertJsonPath('data.summary.stock.product_count', 1)
            ->assertJsonPath('data.summary.receivables.customer_count', 1);

        $migration = DB::table('data_migrations')->where('store_id', $this->storeId())->first();
        $this->assertSame('completed', $migration->status);
        $this->assertNotNull($migration->cutover_date);
        $this->assertDatabaseHas('fund_ledger_entries', [
            'ref_type' => 'data_migration',
            'ref_id' => (int) $migration->id,
            'entry_type' => 'opening_balance',
            'amount' => '1250.00',
        ]);
        $this->assertDatabaseHas('customer_opening_receivables', [
            'migration_id' => (int) $migration->id,
            'customer_id' => $owner['customer_id'],
            'amount' => '325.00',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'migration.complete',
            'entity_id' => (int) $migration->id,
        ]);
        $this->assertSame(1, DB::table('inventory_movements')->where('product_id', $owner['product_id'])->count());

        $this->putJson('/api/migration/cash', ['amount' => '0', 'note' => null])
            ->assertStatus(409)
            ->assertJsonValidationErrors(['status']);
        $this->postJson('/api/migration/stock-lines', ['items' => [[
            'product_id' => $owner['product_id'],
            'qty' => '1',
        ]]])->assertStatus(409)->assertJsonValidationErrors(['status']);
        $this->postJson('/api/migration/receivable-lines', ['items' => [[
            'customer_id' => $owner['customer_id'],
            'amount' => '1.00',
        ]]])->assertStatus(409)->assertJsonValidationErrors(['status']);
        $this->getJson('/api/migration/summary')
            ->assertOk()
            ->assertJsonPath('data.snapshot.cutover_date', $migration->cutover_date);
        $this->postJson('/api/migration/complete', $this->ownerCredentials($owner))
            ->assertStatus(409)
            ->assertJsonValidationErrors(['status']);
        $this->postJson('/api/migration/remove', $this->ownerCredentials($owner))
            ->assertOk()
            ->assertJsonPath('data.status', 'removed');
        $this->assertDatabaseHas('data_migrations', [
            'id' => (int) $migration->id,
            'status' => 'removed',
        ]);
        $this->assertNotNull(DB::table('data_migrations')->where('id', $migration->id)->value('summary'));
        $this->assertSame(1, DB::table('inventory_movements')->where('product_id', $owner['product_id'])->count());
        $this->assertSame(1, DB::table('fund_ledger_entries')->where('ref_id', $migration->id)->count());
    }

    public function test_completion_posts_register_cash_and_uses_it_as_the_first_shift_balance(): void
    {
        $owner = $this->prepareConfirmedMigration('550.00');
        $registerId = $owner['register_id'];
        $this->assertNotNull($registerId);

        $this->postJson('/api/migration/complete', $this->ownerCredentials($owner))
            ->assertOk()
            ->assertJsonPath('data.summary.cash.registers.0.register_id', $registerId)
            ->assertJsonPath('data.summary.cash.registers.0.amount', '550.00');

        $fundAccountId = DB::table('fund_accounts')
            ->where('store_id', $this->storeId())
            ->where('register_id', $registerId)
            ->where('type', 'petty_cash')
            ->value('id');
        $migrationId = DB::table('data_migrations')->where('store_id', $this->storeId())->value('id');
        $this->assertDatabaseHas('fund_ledger_entries', [
            'fund_account_id' => $fundAccountId,
            'entry_type' => 'opening_balance',
            'amount' => '550.00',
            'ref_type' => 'data_migration',
            'ref_id' => $migrationId,
        ]);

        $this->getJson('/api/registers/available')
            ->assertOk()
            ->assertJsonPath('data.0.opening_balance', '550.00');

        $this->signIn('Kasir');
        $this->postJson('/api/shifts/open', ['register_id' => $registerId])
            ->assertCreated()
            ->assertJsonPath('data.opening_balance', '550.00');
    }

    public function test_active_shift_blocks_migration_of_that_register_cash_balance(): void
    {
        $owner = $this->prepareConfirmedMigration('550.00');
        $registerId = $owner['register_id'];
        $this->assertNotNull($registerId);

        $this->signIn('Kasir');
        $this->postJson('/api/shifts/open', ['register_id' => $registerId])->assertCreated();

        $this->signIn('Admin');
        $this->getJson('/api/migration/summary')
            ->assertOk()
            ->assertJsonFragment(['code' => 'cash_register_shift_open']);
        $this->postJson('/api/migration/complete', $this->ownerCredentials($owner))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['migration']);

        $this->assertSame(
            0,
            DB::table('fund_ledger_entries')
                ->where('ref_type', 'data_migration')
                ->where('entry_type', 'opening_balance')
                ->count(),
        );
    }

    public function test_explicit_zero_register_balance_is_saved_as_the_cutover_balance(): void
    {
        $owner = $this->prepareConfirmedMigration('0.00');
        $registerId = $owner['register_id'];
        $this->assertNotNull($registerId);

        $response = $this->postJson('/api/migration/complete', $this->ownerCredentials($owner))
            ->assertOk()
            ->assertJsonPath('data.summary.cash.registers.0.amount', '0.00');
        $ledgerEntryId = $response->json('data.summary.cash.registers.0.ledger_entry_id');
        $this->assertNotNull($ledgerEntryId);

        $fundAccountId = DB::table('fund_accounts')
            ->where('store_id', $this->storeId())
            ->where('register_id', $registerId)
            ->where('type', 'petty_cash')
            ->value('id');
        $this->assertDatabaseHas('fund_ledger_entries', [
            'id' => $ledgerEntryId,
            'fund_account_id' => $fundAccountId,
            'entry_type' => 'opening_balance',
            'amount' => '0.00',
            'ref_type' => 'data_migration',
        ]);
    }

    public function test_migration_balance_takes_effect_after_a_pre_cutover_closed_shift(): void
    {
        $storeId = $this->storeId();
        $registerId = (int) DB::table('registers')->where('store_id', $storeId)->value('id');
        $cashier = $this->makeUser('Kasir', 'migration-before-cutover');
        $closedAt = now('Asia/Jakarta')->startOfDay()->subDay()->utc();
        DB::table('cash_shifts')->insert([
            'store_id' => $storeId,
            'doc_number' => 'MIG-OLD-SHIFT',
            'register_id' => $registerId,
            'cashier_id' => (int) $cashier->getKey(),
            'opening_balance' => '300.00',
            'float_kept' => '300.00',
            'status' => 'closed',
            'opened_at' => $closedAt->copy()->subHour(),
            'closed_at' => $closedAt,
        ]);
        $owner = $this->prepareConfirmedMigration('0.00');

        $this->postJson('/api/migration/complete', $this->ownerCredentials($owner))
            ->assertOk()
            ->assertJsonPath('data.summary.cash.registers.0.amount', '0.00');
        $this->assertSame(
            '0.00',
            app(RegisterService::class)->openingBalance($storeId, $registerId),
        );
    }

    public function test_completion_rolls_back_all_postings_when_pr_refresh_fails(): void
    {
        $owner = $this->prepareConfirmedMigration();
        $this->instance(
            PurchaseRequisitionService::class,
            \Mockery::mock(PurchaseRequisitionService::class, function ($mock): void {
                $mock->shouldReceive('synchronizeAutomatic')->once()->andThrow(new \RuntimeException('PR refresh failed'));
            }),
        );

        $this->postJson('/api/migration/complete', $this->ownerCredentials($owner))
            ->assertStatus(500);

        $this->assertDatabaseHas('data_migrations', [
            'store_id' => $this->storeId(),
            'status' => 'in_progress',
            'completed_at' => null,
        ]);
        $this->assertSame(0, DB::table('fund_ledger_entries')->where('ref_type', 'data_migration')->count());
        $this->assertSame(0, DB::table('inventory_movements')->where('product_id', $owner['product_id'])->count());
        $this->assertSame(0, DB::table('customer_opening_receivables')->count());
    }

    public function test_completion_rejects_an_unconfigured_username_and_invalid_owner_password(): void
    {
        $owner = $this->prepareConfirmedMigration();
        $credentials = $this->ownerCredentials($owner);

        $this->postJson('/api/migration/complete', array_merge($credentials, [
            'approver_username' => 'another-user',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['approver_username']);

        $this->postJson('/api/migration/complete', array_merge($credentials, [
            'approver_password' => 'incorrect-password',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['approver_password']);

        $this->assertDatabaseHas('data_migrations', [
            'store_id' => $this->storeId(),
            'status' => 'in_progress',
            'completed_at' => null,
        ]);
        $this->assertSame(0, DB::table('fund_ledger_entries')->where('ref_type', 'data_migration')->count());
        $this->assertSame(0, DB::table('inventory_movements')->where('product_id', $owner['product_id'])->count());
    }

    public function test_completion_requires_migration_manage_permission(): void
    {
        $this->signIn('Kasir');

        $this->postJson('/api/migration/complete', [
            'approver_username' => 'migration-owner',
            'approver_password' => 'owner-secret-123',
        ])->assertForbidden();
    }

    public function test_remove_is_allowed_before_migration_is_started(): void
    {
        $this->signIn('Admin');
        $owner = $this->makeUser('Owner', 'migration-owner', 'owner-secret-123');
        DB::table('settings')->insert([
            'store_id' => $this->storeId(),
            'setting_key' => 'purchase_order_owner_user_id',
            'setting_value' => json_encode((int) $owner->getKey()),
        ]);
        $credentials = [
            'approver_user_id' => (int) $owner->getKey(),
            'approver_username' => (string) $owner->getAttribute('username'),
            'approver_password' => 'owner-secret-123',
        ];

        $this->postJson('/api/migration/remove', $credentials)
            ->assertOk()
            ->assertJsonPath('data.status', 'removed');
        $this->getJson('/api/migration/status')
            ->assertOk()
            ->assertJsonPath('data.status', 'removed')
            ->assertJsonPath('data.accessible', false);
    }

    public function test_remove_is_rejected_while_migration_is_in_progress(): void
    {
        $this->signIn('Admin');
        $owner = $this->makeUser('Owner', 'migration-owner', 'owner-secret-123');
        DB::table('settings')->insert([
            'store_id' => $this->storeId(),
            'setting_key' => 'purchase_order_owner_user_id',
            'setting_value' => json_encode((int) $owner->getKey()),
        ]);
        $this->postJson('/api/migration/start')->assertCreated();

        $this->postJson('/api/migration/remove', [
            'approver_user_id' => (int) $owner->getKey(),
            'approver_username' => (string) $owner->getAttribute('username'),
            'approver_password' => 'owner-secret-123',
        ])->assertStatus(409)->assertJsonValidationErrors(['status']);

        $this->assertDatabaseHas('data_migrations', [
            'store_id' => $this->storeId(),
            'status' => 'in_progress',
        ]);
    }
}
