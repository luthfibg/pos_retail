import { describe, expect, it } from 'vitest';
import { discountLabel, formatDiscountPercent } from './productDiscount';

describe('productDiscount', () => {
  it('memformat persen tanpa nol di belakang koma dengan koma desimal', () => {
    expect(formatDiscountPercent('10.00')).toBe('10%');
    expect(formatDiscountPercent('12.50')).toBe('12,5%');
    expect(formatDiscountPercent('7.25')).toBe('7,25%');
    expect(formatDiscountPercent('100.00')).toBe('100%');
    expect(formatDiscountPercent('0.50')).toBe('0,5%');
  });

  it('mengembalikan teks kosong untuk nilai yang bukan angka', () => {
    expect(formatDiscountPercent('abc')).toBe('');
  });

  it('menyusun label diskon', () => {
    expect(discountLabel({ percent: '15.00' })).toBe('Diskon 15%');
  });
});
