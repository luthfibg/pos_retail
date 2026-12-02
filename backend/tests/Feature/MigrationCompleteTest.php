<?php

namespace Tests\Feature;

use App\Services\PurchaseRequisitionService;
use App\Services\RegisterService;
use Illuminate\Support\Facades\DB;
use Tests\SeededTestCase;

class MigrationCompleteTest extends SeededTestCase
{
    /** @return array{owner_id: int, owner_username: string, product_draft_id: int, product_sku: string, customer_id: int, register_id: ?int} */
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

        $customerId = (int) DB::table('customers')->insertGetId([
            'store_id' => $storeId,
            'customer_no' => 'MIG-COMPLETE-CUSTOMER',
            'name' => 'Debitur Migrasi',
            'created_by' => (int) $admin->getKey(),
        ]);

        $this->postJson('/api/migration/start')->assertCreated();
        $this->postJson('/api/migration/catalog/confirm')->assertOk();
        $productDraftId = (int) $this->postJson('/api/migration/product-drafts', [
            'sku' => 'MIG-COMPLETE-1',
            'barcode' => 'MIG-COMPLETE-1',
            'name' => 'Produk Migrasi',
            'supplier_ids' => [],
            'draft_supplier_ids' => [],
            'category_id' => null,
            'draft_category_id' => null,
            'unit_name' => 'pcs',
            'track_expiry' => false,
            'sell_price' => '5000.00',
            'unit_cost' => '1000.0000',
            'min_stock' => '0',
            'critical_stock' => '0',
            'restock_quantity' => '0',
            'stock_lines' => [['qty' => '3', 'unit_cost' => '1000.0000', 'expiry_date' => null]],
        ])->assertCreated()->json('data.id');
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
        $this->postJson('/api/migration/stock/confirm', ['empty' => false])->assertOk();
        $this->postJson('/api/migration/receivable-lines', ['items' => [[
            'customer_id' => $customerId,
            'amount' => '325.00',
            'credit_limit' => '0',
        ]]])->assertCreated();
        $this->postJson('/api/migration/receivables/confirm', ['empty' => false])->assertOk();

        return [
            'owner_id' => (int) $owner->getKey(),
            'owner_username' => (string) $owner->getAttribute('username'),
            'product_draft_id' => $productDraftId,
            'product_sku' => 'MIG-COMPLETE-1',
            'customer_id' => $customerId,
            'register_id' => $registerId,
        ];
    }

    /** @param array{product_sku: string} $migration */
    private function migratedProductId(array $migration): int
    {
        $productId = DB::table('products')->where('store_id', $this->storeId())
            ->where('sku', $migration['product_sku'])
            ->value('id');
        $this->assertNotNull($productId);

        return (int) $productId;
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
            ->assertJsonFragment(['code' => 'stage_catalog_unconfirmed'])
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
        $productId = $this->migratedProductId($owner);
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
        $this->assertDatabaseHas('customer_credit_limits', [
            'customer_id' => $owner['customer_id'],
            'limit_amount' => '0.00',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'migration.complete',
            'entity_id' => (int) $migration->id,
        ]);
        $this->assertSame(1, DB::table('inventory_movements')->where('product_id', $productId)->count());

        $this->putJson('/api/migration/cash', ['amount' => '0', 'note' => null])
            ->assertStatus(409)
            ->assertJsonValidationErrors(['status']);
        $this->postJson('/api/migration/stock-lines', ['items' => []])->assertStatus(405);
        $this->postJson('/api/migration/receivable-lines', ['items' => [[
            'customer_id' => $owner['customer_id'],
            'amount' => '1.00',
            'credit_limit' => '0',
        ]]])->assertStatus(409)->assertJsonValidationErrors(['status']);
        $this->getJson('/api/migration/summary')
            ->assertOk()
            ->assertJsonPath('data.reset_available', true)
            ->assertJsonPath('data.snapshot.cutover_date', $migration->cutover_date);
        $this->postJson('/api/migration/complete', $this->ownerCredentials($owner))
            ->assertStatus(409)
            ->assertJsonValidationErrors(['status']);
        $this->getJson('/api/migration/status')
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.accessible', false);
        $this->assertDatabaseHas('data_migrations', [
            'id' => (int) $migration->id,
            'status' => 'completed',
        ]);
        $this->assertNotNull(DB::table('data_migrations')->where('id', $migration->id)->value('summary'));
        $this->assertSame(1, DB::table('inventory_movements')->where('product_id', $productId)->count());
        $this->assertSame(1, DB::table('fund_ledger_entries')->where('ref_id', $migration->id)->count());
    }

    public function test_product_csv_import_resolves_catalog_and_is_atomic(): void
    {
        $this->signIn('Admin', 'migration-admin');
        $this->postJson('/api/migration/start')->assertCreated();
        $this->postJson('/api/migration/catalog/suppliers', [
            'code' => 'CSV-SUP',
            'name' => 'Supplier CSV',
        ])->assertCreated();
        $this->postJson('/api/migration/catalog/categories', [
            'name' => 'Kategori CSV',
        ])->assertCreated();
        $this->postJson('/api/migration/catalog/confirm')->assertOk();

        $product = [
            'line' => 2,
            'sku' => 'CSV-PRODUCT-1',
            'barcode' => 'CSV-BARCODE-1',
            'name' => 'Produk CSV',
            'unit_name' => 'pcs',
            'track_expiry' => true,
            'sell_price' => '2500.00',
            'unit_cost' => '900.0000',
            'min_stock' => '2.000',
            'critical_stock' => '1.000',
            'restock_quantity' => '5.000',
            'category_name' => 'Kategori CSV',
            'supplier_codes' => ['CSV-SUP'],
            'stock_lines' => [
                ['line' => 2, 'qty' => '2.000', 'unit_cost' => '1000.0000', 'expiry_date' => '2099-01-31'],
                ['line' => 3, 'qty' => '3.000', 'unit_cost' => null, 'expiry_date' => '2099-02-28'],
            ],
        ];
        $this->postJson('/api/migration/product-drafts/import-preview', ['products' => [$product]])
            ->assertOk()
            ->assertJsonPath('data.valid', true)
            ->assertJsonPath('data.rows.0.stock_line_count', 2);
        $this->postJson('/api/migration/product-drafts/import', ['products' => [$product]])
            ->assertCreated()
            ->assertJsonPath('data.0.sku', 'CSV-PRODUCT-1')
            ->assertJsonPath('data.0.name', 'Produk CSV')
            ->assertJsonCount(2, 'data.0.stock_lines');

        $migrationId = (int) DB::table('data_migrations')->where('store_id', $this->storeId())->value('id');
        $draftId = (int) DB::table('data_migration_products')
            ->where('migration_id', $migrationId)
            ->where('sku', 'CSV-PRODUCT-1')
            ->value('id');
        $this->assertDatabaseHas('data_migration_products', [
            'id' => $draftId,
            'sell_price' => '2500.00',
            'unit_cost' => '900.0000',
            'min_stock' => '2.000',
            'critical_stock' => '1.000',
            'restock_quantity' => '5.000',
        ]);
        $this->assertDatabaseHas('data_migration_product_suppliers', [
            'migration_product_id' => $draftId,
            'draft_supplier_id' => DB::table('data_migration_suppliers')->where('migration_id', $migrationId)->where('code', 'CSV-SUP')->value('id'),
        ]);
        $this->assertSame(2, DB::table('data_migration_stock_lines')->where('draft_product_id', $draftId)->count());

        $invalidBatch = [
            array_replace($product, ['sku' => 'CSV-ROLLBACK-1', 'barcode' => 'CSV-ROLLBACK-BARCODE', 'name' => 'Produk batal impor']),
            array_replace($product, [
                'line' => 4,
                'sku' => 'CSV-ROLLBACK-2',
                'barcode' => 'CSV-ROLLBACK-BARCODE-2',
                'name' => 'Produk kategori tidak ada',
                'category_name' => 'Kategori tidak ada',
                'stock_lines' => [[
                    'line' => 4,
                    'qty' => '1.000',
                    'unit_cost' => null,
                    'expiry_date' => '2099-03-31',
                ]],
            ]),
        ];
        $this->postJson('/api/migration/product-drafts/import-preview', ['products' => $invalidBatch])
            ->assertOk()
            ->assertJsonPath('data.valid', false)
            ->assertJsonPath('data.errors.0.line', 4);
        $this->postJson('/api/migration/product-drafts/import', ['products' => $invalidBatch])
            ->assertUnprocessable();
        $this->assertDatabaseMissing('data_migration_products', [
            'migration_id' => $migrationId,
            'sku' => 'CSV-ROLLBACK-1',
        ]);
    }

    public function test_catalog_product_and_opening_stock_drafts_are_promoted_and_can_be_retried_after_reset(): void
    {
        $owner = $this->prepareConfirmedMigration();
        $supplierId = $this->postJson('/api/migration/catalog/suppliers', [
            'code' => 'MIG-NEW-SUP',
            'name' => 'Supplier Draft',
        ])->assertCreated()->json('data.id');
        $categoryId = $this->postJson('/api/migration/catalog/categories', [
            'name' => 'Kategori Draft',
        ])->assertCreated()->json('data.id');
        $this->postJson('/api/migration/product-drafts', [
            'name' => 'Belum Boleh Disimpan',
            'unit_name' => 'pcs',
            'track_expiry' => false,
            'sell_price' => '1000.00',
            'stock_lines' => [['qty' => '1']],
        ])->assertStatus(409)->assertJsonValidationErrors(['catalog']);
        $this->postJson('/api/migration/catalog/confirm')->assertOk();

        $this->postJson('/api/migration/product-drafts', [
            'name' => 'Harga Wajib',
            'unit_name' => 'pcs',
            'track_expiry' => false,
            'unit_cost' => '1000.0000',
            'stock_lines' => [['qty' => '1']],
        ])->assertUnprocessable()->assertJsonValidationErrors(['sell_price']);

        $draftId = $this->postJson('/api/migration/product-drafts', [
            'sku' => 'MIG-DRAFT-PRODUCT',
            'barcode' => 'MIG-DRAFT-PRODUCT',
            'name' => 'Produk Draft Baru',
            'supplier_ids' => [],
            'draft_supplier_ids' => [$supplierId],
            'category_id' => null,
            'draft_category_id' => $categoryId,
            'unit_name' => 'pcs',
            'track_expiry' => false,
            'sell_price' => '2500.00',
            'unit_cost' => '1250.0000',
            'min_stock' => '0',
            'critical_stock' => '0',
            'restock_quantity' => '0',
            'stock_lines' => [
                ['qty' => '5', 'unit_cost' => '1250.0000', 'expiry_date' => null],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.product_id', null)
            ->assertJsonPath('data.sell_price', '2500.00')
            ->json('data.id');
        $this->postJson('/api/migration/product-drafts', [
            'sku' => 'MIG-OPTIONAL-PRODUCT',
            'barcode' => 'MIG-OPTIONAL-PRODUCT',
            'name' => 'Produk Tanpa Supplier dan Kategori',
            'supplier_ids' => [],
            'draft_supplier_ids' => [],
            'category_id' => null,
            'draft_category_id' => null,
            'unit_name' => 'pcs',
            'track_expiry' => false,
            'sell_price' => '1500.00',
            'stock_lines' => [['qty' => '2', 'unit_cost' => '750.0000']],
        ])->assertCreated();

        $this->getJson('/api/migration/stock-lines')
            ->assertOk()
            ->assertJsonFragment([
                'draft_product_id' => $draftId,
                'product_id' => null,
            ]);
        $this->postJson('/api/migration/stock/confirm', ['empty' => false])->assertOk();
        $this->postJson('/api/migration/complete', $this->ownerCredentials($owner))->assertOk();

        $productId = (int) DB::table('products')->where('sku', 'MIG-DRAFT-PRODUCT')->value('id');
        $optionalProductId = (int) DB::table('products')->where('sku', 'MIG-OPTIONAL-PRODUCT')->value('id');
        $supplierMasterId = (int) DB::table('suppliers')->where('code', 'MIG-NEW-SUP')->value('id');
        $categoryMasterId = (int) DB::table('categories')->where('name', 'Kategori Draft')->value('id');
        $this->assertNotSame(0, $productId);
        $this->assertDatabaseHas('products', [
            'id' => $productId,
            'status' => 'active',
            'sell_price' => '2500.00',
            'category_id' => $categoryMasterId,
        ]);
        $this->assertDatabaseHas('product_suppliers', [
            'product_id' => $productId,
            'supplier_id' => $supplierMasterId,
        ]);
        $this->assertSame('5.000', DB::table('inventory_balances')->where('product_id', $productId)->sum('qty_sellable'));
        $this->assertDatabaseHas('products', ['id' => $optionalProductId, 'status' => 'active', 'category_id' => null]);
        $this->assertSame(0, DB::table('product_suppliers')->where('product_id', $optionalProductId)->count());
        $this->assertSame('2.000', DB::table('inventory_balances')->where('product_id', $optionalProductId)->value('qty_sellable'));

        $this->postJson('/api/migration/reset', $this->ownerCredentials($owner))
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress');
        $this->assertDatabaseMissing('suppliers', ['id' => $supplierMasterId]);
        $this->assertDatabaseMissing('categories', ['id' => $categoryMasterId]);
        $this->assertDatabaseHas('products', ['id' => $productId, 'status' => 'inactive', 'category_id' => null]);

        $this->postJson('/api/migration/catalog/confirm')->assertOk();
        $this->postJson('/api/migration/cash/confirm')->assertOk();
        $this->postJson('/api/migration/stock/confirm', ['empty' => false])->assertOk();
        $this->postJson('/api/migration/receivables/confirm', ['empty' => false])->assertOk();
        $this->postJson('/api/migration/complete', $this->ownerCredentials($owner))->assertOk();

        $this->assertDatabaseHas('products', ['id' => $productId, 'status' => 'active']);
        $this->assertDatabaseHas('products', ['id' => $optionalProductId, 'status' => 'active', 'category_id' => null]);
        $this->assertSame('5.000', DB::table('inventory_balances')->where('product_id', $productId)->sum('qty_sellable'));
        $this->assertSame('2.000', DB::table('inventory_balances')->where('product_id', $optionalProductId)->sum('qty_sellable'));
        $this->assertSame(1, DB::table('product_suppliers')->where('product_id', $productId)->count());
    }

    public function test_reset_is_blocked_when_a_migration_category_is_used_by_a_shelf(): void
    {
        $owner = $this->prepareConfirmedMigration();
        $categoryId = $this->postJson('/api/migration/catalog/categories', [
            'name' => 'Kategori untuk Rak',
        ])->assertCreated()->json('data.id');
        $this->postJson('/api/migration/catalog/confirm')->assertOk();
        $this->postJson('/api/migration/product-drafts', [
            'sku' => 'MIG-SHELF-CATEGORY',
            'barcode' => 'MIG-SHELF-CATEGORY',
            'name' => 'Produk Kategori Rak',
            'supplier_ids' => [],
            'draft_supplier_ids' => [],
            'category_id' => null,
            'draft_category_id' => $categoryId,
            'unit_name' => 'pcs',
            'track_expiry' => false,
            'sell_price' => '2500.00',
            'stock_lines' => [['qty' => '1']],
        ])->assertCreated();
        $this->postJson('/api/migration/stock/confirm', ['empty' => false])->assertOk();
        $this->postJson('/api/migration/complete', $this->ownerCredentials($owner))->assertOk();

        DB::table('shelves')->insert([
            'location_id' => DB::table('locations')->where('store_id', $this->storeId())->value('id'),
            'code' => 'MIG-CAT-SHELF',
            'name' => 'Rak kategori migrasi',
            'category_id' => DB::table('categories')->where('name', 'Kategori untuk Rak')->value('id'),
        ]);

        $this->postJson('/api/migration/reset', $this->ownerCredentials($owner))
            ->assertStatus(409)
            ->assertJsonValidationErrors(['migration']);
    }

    public function test_reset_reverses_postings_and_reopens_migration_for_a_new_completion(): void
    {
        $owner = $this->prepareConfirmedMigration('550.00');
        $adminId = (int) DB::table('users')->where('username', 'migration-admin')->value('id');
        DB::table('customer_credit_limits')->insert([
            'customer_id' => $owner['customer_id'],
            'limit_amount' => '800.00',
            'effective_from' => '2020-01-01 00:00:00',
            'set_by' => $adminId,
        ]);
        DB::table('data_migration_stock_lines')
            ->where('draft_product_id', $owner['product_draft_id'])
            ->update(['unit_cost' => '1500.0000']);
        $this->postJson('/api/migration/complete', $this->ownerCredentials($owner))->assertOk();
        $migrationId = (int) DB::table('data_migrations')->where('store_id', $this->storeId())->value('id');
        $productId = $this->migratedProductId($owner);
        $this->assertSame('1500.0000', DB::table('products')->where('id', $productId)->value('unit_cost'));
        $summary = json_decode((string) DB::table('data_migrations')->where('id', $migrationId)->value('summary'), true);
        $this->assertSame('0.00', $summary['receivables']['credit_limits'][0]['migration_limit']);
        $this->assertSame('0.00', DB::table('customer_credit_limits')
            ->where('customer_id', $owner['customer_id'])
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->value('limit_amount'));

        $this->postJson('/api/migration/reset', $this->ownerCredentials($owner))
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress');

        $this->assertDatabaseHas('data_migrations', [
            'id' => $migrationId,
            'status' => 'in_progress',
            'completed_at' => null,
            'cash_confirmed_at' => null,
            'stock_confirmed_at' => null,
            'receivables_confirmed_at' => null,
        ]);
        $this->assertSame('0.000', DB::table('inventory_balances')
            ->where('product_id', $productId)
            ->sum('qty_sellable'));
        $this->assertSame(2, DB::table('inventory_movements')
            ->where('data_migration_id', $migrationId)
            ->count());
        $this->assertDatabaseHas('inventory_movements', [
            'data_migration_id' => $migrationId,
            'ref_type' => 'migration_reset',
            'movement_type' => 'opening_balance',
            'from_bucket' => 'sellable',
        ]);
        $this->assertSame(0, DB::table('customer_opening_receivables')->where('migration_id', $migrationId)->count());
        $this->assertSame('800.00', DB::table('customer_credit_limits')
            ->where('customer_id', $owner['customer_id'])
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->value('limit_amount'));
        $this->assertSame('1000.0000', DB::table('products')->where('id', $productId)->value('unit_cost'));
        $this->assertDatabaseHas('fund_ledger_entries', [
            'ref_type' => 'migration_reset',
            'ref_id' => $migrationId,
            'amount' => '-1250.00',
        ]);
        $this->assertDatabaseHas('fund_ledger_entries', [
            'ref_type' => 'migration_reset',
            'ref_id' => $migrationId,
            'amount' => '-550.00',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'migration.reset',
            'entity_id' => $migrationId,
        ]);

        $this->postJson('/api/migration/catalog/confirm')->assertOk();
        $this->postJson('/api/migration/cash/confirm')->assertOk();
        $this->postJson('/api/migration/stock/confirm', ['empty' => false])->assertOk();
        $this->postJson('/api/migration/receivables/confirm', ['empty' => false])->assertOk();
        $this->postJson('/api/migration/complete', $this->ownerCredentials($owner))
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');
        $this->assertSame('3.000', DB::table('inventory_balances')
            ->where('product_id', $productId)
            ->sum('qty_sellable'));
        $this->assertSame('1500.0000', DB::table('products')->where('id', $productId)->value('unit_cost'));
        $this->assertSame(1, DB::table('customer_opening_receivables')->where('migration_id', $migrationId)->count());
    }

    public function test_reset_is_blocked_if_credit_limit_changes_after_cutover(): void
    {
        $owner = $this->prepareConfirmedMigration();
        $this->postJson('/api/migration/complete', $this->ownerCredentials($owner))->assertOk();
        $adminId = (int) DB::table('users')->where('username', 'migration-admin')->value('id');
        DB::table('customer_credit_limits')->insert([
            'customer_id' => $owner['customer_id'],
            'limit_amount' => '900.00',
            'effective_from' => now()->addSecond(),
            'set_by' => $adminId,
        ]);

        $this->postJson('/api/migration/reset', $this->ownerCredentials($owner))
            ->assertStatus(409)
            ->assertJsonValidationErrors(['migration']);
        $this->assertDatabaseHas('data_migrations', [
            'store_id' => $this->storeId(),
            'status' => 'completed',
        ]);
        $this->assertSame('900.00', DB::table('customer_credit_limits')
            ->where('customer_id', $owner['customer_id'])
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->value('limit_amount'));
    }

    public function test_reset_deletes_unused_profiles_created_by_migration_and_restores_editable_line(): void
    {
        $owner = $this->prepareConfirmedMigration();
        $migrationId = (int) DB::table('data_migrations')->where('store_id', $this->storeId())->value('id');
        DB::table('data_migration_receivable_lines')->where('migration_id', $migrationId)->delete();
        DB::table('data_migration_receivable_lines')->insert([
            'migration_id' => $migrationId,
            'customer_id' => null,
            'amount' => '325.00',
            'credit_limit' => '0.00',
            'customer_no' => 'MIG-NEW-CUSTOMER',
            'ktp_no' => '1234567890123456',
            'name' => 'Debitur Baru Migrasi',
            'phone' => '081234567890',
            'address' => 'Alamat rumah',
            'domicile' => 'Domisili',
            'company_name' => 'Pabrik',
            'position' => 'Operator',
            'department' => 'Produksi',
            'employment_type' => 'permanent',
            'employment_start_date' => '2025-01-01',
            'hrd_name' => 'HRD',
            'hrd_phone' => '081234567891',
            'supervisor_name' => 'Atasan',
            'supervisor_phone' => '081234567892',
        ]);
        $this->postJson('/api/migration/complete', $this->ownerCredentials($owner))->assertOk();

        $customerId = (int) DB::table('customers')->where('customer_no', 'MIG-NEW-CUSTOMER')->value('id');
        $this->assertNotSame(0, $customerId);
        $this->assertDatabaseHas('data_migration_receivable_lines', [
            'migration_id' => $migrationId,
            'customer_id' => $customerId,
            'customer_created_by_migration' => true,
        ]);

        $this->postJson('/api/migration/reset', array_merge($this->ownerCredentials($owner), [
            'approver_password' => 'incorrect-password',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['approver_password']);
        $this->assertDatabaseHas('data_migrations', [
            'id' => $migrationId,
            'status' => 'completed',
        ]);

        $this->postJson('/api/migration/reset', $this->ownerCredentials($owner))
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress');
        $this->assertDatabaseMissing('customers', ['id' => $customerId]);
        $this->assertDatabaseHas('data_migration_receivable_lines', [
            'migration_id' => $migrationId,
            'customer_id' => null,
            'customer_no' => 'MIG-NEW-CUSTOMER',
            'customer_created_by_migration' => false,
        ]);
    }

    public function test_reset_is_blocked_while_a_post_migration_cashier_shift_exists(): void
    {
        $owner = $this->prepareConfirmedMigration('550.00');
        $this->postJson('/api/migration/complete', $this->ownerCredentials($owner))->assertOk();

        $this->signIn('Kasir');
        $this->postJson('/api/shifts/open', ['register_id' => $owner['register_id']])->assertCreated();
        $this->signIn('Admin');

        $this->postJson('/api/migration/reset', $this->ownerCredentials($owner))
            ->assertStatus(409)
            ->assertJsonValidationErrors(['migration']);
        $this->assertDatabaseHas('data_migrations', [
            'store_id' => $this->storeId(),
            'status' => 'completed',
        ]);
    }

    public function test_reset_is_blocked_when_a_migrated_product_has_later_stock_movements(): void
    {
        $owner = $this->prepareConfirmedMigration();
        $this->postJson('/api/migration/complete', $this->ownerCredentials($owner))->assertOk();
        $productId = $this->migratedProductId($owner);
        $migration = DB::table('data_migrations')->where('store_id', $this->storeId())->first();
        $admin = DB::table('users')->where('username', 'migration-admin')->first();

        DB::table('inventory_movements')->insert([
            'store_id' => $this->storeId(),
            'product_id' => $productId,
            'qty' => '1.000',
            'movement_type' => 'adjustment',
            'ref_type' => 'test_adjustment',
            'ref_id' => 999,
            'occurred_at' => now(),
            'created_by' => (int) $admin->id,
        ]);

        $this->postJson('/api/migration/reset', $this->ownerCredentials($owner))
            ->assertStatus(409)
            ->assertJsonValidationErrors(['migration']);
        $this->assertDatabaseHas('data_migrations', [
            'id' => (int) $migration->id,
            'status' => 'completed',
        ]);
        $this->assertSame(1, DB::table('customer_opening_receivables')
            ->where('migration_id', $migration->id)
            ->count());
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
        $migrationId = (int) DB::table('data_migrations')->where('store_id', $this->storeId())->value('id');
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
        $this->assertSame(0, DB::table('inventory_movements')->where('data_migration_id', $migrationId)->count());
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
        $migrationId = (int) DB::table('data_migrations')->where('store_id', $this->storeId())->value('id');
        $this->assertSame(0, DB::table('inventory_movements')->where('data_migration_id', $migrationId)->count());
    }

    public function test_completion_requires_migration_manage_permission(): void
    {
        $this->signIn('Kasir');

        $this->postJson('/api/migration/complete', [
            'approver_username' => 'migration-owner',
            'approver_password' => 'owner-secret-123',
        ])->assertForbidden();
    }

    public function test_migration_remains_available_before_it_is_started(): void
    {
        $this->signIn('Admin');
        $this->getJson('/api/migration/status')
            ->assertOk()
            ->assertJsonPath('data.status', 'not_started')
            ->assertJsonPath('data.accessible', true);
        $this->assertSame(0, DB::table('data_migrations')->where('store_id', $this->storeId())->count());
    }

    public function test_legacy_removed_migration_without_postings_can_be_started_again(): void
    {
        $this->signIn('Admin');
        DB::table('data_migrations')->insert([
            'store_id' => $this->storeId(),
            'status' => 'removed',
            'removed_at' => now(),
            'created_at' => now(),
        ]);

        $this->getJson('/api/migration/status')
            ->assertOk()
            ->assertJsonPath('data.status', 'not_started')
            ->assertJsonPath('data.accessible', true);
        $this->postJson('/api/migration/start')
            ->assertCreated()
            ->assertJsonPath('data.status', 'in_progress');
        $this->assertDatabaseHas('data_migrations', [
            'store_id' => $this->storeId(),
            'status' => 'in_progress',
            'removed_at' => null,
        ]);
    }

    public function test_manual_migration_removal_endpoint_is_not_available(): void
    {
        $this->signIn('Admin');
        $this->postJson('/api/migration/remove', [])->assertNotFound();
        $this->assertSame(0, DB::table('data_migrations')->where('store_id', $this->storeId())->count());
    }
}
