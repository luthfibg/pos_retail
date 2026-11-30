import type { MigrationStockImportRow, MigrationStockLineInput } from '@/lib/api/types';
import { normalizeDecimal } from '@/features/products/productForm';

const QTY_RE = /^\d{1,9}(?:\.\d{1,3})?$/;
const COST_RE = /^\d{1,12}(?:\.\d{1,4})?$/;
const DATE_RE = /^\d{4}-\d{2}-\d{2}$/;

export interface MigrationStockDraft {
  productId: number | null;
  qty: string;
  unitCost: string;
  expiryDate: string;
  trackExpiry: boolean;
}

export type MigrationStockDraftErrors = Partial<Record<'product' | 'qty' | 'unit_cost' | 'expiry_date', string>>;

export interface MigrationImportError {
  line: number;
  field: string;
  message: string;
}

export function validateMigrationStockDraft(values: MigrationStockDraft): MigrationStockDraftErrors {
  const errors: MigrationStockDraftErrors = {};
  const qty = normalizeDecimal(values.qty);
  const cost = normalizeDecimal(values.unitCost);

  if (!values.productId) errors.product = 'Pilih produk.';
  if (!QTY_RE.test(qty) || !/[1-9]/.test(qty)) errors.qty = 'Qty harus lebih dari 0 (maks. 3 desimal).';
  if (cost && !COST_RE.test(cost)) errors.unit_cost = 'HPP tidak valid (maks. 4 desimal).';
  if (values.trackExpiry && !values.expiryDate) errors.expiry_date = 'Tanggal kedaluwarsa wajib diisi.';
  if (values.expiryDate && !DATE_RE.test(values.expiryDate)) errors.expiry_date = 'Tanggal tidak valid.';
  if (!values.trackExpiry && values.expiryDate) errors.expiry_date = 'Produk ini tidak melacak tanggal kedaluwarsa.';

  return errors;
}

export function buildMigrationStockInput(values: MigrationStockDraft): MigrationStockLineInput | null {
  if (Object.keys(validateMigrationStockDraft(values)).length > 0 || !values.productId) return null;

  const qty = normalizeDecimal(values.qty);
  const unitCost = normalizeDecimal(values.unitCost);

  return {
    product_id: values.productId,
    qty,
    ...(unitCost ? { unit_cost: unitCost } : {}),
    ...(values.expiryDate ? { expiry_date: values.expiryDate } : {}),
  };
}

export function mapMigrationImportErrors(
  errors: Record<string, string[]> | undefined,
  rows: MigrationStockImportRow[],
): MigrationImportError[] {
  return Object.entries(errors ?? {}).flatMap(([key, messages]) => {
    const match = /^rows\.(\d+)\.(\w+)$/.exec(key);
    if (!match || !match[2]) return [];
    const line = rows[Number(match[1])]?.line;
    if (line === undefined) return [];

    return [{ line, field: match[2], message: messages[0] ?? 'Nilai tidak valid.' }];
  });
}
