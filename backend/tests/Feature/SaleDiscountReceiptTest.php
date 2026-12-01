<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\InventoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\SeededTestCase;

/** Diskon terlihat jelas di pratinjau kasir dan struk: harga kotor, persen, dan nama diskon dihitung server. */
class SaleDiscountReceiptTest extends SeededTestCase
{
    private User $cashier;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cashier = $this->makeUser('Kasir', 'kasir-struk-diskon');
        Sanctum::actingAs($this->cashier, ['*']);
        $this->postJson('/api/shifts/open')->assertCreated();
    }

    private function product(string $price): int
    {
        $this->sequence++;

        $id = DB::table('products')->insertGetId([
            'store_id' => $this->storeId(), 'sku' => 'SD-'.uniqid().$this->sequence, 'barcode' => sprintf('8997100%06d', random_int(0, 999999)),
            'name' => "Produk Struk Diskon {$this->sequence}", 'sell_price' => $price, 'status' => 'active',
        ]);
        DB::transaction(fn () => app(InventoryService::class)->receive(
            $this->storeId(), $id, '20', '5000', null, null, null, 'goods_receipt', 1, null,
        ));

        return $id;
    }

    private function discount(int $productId, string $type, string $value, string $name = 'Promo Struk'): int
    {
        return DB::table('discounts')->insertGetId([
            'store_id' => $this->storeId(), 'name' => $name, 'target_type' => 'product', 'target_id' => $productId,
            'discount_type' => $type, 'value' => $value, 'starts_at' => now()->subDay(), 'ends_at' => null,
            'is_active' => 1, 'created_by' => $this->cashier->id,
        ]);
    }

    /** @param list<array{product_id: int, qty: string}> $items */
    private function sell(array $items, string $tendered = '100000')
    {
        return $this->postJson('/api/sales', [
            'idempotency_key' => (string) Str::uuid(), 'payment_mode' => 'cash', 'amount_tendered' => $tendered, 'items' => $items,
        ]);
    }

    public function test_preview_lines_carry_gross_percent_and_discount_name(): void
    {
        $discounted = $this->product('10000');
        $plain = $this->product('4000');
        $this->discount($discounted, 'percent', '10', 'Promo Akhir Tahun');

        $this->postJson('/api/sales/preview', ['payment_mode' => 'cash', 'items' => [
            ['product_id' => $discounted, 'qty' => '2'],
            ['product_id' => $plain, 'qty' => '1'],
        ]])->assertOk()
            ->assertJsonPath('data.lines.0.gross', '20000.00')
            ->assertJsonPath('data.lines.0.discount_amount', '2000.00')
            ->assertJsonPath('data.lines.0.discount_percent', '10.00')
            ->assertJsonPath('data.lines.0.discount_name', 'Promo Akhir Tahun')
            ->assertJsonPath('data.lines.0.line_total', '18000.00')
            ->assertJsonPath('data.lines.1.discount_percent', null)
            ->assertJsonPath('data.lines.1.discount_name', null);
    }

    public function test_receipt_lines_show_gross_percent_and_name_for_discounted_items_only(): void
    {
        $discounted = $this->product('10000');
        $plain = $this->product('4000');
        $this->discount($discounted, 'percent', '10', 'Promo Akhir Tahun');

        $response = $this->sell([['product_id' => $discounted, 'qty' => '2'], ['product_id' => $plain, 'qty' => '1']])
            ->assertCreated()
            ->assertJsonPath('data.items.0.unit_price', '10000.00')
            ->assertJsonPath('data.items.0.gross', '20000.00')
            ->assertJsonPath('data.items.0.discount_amount', '2000.00')
            ->assertJsonPath('data.items.0.discount_percent', '10.00')
            ->assertJsonPath('data.items.0.discount_name', 'Promo Akhir Tahun')
            ->assertJsonPath('data.items.0.line_total', '18000.00')
            ->assertJsonPath('data.items.1.gross', '4000.00')
            ->assertJsonPath('data.items.1.discount_percent', null)
            ->assertJsonPath('data.items.1.discount_name', null)
            ->assertJsonPath('data.discount_total', '2000.00');

        $saleId = $response->json('data.id');
        $this->getJson("/api/sales/{$saleId}")->assertOk()
            ->assertJsonPath('data.items.0.discount_percent', '10.00')
            ->assertJsonPath('data.items.0.gross', '20000.00');
    }

    public function test_amount_discount_is_reported_as_an_equivalent_percent_on_the_receipt(): void
    {
        $product = $this->product('8000');
        $this->discount($product, 'amount', '1000');

        $this->sell([['product_id' => $product, 'qty' => '1']])
            ->assertCreated()
            ->assertJsonPath('data.items.0.discount_amount', '1000.00')
            ->assertJsonPath('data.items.0.discount_percent', '12.50')
            ->assertJsonPath('data.items.0.line_total', '7000.00');
    }
}
