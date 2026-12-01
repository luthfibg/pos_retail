import { describe, expect, it } from 'vitest';
import { phoneDigitPlaceholderSuffix } from './PhoneInput';
import { ktpDigitPlaceholderSuffix } from './KtpInput';

describe('phoneDigitPlaceholderSuffix', () => {
  it('shows twelve zeroes when no digits have been entered', () => {
    expect(phoneDigitPlaceholderSuffix('')).toBe('000000000000');
  });

  describe('ktpDigitPlaceholderSuffix', () => {
    it('shows sixteen zeroes and keeps the remaining guide visible as digits are entered', () => {
      expect(ktpDigitPlaceholderSuffix('')).toBe('0000000000000000');
      expect(ktpDigitPlaceholderSuffix('1234 5678')).toBe('00000000');
      expect(ktpDigitPlaceholderSuffix('1234567890123456')).toBe('');
    });
  });

  it('reduces the guide by entered digits, ignoring phone formatting', () => {
    expect(phoneDigitPlaceholderSuffix('0812-345')).toBe('00000');
    expect(phoneDigitPlaceholderSuffix('+62 (812) 345')).toBe('0000');
  });

  it('shows no extra zeroes after twelve digits', () => {
    expect(phoneDigitPlaceholderSuffix('081234567890')).toBe('');
    expect(phoneDigitPlaceholderSuffix('0812345678901')).toBe('');
  });
});
