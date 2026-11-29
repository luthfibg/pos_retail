import { describe, expect, it } from 'vitest';
import { defaultSupplierId, groupLinesBySupplier, type OrderLine } from './purchaseOrderBatch';

const line = (supplierId: string, over: Partial<OrderLine> = {}): OrderLine => ({
  selected: true, qty: '2', price: '1500', supplierId, ...over,
});

describe('purchaseOrderBatch', () => {
  it('memilih supplier pertama dari daftar sebagai default, kosong bila tidak ada', () => {
    const supplier = (id: number) => ({ id, code: `S${id}`, name: `Supplier ${id}` });
    expect(defaultSupplierId({ suppliers: [supplier(7), supplier(3)] })).toBe('7');
    expect(defaultSupplierId({ suppliers: [] })).toBe('');
  });

  it('mengelompokkan baris terpilih menjadi satu PO per supplier', () => {
    const items = [{ product_id: 1 }, { product_id: 2 }, { product_id: 3 }, { product_id: 4 }];
    const orders = groupLinesBySupplier(items, {
      1: line('10'),
      2: line('20', { qty: '5', price: '900' }),
      3: line('10', { qty: '1' }),
      4: line('30'),
    });

    expect(orders.map((order) => order.supplier_id)).toEqual([10, 20, 30]);
    expect(orders[0]?.items).toEqual([
      { product_id: 1, qty_ordered: '2', unit_price: '1500' },
      { product_id: 3, qty_ordered: '1', unit_price: '1500' },
    ]);
    expect(orders[1]?.items).toEqual([{ product_id: 2, qty_ordered: '5', unit_price: '900' }]);
  });

  it('melewati baris yang tidak dipilih, tanpa supplier, atau belum diatur', () => {
    const items = [{ product_id: 1 }, { product_id: 2 }, { product_id: 3 }];
    const orders = groupLinesBySupplier(items, {
      1: line('10', { selected: false }),
      2: line(''),
    });
    expect(orders).toEqual([]);
  });
});
