import { describe, expect, it } from 'vitest';
import { parsePlatformCliLoginFragment } from './cliLogin';

describe('parsePlatformCliLoginFragment', () => {
  it('accepts legacy CLI links without a fingerprint', () => {
    expect(parsePlatformCliLoginFragment('#ticket=encrypted-ticket')).toEqual({
      ticket: 'encrypted-ticket',
      issuedFingerprint: null,
    });
  });

  it('returns a valid fingerprint when the current CLI includes one', () => {
    expect(parsePlatformCliLoginFragment('#ticket=encrypted-ticket&fingerprint=0123456789ab')).toEqual({
      ticket: 'encrypted-ticket',
      issuedFingerprint: '0123456789ab',
    });
  });

  it('rejects links without a ticket or with a malformed fingerprint', () => {
    expect(() => parsePlatformCliLoginFragment('#fingerprint=0123456789ab')).toThrow('Tiket login CLI tidak ditemukan.');
    expect(() => parsePlatformCliLoginFragment('#ticket=encrypted-ticket&fingerprint=invalid')).toThrow(
      'Fingerprint tautan login CLI tidak valid.',
    );
  });
});
