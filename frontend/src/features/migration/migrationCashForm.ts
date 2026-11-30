import { normalizeDecimal } from '@/features/products/productForm';
import { centsToMoney, moneyToCents } from '@/lib/money';

const MONEY_RE = /^\d{1,12}(?:\.\d{1,2})?$/;
const MAX_CENTS = 999_999_999_999_00n;

export interface MigrationCashValues {
  amount: string;
  note: string;
}

export interface MigrationCashErrors {
  amount?: string;
  note?: string;
}

export function validateMigrationCash(values: MigrationCashValues): MigrationCashErrors {
  const errors: MigrationCashErrors = {};
  const amount = normalizeDecimal(values.amount);
  const cents = moneyToCents(amount);

  if (!amount) errors.amount = 'Saldo awal Kas Besar wajib diisi.';
  else if (!MONEY_RE.test(amount) || cents === null) errors.amount = 'Nominal tidak valid (maks. 2 desimal).';
  else if (cents > MAX_CENTS) errors.amount = 'Nominal maksimal Rp999.999.999.999,00.';

  if (values.note.trim().length > 255) errors.note = 'Catatan maksimal 255 karakter.';
  return errors;
}

export function buildMigrationCashInput(values: MigrationCashValues): { amount: string; note: string | null } | null {
  if (Object.keys(validateMigrationCash(values)).length > 0) return null;

  const cents = moneyToCents(normalizeDecimal(values.amount));
  if (cents === null) return null;

  const note = values.note.trim();
  return { amount: centsToMoney(cents), note: note || null };
}
