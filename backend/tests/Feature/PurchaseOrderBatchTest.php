<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsPurchasing;
use Tests\SeededTestCase;

class PurchaseOrderBatchTest extends SeededTestCase
{
    use BuildsPurchasing;

    private User $cashier;

    private int $bankSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bankSequence = 0;
        $this->cashier = $this->makeUser('Kasir', 'kasir-po-batch');
        $this->actAsAdmin();
    }

    private function bankAccount(): int
    {
        $this->bankSequence++;

        return $this->postJson('/api/settings/bank-accounts', [
            'bank_name' => 'Bank Uji',
            'account_name' => 'POS Retail',
            'account_number' => sprintf('654321%04d', $this->bankSequence),
        ])->assertCreated()->json('data.id');
    }

    private function link(int $productId, int $supplierId): void
    {
        DB::table('product_suppliers')->insertOrIgnore(['product_id' => $productId, 'supplier_id' => $supplierId]);
    }

    /**
     * @param  list<array{supplier_id: int, items: list<array<string, string|int>>}>  $orders
     * @return array<string, mixed>
     */
    private function payload(int $prId, array $orders): array
    {
        return [
            'pr_id' => $prId,
            'bank_account_id' => $this->bankAccount(),
            ...$this->adminCreds(),
            'orders' => $orders,
        ];
    }

    /** @return array{supplier_id: int, items: list<array<string, string|int>>} */
    private function order(int $supplierId, array $lines): array
    {
        $items = [];
        foreach ($lines as $productId => [$qty, $price]) {
            $this->link($productId, $supplierId);
            $items[] = ['product_id' => $productId, 'qty_ordered' => $qty, 'unit_price' => $price];
        }

        return ['supplier_id' => $supplierId, 'items' => $items];
    }

    public function test_creates_one_po_per_supplier_in_a_single_submit_and_converts_the_pr(): void
    {
        [$p1, $p2, $p3] = [$this->product(), $this->product(), $this->product()];
        [$alfa, $beta] = [$this->supplier(['name' => 'Alfa Supplier']), $this->supplier(['name' => 'Beta Supplier'])];
        $pr = $this->pr($this->cashier->id, [$p1 => ['10', '2500'], $p2 => ['4', '1000'], $p3 => ['6', '500']]);

        $payload = $this->payload($pr, [
            $this->order($alfa, [$p1 => ['10', '2400'], $p2 => ['4', '900']]),
            $this->order($beta, [$p3 => ['6', '500']]),
        ]);
        $payload['payment_terms'] = 'top';
        $payload['payment_term_days'] = 14;

        $response = $this->postJson('/api/purchase-orders/batch', $payload)
            ->assertCreated()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.status', 'approved')
            ->assertJsonPath('data.0.supplier_id', $alfa)
            ->assertJsonPath('data.0.total', '27600.00')
            ->assertJsonPath('data.0.payment_terms', 'top')
            ->assertJsonPath('data.0.payment_term_days', 14)
            ->assertJsonCount(2, 'data.0.items')
            ->assertJsonPath('data.1.supplier_id', $beta)
            ->assertJsonPath('data.1.total', '3000.00')
            ->assertJsonPath('data.1.payment_terms', 'top');

        $this->assertNotSame($response->json('data.0.doc_number'), $response->json('data.1.doc_number'));
        $this->assertSame(2, DB::table('purchase_orders')->where('pr_id', $pr)->count());
        $this->assertSame('converted', DB::table('purchase_requisitions')->where('id', $pr)->value('status'));
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'purchase_order.create')->count());
    }

    public function test_one_invalid_order_rolls_back_every_po_in_the_submit(): void
    {
        [$p1, $p2] = [$this->product(), $this->product()];
        [$alfa, $beta] = [$this->supplier(), $this->supplier()];
        $pr = $this->pr($this->cashier->id, [$p1 => ['10', '2500'], $p2 => ['4', '1000']]);

        $this->postJson('/api/purchase-orders/batch', $this->payload($pr, [
            $this->order($alfa, [$p1 => ['10', '2400']]),
            $this->order($beta, [$p2 => ['5', '900']]),
        ]))->assertUnprocessable()->assertJsonValidationErrors(['orders.1.items.0.qty_ordered']);

        $this->assertSame(0, DB::table('purchase_orders')->count());
        $this->assertSame('approved', DB::table('purchase_requisitions')->where('id', $pr)->value('status'));
    }

    public function test_rejects_supplier_not_linked_to_the_product_with_the_order_index(): void
    {
        [$p1, $p2] = [$this->product(), $this->product()];
        [$alfa, $beta] = [$this->supplier(), $this->supplier()];
        $pr = $this->pr($this->cashier->id, [$p1 => ['10', '2500'], $p2 => ['4', '1000']]);

        $payload = $this->payload($pr, [
            $this->order($alfa, [$p1 => ['10', '2400']]),
            ['supplier_id' => $beta, 'items' => [['product_id' => $p2, 'qty_ordered' => '4', 'unit_price' => '900']]],
        ]);

        $this->postJson('/api/purchase-orders/batch', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['orders.1.items.0.product_id']);
        $this->assertSame(0, DB::table('purchase_orders')->count());
    }

    public function test_rejects_the_same_supplier_twice_in_one_submit(): void
    {
        [$p1, $p2] = [$this->product(), $this->product()];
        $alfa = $this->supplier();
        $pr = $this->pr($this->cashier->id, [$p1 => ['10', '2500'], $p2 => ['4', '1000']]);

        $this->postJson('/api/purchase-orders/batch', $this->payload($pr, [
            $this->order($alfa, [$p1 => ['10', '2400']]),
            $this->order($alfa, [$p2 => ['4', '900']]),
        ]))->assertUnprocessable()->assertJsonValidationErrors(['orders.0.supplier_id', 'orders.1.supplier_id']);
    }

    public function test_pr_stays_open_when_the_submit_covers_only_part_of_it(): void
    {
        [$p1, $p2] = [$this->product(), $this->product()];
        $alfa = $this->supplier();
        $pr = $this->pr($this->cashier->id, [$p1 => ['10', '2500'], $p2 => ['4', '1000']]);

        $this->postJson('/api/purchase-orders/batch', $this->payload($pr, [
            $this->order($alfa, [$p1 => ['10', '2400']]),
        ]))->assertCreated()->assertJsonCount(1, 'data');

        $this->assertSame('approved', DB::table('purchase_requisitions')->where('id', $pr)->value('status'));
    }

    public function test_batch_requires_purchase_order_permission(): void
    {
        $p1 = $this->product();
        $alfa = $this->supplier();
        $pr = $this->pr($this->cashier->id, [$p1 => ['10', '2500']]);
        $payload = $this->payload($pr, [$this->order($alfa, [$p1 => ['10', '2400']])]);

        Sanctum::actingAs($this->cashier, ['*']);

        $this->postJson('/api/purchase-orders/batch', $payload)->assertForbidden();
        $this->assertSame(0, DB::table('purchase_orders')->count());
    }

    public function test_requisition_list_reports_how_many_suppliers_a_default_po_run_needs(): void
    {
        [$p1, $p2, $p3] = [$this->product(), $this->product(), $this->product()];
        [$alfa, $beta] = [$this->supplier(['name' => 'Alfa Supplier']), $this->supplier(['name' => 'Beta Supplier'])];
        $this->link($p1, $alfa);
        $this->link($p2, $beta);
        $this->link($p2, $alfa);
        $this->link($p3, $beta);

        $many = $this->pr($this->cashier->id, [$p1 => ['10', '2500'], $p2 => ['4', '1000'], $p3 => ['6', '500']]);
        $single = $this->pr($this->cashier->id, [$p1 => ['10', '2500'], $p2 => ['4', '1000']]);
        $submitted = $this->pr($this->cashier->id, [$p1 => ['10', '2500']], 'submitted');

        $rows = collect($this->getJson('/api/purchase-requisitions?per_page=100')->assertOk()->json('data'));

        $this->assertSame(2, $rows->firstWhere('id', $many)['po_supplier_count']);
        $this->assertSame(1, $rows->firstWhere('id', $single)['po_supplier_count']);
        $this->assertNull($rows->firstWhere('id', $submitted)['po_supplier_count']);

        $this->postJson('/api/purchase-orders/batch', $this->payload($many, [
            $this->order($alfa, [$p1 => ['10', '2400'], $p2 => ['4', '900']]),
        ]))->assertCreated();

        $rows = collect($this->getJson('/api/purchase-requisitions?per_page=100')->json('data'));
        $this->assertSame(1, $rows->firstWhere('id', $many)['po_supplier_count']);
    }
}
