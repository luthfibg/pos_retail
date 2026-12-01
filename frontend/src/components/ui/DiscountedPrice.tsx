import type { Decimal, ProductDiscount } from '@/lib/api/types';
import { discountLabel } from '@/features/inventory/productDiscount';
import { formatDateTime, formatRupiah } from '@/lib/format';

/**
 * Harga jual satu unit. Bila ada diskon berlaku: label persen, harga asli dicoret, dan harga akhir.
 * Tanpa diskon hanya harga jual. Rata kanan (untuk sel tabel).
 */
export function DiscountedPrice({ price, discount }: { price: Decimal | null; discount?: ProductDiscount | null }) {
  if (!discount || price === null) return <>{formatRupiah(price)}</>;

  const hint = `${discount.name}${discount.target_type === 'category' ? ' (diskon kategori)' : ''} · ${discount.ends_at ? `sampai ${formatDateTime(discount.ends_at)}` : 'tanpa batas waktu'}`;

  return (
    <span className="flex flex-col items-end gap-0.5" title={hint}>
      <span className="inline-flex items-center rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-medium text-emerald-800 ring-1 ring-inset ring-emerald-200">
        {discountLabel(discount)}
      </span>
      <span className="text-xs text-slate-400 line-through" aria-label={`Harga asli ${formatRupiah(price)}`}>{formatRupiah(price)}</span>
      <span className="font-semibold text-slate-900" aria-label={`Harga diskon ${formatRupiah(discount.final_price)}`}>{formatRupiah(discount.final_price)}</span>
    </span>
  );
}
