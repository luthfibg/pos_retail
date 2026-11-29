import type { PurchaseOrderBatchInput, PurchaseOrderRequisitionItem } from '@/lib/api/types';

export type OrderLine = { selected: boolean; qty: string; price: string; supplierId: string };

/**
 * Supplier awal sebuah produk: yang pertama dari daftar backend (urut nama, lalu id).
 * Backend memakai aturan yang sama untuk menghitung `po_supplier_count` (label tombol di daftar Permintaan).
 */
export function defaultSupplierId(item: Pick<PurchaseOrderRequisitionItem, 'suppliers'>): string {
  const first = item.suppliers[0];
  return first ? String(first.id) : '';
}

/** Mengelompokkan baris terpilih menjadi satu PO per supplier; urutan PO mengikuti kemunculan pertama supplier. */
export function groupLinesBySupplier(
  items: ReadonlyArray<Pick<PurchaseOrderRequisitionItem, 'product_id'>>,
  lines: Record<number, OrderLine | undefined>,
): PurchaseOrderBatchInput['orders'] {
  const orders = new Map<number, PurchaseOrderBatchInput['orders'][number]>();
  for (const item of items) {
    const line = lines[item.product_id];
    if (!line?.selected || line.supplierId === '') continue;
    const supplierId = Number(line.supplierId);
    let order = orders.get(supplierId);
    if (!order) {
      order = { supplier_id: supplierId, items: [] };
      orders.set(supplierId, order);
    }
    order.items.push({ product_id: item.product_id, qty_ordered: line.qty, unit_price: line.price });
  }
  return [...orders.values()];
}
