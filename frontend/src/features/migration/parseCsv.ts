import type { CustomerInput, MigrationReceivableImportRow, MigrationStockImportRow } from '@/lib/api/types';

export interface CsvParseError {
  line: number;
  field: string;
  message: string;
}

export interface ParsedMigrationStockCsv {
  rows: MigrationStockImportRow[];
  errors: CsvParseError[];
}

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

export function parseMigrationStockCsv(source: string): ParsedMigrationStockCsv {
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
  const skuIndex = headers.indexOf('sku');
  const barcodeIndex = headers.indexOf('barcode');
  const qtyIndex = headers.indexOf('qty');
  const costIndex = headers.indexOf('unit_cost');
  const expiryIndex = headers.indexOf('expiry_date');

  if ((skuIndex >= 0) === (barcodeIndex >= 0)) {
    errors.push({ line: headerRecord.line, field: 'header', message: 'Gunakan tepat satu kolom sku atau barcode.' });
  }
  if (qtyIndex < 0) errors.push({ line: headerRecord.line, field: 'header', message: 'Kolom qty wajib ada.' });
  if (new Set(headers).size !== headers.length) {
    errors.push({ line: headerRecord.line, field: 'header', message: 'Nama kolom tidak boleh berulang.' });
  }
  if (errors.length > 0) return { rows: [], errors };

  const identifierIndex = skuIndex >= 0 ? skuIndex : barcodeIndex;
  const identifierField = skuIndex >= 0 ? 'sku' : 'barcode';
  const rows: MigrationStockImportRow[] = [];

  for (const [dataIndex, record] of dataRecords.entries()) {
    if (dataIndex >= 2000) {
      errors.push({ line: record.line, field: 'csv', message: 'Maksimal 2.000 baris data per impor.' });
      break;
    }
    const value = (index: number) => index < 0 ? '' : (record.cells[index] ?? '').trim();
    const identifier = value(identifierIndex);
    const qty = value(qtyIndex);
    const cost = value(costIndex);
    const expiry = value(expiryIndex);
    let invalid = false;

    if (record.cells.length > headers.length) {
      errors.push({ line: record.line, field: 'csv', message: 'Jumlah kolom tidak sesuai dengan header.' });
      invalid = true;
    }
    if (!identifier) {
      errors.push({ line: record.line, field: identifierField, message: 'SKU atau barcode wajib diisi.' });
      invalid = true;
    }
    if (!/^\d{1,9}(?:\.\d{1,3})?$/.test(qty) || !/[1-9]/.test(qty)) {
      errors.push({ line: record.line, field: 'qty', message: 'Qty harus lebih dari 0, maksimal 3 desimal, gunakan titik desimal.' });
      invalid = true;
    }
    if (cost && !/^\d{1,12}(?:\.\d{1,4})?$/.test(cost)) {
      errors.push({ line: record.line, field: 'unit_cost', message: 'HPP harus nonnegatif, maksimal 4 desimal, gunakan titik desimal.' });
      invalid = true;
    }
    if (expiry && !validDate(expiry)) {
      errors.push({ line: record.line, field: 'expiry_date', message: 'Tanggal harus memakai format YYYY-MM-DD.' });
      invalid = true;
    }
    if (invalid) continue;

    rows.push({
      line: record.line,
      [identifierField]: identifier,
      qty,
      ...(cost ? { unit_cost: cost } : {}),
      ...(expiry ? { expiry_date: expiry } : {}),
    });
  }

  return { rows, errors };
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
    'hrd_phone', 'supervisor_name', 'supervisor_phone', 'amount',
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
    for (const field of requiredHeaders.filter((item) => item !== 'amount')) {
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
    if (values.employment_type && values.employment_type !== 'permanent' && values.employment_type !== 'contract') {
      errors.push({ line: record.line, field: 'employment_type', message: 'Isi permanent atau contract.' });
      invalid = true;
    }
    if (values.employment_start_date && !validDate(values.employment_start_date)) {
      errors.push({ line: record.line, field: 'employment_start_date', message: 'Tanggal harus memakai format YYYY-MM-DD.' });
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
    if (invalid || (values.employment_type !== 'permanent' && values.employment_type !== 'contract')) continue;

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
      employment_type: values.employment_type,
      employment_start_date: values.employment_start_date,
      hrd_name: values.hrd_name,
      hrd_phone: values.hrd_phone,
      supervisor_name: values.supervisor_name,
      supervisor_phone: values.supervisor_phone,
    };
    rows.push({ line: record.line, ...profile, amount: values.amount });
  }

  return { rows, errors };
}
