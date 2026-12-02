import { describe, expect, it } from 'vitest';
import {
  migrationProductDraftCsvHeader,
  parseMigrationProductDraftCsv,
  parseMigrationReceivableCsv,
  parseMigrationStockCsv,
} from './parseCsv';

describe('parseMigrationProductDraftCsv', () => {
  const header = migrationProductDraftCsvHeader;
  const productLine = (qty: string, expiry: string, stockCost = '1000.0000') =>
    `SKU-1;BAR-1;Produk Satu;pcs;true;2500.00;900.0000;2;1;5;Kategori A;SUP-1|SUP-2;${qty};${stockCost};${expiry}`;

  it('parses all product fields and groups repeated rows into stock lots', () => {
    const result = parseMigrationProductDraftCsv(`\uFEFF${header}\r\n${productLine('2', '2099-01-31')}\r\n${productLine('3', '2099-02-28', '')}`);

    expect(result.errors).toEqual([]);
    expect(result.products).toEqual([{
      line: 2,
      sku: 'SKU-1',
      barcode: 'BAR-1',
      name: 'Produk Satu',
      unit_name: 'pcs',
      track_expiry: true,
      sell_price: '2500.00',
      unit_cost: '900.0000',
      min_stock: '2',
      critical_stock: '1',
      restock_quantity: '5',
      category_name: 'Kategori A',
      supplier_codes: ['SUP-1', 'SUP-2'],
      stock_lines: [
        { line: 2, qty: '2', unit_cost: '1000.0000', expiry_date: '2099-01-31' },
        { line: 3, qty: '3', unit_cost: null, expiry_date: '2099-02-28' },
      ],
    }]);
  });

  it('allows optional codes and catalog references when not provided', () => {
    const row = ';;Produk Baru;pcs;false;2500;;0;0;0;;;1;;';
    const result = parseMigrationProductDraftCsv(`${header}\n${row}`);

    expect(result.errors).toEqual([]);
    expect(result.products[0]).toMatchObject({
      sku: null,
      barcode: null,
      unit_cost: null,
      category_name: null,
      supplier_codes: [],
      track_expiry: false,
      stock_lines: [{ qty: '1', expiry_date: null }],
    });
  });

  it('rejects inconsistent product fields across lots and duplicate expiry dates', () => {
    const inconsistent = productLine('1', '2099-01-31').replace('2500.00', '2600.00');
    const result = parseMigrationProductDraftCsv(`${header}\n${productLine('2', '2099-01-31')}\n${inconsistent}\n${productLine('1', '2099-01-31')}`);

    expect(result.errors).toEqual(expect.arrayContaining([
      { line: 3, field: 'product', message: 'Data produk harus sama pada semua baris lot dengan SKU atau barcode yang sama.' },
      { line: 4, field: 'expiry_date', message: 'Tanggal kedaluwarsa tidak boleh duplikat untuk produk yang sama.' },
    ]));
  });

  it('requires the complete template header', () => {
    expect(parseMigrationProductDraftCsv('sku;qty').errors[0]?.field).toBe('header');
  });
});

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

  describe('parseMigrationReceivableCsv', () => {
    const header = 'customer_no;ktp_no;name;phone;address;domicile;company_name;position;department;employment_type;employment_start_date;hrd_name;hrd_phone;supervisor_name;supervisor_phone;amount';
    const row = (number: string, ktp: string, amount: string) =>
      `${number};${ktp};Nama Debitur;08123456789;Alamat KTP;Alamat tinggal;Perusahaan;Staf;Produksi;permanent;2020-01-15;Nama HRD;08123456780;Nama Atasan;08123456781;${amount}`;

    it('removes BOM and parses debtor balances separated by semicolons', () => {
      const result = parseMigrationReceivableCsv(`\uFEFF${header}\r\n${row('NIK-1', '1234567890123456', '12500.50')}`);
      expect(result).toEqual({
        rows: [{
          line: 2,
          customer_no: 'NIK-1',
          ktp_no: '1234567890123456',
          name: 'Nama Debitur',
          phone: '08123456789',
          address: 'Alamat KTP',
          domicile: 'Alamat tinggal',
          company_name: 'Perusahaan',
          position: 'Staf',
          department: 'Produksi',
          employment_type: 'permanent',
          employment_start_date: '2020-01-15',
          hrd_name: 'Nama HRD',
          hrd_phone: '08123456780',
          supervisor_name: 'Nama Atasan',
          supervisor_phone: '08123456781',
          amount: '12500.50',
        }],
        errors: [],
      });
    });

    it('rejects duplicate debtors and decimal commas with source lines', () => {
      const result = parseMigrationReceivableCsv(`${header}\n${row('NIK-1', '1234567890123456', '12,25')}\n${row('NIK-1', '1234567890123457', '12.25')}`);
      expect(result.rows).toEqual([]);
      expect(result.errors).toEqual(expect.arrayContaining([
        { line: 2, field: 'amount', message: 'Nominal harus lebih dari 0, maksimal dua desimal, gunakan titik desimal.' },
        { line: 3, field: 'customer_no', message: 'Nomor debitur duplikat dalam berkas.' },
      ]));
    });
  });

  it('reports invalid headers and unclosed quotes', () => {
    expect(parseMigrationStockCsv('sku,barcode,qty\nA,,1').errors[0]?.message)
      .toBe('Gunakan tepat satu kolom sku atau barcode.');
    expect(parseMigrationStockCsv('sku,qty\n"A,1').errors[0]?.message)
      .toBe('Tanda kutip CSV belum ditutup.');
  });
});
