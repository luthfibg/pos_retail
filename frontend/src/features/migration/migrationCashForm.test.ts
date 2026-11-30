import { describe, expect, it } from 'vitest';
import { buildMigrationCashInput, validateMigrationCash } from './migrationCashForm';

describe('migration cash form', () => {
  it('accepts zero and formats input as canonical decimal text', () => {
    expect(validateMigrationCash({ amount: '0', note: '' })).toEqual({});
    expect(buildMigrationCashInput({ amount: '1250,5', note: '  Kas lama  ' })).toEqual({
      amount: '1250.50',
      note: 'Kas lama',
    });
  });

  it('rejects invalid precision and amounts above the financial limit', () => {
    expect(validateMigrationCash({ amount: '1,001', note: '' }).amount).toBe('Nominal tidak valid (maks. 2 desimal).');
    expect(validateMigrationCash({ amount: '999999999999,01', note: '' }).amount)
      .toBe('Nominal maksimal Rp999.999.999.999,00.');
  });

  it('limits notes to 255 characters', () => {
    expect(validateMigrationCash({ amount: '0', note: 'x'.repeat(256) }).note).toBe('Catatan maksimal 255 karakter.');
  });
});
