import { describe, expect, it } from 'vitest';
import type { MigrationStockImportRow } from '@/lib/api/types';
import {
  buildMigrationStockInput, mapMigrationImportErrors, validateMigrationStockDraft,
  type MigrationStockDraft,
} from './migrationStockForm';

const draft = (values: Partial<MigrationStockDraft> = {}): MigrationStockDraft => ({
  productId: 12,
  qty: '2,5',
  unitCost: '1000,1234',
  expiryDate: '',
  trackExpiry: false,
  ...values,
});

describe('migration stock draft', () => {
  it('normalizes qty and unit cost without exposing batch codes', () => {
    expect(buildMigrationStockInput(draft())).toEqual({
      product_id: 12,
      qty: '2.5',
      unit_cost: '1000.1234',
    });
  });

  it('requires expiry only for tracked products and rejects invalid quantities', () => {
    expect(validateMigrationStockDraft(draft({ trackExpiry: true })).expiry_date).toBeTruthy();
    expect(validateMigrationStockDraft(draft({ trackExpiry: true, expiryDate: '2027-01-30' })).expiry_date).toBeUndefined();
    expect(validateMigrationStockDraft(draft({ qty: '0' })).qty).toBeTruthy();
    expect(validateMigrationStockDraft(draft({ qty: '1.2345' })).qty).toBeTruthy();
  });

  it('maps import validation keys to original CSV line numbers', () => {
    const rows: MigrationStockImportRow[] = [
      { line: 4, sku: 'A', qty: '1' },
      { line: 8, sku: 'B', qty: '2' },
    ];
    expect(mapMigrationImportErrors({ 'rows.1.sku': ['Produk tidak ditemukan.'] }, rows)).toEqual([
      { line: 8, field: 'sku', message: 'Produk tidak ditemukan.' },
    ]);
  });
});
