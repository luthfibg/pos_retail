import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { NAV_GROUPS } from './nav';

describe('ikon grup sidebar', () => {
  // Dibaca sebagai teks agar tes tidak memuat ribuan ikon; yang dijaga: grup baru di nav.ts wajib diberi ikon.
  const source = readFileSync(join(process.cwd(), 'src/components/layout/navIcons.ts'), 'utf8');

  it('setiap grup sidebar punya ikon', () => {
    for (const group of NAV_GROUPS) {
      const key = /^[A-Za-z]+$/.test(group.label) ? group.label : `'${group.label}'`;
      expect(source.includes(`${key}:`), group.label).toBe(true);
    }
  });
});
