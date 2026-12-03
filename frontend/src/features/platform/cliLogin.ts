export function parsePlatformCliLoginFragment(hash: string): {
  ticket: string;
  issuedFingerprint: string | null;
} {
  const fragment = new URLSearchParams(hash.startsWith('#') ? hash.slice(1) : hash);
  const ticket = fragment.get('ticket');
  if (!ticket) throw new Error('Tiket login CLI tidak ditemukan.');

  const issuedFingerprint = fragment.get('fingerprint');
  if (issuedFingerprint !== null && !/^[a-f0-9]{12}$/.test(issuedFingerprint)) {
    throw new Error('Fingerprint tautan login CLI tidak valid. Jalankan ulang platform:operator-login dan gunakan tab browser yang baru terbuka.');
  }

  return { ticket, issuedFingerprint };
}
