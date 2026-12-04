# Ritel — POS & Manajemen Toko

Ritel adalah aplikasi point of sale dan operasional toko retail. Aplikasi mengelola transaksi kasir, persediaan, pembelian, kas, debitur dan tagihan, laporan, serta pengaturan toko. Sistem mendukung beberapa tenant/toko; data dan hak akses operasional dibatasi menurut toko, sementara operator platform mengelola tenant melalui panel terpisah.

## Daftar isi

- [Fitur](#fitur)
- [Teknologi](#teknologi)
- [Menjalankan secara lokal](#menjalankan-secara-lokal)
- [Pengujian](#pengujian)
- [Build dan deployment frontend](#build-dan-deployment-frontend)
- [Struktur proyek](#struktur-proyek)
- [Dokumentasi](#dokumentasi)

## Fitur

### Kasir dan penjualan

- POS untuk mencari atau memindai barcode produk, mengelola keranjang, dan menyelesaikan penjualan.
- Pembayaran tunai dan kredit karyawan/debitur dengan validasi saldo stok, batas kredit, serta diskon dan PPN yang dihitung backend.
- Alokasi stok mengikuti FEFO untuk produk berbasis batch dan kedaluwarsa.
- Pratinjau transaksi berasal dari backend; kunci idempotensi membantu mencegah transaksi ganda.
- Buka dan tutup shift kasir, hitung kas, setoran akhir, serta kebijakan saldo kas kecil per mesin/register.
- Riwayat dan cetak ulang struk dengan penanda salinan.

### Data awal dan migrasi

Alur **Migrasi Data** membantu menyiapkan toko sebelum mulai beroperasi. Data dapat dimasukkan melalui formulir atau template CSV yang tersedia di layar:

- Saldo awal Kas Besar dan saldo kas kecil per mesin kasir.
- Kategori, pemasok, produk baru, dan stok/batch awal.
- Debitur, profil, batas kredit, dan saldo piutang awal.
- Pemindaian barcode, termasuk dukungan GS1 untuk data batch/kedaluwarsa bila tersedia.
- Draft dapat ditinjau dan dilanjutkan kembali sebelum migrasi diselesaikan. Pengelolaan migrasi juga menyediakan alur reset yang dibatasi dan memerlukan otorisasi.

### Persediaan dan pembelian

- Master kategori, pemasok, produk, harga modal, harga jual, dan relasi produk-pemasok.
- Stok per batch/lokasi, tanggal kedaluwarsa, kartu stok, pemantauan stok menipis, dan pergerakan persediaan.
- Stok awal toko, transfer antar lokasi, adjustment stok, serta stock opname dengan penghitungan dan laporan.
- Permintaan pembelian (PR), purchase order (PO), penerimaan barang, lampiran dokumen penerimaan, dan retur pemasok.
- Rekomendasi atau draft PR dapat mengikuti ambang stok dan jumlah isi ulang produk.

### Debitur, keuangan, dan laporan

- Pendaftaran dan pengelolaan data debitur serta batas kredit.
- Periode tagihan kredit, pembuatan dan penerbitan invoice untuk HRD, serah terima, dan pencatatan pembayaran.
- Laporan penjualan, persediaan, arus kas, laba, dan rekap piutang tahunan.
- Pencatatan biaya operasional dan gaji sesuai hak akses.
- Dashboard dan panduan pengguna mengikuti izin yang dimiliki akun.

### Pengguna, pengaturan, dan tenant

- Autentikasi dan kontrol akses berbasis role serta permission di sisi backend.
- Pengaturan toko seperti nama toko, PPN, pemantauan stok, kebijakan kas kecil, dan pengaturan operasional lain yang tersedia bagi role terkait.
- Operator platform memiliki panel terpisah untuk mencari dan membuat tenant, melihat detail, mengaktifkan atau menonaktifkan tenant, serta mengubah nama toko dan profil akun Admin.
- Login operator dapat dilakukan dari CLI dengan tiket browser sekali pakai. Kredensial operator dikelola melalui command CLI server, bukan endpoint publik.
- Perubahan penting dicatat pada audit log.

## Teknologi

- **Backend:** PHP 8.3+, Laravel 13, Laravel Sanctum, MySQL 8.
- **Frontend:** React 19, TypeScript, Vite, React Router, TanStack Query, Tailwind CSS.
- **Waktu:** backend menyimpan timestamp dalam UTC. Toko memiliki zona waktunya sendiri (contoh `Asia/Jakarta`) untuk batas periode dan tampilan tanggal.

## Menjalankan secara lokal

### Prasyarat

- PHP 8.3 atau lebih baru dan Composer.
- Node.js dan npm.
- MySQL 8 untuk pengembangan yang sejalan dengan konfigurasi server dan pengujian backend. Laravel juga menyediakan konfigurasi SQLite untuk penggunaan lokal sederhana.

### Backend

Dari PowerShell:

```powershell
cd backend
composer install
Copy-Item .env.example .env
```

Atur `APP_URL`, `PLATFORM_UI_URL`, dan koneksi database pada `backend/.env`. Untuk MySQL, isi setidaknya `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, dan `DB_PASSWORD`; buat database terlebih dahulu. Setelah itu:

```powershell
php artisan key:generate
php artisan migrate
php artisan db:seed
php artisan serve
```

Seeder membuat toko default dan akun awal yang belum ada. Jika password tidak ditentukan di environment, password Admin awal dibuat acak dan ditampilkan **satu kali** di terminal; catat dan simpan dengan aman. Jangan jalankan seeder pada database berisi data produksi tanpa memahami dampaknya.

Backend tersedia di `http://127.0.0.1:8000/api`.

### Frontend

Buka terminal PowerShell lain:

```powershell
cd frontend
npm install
npm run dev
```

Buka URL Vite yang ditampilkan, biasanya `http://localhost:5173`. Proxy Vite meneruskan `/api` ke `http://127.0.0.1:8000`. Target proxy dapat diubah melalui `VITE_DEV_API_TARGET`; untuk API pada origin terpisah, atur `VITE_API_BASE_URL` sesuai `frontend/.env.example`.

### Operator platform

Setelah migration dan seeder tersedia, buat operator melalui terminal backend:

```powershell
cd backend
php artisan platform:operator-create operator-sistem "Operator Sistem"
```

Command meminta password secara tersembunyi dan memerlukan minimal 12 karakter. Untuk masuk ke panel, gunakan:

```powershell
php artisan platform:operator-login
```

Pastikan `PLATFORM_UI_URL` menunjuk ke origin frontend. Command pemulihan kredensial dan detail alur ada di [Daftar Command Operator](docs/OPERATOR_COMMANDS.md).

## Pengujian

Frontend:

```powershell
cd frontend
npm run typecheck
npm test
npm run build
```

Backend: siapkan database **khusus pengujian** bernama `pos_retail_test`, lalu dari folder `backend` jalankan:

```powershell
php artisan test
```

Konfigurasi PHPUnit memakai database tersebut. Test dapat membuat ulang tabel; jangan arahkan pengujian ke database pengembangan atau produksi. Lihat README backend untuk konvensi API dan struktur lebih rinci.

## Build dan deployment frontend

Untuk menyiapkan build frontend bagi deployment bersama Laravel:

```powershell
cd frontend
npm run build:deploy
```

Perintah ini menjalankan build TypeScript/Vite, lalu mengganti `dist/index.html` menjadi `dist/app.html`. Isi `frontend/dist/` disiapkan agar dapat ditempatkan pada direktori publik Laravel; aturan rewrite pada `backend/public/.htaccess` meneruskan endpoint API ke Laravel dan route aplikasi web ke `app.html`.

Sebelum deployment, siapkan backup database, periksa konfigurasi environment production, dan terapkan migration sesuai prosedur rilis. Jangan memasukkan file `.env`, kredensial, atau dump database ke repositori.

## Struktur proyek

```text
backend/     Laravel API, migration, seeder, dan test
frontend/    React SPA, fitur UI, dan test frontend
docs/        Panduan operasional, progres, aturan bisnis, dan desain database
```

Logika bisnis dan otorisasi berada di backend. Permission pada frontend hanya mengatur tampilan menu dan aksi; API tetap memvalidasi setiap permintaan.

## Dokumentasi

- [Progres backend dan kontrak API](docs/BACKEND_PROGRESS.md)
- [Progres dan cakupan frontend](docs/FRONTEND_PROGRESS.md)
- [Peta jalan dan catatan fitur](docs/ROADMAP_PROGRESS.md)
- [Command CLI operator platform](docs/OPERATOR_COMMANDS.md)
- [Panduan stock opname](docs/PANDUAN_OPNAME.md)
- [Panduan scanner Bluetooth](docs/PANDUAN_SCANNER_BLUETOOTH.md)
- [Aturan keuangan](docs/KEUANGAN.md)
- [Aturan bisnis dan arsitektur](docs/HANDOFF_POS_RETAIL_SMK.md)
- [ERD](docs/erd_paket1.md) dan [skema database](docs/schema_paket1.sql)
