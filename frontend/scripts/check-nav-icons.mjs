// Memeriksa bahwa setiap ikon yang diimpor di navIcons.ts benar-benar ada di @hugeicons/core-free-icons.
// Jalankan dari folder frontend setelah paket terpasang:  node scripts/check-nav-icons.mjs
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const file = fileURLToPath(new URL('../src/components/layout/navIcons.ts', import.meta.url));
const source = readFileSync(file, 'utf8');
const block = /import\s*\{([^}]*)\}\s*from\s*'@hugeicons\/core-free-icons'/.exec(source);
if (!block) {
  console.error('Impor dari @hugeicons/core-free-icons tidak ditemukan di navIcons.ts');
  process.exit(1);
}

const names = block[1].split(',').map((name) => name.trim()).filter(Boolean);
const icons = await import('@hugeicons/core-free-icons');
let missing = 0;

for (const name of names) {
  if (name in icons) {
    console.log('OK     ', name);
    continue;
  }
  missing += 1;
  const stem = name.replace(/\d*Icon$/, '').slice(0, 5).toLowerCase();
  const similar = Object.keys(icons).filter((key) => key.toLowerCase().includes(stem)).slice(0, 8);
  console.log('HILANG ', name, similar.length ? `-> mirip: ${similar.join(', ')}` : '');
}

console.log(missing === 0 ? '\nSemua ikon ada.' : `\n${missing} ikon tidak ditemukan. Ganti namanya di navIcons.ts.`);
process.exit(missing === 0 ? 0 : 1);
