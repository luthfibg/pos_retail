<?php

namespace Tests\Feature;

use App\Services\InventoryService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsPurchasing;
use Tests\SeededTestCase;

/** Diskon yang berlaku ditampilkan di daftar produk (Stok Barang): persen, harga coret, dan harga akhir per 1 unit. */
class ProductDiscountDisplayTest extends SeededTestCase
{
    use BuildsPurchasing;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actAsAdmin();
    }

    private function item(string $price, array $overrides = []): array
    {
        $this->sequence++;
        $name = 'Tampil Diskon '.uniqid().$this->sequence;
        $id = $this->product($overrides + ['name' => $name, 'sell_price' => $price]);

        return [$id, $name];
    }

    private function discount(array $overrides): int
    {
        return DB::table('discounts')->insertGetId($overrides + [
            'store_id' => $this->storeId(), 'name' => 'Promo Uji', 'discount_type' => 'percent', 'value' => '10',
            'starts_at' => now()->subDay(), 'ends_at' => null, 'is_active' => 1,
            'created_by' => $this->seededAdmin()->id,
        ]);
    }

    /** @return array<string, mixed> */
    private function listed(string $name): array
    {
        $rows = $this->getJson('/api/products?per_page=100&q='.rawurlencode($name))->assertOk()->json('data');
        $this->assertCount(1, $rows);

        return $rows[0];
    }

    public function test_percent_discount_on_a_product_shows_percent_struck_price_and_final_price(): void
    {
        [$id, $name] = $this->item('20000.00');
        $discountId = $this->discount(['target_type' => 'product', 'target_id' => $id, 'name' => 'Promo Akhir Tahun', 'value' => '10']);

        $row = $this->listed($name);

        $this->assertSame('20000.00', $row['sell_price']);
        $this->assertSame($discountId, $row['discount']['id']);
        $this->assertSame('Promo Akhir Tahun', $row['discount']['name']);
        $this->assertSame('product', $row['discount']['target_type']);
        $this->assertSame('percent', $row['discount']['discount_type']);
        $this->assertSame('10.00', $row['discount']['percent']);
        $this->assertSame('2000.00', $row['discount']['unit_amount']);
        $this->assertSame('18000.00', $row['discount']['final_price']);
    }

    public function test_amount_discount_shows_the_equivalent_percent(): void
    {
        [$id, $name] = $this->item('8000.00');
        $this->discount(['target_type' => 'product', 'target_id' => $id, 'discount_type' => 'amount', 'value' => '1000']);

        $row = $this->listed($name);

        $this->assertSame('amount', $row['discount']['discount_type']);
        $this->assertSame('12.50', $row['discount']['percent']);
        $this->assertSame('1000.00', $row['discount']['unit_amount']);
        $this->assertSame('7000.00', $row['discount']['final_price']);
    }

    public function test_the_largest_of_product_and_category_discount_is_shown(): void
    {
        $category = DB::table('categories')->insertGetId(['store_id' => $this->storeId(), 'name' => 'Minuman '.uniqid(), 'is_active' => 1]);
        [$id, $name] = $this->item('10000.00', ['category_id' => $category]);
        $this->discount(['target_type' => 'product', 'target_id' => $id, 'value' => '10']);
        $this->discount(['target_type' => 'category', 'target_id' => $category, 'discount_type' => 'amount', 'value' => '1500', 'name' => 'Promo Kategori']);

        $row = $this->listed($name);

        $this->assertSame('category', $row['discount']['target_type']);
        $this->assertSame('Promo Kategori', $row['discount']['name']);
        $this->assertSame('15.00', $row['discount']['percent']);
        $this->assertSame('8500.00', $row['discount']['final_price']);
    }

    public function test_discount_larger_than_the_price_is_capped_at_the_price(): void
    {
        [$id, $name] = $this->item('5000.00');
        $this->discount(['target_type' => 'product', 'target_id' => $id, 'discount_type' => 'amount', 'value' => '9000']);

        $row = $this->listed($name);

        $this->assertSame('5000.00', $row['discount']['unit_amount']);
        $this->assertSame('100.00', $row['discount']['percent']);
        $this->assertSame('0.00', $row['discount']['final_price']);
    }

    public function test_inactive_expired_scheduled_discounts_and_unpriced_products_show_no_discount(): void
    {
        [$id, $name] = $this->item('10000.00');
        $this->discount(['target_type' => 'product', 'target_id' => $id, 'is_active' => 0]);
        $this->discount(['target_type' => 'product', 'target_id' => $id, 'ends_at' => now()->subHour()]);
        $this->discount(['target_type' => 'product', 'target_id' => $id, 'starts_at' => now()->addDay()]);

        $this->assertNull($this->listed($name)['discount']);

        [$unpricedId, $unpricedName] = $this->item('1.00', ['status' => 'pending_price']);
        DB::table('products')->where('id', $unpricedId)->update(['sell_price' => null]);
        $this->discount(['target_type' => 'product', 'target_id' => $unpricedId]);

        $this->assertNull($this->listed($unpricedName)['discount']);
    }

    public function test_product_without_any_discount_has_a_null_discount(): void
    {
        [, $name] = $this->item('12000.00');

        $this->assertNull($this->listed($name)['discount']);
    }

    public function test_deactivating_the_discount_removes_the_label(): void
    {
        [$id, $name] = $this->item('10000.00');
        $discountId = $this->discount(['target_type' => 'product', 'target_id' => $id]);
        $this->assertNotNull($this->listed($name)['discount']);

        $this->patchJson("/api/discounts/{$discountId}", ['is_active' => false])->assertOk();

        $this->assertNull($this->listed($name)['discount']);
    }

    public function test_listed_unit_discount_matches_what_the_cashier_is_charged_for_one_unit(): void
    {
        $category = DB::table('categories')->insertGetId(['store_id' => $this->storeId(), 'name' => 'Snack '.uniqid(), 'is_active' => 1]);
        [$id, $name] = $this->item('12345.00', ['category_id' => $category]);
        $this->discount(['target_type' => 'product', 'target_id' => $id, 'value' => '12.5']);
        $this->discount(['target_type' => 'category', 'target_id' => $category, 'discount_type' => 'amount', 'value' => '1000']);
        $listed = $this->listed($name)['discount'];

        DB::transaction(fn () => app(InventoryService::class)->receive(
            $this->storeId(), $id, '5', '5000', null, null, null, 'goods_receipt', 1, null,
        ));
        $cashier = $this->makeUser('Kasir', 'kasir-diskon-tampil');
        Sanctum::actingAs($cashier, ['*']);
        $this->postJson('/api/shifts/open')->assertCreated();

        $this->postJson('/api/sales/preview', ['payment_mode' => 'cash', 'items' => [['product_id' => $id, 'qty' => '1']]])
            ->assertOk()
            ->assertJsonPath('data.lines.0.discount_amount', $listed['unit_amount'])
            ->assertJsonPath('data.lines.0.line_total', $listed['final_price']);
    }
}
