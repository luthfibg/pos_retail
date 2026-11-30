export type ParsedStockBarcode =
  | { kind: 'barcode'; barcode: string; expiryDate: string | null }
  | { kind: 'error'; message: string };

const GROUP_SEPARATOR = '\u001d';
const FIXED_AI_LENGTHS: Record<string, number> = {
  '00': 18,
  '02': 14,
  '11': 6,
  '12': 6,
  '13': 6,
  '14': 6,
  '15': 6,
  '16': 6,
  '20': 2,
};
const VARIABLE_AI_CODES = [
  '10', '21', '22', '30', '37',
  '240', '241', '242', '250', '251',
  '400', '401', '402', '403', '420', '421', '422', '423', '424', '425', '426',
  '90', '91', '92', '93', '94', '95', '96', '97', '98', '99',
].sort((left, right) => right.length - left.length);

function parseGs1Date(value: string): string | null {
  if (!/^\d{6}$/.test(value)) return null;

  const yearValue = Number(value.slice(0, 2));
  const year = yearValue >= 50 ? 1900 + yearValue : 2000 + yearValue;
  const month = Number(value.slice(2, 4));
  const encodedDay = Number(value.slice(4, 6));
  if (month < 1 || month > 12 || encodedDay > 31) return null;

  const lastDay = new Date(Date.UTC(year, month, 0)).getUTCDate();
  const day = encodedDay === 0 ? lastDay : encodedDay;
  const date = new Date(Date.UTC(year, month - 1, day));
  if (date.getUTCMonth() !== month - 1 || date.getUTCDate() !== day) return null;

  return `${year}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
}

function parseParenthesizedGs1(value: string): ParsedStockBarcode | null {
  if (!/^\(\d{2,4}\)/.test(value)) return null;

  const gtin = /\(01\)(\d{14})/.exec(value)?.[1];
  if (!gtin) {
    return { kind: 'error', message: 'Barcode GS1 tidak memuat identitas produk (AI 01).' };
  }
  const encodedExpiry = /\(17\)(\d{6})/.exec(value)?.[1];
  if (!encodedExpiry) return { kind: 'barcode', barcode: gtin, expiryDate: null };

  const expiryDate = parseGs1Date(encodedExpiry);
  if (!expiryDate) {
    return { kind: 'error', message: 'Tanggal kedaluwarsa pada barcode GS1 tidak valid.' };
  }

  return { kind: 'barcode', barcode: gtin, expiryDate };
}

function parseGs1ElementString(value: string): ParsedStockBarcode | null {
  const match = /^01(\d{14})/.exec(value);
  if (!match) return null;

  const barcode = match[1]!;
  let cursor = match[0].length;
  let expiryDate: string | null = null;

  while (cursor < value.length) {
    if (value[cursor] === GROUP_SEPARATOR) {
      cursor += 1;
      continue;
    }

    const variableAi = VARIABLE_AI_CODES.find((code) => value.startsWith(code, cursor));
    if (variableAi) {
      const separatorIndex = value.indexOf(GROUP_SEPARATOR, cursor + variableAi.length);
      if (separatorIndex < 0) break;
      cursor = separatorIndex + 1;
      continue;
    }

    const measurementAi = /^3[1-6]\d{2}/.exec(value.slice(cursor))?.[0];
    if (measurementAi) {
      cursor += measurementAi.length + 6;
      continue;
    }

    const ai = value.slice(cursor, cursor + 2);
    if (ai === '17') {
      const encodedExpiry = value.slice(cursor + 2, cursor + 8);
      if (encodedExpiry.length !== 6) {
        return { kind: 'error', message: 'Tanggal kedaluwarsa pada barcode GS1 tidak lengkap.' };
      }
      expiryDate = parseGs1Date(encodedExpiry);
      if (!expiryDate) {
        return { kind: 'error', message: 'Tanggal kedaluwarsa pada barcode GS1 tidak valid.' };
      }
      cursor += 8;
      continue;
    }

    const fieldLength = FIXED_AI_LENGTHS[ai];
    if (fieldLength !== undefined) {
      cursor += 2 + fieldLength;
      continue;
    }

    break;
  }

  return { kind: 'barcode', barcode, expiryDate };
}

export function parseStockBarcode(rawValue: string): ParsedStockBarcode | null {
  const raw = rawValue.trim();
  const hasSymbologyIdentifier = /^\](?:C1|d2|Q3)/.test(raw);
  const value = raw.replace(/^\](?:C1|d2|Q3)/, '');
  if (!value) return null;

  const parenthesized = parseParenthesizedGs1(value);
  if (parenthesized) return parenthesized;

  const gs1 = parseGs1ElementString(value);
  if (gs1) return gs1;
  if (hasSymbologyIdentifier) {
    return { kind: 'error', message: 'Barcode GS1 tidak memuat identitas produk yang dapat dibaca.' };
  }

  return { kind: 'barcode', barcode: value, expiryDate: null };
}
