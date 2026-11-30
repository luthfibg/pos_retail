import { describe, expect, it } from 'vitest';
import { parseStockBarcode } from './parseStockBarcode';

describe('parseStockBarcode', () => {
  it('keeps ordinary product barcodes unchanged', () => {
    expect(parseStockBarcode('8997000012345')).toEqual({
      kind: 'barcode',
      barcode: '8997000012345',
      expiryDate: null,
    });
  });

  it('reads GTIN and expiry from GS1 element strings with a scanner prefix', () => {
    expect(parseStockBarcode(']d2010950600013435217261231')).toEqual({
      kind: 'barcode',
      barcode: '09506000134352',
      expiryDate: '2026-12-31',
    });
  });

  it('reads expiry after a variable-length lot and handles GS1 day zero', () => {
    expect(parseStockBarcode('010950600013435210LOT-7\u001d17261200')).toEqual({
      kind: 'barcode',
      barcode: '09506000134352',
      expiryDate: '2026-12-31',
    });
    expect(parseStockBarcode('0109506000134352305\u001d17270101')).toEqual({
      kind: 'barcode',
      barcode: '09506000134352',
      expiryDate: '2027-01-01',
    });
  });

  it('reads human-readable GS1 data and validates encoded dates', () => {
    expect(parseStockBarcode('(01)09506000134352(17)270101')).toEqual({
      kind: 'barcode',
      barcode: '09506000134352',
      expiryDate: '2027-01-01',
    });
    expect(parseStockBarcode('010950600013435217261332')).toEqual({
      kind: 'error',
      message: 'Tanggal kedaluwarsa pada barcode GS1 tidak valid.',
    });
    expect(parseStockBarcode('(01)09506000134352(17)991231')).toEqual({
      kind: 'barcode',
      barcode: '09506000134352',
      expiryDate: '1999-12-31',
    });
  });

  it('rejects GS1 parenthesized data without a product identifier', () => {
    expect(parseStockBarcode('(17)271231')).toEqual({
      kind: 'error',
      message: 'Barcode GS1 tidak memuat identitas produk (AI 01).',
    });
    expect(parseStockBarcode(']C1invalid')).toEqual({
      kind: 'error',
      message: 'Barcode GS1 tidak memuat identitas produk yang dapat dibaca.',
    });
  });
});
