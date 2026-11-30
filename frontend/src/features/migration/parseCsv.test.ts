import { describe, expect, it } from 'vitest';
import { parseMigrationStockCsv } from './parseCsv';

describe('parseMigrationStockCsv', () => {
  it('removes BOM, detects semicolon, and preserves quoted values and source line numbers', () => {
    const result = parseMigrationStockCsv('\uFEFFsku;qty;unit_cost;expiry_date\r\n"SKU;A";2;1250.5000;2027-01-31');
    expect(result.errors).toEqual([]);
    expect(result.rows).toEqual([{
      line: 2,
      sku: 'SKU;A',
      qty: '2',
      unit_cost: '1250.5000',
      expiry_date: '2027-01-31',
    }]);
  });

  it('handles quoted commas and escaped quotes using a comma delimiter', () => {
    const result = parseMigrationStockCsv('barcode,qty,unit_cost\r\n"SKU, ""A""",1,0');
    expect(result.errors).toEqual([]);
    expect(result.rows[0]).toMatchObject({ line: 2, barcode: 'SKU, "A"', qty: '1', unit_cost: '0' });
  });

  it('rejects decimal commas and reports the CSV line', () => {
    const result = parseMigrationStockCsv('sku;qty\r\nA;1,5');
    expect(result.rows).toEqual([]);
    expect(result.errors).toContainEqual({
      line: 2,
      field: 'qty',
      message: 'Qty harus lebih dari 0, maksimal 3 desimal, gunakan titik desimal.',
    });
  });

  it('reports invalid headers and unclosed quotes', () => {
    expect(parseMigrationStockCsv('sku,barcode,qty\nA,,1').errors[0]?.message)
      .toBe('Gunakan tepat satu kolom sku atau barcode.');
    expect(parseMigrationStockCsv('sku,qty\n"A,1').errors[0]?.message)
      .toBe('Tanda kutip CSV belum ditutup.');
  });
});
