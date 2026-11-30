<?php

namespace Tests\Feature;

use App\Services\MigrationStockService;
use App\Support\Decimal;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\SeededTestCase;

class MigrationStockTest extends SeededTestCase
{
    private function makeProduct(array $overrides = []): int
    {
        $counter = DB::table('products')->count() + 1;

        return DB::table('products')->insertGetId($overrides + [
            'store_id' => $this->storeId(),
            'sku' => "MST-{$counter}",
            'barcode' => sprintf('89970000%05d', $counter),
            'name' => "Produk migrasi {$counter}",
            'unit_name' => 'pcs',
            'track_expiry' => 0,
            'unit_cost' => '1000.0000',
            'sell_price' => '2000.00',
            'restock_quantity' => '0.000',
            'status' => 'active',
        ]);
    }

    private function startMigration(): int
    {
        $this->postJson('/api/migration/start')->assertCreated();

        return (int) DB::table('data_migrations')->where('store_id', $this->storeId())->value('id');
    }

    public function test_admin_can_create_update_search_and_delete_draft_stock_lines_without_posting_stock(): void
    {
        $this->signIn('Admin');
        $this->postJson('/api/migration/start')->assertCreated();
        $productId = $this->makeProduct();

        $created = $this->postJson('/api/migration/stock-lines', [
            'product_id' => $productId,
            'qty' => '2.500',
            'unit_cost' => '1000.1234',
        ])->assertCreated()
            ->assertJsonPath('data.0.qty', '2.500')
            ->assertJsonPath('data.0.unit_cost', '1000.1234')
            ->assertJsonPath('data.0.line_total', '2500.31');
        $lineId = (int) $created->json('data.0.id');

        $this->assertSame(0, DB::table('inventory_movements')->count());
        $this->assertSame('1000.0000', DB::table('products')->where('id', $productId)->value('unit_cost'));

        $this->patchJson("/api/migration/stock-lines/{$lineId}", ['qty' => '3'])
            ->assertOk()
            ->assertJsonPath('data.qty', '3.000')
            ->assertJsonPath('data.line_total', '3000.37');

        $this->getJson('/api/migration/stock-lines?q=MST-')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.product.id', $productId);
        $this->getJson('/api/migration/stock/summary')
            ->assertOk()
            ->assertJsonPath('data.line_count', 1)
            ->assertJsonPath('data.product_count', 1)
            ->assertJsonPath('data.inventory_value', '3000.37');

        $this->deleteJson("/api/migration/stock-lines/{$lineId}")
            ->assertOk()
            ->assertJsonPath('data.deleted', 1);
        $this->assertSame(0, DB::table('data_migration_stock_lines')->count());
    }

    public function test_duplicate_product_and_expiry_combinations_are_rejected_but_distinct_dates_are_allowed(): void
    {
        $this->signIn('Admin');
        $migrationId = $this->startMigration();
        $tracked = $this->makeProduct(['track_expiry' => 1]);
        $date = Carbon::today('Asia/Jakarta')->addDays(30)->toDateString();
        $otherDate = Carbon::today('Asia/Jakarta')->addDays(31)->toDateString();

        $this->postJson('/api/migration/stock-lines', ['items' => [
            ['product_id' => $tracked, 'qty' => '1', 'expiry_date' => $date],
            ['product_id' => $tracked, 'qty' => '2', 'expiry_date' => $date],
        ]])->assertUnprocessable()->assertJsonValidationErrors(['items.1.expiry_date']);
        $this->assertSame(0, DB::table('data_migration_stock_lines')->count());

        $this->postJson('/api/migration/stock-lines', [
            'items' => [
                ['product_id' => $tracked, 'qty' => '1', 'expiry_date' => $date],
                ['product_id' => $tracked, 'qty' => '2', 'expiry_date' => $otherDate],
            ],
        ])->assertCreated()->assertJsonCount(2, 'data');

        $this->assertDatabaseHas('data_migrations', [
            'id' => $migrationId,
            'stock_confirmed_at' => null,
        ]);
    }

    public function test_stock_line_requires_active_operationally_unused_products_and_valid_expiry(): void
    {
        $this->signIn('Admin');
        $this->postJson('/api/migration/start')->assertCreated();
        $inactive = $this->makeProduct(['status' => 'inactive']);
        $tracked = $this->makeProduct(['track_expiry' => 1]);
        $untracked = $this->makeProduct();
        $operated = $this->makeProduct();
        DB::table('inventory_movements')->insert([
            'store_id' => $this->storeId(),
            'product_id' => $operated,
            'from_bucket' => 'sellable',
            'qty' => '1.000',
            'movement_type' => 'sale',
            'ref_type' => 'sale',
            'ref_id' => 1,
            'occurred_at' => now(),
        ]);

        $this->postJson('/api/migration/stock-lines', ['product_id' => $inactive, 'qty' => '1'])
            ->assertUnprocessable()->assertJsonValidationErrors(['items.0.product_id']);
        $this->postJson('/api/migration/stock-lines', ['product_id' => $operated, 'qty' => '1'])
            ->assertUnprocessable()->assertJsonValidationErrors(['items.0.product_id']);
        $this->postJson('/api/migration/stock-lines', ['product_id' => $tracked, 'qty' => '1'])
            ->assertUnprocessable()->assertJsonValidationErrors(['items.0.expiry_date']);
        $this->postJson('/api/migration/stock-lines', [
            'product_id' => $untracked,
            'qty' => '1',
            'expiry_date' => Carbon::today('Asia/Jakarta')->addDays(2)->toDateString(),
        ])->assertUnprocessable()->assertJsonValidationErrors(['items.0.expiry_date']);
        $this->postJson('/api/migration/stock-lines', [
            'product_id' => $tracked,
            'qty' => '1',
            'expiry_date' => Carbon::today('Asia/Jakarta')->subDay()->toDateString(),
        ])->assertUnprocessable()->assertJsonValidationErrors(['items.0.expiry_date']);

        $this->assertSame(0, DB::table('data_migration_stock_lines')->count());
    }

    public function test_csv_preview_reports_source_lines_and_import_is_all_or_nothing(): void
    {
        $this->signIn('Admin');
        $this->postJson('/api/migration/start')->assertCreated();
        $productId = $this->makeProduct();
        $rows = [
            ['line' => 2, 'sku' => DB::table('products')->where('id', $productId)->value('sku'), 'qty' => '2'],
            ['line' => 7, 'sku' => 'UNKNOWN', 'qty' => '1'],
        ];

        $this->postJson('/api/migration/stock-lines/import-preview', ['rows' => $rows])
            ->assertOk()
            ->assertJsonPath('data.valid', false)
            ->assertJsonPath('data.rows.0.product.id', $productId)
            ->assertJsonPath('data.errors.0.line', 7);
        $importResponse = $this->postJson('/api/migration/stock-lines/import', ['rows' => $rows]);
        $importResponse
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rows.1.sku']);
        $this->assertSame(
            'Baris 7: Produk tidak ditemukan di toko ini.',
            $importResponse->json('errors')['rows.1.sku'][0],
        );
        $this->assertSame(0, DB::table('data_migration_stock_lines')->count());

        $this->postJson('/api/migration/stock-lines/import', ['rows' => [
            ['line' => 2, 'barcode' => DB::table('products')->where('id', $productId)->value('barcode'), 'qty' => '2'],
        ]])->assertCreated()->assertJsonPath('data.summary.line_count', 1);

        $this->assertSame(1, DB::table('data_migration_stock_lines')->count());
        $this->assertSame(0, DB::table('inventory_movements')->count());
    }

    public function test_stock_stage_requires_explicit_empty_confirmation_and_changes_reopen_it(): void
    {
        $this->signIn('Admin');
        $this->postJson('/api/migration/start')->assertCreated();

        $this->postJson('/api/migration/stock/confirm')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['empty']);
        $this->postJson('/api/migration/stock/confirm', ['empty' => true])
            ->assertOk()
            ->assertJsonPath('data.state', 'confirmed');
        $this->getJson('/api/migration/status')
            ->assertOk()
            ->assertJsonPath('data.stages.1.state', 'confirmed');

        $productId = $this->makeProduct();
        $this->postJson('/api/migration/stock-lines', ['product_id' => $productId, 'qty' => '1'])
            ->assertCreated();
        $this->getJson('/api/migration/status')
            ->assertOk()
            ->assertJsonPath('data.stages.1.state', 'draft');
        $this->postJson('/api/migration/stock/confirm', ['empty' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['empty']);
    }

    public function test_post_stock_revalidates_and_rejects_operational_movements_added_after_confirmation(): void
    {
        $admin = $this->signIn('Admin');
        $migrationId = $this->startMigration();
        $productId = $this->makeProduct();
        $this->postJson('/api/migration/stock-lines', ['product_id' => $productId, 'qty' => '1'])->assertCreated();
        $this->postJson('/api/migration/stock/confirm')->assertOk();
        DB::table('inventory_movements')->insert([
            'store_id' => $this->storeId(),
            'product_id' => $productId,
            'from_bucket' => 'sellable',
            'qty' => '1.000',
            'movement_type' => 'sale',
            'ref_type' => 'sale',
            'ref_id' => 1,
            'occurred_at' => now(),
        ]);

        try {
            DB::transaction(fn () => app(MigrationStockService::class)->postStock($admin, $this->storeId(), $migrationId));
            $this->fail('Posting must revalidate stock movement eligibility.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('items.0.product_id', $exception->errors());
        }

        $this->assertSame(0, DB::table('product_batches')->count());
        $this->assertSame(1, DB::table('inventory_movements')->count());
    }

    public function test_post_stock_reports_value_using_product_cost_when_line_cost_is_empty(): void
    {
        $admin = $this->signIn('Admin');
        $migrationId = $this->startMigration();
        $productId = $this->makeProduct(['unit_cost' => '123.4567']);
        DB::table('data_migration_stock_lines')->insert([
            'migration_id' => $migrationId,
            'product_id' => $productId,
            'qty' => '2.000',
            'created_at' => now(),
        ]);
        DB::table('data_migrations')->where('id', $migrationId)->update(['stock_confirmed_at' => now()]);

        $result = DB::transaction(fn () => app(MigrationStockService::class)->postStock(
            $admin,
            $this->storeId(),
            $migrationId,
        ));

        $this->assertSame('246.91', $result['inventory_value']);
        $this->assertSame('123.4567', DB::table('products')->where('id', $productId)->value('unit_cost'));
        $this->assertNull(DB::table('inventory_movements')->where('product_id', $productId)->value('unit_cost'));
    }

    public function test_post_stock_chunks_at_200_lines_and_does_not_create_automatic_purchase_requisition(): void
    {
        $admin = $this->signIn('Admin');
        $migrationId = $this->startMigration();
        $productId = $this->makeProduct([
            'track_expiry' => 1,
            'unit_cost' => '200.0000',
            'restock_quantity' => '5.000',
        ]);
        $today = Carbon::today('Asia/Jakarta');
        for ($index = 1; $index <= 201; $index++) {
            DB::table('data_migration_stock_lines')->insert([
                'migration_id' => $migrationId,
                'product_id' => $productId,
                'qty' => '0.001',
                'unit_cost' => '200.0000',
                'expiry_date' => $today->copy()->addDays($index)->toDateString(),
                'created_at' => now(),
            ]);
        }
        DB::table('data_migrations')->where('id', $migrationId)->update(['stock_confirmed_at' => now()]);

        $result = DB::transaction(fn () => app(MigrationStockService::class)->postStock(
            $admin,
            $this->storeId(),
            $migrationId,
        ));

        $this->assertSame(['OPEN-000001', 'OPEN-000002'], $result['document_numbers']);
        $this->assertSame(201, $result['line_count']);
        $this->assertSame('40.20', $result['inventory_value']);
        $this->assertSame('0.201', Decimal::qtyString(Decimal::qty((string) DB::table('inventory_balances')
            ->where('product_id', $productId)
            ->sum('qty_sellable'))));
        $this->assertSame(0, DB::table('purchase_requisitions')
            ->where('store_id', $this->storeId())
            ->where('is_auto_generated', 1)
            ->count());
    }

    public function test_cashier_cannot_access_migration_stock_and_create_caps_requests_at_200_lines(): void
    {
        $admin = $this->signIn('Admin');
        $this->postJson('/api/migration/start')->assertCreated();
        $productId = $this->makeProduct();

        $this->signIn('Kasir');
        $this->getJson('/api/migration/stock-lines')->assertForbidden();
        Sanctum::actingAs($admin, ['*']);
        $this->postJson('/api/migration/stock-lines', ['items' => array_fill(0, 201, [
            'product_id' => $productId,
            'qty' => '1',
        ])])->assertUnprocessable()->assertJsonValidationErrors(['items']);
    }

    public function test_stock_lines_cannot_be_read_or_modified_across_migration_tenants(): void
    {
        $this->signIn('Admin');
        $migrationId = $this->startMigration();
        $productId = $this->makeProduct();
        $lineId = (int) DB::table('data_migration_stock_lines')->insertGetId([
            'migration_id' => $migrationId,
            'product_id' => $productId,
            'qty' => '1.000',
            'created_at' => now(),
        ]);
        $foreignStoreId = DB::table('stores')->insertGetId([
            'code' => 'OTHER',
            'name' => 'Toko lain',
            'timezone' => 'Asia/Jakarta',
            'currency' => 'IDR',
            'is_active' => 1,
            'created_at' => now(),
        ]);
        $foreignProductId = $this->makeProduct([
            'store_id' => $foreignStoreId,
            'sku' => 'OTHER-1',
            'barcode' => '8997000099999',
        ]);

        $this->patchJson("/api/migration/stock-lines/{$lineId}", ['qty' => '2'])->assertOk();
        $this->postJson('/api/migration/stock-lines', ['product_id' => $foreignProductId, 'qty' => '1'])
            ->assertUnprocessable()->assertJsonValidationErrors(['items.0.product_id']);

        DB::table('data_migrations')->insert([
            'store_id' => $foreignStoreId,
            'status' => 'in_progress',
            'started_at' => now(),
            'created_at' => now(),
        ]);
        $foreignMigrationId = (int) DB::table('data_migrations')->where('store_id', $foreignStoreId)->value('id');
        $foreignLineId = (int) DB::table('data_migration_stock_lines')->insertGetId([
            'migration_id' => $foreignMigrationId,
            'product_id' => $foreignProductId,
            'qty' => '1.000',
            'created_at' => now(),
        ]);
        $this->deleteJson("/api/migration/stock-lines/{$foreignLineId}")->assertNotFound();
        $this->assertDatabaseHas('data_migration_stock_lines', ['id' => $foreignLineId]);
    }
}
