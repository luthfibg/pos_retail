<?php

namespace Tests\Feature;

use App\Services\MigrationProductDraftService;
use App\Services\MigrationStockService;
use App\Support\Decimal;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\SeededTestCase;

class MigrationStockTest extends SeededTestCase
{
    private function startMigration(): int
    {
        $this->postJson('/api/migration/start')->assertCreated();

        return (int) DB::table('data_migrations')->where('store_id', $this->storeId())->value('id');
    }

    /** @param array<string, mixed> $overrides */
    private function createProductDraft(array $overrides = []): int
    {
        $migration = DB::table('data_migrations')->where('store_id', $this->storeId())->first();
        if ($migration->catalog_confirmed_at === null) {
            $this->postJson('/api/migration/catalog/confirm')->assertOk();
        }

        $counter = DB::table('data_migration_products')->count() + 1;
        $draft = $overrides + [
            'sku' => "MIG-STOCK-{$counter}",
            'barcode' => "MIG-STOCK-{$counter}",
            'name' => "Produk Stok Awal {$counter}",
            'supplier_ids' => [],
            'draft_supplier_ids' => [],
            'category_id' => null,
            'draft_category_id' => null,
            'unit_name' => 'pcs',
            'track_expiry' => false,
            'sell_price' => '2000.00',
            'unit_cost' => '1000.0000',
            'min_stock' => '0',
            'critical_stock' => '0',
            'restock_quantity' => '0',
            'stock_lines' => [
                ['qty' => '2.500', 'unit_cost' => '1000.1234', 'expiry_date' => null],
            ],
        ];

        return (int) $this->postJson('/api/migration/product-drafts', $draft)
            ->assertCreated()
            ->json('data.id');
    }

    public function test_products_and_initial_stock_are_saved_as_one_migration_draft(): void
    {
        $this->signIn('Admin');
        $migrationId = $this->startMigration();
        $draftId = $this->createProductDraft();

        $this->assertSame(0, DB::table('products')->where('store_id', $this->storeId())->count());
        $this->assertDatabaseHas('data_migration_stock_lines', [
            'migration_id' => $migrationId,
            'product_id' => null,
            'draft_product_id' => $draftId,
            'qty' => '2.500',
            'unit_cost' => '1000.1234',
        ]);
        $this->assertSame(0, DB::table('inventory_movements')->count());

        $this->getJson('/api/migration/stock-lines')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.draft_product_id', $draftId)
            ->assertJsonPath('data.0.product_id', null);
    }

    public function test_stock_only_master_product_routes_are_no_longer_available(): void
    {
        $this->signIn('Admin');
        $this->startMigration();

        $this->postJson('/api/migration/stock-lines', ['product_id' => 1, 'qty' => '1'])
            ->assertStatus(405);
        $this->postJson('/api/migration/stock-lines/import-preview', ['rows' => []])->assertNotFound();
        $this->postJson('/api/migration/stock-lines/import', ['rows' => []])->assertNotFound();
        $this->postJson('/api/migration/stock-lines/delete', ['ids' => [1]])->assertNotFound();
        $this->patchJson('/api/migration/stock-lines/1', ['qty' => '1'])->assertNotFound();
        $this->deleteJson('/api/migration/stock-lines/1')->assertNotFound();

        $this->assertSame(0, DB::table('data_migration_stock_lines')->count());
    }

    public function test_stock_stage_requires_explicit_empty_confirmation_and_draft_changes_reopen_it(): void
    {
        $this->signIn('Admin');
        $this->startMigration();

        $this->postJson('/api/migration/stock/confirm')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['empty']);
        $this->postJson('/api/migration/stock/confirm', ['empty' => true])
            ->assertOk()
            ->assertJsonPath('data.state', 'confirmed');
        $this->getJson('/api/migration/status')
            ->assertOk()
            ->assertJsonPath('data.stages.2.state', 'confirmed');

        $this->createProductDraft();
        $this->getJson('/api/migration/status')
            ->assertOk()
            ->assertJsonPath('data.stages.2.state', 'draft');
        $this->postJson('/api/migration/stock/confirm', ['empty' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['empty']);
        $this->postJson('/api/migration/stock/confirm')
            ->assertOk()
            ->assertJsonPath('data.state', 'confirmed');
    }

    public function test_post_stock_revalidates_operational_movements_added_after_confirmation(): void
    {
        $admin = $this->signIn('Admin');
        $migrationId = $this->startMigration();
        $draftId = $this->createProductDraft();
        $this->postJson('/api/migration/stock/confirm')->assertOk();

        DB::transaction(fn () => app(MigrationProductDraftService::class)->postDrafts(
            $admin,
            $this->storeId(),
            $migrationId,
        ));
        $productId = (int) DB::table('data_migration_products')->where('id', $draftId)->value('product_id');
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
            DB::transaction(fn () => app(MigrationStockService::class)->postStock(
                $admin,
                $this->storeId(),
                $migrationId,
            ));
            $this->fail('Posting must revalidate stock movement eligibility.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('items.0.product_id', $exception->errors());
        }

        $this->assertSame(0, DB::table('product_batches')->count());
        $this->assertSame(1, DB::table('inventory_movements')->count());
    }

    public function test_post_stock_uses_draft_product_cost_when_lot_cost_is_empty(): void
    {
        $admin = $this->signIn('Admin');
        $migrationId = $this->startMigration();
        $draftId = $this->createProductDraft([
            'unit_cost' => '123.4567',
            'stock_lines' => [['qty' => '2.000', 'unit_cost' => null, 'expiry_date' => null]],
        ]);
        $this->postJson('/api/migration/stock/confirm')->assertOk();

        $result = DB::transaction(function () use ($admin, $migrationId): array {
            app(MigrationProductDraftService::class)->postDrafts($admin, $this->storeId(), $migrationId);

            return app(MigrationStockService::class)->postStock($admin, $this->storeId(), $migrationId);
        });

        $productId = (int) DB::table('data_migration_products')->where('id', $draftId)->value('product_id');
        $this->assertSame('246.91', $result['inventory_value']);
        $this->assertSame('123.4567', DB::table('products')->where('id', $productId)->value('unit_cost'));
        $this->assertNull(DB::table('inventory_movements')->where('product_id', $productId)->value('unit_cost'));
    }

    public function test_post_stock_chunks_at_200_lines_without_creating_automatic_purchase_requisition(): void
    {
        $admin = $this->signIn('Admin');
        $migrationId = $this->startMigration();
        $draftId = $this->createProductDraft([
            'track_expiry' => true,
            'unit_cost' => '200.0000',
            'restock_quantity' => '5.000',
            'stock_lines' => [[
                'qty' => '0.001',
                'unit_cost' => '200.0000',
                'expiry_date' => Carbon::today('Asia/Jakarta')->addDay()->toDateString(),
            ]],
        ]);
        DB::table('data_migration_stock_lines')->where('draft_product_id', $draftId)->delete();
        $today = Carbon::today('Asia/Jakarta');
        for ($index = 1; $index <= 201; $index++) {
            DB::table('data_migration_stock_lines')->insert([
                'migration_id' => $migrationId,
                'draft_product_id' => $draftId,
                'product_id' => null,
                'qty' => '0.001',
                'unit_cost' => '200.0000',
                'expiry_date' => $today->copy()->addDays($index)->toDateString(),
                'created_at' => now(),
            ]);
        }
        $this->postJson('/api/migration/stock/confirm')->assertOk();

        $result = DB::transaction(function () use ($admin, $migrationId): array {
            app(MigrationProductDraftService::class)->postDrafts($admin, $this->storeId(), $migrationId);

            return app(MigrationStockService::class)->postStock($admin, $this->storeId(), $migrationId);
        });

        $this->assertSame(['OPEN-000001', 'OPEN-000002'], $result['document_numbers']);
        $this->assertSame(201, $result['line_count']);
        $this->assertSame('40.20', $result['inventory_value']);
        $this->assertSame('0.201', Decimal::qtyString(Decimal::qty((string) DB::table('inventory_balances')
            ->where('product_id', DB::table('data_migration_products')->where('id', $draftId)->value('product_id'))
            ->sum('qty_sellable'))));
        $this->assertSame(0, DB::table('purchase_requisitions')
            ->where('store_id', $this->storeId())
            ->where('is_auto_generated', 1)
            ->count());
    }

    public function test_cashier_cannot_access_migration_stock_stage(): void
    {
        $this->signIn('Admin');
        $this->startMigration();

        $this->signIn('Kasir');
        $this->getJson('/api/migration/stock-lines')->assertForbidden();
        $this->getJson('/api/migration/stock/summary')->assertForbidden();
        $this->postJson('/api/migration/stock/confirm', ['empty' => true])->assertForbidden();
    }
}
