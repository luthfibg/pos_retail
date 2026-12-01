import type { ProductDiscount } from '@/lib/api/types';

/** "10.00" -> "10%" ; "12.50" -> "12,5%" ; "7.25" -> "7,25%" (format id-ID, tanpa nol di belakang koma). */
export function formatDiscountPercent(percent: string): string {
  const n = Number(percent);
  if (!Number.isFinite(n)) return '';
  const text = n.toFixed(2).replace(/\.?0+$/, '').replace('.', ',');
  return `${text}%`;
}

/** Label singkat di tabel, mis. "Diskon 10%". */
export function discountLabel(discount: Pick<ProductDiscount, 'percent'>): string {
  return `Diskon ${formatDiscountPercent(discount.percent)}`;
}
