import type { MigrationProductDraft } from '@/lib/api/types';

/** Hasil pemeriksaan digit pengecek GS1. Kode non-numerik/panjang lain (mis. barcode internal alfanumerik) = not_gtin. */
export type BarcodeCheck = 'valid' | 'bad_check_digit' | 'not_gtin';

const GTIN_LENGTHS = [8, 12, 13, 14];

export function checkBarcodeDigit(barcode: string): BarcodeCheck {
  if (!/^\d+$/.test(barcode) || !GTIN_LENGTHS.includes(barcode.length)) return 'not_gtin';

  const digits = barcode.split('').map(Number);
  const checkDigit = digits.pop() as number;
  let sum = 0;
  digits.reverse().forEach((digit, index) => {
    sum += digit * (index % 2 === 0 ? 3 : 1);
  });

  return (10 - (sum % 10)) % 10 === checkDigit ? 'valid' : 'bad_check_digit';
}

/**
 * Kunci pembanding barcode: huruf kecil, dan GTIN numerik (8/12/13/14 digit) disamakan ke 14 digit
 * sehingga UPC-A 12 digit, EAN-13, dan GTIN-14 dari scan GS1 dengan nol di depan dianggap barcode yang sama.
 */
export function barcodeKey(barcode: string): string {
  const value = barcode.trim().toLowerCase();
  return /^\d+$/.test(value) && GTIN_LENGTHS.includes(value.length) ? value.padStart(14, '0') : value;
}

export function findDraftByBarcode(
  drafts: MigrationProductDraft[],
  barcode: string,
): MigrationProductDraft | undefined {
  const key = barcodeKey(barcode);
  if (key === '') return undefined;

  return drafts.find((draft) => draft.barcode !== null && barcodeKey(draft.barcode) === key);
}

export type DraftIssue = 'no_barcode' | 'no_cost' | 'no_category';

export const DRAFT_ISSUE_LABEL: Record<DraftIssue, string> = {
  no_barcode: 'Belum ada barcode',
  no_cost: 'HPP kosong',
  no_category: 'Tanpa kategori',
};

const hasPositiveAmount = (value: string | null): boolean => value !== null && /[1-9]/.test(value);

/** Kekurangan data sebuah draft produk. Daftar kosong berarti draft sudah lengkap. */
export function draftIssues(draft: MigrationProductDraft): DraftIssue[] {
  const issues: DraftIssue[] = [];
  if (draft.barcode === null || draft.barcode.trim() === '') issues.push('no_barcode');
  if (!hasPositiveAmount(draft.unit_cost) && !draft.stock_lines.some((line) => hasPositiveAmount(line.unit_cost))) {
    issues.push('no_cost');
  }
  if (draft.category_id === null && draft.draft_category_id === null) issues.push('no_category');

  return issues;
}

export type DraftFilter = 'all' | DraftIssue | 'complete';

export const DRAFT_FILTERS: Array<{ key: DraftFilter; label: string }> = [
  { key: 'all', label: 'Semua' },
  { key: 'no_barcode', label: DRAFT_ISSUE_LABEL.no_barcode },
  { key: 'no_cost', label: DRAFT_ISSUE_LABEL.no_cost },
  { key: 'no_category', label: DRAFT_ISSUE_LABEL.no_category },
  { key: 'complete', label: 'Lengkap' },
];

export function filterDrafts(drafts: MigrationProductDraft[], filter: DraftFilter): MigrationProductDraft[] {
  if (filter === 'all') return drafts;
  if (filter === 'complete') return drafts.filter((draft) => draftIssues(draft).length === 0);

  return drafts.filter((draft) => draftIssues(draft).includes(filter));
}

export function countDrafts(drafts: MigrationProductDraft[]): Record<DraftFilter, number> {
  const counts: Record<DraftFilter, number> = {
    all: drafts.length,
    no_barcode: 0,
    no_cost: 0,
    no_category: 0,
    complete: 0,
  };
  for (const draft of drafts) {
    const issues = draftIssues(draft);
    if (issues.length === 0) counts.complete += 1;
    for (const issue of issues) counts[issue] += 1;
  }

  return counts;
}

export type ScanOutcome = 'baru' | 'dilampirkan' | 'duplikat' | 'master' | 'periksa' | 'gagal';

export interface ScanLogEntry {
  id: number;
  barcode: string;
  outcome: ScanOutcome;
  detail: string;
}

export const SCAN_OUTCOME_LABEL: Record<ScanOutcome, string> = {
  baru: 'Baru',
  dilampirkan: 'Dilampirkan',
  duplikat: 'Sudah ada di draft',
  master: 'Sudah ada di master',
  periksa: 'Periksa',
  gagal: 'Gagal',
};

/** Menambah entri terbaru di depan dan membatasi riwayat agar tabel sesi tetap ringkas. */
export function pushScanLog(log: ScanLogEntry[], entry: ScanLogEntry, limit = 8): ScanLogEntry[] {
  return [entry, ...log].slice(0, limit);
}
