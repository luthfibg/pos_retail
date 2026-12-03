// Dijalankan setelah `vite build` (lewat `npm run build:deploy`).
// Mengganti dist/index.html -> dist/app.html supaya tidak bentrok dengan public/index.php milik Laravel
// ketika isi dist/ diupload ke backend/public/ (lihat public/.htaccess: semua rute non-API dilayani app.html).
import { existsSync, renameSync, readdirSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const dist = resolve(dirname(fileURLToPath(import.meta.url)), '..', 'dist');
const from = resolve(dist, 'index.html');
const to = resolve(dist, 'app.html');

if (!existsSync(from)) {
  console.error('dist/index.html tidak ditemukan. Jalankan `npm run build` dulu.');
  process.exit(1);
}
renameSync(from, to);

console.log('OK: dist/index.html -> dist/app.html');
console.log('Isi dist/ siap diupload ke public_html/ritel/public/ :');
for (const f of readdirSync(dist)) console.log('  -', f);
