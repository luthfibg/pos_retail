# HANDOFF MIGRASI #4 — Tab 3: Piutang Debitur Awal

Proyek: POS Retail SMK · Seri: Migrasi Data (Handoff #4 dari 5) · Dibuat: 30 November 2026 · Status: implementasi dan validasi otomatis selesai; UAT browser dan Handoff #5 masih terbuka · Baca dulu: `HANDOFF_MIGRASI_00_gambaran-dan-urutan.md`

## 0. Keputusan dan ringkasan

Pengguna memilih **Opsi A: migrasikan saldo awal per debitur**, dengan aturan yang disetujui:

- Saldo awal tampil terpisah per debitur di Laporan Piutang dan dihitung pada tahun periode invoice yang menampungnya. Saldo ini tidak menambah `sales_count`.
- Saldo masuk ke invoice pada periode tagihan pertama yang ditutup setelah cutover. Jika tidak ada penjualan kredit pada periode tersebut, invoice boleh hanya berisi saldo awal. Saldo lama tidak dikenai pajak ulang.
- Saldo yang belum lunas mengurangi sisa batas kredit sampai dibayar. Kalkulasi pemakaian harus mencakup invoice yang masih terutang, bukan hanya penjualan belum ditagih seperti perilaku sekarang.
- Pembayaran tetap dicatat sebagai pembayaran invoice HRD yang sudah ada, termasuk pembayaran parsial. Untuk laporan/pemakaian batas kredit, pembayaran invoice gabungan dialokasikan proporsional antar debitur sesuai bagian tagihan masing-masing.
- Saldo dapat ditautkan ke debitur terdaftar yang belum diarsipkan atau ke profil debitur baru. Profil baru disimpan dalam draft migrasi dan baru dibuat di master secara atomik saat **Selesaikan Migrasi**.
- Laporan tahunan mengikuti **tahun periode invoice**, bukan tahun cutover, walaupun tahun keduanya berbeda.

Implementasi tetap memakai draft per toko dan baru memposting catatan saldo awal permanen saat **Selesaikan Migrasi** (Handoff #5). Tidak membuat penjualan sintetis.

## 1. Cakupan

**Termasuk:** draft saldo awal per debitur; tambah/ubah/hapus dan hapus banyak; impor CSV dengan pratinjau dan validasi semua-atau-tidak; ringkasan dan konfirmasi tahap; helper `MigrationReceivableService::postReceivables` untuk Handoff #5; integrasi ke invoice, laporan piutang, serta pemakaian batas kredit; UI tahap `/migration/receivables`; test.

**Tidak termasuk:** penjualan sintetis; pembayaran tunai langsung per debitur di luar invoice HRD; pembuatan customer master sebelum penyelesaian migrasi; perubahan tanggal cutover manual (tanggal ditetapkan saat penyelesaian migrasi, sesuai Handoff #00); perubahan aturan harga/PPN untuk transaksi penjualan baru.

## 2. Temuan kode yang menjadi dasar

- `BillingService::generateInvoice` membuat satu invoice per periode tertutup, hanya dari penjualan `payroll_credit`; saat ini menolak periode tanpa penjualan. Baris `receivable_invoice_lines` wajib menunjuk `sale_id` unik.
- `BillingService::recordPayment` menerima pembayaran parsial pada invoice yang sudah diterbitkan/diserahkan, menolak jumlah di atas sisa invoice, dan mencatat penerimaan ke Kas Besar. Pembayaran tersimpan pada level invoice, bukan per debitur.
- `BillingService::annualReport` menyusun billed dan paid per debitur dari invoice lines; tax dan pembayaran invoice dialokasikan proporsional. Laporan menampilkan billed, paid, outstanding, dan jumlah sales.
- `CustomerService` sekarang menghitung `credit_used` dari `sales.total` berstatus kredit yang `billing_period_id`-nya null. Invoice terutang tidak mengurangi batas kredit setelah sales ditagihkan; perilaku ini harus diperluas untuk memenuhi keputusan di atas.
- `customers` memiliki nomor debitur unik per toko. `customer_credit_limits` berisi riwayat batas kredit per customer. Periode tagihan memiliki satu periode open per toko; invoice dibatasi satu per periode.

## 3. Aturan bisnis dan validasi

- Satu debitur hanya memiliki satu baris saldo awal per migrasi. Nilai wajib lebih dari nol, maksimal dua desimal. Debitur dengan saldo nol tidak dibuatkan baris.
- Draft menerima debitur terdaftar yang belum diarsipkan atau profil baru dengan seluruh field profil Data Debitur: nomor debitur, KTP, nama, telepon, alamat KTP, domisili, perusahaan, jabatan, departemen, status karyawan, tanggal mulai bekerja, nama/telepon HRD, dan nama/telepon atasan langsung. Profil baru tidak membuat record master sebelum penyelesaian migrasi. Nomor debitur/KTP duplikat pada master atau draft, serta nomor debitur terdaftar yang diarsipkan, menghasilkan galat.
- Saldo lama dicatat sebesar total utang yang masih harus dibayar pada cutover. Tidak perlu tanggal transaksi lama; tanggal yang dipakai adalah `cutover_date` migrasi (tanggal WIB saat penyelesaian).
- Konfirmasi tahap memerlukan minimal satu baris, atau pernyataan eksplisit **Tidak ada piutang awal**. Perubahan data setelah konfirmasi mengembalikan tahap ke `draft`.
- Saldo permanen dibebankan ke periode pertama yang ditutup setelah cutover, termasuk periode yang sedang open pada tanggal cutover. Pengaitan harus terjadi satu kali saja. Periode tersebut dapat menghasilkan invoice saldo-awal-saja.
- Saldo awal tidak dikenai pajak ulang. Untuk invoice campuran, `total` adalah penjualan kredit beserta pajaknya ditambah nilai saldo awal; `tax_amount` hanya pajak dari penjualan kredit. Rincian saldo awal ditampilkan sebagai komponen tersendiri, bukan sale line.
- Pembayaran invoice dialokasikan proporsional berdasarkan porsi tagihan bruto tiap debitur. Pembulatan harus deterministik dan total alokasi harus sama dengan jumlah pembayaran yang dialokasikan.
- Pemakaian kredit debitur = penjualan kredit yang belum masuk periode tagihan + bagian saldo invoice yang belum lunas. Saldo awal yang belum masuk invoice dihitung langsung; setelah masuk invoice, sumber saldo awal tidak boleh dihitung lagi secara terpisah. Invoice cancelled tidak dihitung.
- Semua query dan mutasi dibatasi `store_id`; semua tulis memerlukan `migration.manage` dan status `in_progress`. Status `completed` read-only.

## Keputusan implementasi yang telah dikonfirmasi

- Debitur terdaftar harus belum diarsipkan pada saat pemilihan/impor maupun validasi ulang ketika posting. Profil baru disimpan hanya pada draft dan dibuat saat posting. Skema Data Debitur terbaru tidak lagi menyimpan kolom status.
- Laporan tahunan mengelompokkan saldo awal berdasarkan tahun `billing_periods.period_month` dari invoice, bukan `cutover_date`.

## 4. Bagian A — Backend

### 4.1 Skema

Migration baru, tanpa mengubah migration lama:

- `data_migration_receivable_lines`: draft per `migration_id` dan nilai saldo; `customer_id` nullable untuk profil baru, dengan seluruh field profil tersimpan pada draft. Unique per customer terdaftar, nomor debitur, dan KTP dalam satu migrasi.
- Kolom konfirmasi tahap piutang pada `data_migrations` (mis. `receivables_confirmed_at`).
- `customer_opening_receivables`: saldo yang sudah diposting, dengan `store_id`, `migration_id`, `customer_id`, nilai, `cutover_date`, dan referensi periode/invoice saat ditagihkan. Unique per migrasi/debitur.
- `receivable_invoice_opening_lines`: hubungan saldo awal dengan invoice, termasuk `customer_id` dan nominal yang ditagihkan. Setiap saldo awal hanya boleh tertaut ke satu invoice.

Pertahankan `receivable_invoice_lines.sale_id` wajib dan unik; jangan mengubah arti sale line untuk menampung saldo non-penjualan. Tambahkan indeks/FK yang sesuai dan constraint nominal positif.

### 4.2 Service, tahap, endpoint

- `MigrationReceivableService`: list, create/update/delete satu, delete banyak, import preview/import, summary, confirm, dan `postReceivables(User $actor, int $storeId, int $migrationId, string $cutoverDate): array`.
- `postReceivables` dipanggil Handoff #5 di dalam transaksi penyelesaian. Validasi ulang draft; buat customer baru beserta saldo permanen secara atomik dengan tanggal cutover; validasi ulang customer terdaftar; dan menolak posting ganda. Bila tahap dikonfirmasi kosong, hasil posting kosong yang sah.
- Perluas `BillingService` agar saat periode pertama eligible ditutup, saldo awal yang belum ditagihkan dialokasikan ke periode tersebut. Pembuatan invoice menggabungkan saldo awal dan sales jika ada; saldo awal saja juga cukup untuk membuat invoice. Operasi harus transaksional dan mencegah sumber yang sama masuk invoice ganda.
- Perluas summary periode/customer tanpa mengubah arti `sales_count`; tampilkan jumlah dan nominal saldo awal terpisah.
- Perluas `annualReport` supaya saldo awal masuk laporan sejak cutover, menampilkan nominal saldo awal, menghitung outstanding serta alokasi pembayaran konsisten, dan tidak mengubah jumlah penjualan.
- Ekstrak/pakai helper alokasi tagihan invoice yang sama untuk laporan dan `CustomerService`, supaya pembayaran parsial, pajak penjualan, saldo awal, dan batas kredit memakai aturan proporsi/pembulatan yang identik.
- Perluas perhitungan pemakaian kredit di `CustomerService`; jaga isolasi toko dan hindari hitung ganda sebelum/sesudah saldo ditautkan ke invoice.
- Tambah tahap `receivables` berlabel **Piutang Debitur** pada satu katalog tahap backend. Lakukan perubahan itu bersama route/type/UI frontend di bagian 5 agar tidak ada tab yang mengarah ke halaman kosong.

Endpoint di `routes/api/migration.php`:

- `GET /api/migration/receivable-lines?q=&page=&per_page=`
- `GET /api/migration/receivable-customers?q=&page=&per_page=` (hanya debitur terdaftar yang belum diarsipkan)
- `POST /api/migration/receivable-lines` (satu baris atau `items[]`)
- `PATCH /api/migration/receivable-lines/{id}`
- `DELETE /api/migration/receivable-lines/{id}`
- `POST /api/migration/receivable-lines/delete` `{ ids: [] }`
- `POST /api/migration/receivable-lines/import-preview` dan `/import` dengan baris berisi seluruh field profil dan `amount`
- `GET /api/migration/receivables/summary`
- `POST /api/migration/receivables/confirm`

Semua endpoint tulis memakai `assertInProgress`; validasi memakai 422 dengan kunci baris dan nomor baris CSV. Konfirmasi dicatat melalui audit `migration.stage_confirm` dengan `stage: receivables`. Mutasi draft setelah konfirmasi mengembalikan state ke `draft`.

## 5. Bagian B — Frontend (`/migration/receivables`)

- Tambahkan `receivables` pada `MigrationStageKey`, pemetaan status/path, redirect tahap pertama yang belum dikonfirmasi, route, dan daftar tab. Urutan: Saldo Awal Kas Besar → Stok Awal → Piutang Debitur → Resume.
- Form tambah/ubah dapat memilih debitur terdaftar atau mengisi profil lengkap mengikuti Data Debitur, termasuk data HRD dan atasan. Tidak ada cetak/pengesahan dan tidak ada input tanggal cutover.
- Tabel draft menampilkan nomor debitur, nama, saldo awal; pencarian, edit, hapus dan hapus banyak.
- Impor CSV memuat 15 field profil dan `amount` (16 kolom; delimiter koma atau titik koma, desimal titik, BOM didukung). Sediakan pratinjau dan galat per nomor baris; batas 2.000 baris; impor bersifat semua-atau-tidak.
- Ringkasan menampilkan jumlah debitur dan total saldo awal. Sediakan **Tandai tahap selesai** dan opsi **Tidak ada piutang awal**.
- Tahap `completed` hanya-baca. Perubahan setelah konfirmasi meminta konfirmasi ulang sesuai pola tahap stok.
- UI berbahasa Indonesia, tanpa paragraf instruksi panjang. Jangan tampilkan atau kirim data pribadi customer yang tidak diperlukan.

## 6. Test dan validasi

Backend (`MigrationReceivableTest` dan test billing/customer terkait):

- CRUD dan konfirmasi dengan data serta konfirmasi kosong; perubahan setelah konfirmasi kembali ke draft; status/izin 403 atau 409; audit; isolasi toko.
- Tolak jumlah nol/negatif/format tidak valid, customer toko lain/tidak ditemukan, nomor debitur/KTP duplikat, dan impor parsial ketika satu baris gagal.
- Profil debitur baru tersimpan di draft tanpa membuat master, lalu `postReceivables` membuat master dan saldo dalam transaksi yang sama; validasi posting gagal tanpa menyisakan sebagian data.
- `postReceivables` memvalidasi ulang customer terdaftar/profil baru, mencatat tanggal cutover, tidak memposting dua kali, dan menangani tahap kosong.
- Saldo awal ditempatkan pada periode pertama yang ditutup setelah cutover; tidak masuk periode sebelum cutover; hanya tertaut ke satu invoice.
- Invoice campuran menghitung total benar dan tidak mengenakan pajak ulang pada saldo awal. Invoice saldo-awal-saja dapat dibuat dan dibayar melalui alur pembayaran yang ada.
- Laporan tahunan mencakup saldo awal sejak cutover, menampilkan breakdown-nya, mempertahankan `sales_count`, menghitung outstanding dan pembayaran parsial dengan alokasi deterministik.
- Batas kredit turun sesuai saldo awal, tetap turun setelah di-invoice, bertambah setelah pembayaran, dan tidak menghitung sumber saldo dua kali.

Frontend:

- Parser CSV profil lengkap untuk BOM, delimiter `;`/`,`, desimal titik, kolom salah, duplikat debitur/KTP, dan nomor baris galat.
- Status/redirect tahap memasukkan `receivables`; navigasi tidak memiliki tab/rute kosong.
- Form saldo menggunakan util uang dan mengirim string desimal tanpa float.

Validasi otomatis: backend terarah sebelumnya 28 test/411 assertions; test `MigrationReceivablesTest` terbaru 4/77 lulus, termasuk penundaan pembuatan profil master hingga posting dan impor profil lengkap; Pint file terkait lulus. Frontend typecheck, tes parser CSV (6/6), dan build lulus (peringatan chunk utama >500 kB); suite frontend penuh terakhir lulus 302/46 sebelum perluasan profil. UAT browser belum dilakukan dan Handoff #5 belum menghubungkan penyelesaian migrasi ke `postReceivables`.

## 7. Ketergantungan dan definisi selesai

- Handoff #1 menyediakan katalog tahap, status migrasi dan izin.
- Handoff #2/#3 menyediakan pola draft, konfirmasi, audit, serta posting tertunda.
- Handoff #5 harus memanggil `postReceivables` dalam transaksi penyelesaian, menetapkan tanggal cutover WIB, memasukkan piutang ke Resume, dan tidak menyelesaikan migrasi bila tahap belum dikonfirmasi.
- Handoff #5 tetap dikerjakan setelah #4.

Selesai bila Admin dapat menyusun/impor dan mengonfirmasi saldo awal per debitur, termasuk profil debitur baru dengan pembuatan master yang ditunda sampai penyelesaian; invoice periode pertama, Laporan Piutang, pembayaran, dan batas kredit konsisten; dan seluruh test terkait lulus.
