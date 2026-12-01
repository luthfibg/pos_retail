# HANDOFF MIGRASI DATA — 00: Gambaran, Keputusan Bersama, dan Urutan Kerja

Proyek: POS Retail SMK · Seri: Migrasi Data (indeks dari 5 handoff tahap) · Dibuat: 30 November 2026 · Status: siap dikerjakan mulai Handoff #1

## 0. Ringkasan untuk agent yang baru bergabung

Saat sebuah toko klien pindah dari sistem lama, dua hal harus masuk **tanpa** terbaca sebagai transaksi harian: **stok awal** dan **saldo Kas Besar awal**. Tanpa jalur khusus, setiap produk yang dimasukkan dengan stok 0 langsung memicu **PR otomatis** (pemantauan stok), dan PO tidak bisa dibayar karena Kas Besar masih Rp 0.

Seri ini membangun **grup menu "Migrasi Data"** di posisi paling atas sidebar, sebelum Dashboard: satu alur bertahap (UI tab-progress seperti halaman Permintaan Pembelian Admin) yang dipakai **sekali** saat implementasi di toko klien. Data diisi per tahap sebagai **draft**, diperiksa di tab **Resume**, lalu diposting **atomik** lewat tombol **Selesaikan Migrasi** yang memerlukan otorisasi Owner. Setelah itu grup menu dikunci dan akhirnya dihapus dengan tombol **Hapus Migrasi** (otorisasi Owner juga).

## 1. Urutan handoff

| # | Berkas | Isi | Bergantung pada |
|---|---|---|---|
| 1 | `HANDOFF_MIGRASI_01_fondasi-dan-kerangka.md` | Status migrasi, izin, penangguhan PR otomatis, grup menu, kerangka tab-progress, rute per tahap | — |
| 2 | `HANDOFF_MIGRASI_02_saldo-awal-kas-besar.md` | Tab 1: saldo awal Kas Besar dan saldo Kasir opsional per register (draft, konfirmasi, ledger, shift pertama, dan laporan) | #1 |
| 3 | `HANDOFF_MIGRASI_03_stok-awal.md` | Tab 2: stok awal (draft per baris, impor CSV, validasi, nilai persediaan) | #1 |
| 4 | `HANDOFF_MIGRASI_04_piutang-debitur-awal.md` | Tab 3 (opsional): **gerbang keputusan**, jangan dikodekan sebelum pengguna memutuskan | #1 |
| 5 | `HANDOFF_MIGRASI_05_resume-selesai-hapus.md` | Tab terakhir: resume, Selesaikan Migrasi, penguncian, Hapus Migrasi | #1 sampai #3 |

#2 dan #3 boleh paralel setelah #1 selesai. #5 dikerjakan terakhir.

## 2. Siklus status migrasi (sumber kebenaran: backend)

`not_started` → `in_progress` → `completed` → `removed`

- `not_started`: belum ada catatan migrasi. Grup menu tampil untuk pemegang izin; tab menampilkan tombol **Mulai Migrasi**. Toko yang tidak memerlukan migrasi dapat langsung **Hapus Migrasi** dari status ini (**ASUMSI-2**, lihat Handoff #5).
- `in_progress`: tab bisa diisi. **PR otomatis ditangguhkan** (lihat 3.1).
- `completed`: data sudah diposting. Semua endpoint tulis ditolak (409). Grup menu tampil **hanya-baca** dengan Resume dan satu tombol **Hapus Migrasi**.
- `removed`: akhir. Grup menu tidak tampil dan semua endpoint migrasi menolak kecuali `GET /api/migration/status` (yang mengembalikan `accessible: false`).

> **ASUMSI-1 (konfirmasi pengguna diperlukan).** Permintaan pengguna: grup "tidak dapat diakses setelah migrasi selesai, dengan satu tombol hapus migrasi yang memerlukan otorisasi password Owner", sementara tab terakhir punya tombol "Selesaikan migrasi" dengan otorisasi Owner. Dua tombol itu dibaca sebagai dua langkah: Selesaikan (memposting data) lalu Hapus (menutup akses permanen). Bila pengguna ternyata ingin satu langkah saja (Selesaikan langsung menyembunyikan grup), cukup menggabungkan transisi `completed` → `removed` di Handoff #5; tidak ada perubahan skema.

## 3. Keputusan bersama (berlaku untuk semua handoff)

### 3.1 PR otomatis ditangguhkan selama `in_progress`
Semua pemicu PR otomatis melewati **satu pintu**: `PurchaseRequisitionService::synchronizeAutomatic(User, int $storeId, ?array $productIds)` (dipanggil dari `ProductService`, `InventoryService`, `PurchaseOrderService`, `StockMonitoringSettingService`, dan lainnya). Tambahkan penjaga di awal metode itu: bila toko berstatus migrasi `in_progress`, kembalikan `null` tanpa menyentuh PR. Saat **Selesaikan Migrasi** (Handoff #5), panggil sinkronisasi **penuh** (`$productIds = null`) setelah status menjadi `completed`, sehingga hanya produk yang benar-benar di bawah ambang yang muncul di PR.

### 3.2 Model draft lalu posting atomik
Data tiap tab disimpan sebagai **draft** di tabel migrasi (bisa diubah dan dihapus bebas). Ledger Kas Besar dan saldo stok bersifat append-only, sehingga **tidak ada yang diposting sebelum Selesaikan Migrasi**. Dengan begitu salah ketik tidak perlu dikoreksi lewat entri pengganti, dan PR otomatis cukup dihitung sekali. Tiap tahap punya status `empty` → `draft` → `confirmed` (pengguna menekan **Tandai tahap selesai**; tahap boleh dikonfirmasi kosong bila memang tidak ada datanya, dengan pernyataan eksplisit).

### 3.3 Otorisasi Owner memakai mekanisme yang sudah ada
Jangan membuat jalur kredensial baru. Pakai pola `PurchaseOrderService::createMany`: akun Owner dari `PurchaseOrderOwnerSettingService::get($storeId)['owner']`, validasi `approver_user_id`/`approver_username`, lalu `ReauthService::assertProvided` dan `::confirm` (mode `password`, `key`, atau keduanya mengikuti `approval_auth_mode` toko). Izin yang diperiksa pada Owner: `migration.authorize` (baru). Bila akun Owner belum diatur di Pengaturan, tombol dinonaktifkan dengan pesan yang sama seperti dialog PO. Di frontend, ekstrak blok "Persetujuan Owner" dari `PurchaseOrderCreateDialog` menjadi komponen bersama (jangan salin).

### 3.4 Izin baru (`PermissionCatalog`)
- `migration.manage`: mengisi tahap, memulai migrasi. Diberikan ke Admin.
- `migration.authorize`: dicek pada **Owner sebagai pemberi otorisasi**. Tambahkan ke `PermissionCatalog::owner()`.
Verifikasi dulu bagaimana Admin menerima izin (kolom `Admin memiliki seluruh izin` di `docs/KEUANGAN.md`) dan perbarui test katalog/RBAC yang menghitung izin.

### 3.5 Hari bisnis dan zona waktu
`config('app.timezone')` adalah `UTC`; hari bisnis memakai WIB (`Asia/Jakarta`, lihat `PurchasingSupport`). **Tanggal cutover = tanggal WIB saat Selesaikan Migrasi ditekan**, tidak diinput (menghindari tanggal mundur). Simpan di catatan migrasi.

### 3.6 Per toko dan jejak audit
Semua data dan status per `store_id` (platform multi-toko, `StoreContext`). Setiap transisi dan konfirmasi tahap dicatat lewat `AuditLogger->log(action, entity_type, entity_id, after:, reason:, storeId:, actorId:)` dengan aksi `migration.start`, `migration.stage_confirm`, `migration.complete`, `migration.remove`.

### 3.7 Tanpa batch di antarmuka baru
Pengguna menyatakan konsep batch sudah dihapus. `InventoryService::openingBalance` di kode terbaru **masih menerima `batch_code`** dan `product_batches.is_opening`. UI migrasi **tidak boleh** menampilkan atau mengirim `batch_code`. Pastikan itu bukan sisa yang menimbulkan kebingungan; laporkan ke pengguna bila ditemukan perilaku batch yang masih aktif di jalur stok awal.

## 4. Kontrak API ringkas (rancangan; final di Handoff masing-masing)

| Method | Path | Izin | Keterangan |
|---|---|---|---|
| GET | `/api/migration/status` | login | Status, `accessible`, status per tahap, `blockers`. Dipanggil `AppLayout` untuk menu |
| POST | `/api/migration/start` | `migration.manage` | `not_started` → `in_progress` |
| PUT / POST | `/api/migration/cash`, `/cash/confirm` | `migration.manage` | Handoff #2 |
| GET/POST/PATCH/DELETE | `/api/migration/stock-lines…`, `/stock/confirm` | `migration.manage` | Handoff #3 |
| GET | `/api/migration/summary` | `migration.manage` | Handoff #5 |
| POST | `/api/migration/complete` | `migration.manage` + otorisasi Owner | Handoff #5 |
| POST | `/api/migration/remove` | `migration.manage` + otorisasi Owner | Handoff #5 |

Respons validasi memakai 422 `errors.<kunci>`; penolakan karena status memakai 409 dengan kunci `status`. Satu berkas route: `routes/api/migration.php` dimuat dari `routes/api.php` (konvensi di `docs/HANDOFF_POS_RETAIL_SMK.md` bagian 8).

## 5. Terverifikasi dari kode (30 November 2026, `rpos_1.zip`)

- `InventoryService::openingBalance` (± baris 360): satu dokumen `OPEN-…`, maksimal 200 baris per panggilan (`StoreOpeningBalanceRequest`), baris `product_id, qty, unit_cost?, expiry_date?, batch_code?, shelf_position_id?`; hanya produk **aktif** tanpa pergerakan stok selain `opening_balance`; lokasi = lantai toko aktif; memanggil sinkronisasi PR otomatis di akhir; audit `inventory.opening_balance`; rute `POST /api/inventory/opening-balances` dengan izin `inventory.opening_balance`. UI lama: `/inventory/opening` (`OpeningBalancePage`, `openingForm.ts`), tampil hanya bila pengaturan `show_opening_balance` aktif (default mati).
- Kas Besar = `fund_accounts` bertipe `main_cash` (nama "Kas Besar", dibuat `TenantProvisioner`). Ledger `fund_ledger_entries` append-only, saldo = `SUM(amount)` bertanda. Jenis entri yang dipakai sekarang: `deposit_in`, `deposit_out`, `shift_opening_addition`, `payroll_expense`, `operating_expense`, `purchase_order_payment`, `invoice_payment_in`, `sale_cash`. Komentar skema menyebut `opening`, tetapi **belum ada kode yang menulisnya**.
- `FinancialService::report`: `cash_in` = jumlah semua entri positif dalam periode, `cash_out` = jumlah entri negatif, `opening_balance` = saldo sebelum awal periode. Pembayaran PO dan biaya operasional ditolak bila melebihi saldo Kas Besar.
- Menu: `components/layout/nav.ts` (`NAV_GROUPS`, `getVisibleNavGroups`), ikon grup di `navIcons.ts` (kunci = label grup), `AppLayout.tsx` mengambil `settingsApi.inventoryMenus` untuk menyaring menu. Tab bergaya papan: `PurchaseBoardPage.tsx` (`role="tab"`, `aria-selected`, lencana jumlah).

## 6. Pertanyaan terbuka untuk pengguna

1. **ASUMSI-1** di atas (dua tombol: Selesaikan lalu Hapus) dan **ASUMSI-2** (Hapus Migrasi juga boleh dari `not_started` untuk toko tanpa migrasi).
2. **Piutang debitur awal**: lihat Handoff #4; model tagihan sekarang tidak punya tempat untuk saldo lama.
3. **Utang ke supplier awal**: sistem tidak punya buku utang supplier (hanya pembayaran per PO). **Di luar cakupan** seri ini kecuali pengguna meminta.
4. **Rekening bank**: PO tidak lagi terikat saldo rekening; tidak ada saldo awal rekening untuk dimigrasi.

## 7. Aturan kerja (ringkas, rujukan penuh di `docs/HANDOFF_POS_RETAIL_SMK.md` bagian 8)

- Tanpa mengubah migration lama; tabel baru lewat migration baru.
- Setiap tahap menyertakan service, controller, request, test, audit, dan pembaruan `docs/BACKEND_PROGRESS.md` / `docs/FRONTEND_PROGRESS.md` (periksa juga `docs/ROADMAP_PROGRESS.md`).
- Jangan menyatakan selesai sebelum test dijalankan; bila agent tidak punya PHP/Node, tandai 🟡 "belum dijalankan" dan minta pengguna menjalankan `php artisan test`, `npm run typecheck`, `npm test`.
- Tandai asumsi bisnis baru dengan `ASUMSI` dan laporkan; jangan improvisasi bila asumsi yang diverifikasi ternyata salah.
- UI: Bahasa Indonesia, minim teks deskriptif (panduan ada di halaman Panduan), tanpa panel pratinjau yang tidak diminta.
