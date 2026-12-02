<?php

namespace Tests\Feature;

use App\Support\Ean13;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\SeededTestCase;

class ProductTest extends SeededTestCase
{
    private int $supplierSequence = 0;

    private function makeCategory(string $name = 'Minuman', bool $active = true): int
    {
        return DB::table('categories')->insertGetId([
            'store_id' => $this->storeId(),
            'name' => $name,
            'is_active' => $active ? 1 : 0,
        ]);
    }

    /** Membuat produk aktif sebagai Admin (harus sudah signIn). */
    private function makeProduct(array $overrides = []): int
    {
        static $n = 0;
        $n++;

        return $this->createProduct($overrides + [
            'sku' => "SKU-{$n}",
            'barcode' => sprintf('89990000%05d', $n),
            'name' => "Produk {$n}",
            'sell_price' => 5000,
            'unit_cost' => 2000,
        ])->assertCreated()->json('data.id');
    }

    /** @param array<string, mixed> $data */
    private function createProduct(array $data): TestResponse
    {
        if (! array_key_exists('supplier_ids', $data)) {
            $this->supplierSequence++;
            $supplierId = DB::table('suppliers')->insertGetId([
                'store_id' => $this->storeId(),
                'code' => sprintf('SUP-P-%03d', $this->supplierSequence),
                'name' => sprintf('Supplier Produk %03d', $this->supplierSequence),
            ]);
            $data['supplier_ids'] = [$supplierId];
        }

        return $this->postJson('/api/products', $data);
    }

    private function setStock(int $productId, string $qty): void
    {
        $locationId = DB::table('locations')->where('type', 'store_floor')->value('id');

        DB::table('inventory_balances')->updateOrInsert(
            ['product_id' => $productId, 'location_id' => $locationId],
            ['qty_sellable' => $qty],
        );
    }

    public function test_admin_creates_active_product_with_price_history_and_audit(): void
    {
        $admin = $this->signIn('Admin');
        $categoryId = $this->makeCategory();

        $response = $this->createProduct([
            'sku' => 'AQ-600',
            'barcode' => '8999999000011',
            'name' => 'Air Mineral 600ml',
            'category_id' => $categoryId,
            'sell_price' => 3500,
            'unit_cost' => 2500,
            'min_stock' => 24,
            'critical_stock' => 6,
            'track_expiry' => true,
        ])->assertCreated();

        $response->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.sell_price', '3500.00')
            ->assertJsonPath('data.unit_cost', '2500.0000')
            ->assertJsonPath('data.track_expiry', true)
            ->assertJsonPath('data.unit_name', 'pcs')
            ->assertJsonPath('data.category_name', 'Minuman')
            ->assertJsonPath('data.stock_status', 'habis');
        $response->assertJsonPath('data.suppliers.0.name', 'Supplier Produk 001');

        $id = $response->json('data.id');
        $this->assertDatabaseHas('price_history', ['product_id' => $id, 'new_price' => '3500.00', 'changed_by' => $admin->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'product.create', 'entity_id' => $id, 'actor_id' => $admin->id]);
    }

    public function test_operational_product_creation_is_blocked_while_migration_is_in_progress(): void
    {
        $this->signIn('Admin');
        $this->postJson('/api/migration/start')->assertCreated();

        $this->createProduct([
            'sku' => 'CUTOVER-PRODUCT',
            'barcode' => 'CUTOVER-PRODUCT',
            'name' => 'Produk di luar migrasi',
            'sell_price' => 2500,
            'unit_cost' => 1000,
        ])->assertStatus(409)->assertJsonValidationErrors(['migration']);

        $this->assertDatabaseMissing('products', [
            'store_id' => $this->storeId(),
            'sku' => 'CUTOVER-PRODUCT',
        ]);
    }

    public function test_admin_product_without_price_is_pending_price(): void
    {
        $this->signIn('Admin');

        $this->createProduct(['name' => 'Tanpa Harga', 'unit_cost' => '1000'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending_price')
            ->assertJsonPath('data.sell_price', null);

        $this->assertDatabaseCount('price_history', 0);
    }

    public function test_product_creation_requires_positive_unit_cost(): void
    {
        $this->signIn('Admin');

        $this->createProduct(['name' => 'Tanpa Harga Modal'])
            ->assertUnprocessable()->assertJsonValidationErrors(['unit_cost']);
        $this->createProduct(['name' => 'Harga Modal Nol', 'unit_cost' => '0'])
            ->assertUnprocessable()->assertJsonValidationErrors(['unit_cost']);
        $this->createProduct(['name' => 'Presisi Harga Modal', 'unit_cost' => '1.23456'])
            ->assertUnprocessable()->assertJsonValidationErrors(['unit_cost']);
    }

    public function test_product_creation_requires_a_supplier(): void
    {
        $this->signIn('Admin');

        $this->postJson('/api/products', ['name' => 'Tanpa Supplier', 'unit_cost' => '1000'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['supplier_ids']);
    }

    public function test_product_suppliers_can_be_changed_and_must_belong_to_the_store(): void
    {
        $this->signIn('Admin');
        $id = $this->makeProduct();
        $originalSupplierId = (int) DB::table('product_suppliers')->where('product_id', $id)->value('supplier_id');
        $supplierId = DB::table('suppliers')->insertGetId([
            'store_id' => $this->storeId(),
            'code' => 'SUP-P-CHANGE',
            'name' => 'Supplier Pengganti',
        ]);

        $this->patchJson("/api/products/{$id}", ['supplier_ids' => [$originalSupplierId, $supplierId]])
            ->assertOk()
            ->assertJsonCount(2, 'data.suppliers');
        $this->assertDatabaseHas('product_suppliers', ['product_id' => $id, 'supplier_id' => $originalSupplierId]);
        $this->assertDatabaseHas('product_suppliers', ['product_id' => $id, 'supplier_id' => $supplierId]);

        $this->patchJson("/api/products/{$id}", ['supplier_ids' => [$supplierId]])
            ->assertOk()
            ->assertJsonPath('data.suppliers.0.id', $supplierId);
        $this->assertDatabaseMissing('product_suppliers', ['product_id' => $id, 'supplier_id' => $originalSupplierId]);
    }

    public function test_admin_can_correct_unit_cost_and_audit_the_change(): void
    {
        $admin = $this->signIn('Admin');
        $id = $this->makeProduct(['unit_cost' => '2000']);

        $this->patchJson("/api/products/{$id}", ['unit_cost' => '2500.1234'])
            ->assertOk()->assertJsonPath('data.unit_cost', '2500.1234');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'product.update',
            'entity_id' => $id,
            'actor_id' => $admin->id,
        ]);
    }

    public function test_product_restock_quantity_is_saved_and_returned(): void
    {
        $this->signIn('Admin');

        $response = $this->createProduct([
            'name' => 'Stok Otomatis',
            'sell_price' => '5000',
            'unit_cost' => '2500.1234',
            'restock_quantity' => '2.500',
        ])->assertCreated()
            ->assertJsonPath('data.unit_cost', '2500.1234')
            ->assertJsonPath('data.restock_quantity', '2.500');

        $id = $response->json('data.id');
        $this->assertDatabaseHas('products', ['id' => $id, 'restock_quantity' => '2.500']);

        $this->patchJson("/api/products/{$id}", ['restock_quantity' => '4.125'])
            ->assertOk()
            ->assertJsonPath('data.restock_quantity', '4.125');
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'product.update',
            'entity_id' => $id,
            'store_id' => $this->storeId(),
        ]);
    }

    public function test_restock_quantity_must_fit_purchase_quantity_precision(): void
    {
        $this->signIn('Admin');

        $this->createProduct([
            'name' => 'Kuantitas Tidak Valid',
            'unit_cost' => '1000',
            'restock_quantity' => '1.2345',
        ])->assertUnprocessable()->assertJsonValidationErrors(['restock_quantity']);
    }

    public function test_cashier_creates_pending_product_with_generated_sku_and_barcode(): void
    {
        $this->signIn('Kasir');

        $first = $this->createProduct(['name' => 'Permen Baru', 'unit_cost' => '1000'])->assertCreated();
        $second = $this->createProduct(['name' => 'Permen Lain', 'unit_cost' => '1000'])->assertCreated();
        $this->getJson('/api/suppliers?per_page=100')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Supplier Produk 001');

        $first->assertJsonPath('data.status', 'pending_price')->assertJsonPath('data.sell_price', null);

        $barcode = $first->json('data.barcode');
        $this->assertTrue(Ean13::isValid($barcode));
        $this->assertStringStartsWith('20', $barcode);
        $this->assertMatchesRegularExpression('/^P-\d{6}$/', $first->json('data.sku'));

        $this->assertNotSame($barcode, $second->json('data.barcode'));
        $this->assertNotSame($first->json('data.sku'), $second->json('data.sku'));
    }

    public function test_cashier_cannot_set_price_or_update_products(): void
    {
        $this->signIn('Admin', 'admin-uji');
        $id = $this->makeProduct();

        $this->signIn('Kasir', 'kasir-uji');

        $this->createProduct(['name' => 'Coba Harga', 'sell_price' => 1000, 'unit_cost' => '1000'])->assertForbidden();
        $this->patchJson("/api/products/{$id}", ['name' => 'Ubah'])->assertForbidden();
        $this->patchJson("/api/products/{$id}", ['sell_price' => 1])->assertForbidden();
        $this->patchJson("/api/products/{$id}", ['unit_cost' => 1])->assertForbidden();
    }

    public function test_duplicate_sku_and_barcode_are_rejected_even_for_inactive_products(): void
    {
        $this->signIn('Admin');

        $id = $this->makeProduct(['sku' => 'A-1', 'barcode' => '111111']);
        $this->patchJson("/api/products/{$id}", ['status' => 'inactive'])->assertOk();

        $this->createProduct(['name' => 'Baru', 'barcode' => '111111', 'unit_cost' => '1000'])
            ->assertStatus(422)->assertJsonValidationErrors('barcode');
        $this->createProduct(['name' => 'Baru', 'sku' => 'a-1', 'unit_cost' => '1000'])
            ->assertStatus(422)->assertJsonValidationErrors('sku');
    }

    public function test_sku_and_barcode_cannot_be_changed(): void
    {
        $this->signIn('Admin');
        $id = $this->makeProduct();

        $this->patchJson("/api/products/{$id}", ['barcode' => '999'])
            ->assertStatus(422)->assertJsonValidationErrors('barcode');
        $this->patchJson("/api/products/{$id}", ['sku' => 'BARU'])
            ->assertStatus(422)->assertJsonValidationErrors('sku');
    }

    public function test_price_change_is_recorded_and_unchanged_price_is_a_no_op(): void
    {
        $admin = $this->signIn('Admin');
        $id = $this->makeProduct(['sell_price' => 3000]);

        $this->patchJson("/api/products/{$id}", ['sell_price' => 4000])
            ->assertOk()->assertJsonPath('data.sell_price', '4000.00');

        $this->assertDatabaseHas('price_history', ['product_id' => $id, 'old_price' => '3000.00', 'new_price' => '4000.00', 'changed_by' => $admin->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'product.price_change', 'entity_id' => $id]);
        $this->assertSame(2, DB::table('price_history')->where('product_id', $id)->count());

        $this->patchJson("/api/products/{$id}", ['sell_price' => 4000])->assertOk();
        $this->assertSame(2, DB::table('price_history')->where('product_id', $id)->count());
    }

    public function test_activation_requires_a_price(): void
    {
        $this->signIn('Kasir', 'kasir-uji');
        $id = $this->createProduct(['name' => 'Menunggu Harga', 'unit_cost' => '1000'])->json('data.id');

        $this->signIn('Admin', 'admin-uji');

        $this->patchJson("/api/products/{$id}", ['status' => 'active'])
            ->assertStatus(422)->assertJsonValidationErrors('status');

        $this->patchJson("/api/products/{$id}", ['sell_price' => 5000, 'status' => 'active'])
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.sell_price', '5000.00');

        $this->assertDatabaseHas('audit_logs', ['action' => 'product.status_change', 'entity_id' => $id]);
    }

    public function test_product_with_stock_cannot_be_deactivated(): void
    {
        $this->signIn('Admin');
        $id = $this->makeProduct();
        $this->setStock($id, '5.000');

        $this->patchJson("/api/products/{$id}", ['status' => 'inactive'])
            ->assertStatus(422)->assertJsonValidationErrors('status');

        $this->setStock($id, '0.000');

        $this->patchJson("/api/products/{$id}", ['status' => 'inactive', 'reason' => 'Dihentikan supplier'])
            ->assertOk()->assertJsonPath('data.status', 'inactive');

        $this->assertDatabaseHas('audit_logs', ['action' => 'product.status_change', 'entity_id' => $id, 'reason' => 'Dihentikan supplier']);
    }

    public function test_critical_threshold_cannot_exceed_minimum(): void
    {
        $this->signIn('Admin');

        $this->createProduct(['name' => 'X', 'unit_cost' => '1000', 'min_stock' => 5, 'critical_stock' => 9])
            ->assertStatus(422)->assertJsonValidationErrors('critical_stock');

        $id = $this->makeProduct(['min_stock' => 10, 'critical_stock' => 3]);
        $this->patchJson("/api/products/{$id}", ['min_stock' => 2])
            ->assertStatus(422)->assertJsonValidationErrors('critical_stock');
    }

    public function test_inactive_category_cannot_be_assigned(): void
    {
        $this->signIn('Admin');
        $inactive = $this->makeCategory('Lama', active: false);

        $this->createProduct(['name' => 'X', 'unit_cost' => '1000', 'category_id' => $inactive])
            ->assertStatus(422)->assertJsonValidationErrors('category_id');
    }

    public function test_stock_status_is_derived_from_thresholds(): void
    {
        $this->signIn('Admin');
        $id = $this->makeProduct(['min_stock' => 10, 'critical_stock' => 3]);

        $expected = ['0.000' => 'habis', '2.000' => 'kritis', '8.000' => 'hampir_habis', '20.000' => 'aman'];

        foreach ($expected as $qty => $status) {
            $this->setStock($id, $qty);
            $this->getJson("/api/products/{$id}")
                ->assertOk()
                ->assertJsonPath('data.stock_status', $status);
        }
    }

    public function test_search_filters_and_pagination(): void
    {
        $this->signIn('Admin');
        $categoryId = $this->makeCategory();

        $this->makeProduct(['sku' => 'AQ-600', 'barcode' => '8991111000011', 'name' => 'Air Mineral 600ml', 'category_id' => $categoryId]);
        $this->makeProduct(['sku' => 'TB-250', 'barcode' => '8992222000022', 'name' => 'Teh Botol 250ml']);
        $this->createProduct(['name' => 'Belum Berharga', 'unit_cost' => '1000']);

        $this->getJson('/api/products')->assertOk()->assertJsonPath('total', 3);
        $this->getJson('/api/products?q=mineral')->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/products?q=TB-2')->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/products?q=89922')->assertOk()->assertJsonPath('total', 1);
        $this->getJson("/api/products?category_id={$categoryId}")->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/products?status=pending_price')->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/products?per_page=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('total', 3);
        $this->getJson('/api/products?status=salah')->assertStatus(422);
    }

    public function test_lookup_by_barcode_for_pos(): void
    {
        $this->signIn('Admin', 'admin-uji');
        $this->makeProduct(['barcode' => '8993333000033', 'name' => 'Biskuit']);

        $this->signIn('Kasir', 'kasir-uji');

        $this->getJson('/api/products/by-barcode/8993333000033')
            ->assertOk()
            ->assertJsonPath('data.name', 'Biskuit')
            ->assertJsonPath('data.status', 'active');

        $this->getJson('/api/products/by-barcode/0000000000000')->assertNotFound();
    }

    public function test_unauthenticated_and_unknown_product(): void
    {
        $this->getJson('/api/products')->assertUnauthorized();

        $this->signIn('Admin');
        $this->getJson('/api/products/99999')->assertNotFound();
        $this->patchJson('/api/products/99999', ['name' => 'X'])->assertNotFound();
    }
}
