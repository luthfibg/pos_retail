import { describe, expect, it } from 'vitest';
import type { MigrationProductDraft } from '@/lib/api/types';
import {
  barcodeKey,
  checkBarcodeDigit,
  countDrafts,
  draftIssues,
  filterDrafts,
  findDraftByBarcode,
  pushScanLog,
  type ScanLogEntry,
} from './scanSession';

function draft(overrides: Partial<MigrationProductDraft> = {}): MigrationProductDraft {
  return {
    id: 1,
    product_id: null,
    sku: null,
    barcode: '4006381333931',
    name: 'Produk uji',
    category_id: 3,
    draft_category_id: null,
    unit_name: 'pcs',
    track_expiry: false,
    sell_price: '5000.00',
    unit_cost: '3000.0000',
    min_stock: '0',
    critical_stock: '0',
    restock_quantity: '0',
    suppliers: [],
    stock_lines: [{ qty: '10.000', unit_cost: null, expiry_date: null }],
    ...overrides,
  };
}

describe('checkBarcodeDigit', () => {
  it('accepts valid EAN-13, UPC-A, EAN-8, and GTIN-14', () => {
    expect(checkBarcodeDigit('4006381333931')).toBe('valid');
    expect(checkBarcodeDigit('036000291452')).toBe('valid');
    expect(checkBarcodeDigit('96385074')).toBe('valid');
    expect(checkBarcodeDigit('04006381333931')).toBe('valid');
  });

  it('flags a wrong check digit', () => {
    expect(checkBarcodeDigit('4006381333932')).toBe('bad_check_digit');
  });

  it('does not judge non-GTIN codes such as internal alphanumeric barcodes', () => {
    expect(checkBarcodeDigit('ABC-123')).toBe('not_gtin');
    expect(checkBarcodeDigit('12345')).toBe('not_gtin');
  });
});

describe('barcodeKey and findDraftByBarcode', () => {
  it('treats UPC-A, EAN-13, and GTIN-14 with leading zeros as the same barcode', () => {
    expect(barcodeKey('036000291452')).toBe(barcodeKey('0036000291452'));
    expect(barcodeKey('4006381333931')).toBe(barcodeKey('04006381333931'));
  });

  it('compares alphanumeric codes case-insensitively and keeps different lengths apart', () => {
    expect(barcodeKey(' Abc-1 ')).toBe('abc-1');
    expect(barcodeKey('12345')).not.toBe(barcodeKey('012345'));
  });

  it('finds an existing draft by an equivalent barcode only', () => {
    const drafts = [draft({ id: 1, barcode: '4006381333931' }), draft({ id: 2, barcode: null })];
    expect(findDraftByBarcode(drafts, '04006381333931')?.id).toBe(1);
    expect(findDraftByBarcode(drafts, '8991234567890')).toBeUndefined();
    expect(findDraftByBarcode(drafts, '')).toBeUndefined();
  });
});

describe('draftIssues, filterDrafts, countDrafts', () => {
  it('reports a complete draft as having no issues', () => {
    expect(draftIssues(draft())).toEqual([]);
  });

  it('reports missing barcode, cost, and category', () => {
    const incomplete = draft({
      barcode: null,
      unit_cost: '0.0000',
      category_id: null,
      stock_lines: [{ qty: '1.000', unit_cost: '0', expiry_date: null }],
    });
    expect(draftIssues(incomplete)).toEqual(['no_barcode', 'no_cost', 'no_category']);
  });

  it('accepts a lot cost when the product cost is zero', () => {
    const lotCost = draft({ unit_cost: '0', stock_lines: [{ qty: '1.000', unit_cost: '2500.0000', expiry_date: null }] });
    expect(draftIssues(lotCost)).toEqual([]);
  });

  it('counts a draft category as a category', () => {
    expect(draftIssues(draft({ category_id: null, draft_category_id: 9 }))).toEqual([]);
  });

  it('filters and counts per issue', () => {
    const drafts = [
      draft({ id: 1 }),
      draft({ id: 2, barcode: null }),
      draft({ id: 3, barcode: null, category_id: null }),
    ];
    expect(filterDrafts(drafts, 'all')).toHaveLength(3);
    expect(filterDrafts(drafts, 'no_barcode').map((item) => item.id)).toEqual([2, 3]);
    expect(filterDrafts(drafts, 'no_category').map((item) => item.id)).toEqual([3]);
    expect(filterDrafts(drafts, 'complete').map((item) => item.id)).toEqual([1]);
    expect(countDrafts(drafts)).toEqual({ all: 3, no_barcode: 2, no_cost: 0, no_category: 1, complete: 1 });
  });
});

describe('pushScanLog', () => {
  it('puts the newest entry first and caps the history', () => {
    let log: ScanLogEntry[] = [];
    for (let id = 1; id <= 10; id += 1) {
      log = pushScanLog(log, { id, barcode: String(id), outcome: 'baru', detail: '' }, 8);
    }
    expect(log).toHaveLength(8);
    expect(log[0]?.id).toBe(10);
    expect(log[7]?.id).toBe(3);
  });
});
