# HANDOFF MIGRASI #3 — Tab 2: Stok Awal

Proyek: POS Retail SMK · Seri: Migrasi Data (Handoff #3 dari 5) · Dibuat: 30 November 2026 · Status: implementasi selesai; uji klik scanner masih diperlukan · Baca dulu: `HANDOFF_MIGRASI_00_gambaran-dan-urutan.md`

## 0. Ringkasan

Tab kedua: admin menyusun **daftar stok awal** per produk (jumlah, HPP per unit, tanggal kedaluwarsa bila produknya melacak kedaluwarsa), terutama dengan **scanner barcode**; input manual dan impor CSV tetap tersedia sebagai alternatif. Semua baris disimpan sebagai **draft**; baru menjadi saldo stok saat **Selesaikan Migrasi** (Handoff #5), lewat `InventoryService::openingBalance` yang sudah ada. Selama draft, stok produk belum berubah dan PR otomatis tidak terpicu.

## 1. Cakupan

**Termasuk:** tabel draft baris stok; CRUD baris; impor CSV dengan pratinjau validasi; konfirmasi tahap; `MigrationStockService::postStock` (dipakai #5, diuji di sini); UI tab 2; test.

**Tidak termasuk:** membuat produk baru (tetap lewat **Stok Barang**), mengubah `InventoryService::openingBalance`, impor Excel `.xlsx`, batch.

## 2. Pemeriksaan awal wajib

1. Baca `InventoryService::openingBalance` dan `stockIn` (± baris 360 dan 1620) untuk memastikan perilaku **sebenarnya**:
   - bila `unit_cost` tidak dikirim, dari mana HPP diambil (kemungkinan `products.unit_cost`) dan apa yang terjadi bila `0`;
   - apakah tanggal kedaluwarsa yang sudah lewat ditolak (GR menolak; samakan sikapnya, dan catat sebagai **ASUMSI** bila stok awal diizinkan lain);
   - bagaimana `shelf_position_id` dan `batch_code` dipakai. **Jangan tampilkan atau kirim `batch_code`** (lihat gambaran, 3.7); laporkan bila jalur stok awal ternyata masih bergantung pada batch.
2. Aturan yang sudah terverifikasi: hanya produk **aktif** tanpa pergerakan selain `opening_balance`; maksimal 200 baris per panggilan; baris ganda untuk produk yang sama (kedaluwarsa berbeda) diperbolehkan; lokasi = lantai toko aktif.
3. Komponen yang bisa dipakai ulang: `features/inventory/ProductPicker.tsx`, `openingForm.ts` (validasi form lama), util uang/qty di `lib/money.ts` (`moneyToCents`, `qtyToMilli`). Halaman lama `/inventory/opening` **tidak dihapus**.
4. Atribut produk yang dibutuhkan UI: `sku`, `barcode`, `name`, `unit_name`, kategori, `track_expiry`, `unit_cost`, `status`.

## 3. Keputusan

- **Tabel draft** `data_migration_stock_lines`: `id`, `migration_id`, `product_id`, `qty` DECIMAL(18,3) > 0, `unit_cost` DECIMAL(18,4) null, `expiry_date` DATE null, `shelf_position_id` null, `created_at`. Aturan keunikan di aplikasi: satu produk boleh banyak baris **asal kombinasi tanggal kedaluwarsa berbeda** (NULL dianggap sama).
- **Validasi saat simpan draft sama dengan saat posting**: produk ada dan aktif; belum punya pergerakan operasional; `track_expiry` ⇒ `expiry_date` wajib; qty/HPP berformat benar. Validasi **diulang saat posting** (data bisa berubah di antara keduanya).
- **HPP default di UI = `products.unit_cost`**, dapat diubah. Backend menyimpan nilai yang dikirim; bila kosong, memakai perilaku `openingBalance` yang terverifikasi di 2.1.
- **Nilai persediaan awal** = Σ qty × HPP, dihitung server (string uang), ditampilkan di tab dan di Resume.
- **Impor CSV diparse di frontend** (tanpa dependensi baru): `lib/parseCsv.ts` sederhana (kutip ganda, pemisah `,` atau `;` terdeteksi otomatis, BOM dibuang). Kolom: `sku` (atau `barcode`), `qty`, `unit_cost`, `expiry_date` (`YYYY-MM-DD`). Desimal wajib titik; koma sebagai desimal ditolak dengan pesan baris. Sediakan tombol **Unduh templat CSV**. Server memvalidasi hasilnya.
- **Alur utama adalah scan-first**: scanner keyboard-emulation mengirim barcode lalu `Enter`; barcode produk biasa mencari produk, sedangkan GS1 AI `(01)` mencari GTIN dan AI `(17)` mengisi tanggal kedaluwarsa (`YYMMDD`, tahun `00–49` dipetakan ke `20xx`, `50–99` ke `19xx`; `00` pada bagian hari berarti hari terakhir bulan). GTIN-14 dengan nol padding dicoba juga sebagai EAN-13. Bila AI `(17)` tidak ada dan produk melacak kedaluwarsa, fokus berpindah ke input tanggal manual. Scanner memulai fokus di kolom barcode; `Enter` pada tanggal melanjutkan ke qty, `Enter` pada qty menyimpan, lalu fokus kembali ke scanner. Qty yang dimasukkan adalah jumlah total hitungan. Scan ulang kombinasi produk/tanggal yang sama memperbarui qty baris itu, bukan membuat baris duplikat. Barcode tanpa GTIN, tanggal GS1 tidak valid, produk nonaktif, atau tanggal barcode untuk produk yang tidak melacak kedaluwarsa ditolak dengan pesan.
- **Impor bersifat semua-atau-tidak** per berkas: bila ada baris galat, tidak ada yang disimpan; tampilkan daftar galat per nomor baris. Batas 2.000 baris per impor (dipecah per 200 di server bila perlu).
- Konfirmasi tahap: minimal satu baris, **atau** pernyataan eksplisit "Tidak ada stok awal" (`{ "empty": true }`).

## 4. Bagian A — Backend

- Migration baru: tabel `data_migration_stock_lines` (FK ke `data_migrations`, `products`); kolom `stock_confirmed_at` DATETIME(3) null di `data_migrations`.
- `MigrationStockService`: `list`, `create` (satu/banyak, maks 200), `update`, `delete` (satu atau banyak id), `importPreview`, `import`, `confirm`, `summary` (jumlah baris, jumlah produk, nilai persediaan, jumlah produk aktif tanpa baris stok awal). Semua tulis memakai `assertInProgress`; setiap `confirm` dicatat audit `migration.stage_confirm` (`stage: stock`). Mengubah/menghapus/menambah baris setelah konfirmasi mengembalikan tahap ke `draft`.
- `postStock(User $actor, int $storeId, int $migrationId): array` — membaca semua baris, **validasi ulang**, lalu memanggil `InventoryService::openingBalance` **per potongan ≤ 200 baris** dalam transaksi pemanggil; mengembalikan nomor dokumen `OPEN-…`, jumlah baris, dan nilai. Tidak memanggil sinkronisasi PR sendiri (penjaga PR aktif selama `in_progress`).
- Endpoint (semua `can:migration.manage`):
  - `GET /api/migration/stock-lines?q=&page=&per_page=` (paginasi; baris memuat info produk dan `line_total`)
  - `POST /api/migration/stock-lines` (satu objek atau `items[]`), `PATCH /api/migration/stock-lines/{id}`, `DELETE /api/migration/stock-lines/{id}`, `POST /api/migration/stock-lines/delete` `{ ids: [] }`
  - `POST /api/migration/stock-lines/import-preview` dan `POST /api/migration/stock-lines/import` dengan `rows: [{ line, sku|barcode, qty, unit_cost?, expiry_date? }]`
  - `GET /api/migration/stock/summary`, `POST /api/migration/stock/confirm`
- Kunci 422 mengikuti pola `items.N.<field>`; untuk impor, kunci `rows.N.<field>` dan sertakan `line` agar UI menunjuk nomor baris berkas.

## 5. Bagian B — Frontend (`/migration/stock`)

- Ringkasan di atas tabel: jumlah baris, jumlah produk, **nilai persediaan awal**, dan lencana "N produk aktif belum diberi stok awal" (informasi, bukan penghalang; stok 0 sah).
- Tabel baris draft dengan pencarian, edit baris di tempat (jumlah, HPP, kedaluwarsa), hapus, pilih banyak lalu hapus.
- **Tambah produk terutama lewat scanner**; **ProductPicker** tetap tersedia sebagai alternatif manual; **Impor CSV** (pilih berkas → pratinjau valid/galat per baris → Simpan). Tautan **Tambah produk baru** membuka **Stok Barang**.
- `Enter` menyelesaikan langkah aktif: scan barcode → (tanggal manual bila diperlukan) → masukkan qty total → simpan; setelah simpan fokus kembali ke scanner.
- Kolom kedaluwarsa hanya aktif untuk produk `track_expiry`.
- Tombol **Tandai tahap selesai** (dan opsi "Tidak ada stok awal"). Status `completed`: hanya-baca.
- Tanpa teks panjang; format qty/uang memakai util yang ada.

## 6. Test

Backend (`MigrationStockTest`): CRUD baris; produk nonaktif atau sudah punya pergerakan ditolak; `track_expiry` tanpa tanggal ditolak; baris ganda dengan kedaluwarsa sama ditolak, berbeda diterima; impor pratinjau memuat galat per baris dan tidak menyimpan apa pun; impor semua-atau-tidak; konfirmasi (dengan baris, dengan `empty`, tanpa keduanya ditolak); ubah setelah konfirmasi kembali `draft`; `postStock` membuat dokumen `OPEN-…` dan saldo/HPP benar, memecah lebih dari 200 baris, memvalidasi ulang, dan **tidak** membuat PR otomatis selama `in_progress`; izin 403; isolasi toko.
Frontend: `parseCsv` (BOM, `;`, kutip, desimal koma ditolak), `parseStockBarcode` (EAN biasa, GS1 AI 01/17, pemisah FNC1, tanggal invalid), pemetaan galat impor ke nomor baris, perhitungan ringkasan, aturan kolom kedaluwarsa, serta alur fokus Enter.

## 7. Definisi selesai

- Admin dapat menyusun, mengimpor, mengubah, dan mengonfirmasi stok awal di `/migration/stock` tanpa mengubah stok nyata.
- `postStock` teruji dan siap dipakai Handoff #5.
- Test dijalankan atau ditandai 🟡; progres dicatat.
