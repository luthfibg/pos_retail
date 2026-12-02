import type {
  CustomerInput, MigrationProductDraftCsvProduct, MigrationReceivableImportRow,
} from '@/lib/api/types';

export interface CsvParseError {
  line: number;
  field: string;
  message: string;
}

export interface ParsedMigrationProductDraftCsv {
  products: MigrationProductDraftCsvProduct[];
  errors: CsvParseError[];
}

export interface MigrationCatalogSupplierCsvRow {
  line: number;
  code: string;
  name: string;
  contact_name: string | null;
  phone: string | null;
  address: string | null;
}

export interface MigrationCatalogCategoryCsvRow {
  line: number;
  name: string;
}

export interface ParsedMigrationCatalogSupplierCsv {
  suppliers: MigrationCatalogSupplierCsvRow[];
  errors: CsvParseError[];
}

export interface ParsedMigrationCatalogCategoryCsv {
  categories: MigrationCatalogCategoryCsvRow[];
  errors: CsvParseError[];
}

export const migrationProductDraftCsvHeaders = [
  'sku', 'barcode', 'name', 'unit_name', 'track_expiry', 'sell_price', 'product_unit_cost',
  'min_stock', 'critical_stock', 'restock_quantity', 'category_name', 'supplier_codes',
  'qty', 'stock_unit_cost', 'expiry_date',
] as const;
export const migrationProductDraftCsvHeader = migrationProductDraftCsvHeaders.join(';');

export interface ParsedMigrationReceivableCsv {
  rows: MigrationReceivableImportRow[];
  errors: CsvParseError[];
}

interface CsvRecord {
  line: number;
  cells: string[];
}

function chooseDelimiter(text: string): ',' | ';' {
  let quoted = false;
  let commas = 0;
  let semicolons = 0;

  for (let index = 0; index < text.length; index += 1) {
    const character = text[index];
    if (character === '"') {
      if (quoted && text[index + 1] === '"') {
        index += 1;
      } else {
        quoted = !quoted;
      }
    } else if (!quoted && (character === '\n' || character === '\r')) {
      break;
    } else if (!quoted && character === ',') {
      commas += 1;
    } else if (!quoted && character === ';') {
      semicolons += 1;
    }
  }

  return semicolons > commas ? ';' : ',';
}

function parseRecords(text: string, delimiter: ',' | ';'): { records: CsvRecord[]; error?: CsvParseError } {
  const records: CsvRecord[] = [];
  let cells: string[] = [];
  let cell = '';
  let quoted = false;
  let line = 1;
  let recordLine = 1;

  function finishRecord() {
    cells.push(cell);
    if (cells.some((value) => value.trim() !== '')) records.push({ line: recordLine, cells });
    cells = [];
    cell = '';
  }

  for (let index = 0; index < text.length; index += 1) {
    const character = text[index];

    if (quoted) {
      if (character === '"' && text[index + 1] === '"') {
        cell += '"';
        index += 1;
      } else if (character === '"') {
        quoted = false;
      } else if (character === '\r' || character === '\n') {
        if (character === '\r' && text[index + 1] === '\n') index += 1;
        cell += '\n';
        line += 1;
      } else {
        cell += character;
      }
      continue;
    }

    if (character === '"' && cell.length === 0) {
      quoted = true;
    } else if (character === delimiter) {
      cells.push(cell);
      cell = '';
    } else if (character === '\r' || character === '\n') {
      if (character === '\r' && text[index + 1] === '\n') index += 1;
      finishRecord();
      line += 1;
      recordLine = line;
    } else {
      cell += character;
    }
  }

  if (quoted) {
    return {
      records,
      error: { line: recordLine, field: 'csv', message: 'Tanda kutip CSV belum ditutup.' },
    };
  }
  if (cells.length > 0 || cell.length > 0) finishRecord();

  return { records };
}

function validDate(value: string): boolean {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
  if (!match) return false;
  const [year, month, day] = [Number(match[1]), Number(match[2]), Number(match[3])];
  const date = new Date(Date.UTC(year, month - 1, day));
  return date.getUTCFullYear() === year && date.getUTCMonth() === month - 1 && date.getUTCDate() === day;
}

function normalizeMigrationDate(value: string): string | null {
  if (validDate(value)) return value;

  const match = /^(\d{1,2})([/-])(\d{1,2})\2(\d{2}|\d{4})$/.exec(value);
  if (!match) return null;

  const dayValue = match[1];
  const monthValue = match[3];
  const yearValue = match[4];
  if (!dayValue || !monthValue || !yearValue) return null;

  const day = dayValue.padStart(2, '0');
  const month = monthValue.padStart(2, '0');
  const year = String(yearValue.length === 2 ? 2000 + Number(yearValue) : Number(yearValue)).padStart(4, '0');
  const normalized = `${year}-${month}-${day}`;

  return validDate(normalized) ? normalized : null;
}

function parseCatalogTable(source: string, requiredHeaders: readonly string[]) {
  const text = source.replace(/^\uFEFF/, '');
  const parsed = parseRecords(text, chooseDelimiter(text));
  const errors: CsvParseError[] = [];

  if (parsed.error) errors.push(parsed.error);
  if (parsed.records.length === 0) {
    errors.push({ line: 1, field: 'header', message: 'Berkas CSV kosong.' });
    return { dataRecords: [], errors, indexes: new Map<string, number>() };
  }

  const [headerRecord, ...dataRecords] = parsed.records;
  if (!headerRecord) {
    return {
      dataRecords: [],
      errors: [{ line: 1, field: 'header', message: 'Berkas CSV kosong.' }],
      indexes: new Map<string, number>(),
    };
  }
  const headers = headerRecord.cells.map((cell) => cell.trim().toLowerCase());
  if (new Set(headers).size !== headers.length) {
    errors.push({ line: headerRecord.line, field: 'header', message: 'Nama kolom tidak boleh berulang.' });
  }
  if (headers.length !== requiredHeaders.length || requiredHeaders.some((header) => !headers.includes(header))) {
    errors.push({
      line: headerRecord.line,
      field: 'header',
      message: `Templat harus memiliki kolom: ${requiredHeaders.join('; ')}.`,
    });
  }

  return {
    dataRecords,
    errors,
    indexes: new Map(requiredHeaders.map((header) => [header, headers.indexOf(header)])),
  };
}

export function parseMigrationCatalogSupplierCsv(source: string): ParsedMigrationCatalogSupplierCsv {
  const requiredHeaders = ['code', 'name', 'contact_name', 'phone', 'address'] as const;
  const { dataRecords, errors, indexes } = parseCatalogTable(source, requiredHeaders);
  const suppliers: MigrationCatalogSupplierCsvRow[] = [];
  const seenCodes = new Set<string>();

  for (const [dataIndex, record] of dataRecords.entries()) {
    if (dataIndex >= 2000) {
      errors.push({ line: record.line, field: 'csv', message: 'Maksimal 2.000 baris data per impor.' });
      break;
    }

    const values = Object.fromEntries(requiredHeaders.map((field) => [
      field,
      (record.cells[indexes.get(field) ?? -1] ?? '').trim(),
    ])) as Record<typeof requiredHeaders[number], string>;
    let invalid = false;
    const addError = (field: string, message: string) => {
      errors.push({ line: record.line, field, message });
      invalid = true;
    };

    if (record.cells.length !== requiredHeaders.length) addError('csv', 'Jumlah kolom tidak sesuai dengan header.');
    if (!/^[A-Za-z0-9._-]{1,30}$/.test(values.code)) addError('code', 'Kode supplier wajib diisi (maksimal 30 karakter; gunakan huruf, angka, titik, garis bawah, atau tanda hubung).');
    if (!values.name || values.name.length > 150) addError('name', 'Nama supplier wajib diisi (maksimal 150 karakter).');
    if (values.contact_name.length > 120) addError('contact_name', 'Nama kontak maksimal 120 karakter.');
    if (values.phone.length > 40) addError('phone', 'Telepon maksimal 40 karakter.');
    if (values.address.length > 255) addError('address', 'Alamat maksimal 255 karakter.');

    const codeKey = values.code.toUpperCase();
    if (codeKey && seenCodes.has(codeKey)) addError('code', 'Kode supplier duplikat dalam berkas.');
    if (codeKey) seenCodes.add(codeKey);
    if (invalid) continue;

    suppliers.push({
      line: record.line,
      code: codeKey,
      name: values.name,
      contact_name: values.contact_name || null,
      phone: values.phone || null,
      address: values.address || null,
    });
  }

  return { suppliers, errors };
}

export function parseMigrationCatalogCategoryCsv(source: string): ParsedMigrationCatalogCategoryCsv {
  const requiredHeaders = ['name'] as const;
  const { dataRecords, errors, indexes } = parseCatalogTable(source, requiredHeaders);
  const categories: MigrationCatalogCategoryCsvRow[] = [];
  const seenNames = new Set<string>();

  for (const [dataIndex, record] of dataRecords.entries()) {
    if (dataIndex >= 2000) {
      errors.push({ line: record.line, field: 'csv', message: 'Maksimal 2.000 baris data per impor.' });
      break;
    }

    const name = (record.cells[indexes.get('name') ?? -1] ?? '').trim();
    let invalid = false;
    if (record.cells.length !== requiredHeaders.length) {
      errors.push({ line: record.line, field: 'csv', message: 'Jumlah kolom tidak sesuai dengan header.' });
      invalid = true;
    }
    if (!name || name.length > 120) {
      errors.push({ line: record.line, field: 'name', message: 'Nama kategori wajib diisi (maksimal 120 karakter).' });
      invalid = true;
    }

    const nameKey = name.toLowerCase();
    if (nameKey && seenNames.has(nameKey)) {
      errors.push({ line: record.line, field: 'name', message: 'Nama kategori duplikat dalam berkas.' });
      invalid = true;
    }
    if (nameKey) seenNames.add(nameKey);
    if (!invalid) categories.push({ line: record.line, name });
  }

  return { categories, errors };
}

export function parseMigrationProductDraftCsv(source: string): ParsedMigrationProductDraftCsv {
  const text = source.replace(/^\uFEFF/, '');
  const parsed = parseRecords(text, chooseDelimiter(text));
  const errors: CsvParseError[] = [];
  if (parsed.error) errors.push(parsed.error);
  if (parsed.records.length === 0) {
    errors.push({ line: 1, field: 'header', message: 'Berkas CSV kosong.' });
    return { products: [], errors };
  }

  const [headerRecord, ...dataRecords] = parsed.records;
  if (!headerRecord) return { products: [], errors: [{ line: 1, field: 'header', message: 'Berkas CSV kosong.' }] };
  const requiredHeaders = migrationProductDraftCsvHeaders;
  const headers = headerRecord.cells.map((cell) => cell.trim().toLowerCase());
  if (new Set(headers).size !== headers.length) {
    errors.push({ line: headerRecord.line, field: 'header', message: 'Nama kolom tidak boleh berulang.' });
  }
  if (headers.length !== requiredHeaders.length || requiredHeaders.some((header) => !headers.includes(header))) {
    errors.push({
      line: headerRecord.line,
      field: 'header',
      message: `Templat harus memiliki kolom: ${requiredHeaders.join('; ')}.`,
    });
  }
  if (errors.length > 0) return { products: [], errors };

  const indexes = Object.fromEntries(requiredHeaders.map((header) => [header, headers.indexOf(header)])) as Record<typeof requiredHeaders[number], number>;
  const products: MigrationProductDraftCsvProduct[] = [];
  const bySku = new Map<string, MigrationProductDraftCsvProduct>();
  const byBarcode = new Map<string, MigrationProductDraftCsvProduct>();
  const attributesByProduct = new Map<MigrationProductDraftCsvProduct, string[]>();
  const expiryDates = new Map<MigrationProductDraftCsvProduct, Set<string>>();

  for (const [dataIndex, record] of dataRecords.entries()) {
    if (dataIndex >= 2000) {
      errors.push({ line: record.line, field: 'csv', message: 'Maksimal 2.000 baris data per impor.' });
      break;
    }
    const values = Object.fromEntries(requiredHeaders.map((field) => [
      field,
      (record.cells[indexes[field]] ?? '').trim(),
    ])) as Record<typeof requiredHeaders[number], string>;
    let invalid = false;
    const addError = (field: string, message: string) => {
      errors.push({ line: record.line, field, message });
      invalid = true;
    };

    if (record.cells.length !== headers.length) addError('csv', 'Jumlah kolom tidak sesuai dengan header.');
    if (!values.name || values.name.length > 200) addError('name', 'Nama produk wajib diisi (maksimal 200 karakter).');
    if (!values.unit_name || values.unit_name.length > 20) addError('unit_name', 'Satuan wajib diisi (maksimal 20 karakter).');
    if (values.sku && !/^[A-Za-z0-9._-]{1,40}$/.test(values.sku)) addError('sku', 'Format SKU tidak valid (maksimal 40 karakter).');
    if (values.barcode && !/^[A-Za-z0-9-]{1,64}$/.test(values.barcode)) addError('barcode', 'Format barcode tidak valid (maksimal 64 karakter).');
    if (!/^\d{1,12}(?:\.\d{1,2})?$/.test(values.sell_price)) addError('sell_price', 'Harga jual wajib, maksimal dua desimal, gunakan titik desimal.');
    if (values.product_unit_cost && !/^\d{1,14}(?:\.\d{1,4})?$/.test(values.product_unit_cost)) addError('product_unit_cost', 'HPP produk harus nonnegatif, maksimal 4 desimal, gunakan titik desimal.');
    for (const [field, integerDigits] of [['min_stock', 9], ['critical_stock', 9], ['restock_quantity', 5]] as const) {
      if (values[field] && !new RegExp(`^\\d{1,${integerDigits}}(?:\\.\\d{1,3})?$`).test(values[field])) {
        addError(field, 'Nilai harus nonnegatif, maksimal 3 desimal, gunakan titik desimal.');
      }
    }
    const trackExpiryValue = values.track_expiry.toLowerCase();
    if (trackExpiryValue !== 'true' && trackExpiryValue !== 'false') addError('track_expiry', 'Isi true atau false.');
    const trackExpiry = trackExpiryValue === 'true';
    if (!/^\d{1,9}(?:\.\d{1,3})?$/.test(values.qty) || !/[1-9]/.test(values.qty)) {
      addError('qty', 'Qty harus lebih dari 0, maksimal 3 desimal, gunakan titik desimal.');
    }
    if (values.stock_unit_cost && !/^\d{1,12}(?:\.\d{1,4})?$/.test(values.stock_unit_cost)) {
      addError('stock_unit_cost', 'HPP lot harus nonnegatif, maksimal 4 desimal, gunakan titik desimal.');
    }
    const expiryDate = values.expiry_date ? normalizeMigrationDate(values.expiry_date) : null;
    if (values.expiry_date && !expiryDate) {
      addError('expiry_date', 'Tanggal harus memakai format YYYY-MM-DD, DD/MM/YY, DD-MM-YY, DD/MM/YYYY, atau DD-MM-YYYY.');
    }
    if (trackExpiry && !values.expiry_date) addError('expiry_date', 'Tanggal kedaluwarsa wajib untuk produk yang melacak kedaluwarsa.');
    if (!trackExpiry && values.expiry_date) addError('expiry_date', 'Kosongkan tanggal untuk produk yang tidak melacak kedaluwarsa.');
    if (values.category_name.length > 120) addError('category_name', 'Nama kategori maksimal 120 karakter.');

    const supplierCodes = values.supplier_codes ? values.supplier_codes.split('|').map((code) => code.trim().toUpperCase()).filter(Boolean) : [];
    if (supplierCodes.some((code) => !/^[A-Z0-9._-]{1,30}$/.test(code))) addError('supplier_codes', 'Kode supplier tidak valid.');
    if (new Set(supplierCodes).size !== supplierCodes.length) addError('supplier_codes', 'Kode supplier tidak boleh berulang.');
    if (invalid) continue;

    let product = values.sku ? bySku.get(values.sku.toLowerCase()) : undefined;
    const barcodeProduct = values.barcode ? byBarcode.get(values.barcode.toLowerCase()) : undefined;
    if (product && barcodeProduct && product !== barcodeProduct) {
      addError('sku', 'SKU dan barcode mengarah ke produk CSV yang berbeda.');
      continue;
    }
    product ??= barcodeProduct;

    const attributes = [
      values.sku.toLowerCase(), values.barcode.toLowerCase(), values.name, values.unit_name,
      String(trackExpiry), values.sell_price, values.product_unit_cost, values.min_stock || '0',
      values.critical_stock || '0', values.restock_quantity || '0', values.category_name.toLowerCase(),
      supplierCodes.join('|'),
    ];
    if (!product) {
      product = {
        line: record.line,
        sku: values.sku || null,
        barcode: values.barcode || null,
        name: values.name,
        unit_name: values.unit_name,
        track_expiry: trackExpiry,
        sell_price: values.sell_price,
        unit_cost: values.product_unit_cost || null,
        min_stock: values.min_stock || '0',
        critical_stock: values.critical_stock || '0',
        restock_quantity: values.restock_quantity || '0',
        category_name: values.category_name || null,
        supplier_codes: supplierCodes,
        stock_lines: [],
      };
      products.push(product);
      attributesByProduct.set(product, attributes);
      expiryDates.set(product, new Set());
    } else if (JSON.stringify(attributesByProduct.get(product)) !== JSON.stringify(attributes)) {
      addError('product', 'Data produk harus sama pada semua baris lot dengan SKU atau barcode yang sama.');
      continue;
    }

    const expiryKey = expiryDate || '<none>';
    if (expiryDates.get(product)!.has(expiryKey)) {
      addError('expiry_date', 'Tanggal kedaluwarsa tidak boleh duplikat untuk produk yang sama.');
      continue;
    }
    expiryDates.get(product)!.add(expiryKey);
    if (values.sku) bySku.set(values.sku.toLowerCase(), product);
    if (values.barcode) byBarcode.set(values.barcode.toLowerCase(), product);
    product.stock_lines.push({
      line: record.line,
      qty: values.qty,
      unit_cost: values.stock_unit_cost || null,
      expiry_date: expiryDate,
    });
  }

  return { products, errors };
}

export function parseMigrationReceivableCsv(source: string): ParsedMigrationReceivableCsv {
  const text = source.replace(/^\uFEFF/, '');
  const parsed = parseRecords(text, chooseDelimiter(text));
  const errors: CsvParseError[] = [];

  if (parsed.error) errors.push(parsed.error);
  if (parsed.records.length === 0) {
    errors.push({ line: 1, field: 'header', message: 'Berkas CSV kosong.' });
    return { rows: [], errors };
  }

  const [headerRecord, ...dataRecords] = parsed.records;
  if (!headerRecord) {
    return { rows: [], errors: [{ line: 1, field: 'header', message: 'Berkas CSV kosong.' }] };
  }
  const headers = headerRecord.cells.map((cell) => cell.trim().toLowerCase());
  const requiredHeaders = [
    'customer_no', 'ktp_no', 'name', 'phone', 'address', 'domicile', 'company_name',
    'position', 'department', 'employment_type', 'employment_start_date', 'hrd_name',
    'hrd_phone', 'supervisor_name', 'supervisor_phone', 'amount', 'credit_limit',
  ] as const;
  if (new Set(headers).size !== headers.length) {
    errors.push({ line: headerRecord.line, field: 'header', message: 'Nama kolom tidak boleh berulang.' });
  }
  if (headers.length !== requiredHeaders.length || requiredHeaders.some((header) => !headers.includes(header))) {
    errors.push({
      line: headerRecord.line,
      field: 'header',
      message: `Templat harus memiliki kolom: ${requiredHeaders.join(', ')}.`,
    });
  }
  if (errors.length > 0) return { rows: [], errors };

  const indexes = Object.fromEntries(requiredHeaders.map((header) => [header, headers.indexOf(header)])) as Record<typeof requiredHeaders[number], number>;
  const rows: MigrationReceivableImportRow[] = [];
  const seenCustomerNos = new Set<string>();
  const seenKtpNumbers = new Set<string>();
  for (const [dataIndex, record] of dataRecords.entries()) {
    if (dataIndex >= 2000) {
      errors.push({ line: record.line, field: 'csv', message: 'Maksimal 2.000 baris data per impor.' });
      break;
    }

    const values = Object.fromEntries(requiredHeaders.map((field) => [
      field,
      (record.cells[indexes[field]] ?? '').trim(),
    ])) as Record<typeof requiredHeaders[number], string>;
    let invalid = false;
    if (record.cells.length !== headers.length) {
      errors.push({ line: record.line, field: 'csv', message: 'Jumlah kolom tidak sesuai dengan header.' });
      invalid = true;
    }
    for (const field of requiredHeaders.filter((item) => !['amount', 'credit_limit', 'employment_type'].includes(item))) {
      if (!values[field]) {
        errors.push({ line: record.line, field, message: 'Kolom wajib diisi.' });
        invalid = true;
      }
    }
    if (values.customer_no && !/^[A-Za-z0-9._\-\/]{1,40}$/.test(values.customer_no)) {
      errors.push({ line: record.line, field: 'customer_no', message: 'Format nomor debitur tidak valid.' });
      invalid = true;
    }
    if (values.ktp_no && !/^\d{16}$/.test(values.ktp_no)) {
      errors.push({ line: record.line, field: 'ktp_no', message: 'Nomor KTP harus terdiri dari 16 angka.' });
      invalid = true;
    }
    for (const field of ['phone', 'hrd_phone', 'supervisor_phone'] as const) {
      if (values[field] && !/^[+0-9()\-\s]{6,30}$/.test(values[field])) {
        errors.push({ line: record.line, field, message: 'Format nomor telepon tidak valid.' });
        invalid = true;
      }
    }
    const employmentTypeValue = values.employment_type.toLowerCase();
    const employmentType = employmentTypeValue === 'permanent' || employmentTypeValue === 'permanen'
      ? 'permanent'
      : employmentTypeValue === 'contract' || employmentTypeValue === 'kontrak'
        ? 'contract'
        : null;
    if (!employmentType) {
      errors.push({ line: record.line, field: 'employment_type', message: 'Isi permanen atau kontrak.' });
      invalid = true;
    }
    const employmentStartDate = values.employment_start_date
      ? normalizeMigrationDate(values.employment_start_date)
      : null;
    if (values.employment_start_date && !employmentStartDate) {
      errors.push({
        line: record.line,
        field: 'employment_start_date',
        message: 'Tanggal harus memakai format YYYY-MM-DD, DD/MM/YY, DD-MM-YY, DD/MM/YYYY, atau DD-MM-YYYY.',
      });
      invalid = true;
    }
    const customerKey = values.customer_no.toLowerCase();
    const ktpKey = values.ktp_no;
    if (values.customer_no && seenCustomerNos.has(customerKey)) {
      errors.push({ line: record.line, field: 'customer_no', message: 'Nomor debitur duplikat dalam berkas.' });
      invalid = true;
    }
    if (values.ktp_no && seenKtpNumbers.has(ktpKey)) {
      errors.push({ line: record.line, field: 'ktp_no', message: 'Nomor KTP duplikat dalam berkas.' });
      invalid = true;
    }
    if (values.customer_no) seenCustomerNos.add(customerKey);
    if (values.ktp_no) seenKtpNumbers.add(ktpKey);
    if (!/^\d{1,12}(?:\.\d{1,2})?$/.test(values.amount) || !/[1-9]/.test(values.amount)) {
      errors.push({ line: record.line, field: 'amount', message: 'Nominal harus lebih dari 0, maksimal dua desimal, gunakan titik desimal.' });
      invalid = true;
    }
    if (!/^\d{1,12}(?:\.\d{1,2})?$/.test(values.credit_limit)) {
      errors.push({ line: record.line, field: 'credit_limit', message: 'Batas kredit wajib diisi, tidak boleh negatif, maksimal dua desimal, gunakan titik desimal; 0 berarti tanpa fasilitas kredit.' });
      invalid = true;
    }
    if (invalid || !employmentType || !employmentStartDate) continue;

    const profile: CustomerInput = {
      customer_no: values.customer_no,
      ktp_no: values.ktp_no,
      name: values.name,
      phone: values.phone,
      address: values.address,
      domicile: values.domicile,
      company_name: values.company_name,
      position: values.position,
      department: values.department,
      employment_type: employmentType,
      employment_start_date: employmentStartDate,
      hrd_name: values.hrd_name,
      hrd_phone: values.hrd_phone,
      supervisor_name: values.supervisor_name,
      supervisor_phone: values.supervisor_phone,
    };
    rows.push({ line: record.line, ...profile, amount: values.amount, credit_limit: values.credit_limit });
  }

  return { rows, errors };
}
