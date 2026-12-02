import { describe, expect, it } from 'vitest';
import {
  migrationProductDraftCsvHeader,
  parseMigrationCatalogCategoryCsv,
  parseMigrationCatalogSupplierCsv,
  parseMigrationProductDraftCsv,
  parseMigrationReceivableCsv,
} from './parseCsv';

describe('migration catalog CSV parsers', () => {
  it('parses supplier fields, optional blanks, and quoted delimiters', () => {
    const result = parseMigrationCatalogSupplierCsv(
      '\uFEFFcode;name;contact_name;phone;address\r\nSUP-1;"Supplier; Satu";Kontak;08123456789;Alamat\r\nSUP-2;Supplier Dua;;;',
    );

    expect(result.errors).toEqual([]);
    expect(result.suppliers).toEqual([
      {
        line: 2,
        code: 'SUP-1',
        name: 'Supplier; Satu',
        contact_name: 'Kontak',
        phone: '08123456789',
        address: 'Alamat',
      },
      {
        line: 3,
        code: 'SUP-2',
        name: 'Supplier Dua',
        contact_name: null,
        phone: null,
        address: null,
      },
    ]);
  });

  it('rejects duplicate supplier codes and category names within the file', () => {
    const suppliers = parseMigrationCatalogSupplierCsv(
      'code;name;contact_name;phone;address\nSUP-1;Supplier Satu;;;\nsup-1;Supplier Duplikat;;;',
    );
    const categories = parseMigrationCatalogCategoryCsv('name\nMakanan\nmakanan');

    expect(suppliers.errors).toContainEqual({
      line: 3,
      field: 'code',
      message: 'Kode supplier duplikat dalam berkas.',
    });
    expect(categories.errors).toContainEqual({
      line: 3,
      field: 'name',
      message: 'Nama kategori duplikat dalam berkas.',
    });
  });

  it('requires the complete template columns for each catalog CSV', () => {
    expect(parseMigrationCatalogSupplierCsv('code;name').errors[0]?.field).toBe('header');
    expect(parseMigrationCatalogCategoryCsv('category').errors[0]?.field).toBe('header');
  });
});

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

  it('normalizes slash and hyphen dates with two-digit years to ISO dates', () => {
    const result = parseMigrationProductDraftCsv(
      `${header}\n${productLine('2', '31/12/27')}\n${productLine('3', '30-01-28')}`,
    );

    expect(result.errors).toEqual([]);
    expect(result.products[0]?.stock_lines.map((line) => line.expiry_date)).toEqual([
      '2027-12-31',
      '2028-01-30',
    ]);
  });

  it('normalizes the four-digit day-first dates used by spreadsheet exports', () => {
    const result = parseMigrationProductDraftCsv(
      `${header}\n${productLine('2', '31/05/2027')}\n${productLine('3', '15-03-2027')}`,
    );

    expect(result.errors).toEqual([]);
    expect(result.products[0]?.stock_lines.map((line) => line.expiry_date)).toEqual([
      '2027-05-31',
      '2027-03-15',
    ]);
  });

  it('rejects invalid calendar dates in the supported day-first formats', () => {
    const result = parseMigrationProductDraftCsv(`${header}\n${productLine('1', '31/02/27')}`);

    expect(result.errors).toContainEqual({
      line: 2,
      field: 'expiry_date',
      message: 'Tanggal harus memakai format YYYY-MM-DD, DD/MM/YY, DD-MM-YY, DD/MM/YYYY, atau DD-MM-YYYY.',
    });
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

describe('parseMigrationReceivableCsv', () => {
  const header = 'customer_no;ktp_no;name;phone;address;domicile;company_name;position;department;employment_type;employment_start_date;hrd_name;hrd_phone;supervisor_name;supervisor_phone;amount;credit_limit';
  const row = (
    number: string,
    ktp: string,
    amount: string,
    employmentType = 'permanent',
    employmentStartDate = '2020-01-15',
    creditLimit = '0',
  ) =>
    `${number};${ktp};Nama Debitur;08123456789;Alamat KTP;Alamat tinggal;Perusahaan;Staf;Produksi;${employmentType};${employmentStartDate};Nama HRD;08123456780;Nama Atasan;08123456781;${amount};${creditLimit}`;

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
        credit_limit: '0',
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

  it('accepts a zero credit limit and rejects an invalid or missing limit', () => {
    const accepted = parseMigrationReceivableCsv(`${header}\n${row('NIK-1', '1234567890123456', '100', 'permanen', '2020-01-15', '0')}`);
    const rejected = parseMigrationReceivableCsv(`${header}\n${row('NIK-2', '1234567890123457', '100', 'permanen', '2020-01-15', '-1')}\n${row('NIK-3', '1234567890123458', '100', 'permanen', '2020-01-15', '')}`);

    expect(accepted.errors).toEqual([]);
    expect(accepted.rows[0]?.credit_limit).toBe('0');
    expect(rejected.errors.filter((error) => error.field === 'credit_limit')).toHaveLength(2);
  });

  it('normalizes Indonesian employment statuses and day-first employment dates', () => {
    const result = parseMigrationReceivableCsv([
      header,
      row('NIK-1', '1234567890123456', '100', 'permanen', '15/01/20'),
      row('NIK-2', '1234567890123457', '200', 'kontrak', '16-02-21'),
      row('NIK-3', '1234567890123458', '300', 'permanen', '17/03/2022'),
      row('NIK-4', '1234567890123459', '400', 'kontrak', '18-04-2023'),
    ].join('\n'));

    expect(result.errors).toEqual([]);
    expect(result.rows.map(({ employment_type, employment_start_date }) => ({
      employment_type,
      employment_start_date,
    }))).toEqual([
      { employment_type: 'permanent', employment_start_date: '2020-01-15' },
      { employment_type: 'contract', employment_start_date: '2021-02-16' },
      { employment_type: 'permanent', employment_start_date: '2022-03-17' },
      { employment_type: 'contract', employment_start_date: '2023-04-18' },
    ]);
  });

  it('rejects invalid employment dates and reports Indonesian status values', () => {
    const result = parseMigrationReceivableCsv(
      `${header}\n${row('NIK-1', '1234567890123456', '100', 'tetap', '31/02/20')}`,
    );

    expect(result.errors).toEqual(expect.arrayContaining([
      { line: 2, field: 'employment_type', message: 'Isi permanen atau kontrak.' },
      {
        line: 2,
        field: 'employment_start_date',
        message: 'Tanggal harus memakai format YYYY-MM-DD, DD/MM/YY, DD-MM-YY, DD/MM/YYYY, atau DD-MM-YYYY.',
      },
    ]));
  });
});
