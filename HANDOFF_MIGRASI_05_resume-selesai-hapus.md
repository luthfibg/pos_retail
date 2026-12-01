# HANDOFF MIGRASI #5 — Tab Terakhir: Resume, Selesaikan Migrasi, Penguncian, Hapus Migrasi

Proyek: POS Retail SMK · Seri: Migrasi Data (Handoff #5 dari 5) · Dibuat: 30 November 2026 · Status: implementasi berjalan · Baca dulu: `HANDOFF_MIGRASI_00_gambaran-dan-urutan.md`

## 0. Ringkasan

Tab **Resume** merangkum semua tahap, memeriksa prasyarat, dan menyediakan tombol **Selesaikan Migrasi** (otorisasi Owner) yang **memposting seluruh draft secara atomik**: stok awal, saldo awal Kas Besar, saldo Kasir yang diisi per register, dan piutang debitur, lalu menghitung ulang PR otomatis. Saldo Kasir masuk ke akun Kas Kecil register masing-masing dan menjadi saldo pembukaan shift pertamanya bila belum ada riwayat shift. Integrasi piutang termasuk pembuatan master debitur baru yang masih berupa draft selama migrasi. Setelah selesai, semua tahap terkunci (hanya-baca) dan tersedia satu tombol **Hapus Migrasi** (otorisasi Owner) yang menutup akses grup menu secara permanen.

## 1. Cakupan

**Termasuk:** `GET /summary`, `POST /complete`, `POST /remove`; prasyarat dan `blockers`; penguncian; sinkronisasi PR penuh; UI Resume dan dua dialog otorisasi; pembaruan status `can_complete`/`blockers` di `GET /status`; panduan; test.

**Tidak termasuk:** perintah untuk membuka kembali migrasi (tidak dibuat; bila perlu pemulihan oleh developer, usulkan terpisah).

## 2. Pemeriksaan awal wajib

1. Pola otorisasi di `PurchaseOrderService::createMany`: pemeriksaan `approver_user_id`/`approver_username` terhadap Owner dari `PurchaseOrderOwnerSettingService`, mode `approval_auth_mode`, `ReauthService::assertProvided` lalu `confirm(username, password, 'migration.authorize', actor, key)`. **Otorisasi dilakukan sebelum transaksi**, seperti PO; kegagalan memakai pembatas percobaan yang sama.
2. `AuditLogger::log` mendukung `selfApproval` dan `actorId` (lihat pemakaian di `createMany`).
3. `data_migrations`: kolom `started_by`/`started_at` dibuat di Handoff #1. Bila perlu agar **Hapus Migrasi dari `not_started`** (ASUMSI-2) bisa membuat baris tanpa pernah mulai, buat migration baru yang menjadikannya nullable. Jangan ubah migration lama.
4. Bukti bahwa `InventoryService::openingBalance` dan `FinancialService::postOpeningCash` aman dipanggil di dalam satu transaksi luar (transaksi bersarang Laravel memakai savepoint). Uji dengan data > 200 baris stok.
5. Batas waktu eksekusi: perkirakan waktu posting untuk 2.000+ baris; bila lama, laporkan, jangan ubah desain tanpa persetujuan.

## 3. Keputusan

### 3.1 Prasyarat (`blockers`, kode dan pesan Indonesia)
`stage_cash_unconfirmed`, `stage_stock_unconfirmed`, `stage_receivables_unconfirmed`, `owner_not_set` (akun Owner belum diatur di Pengaturan), `main_cash_missing` (bukan tepat satu Kas Besar aktif), `store_location_missing` (lantai toko aktif tidak ada). Untuk tiap saldo Kasir yang diisi, `register_cash_account_missing` mengharuskan satu akun Kas Kecil aktif per register dan `cash_register_shift_open` mengharuskan shift register tersebut sudah ditutup. `can_complete = blockers kosong`. **Peringatan** (tidak menghalangi): sudah ada penjualan, shift, penerimaan barang, atau PO di toko ini ("operasional sudah berjalan; stok awal hanya diterima untuk produk tanpa pergerakan").

### 3.2 `POST /api/migration/complete` (izin `migration.manage`)
Body: kredensial Owner (`approver_username` wajib; `approver_user_id?`, `approver_password?`, `approver_key?`).
1. Otorisasi Owner (3.3 gambaran) **di luar transaksi**; izin yang dicek pada Owner: `migration.authorize`.
2. `DB::transaction`: kunci baris `data_migrations` (`lockForUpdate`) dan pastikan masih `in_progress` (kalau tidak: 409 `status`, mencegah klik ganda); hitung ulang `blockers` (422 `migration` bila tidak kosong).
3. `MigrationStockService::postStock` (Handoff #3), `FinancialService::postOpeningCash` dan `postOpeningRegisterCash` (Handoff #2), dan `MigrationReceivableService::postReceivables` (Handoff #4) dengan `cutover_date` = tanggal WIB saat ini.
4. Set `status = completed`, `completed_by/at`, `cutover_date`, dan **`summary` JSON** (nomor dokumen `OPEN-…`, jumlah baris dan produk, nilai persediaan, saldo kas, id entri ledger).
5. **Setelah status `completed`** (penjaga PR tidak lagi aktif), panggil `PurchaseRequisitionService::synchronizeAutomatic($actor, $storeId, null)` untuk **penyegaran penuh** PR otomatis.
6. Audit `migration.complete` dengan `approved_by` dan `selfApproval` bila pelaksana = Owner.
Kegagalan di langkah mana pun membatalkan semuanya; status tetap `in_progress` dan tidak ada ledger, stok, atau saldo piutang yang berubah. Respons: ringkasan `summary`.

### 3.3 Penguncian setelah `completed`
Semua endpoint tulis migrasi mengembalikan 409 kunci `status`. `GET` tahap tetap bisa (hanya-baca). Endpoint stok awal lama `/api/inventory/opening-balances` tidak diubah.

### 3.4 `POST /api/migration/remove` (izin `migration.manage`, otorisasi Owner yang sama)
- Diizinkan dari `completed`; juga dari `not_started` untuk toko yang **tidak memerlukan migrasi** (**ASUMSI-2**, konfirmasi pengguna). Dari `in_progress`: 409 `status` (selesaikan dulu).
- Efek: `status = removed`, `removed_by/at`; hapus baris draft (`data_migration_stock_lines`, nilai kas draft) **tanpa** menyentuh ledger/stok yang sudah diposting; pertahankan `summary`. Audit `migration.remove`.
- Setelah `removed`: `GET /status` mengembalikan `accessible: false`; endpoint migrasi lain 409 `status`. **Tidak ada jalur membuka kembali dari UI.**

## 4. Bagian A — Backend

- `MigrationService`: `summary`, `complete`, `remove`; `status()` memakai `blockers` untuk `can_complete`. `MigrationFinalizer` (opsional) bila logika posting perlu dipisah.
- Route: `GET /api/migration/summary`, `POST /api/migration/complete`, `POST /api/migration/remove`.
- Bentuk `GET /api/migration/summary`:
```json
{ "data": {
  "status": "in_progress",
  "cash":  { "state": "confirmed", "amount": "5000000.00", "registers": [] },
  "stock": { "state": "confirmed", "lines": 412, "products": 398, "inventory_value": "18250000.00", "active_products_without_stock": 12 },
  "blockers": [], "warnings": [],
  "can_complete": true,
  "receivables": { "state": "confirmed", "lines": 12, "customers": 12, "total": "850000.00" },
  "snapshot": null
} }
```
`snapshot` terisi (isi `summary` tersimpan) setelah `completed`.

## 5. Bagian B — Frontend (`/migration/summary`)

- Resume: ringkasan Saldo Awal Kas Besar dan saldo Kasir terisi, Stok Awal, dan Piutang Debitur dengan status, angka, dan tautan **Buka tahap**; daftar prasyarat dan tautan ke tempat memperbaiki (mis. Pengaturan untuk akun Owner); peringatan bila ada.
- Tombol **Selesaikan Migrasi** nonaktif selama `blockers` tidak kosong. Klik membuka dialog: angka akhir (kas, jumlah produk, nilai persediaan) + komponen otorisasi Owner bersama (Handoff #1, 4.3.1) + **Batal** / **Selesaikan Migrasi**. Galat otorisasi tampil di dialog tanpa menutupnya (kunci `approver_password` / `approver_key`).
- Setelah sukses: segarkan `['migration','status']`; Resume menampilkan `snapshot` (nomor dokumen `OPEN-…`, nilai) dan semua tab menjadi hanya-baca dengan pita **Migrasi selesai**.
- Status `completed`: tombol **Hapus Migrasi** (gaya bahaya) membuka dialog otorisasi Owner yang sama. Setelah sukses: segarkan status (grup menu hilang) lalu arahkan ke beranda (`HomeRedirect`). Untuk `not_started`, tombol **Hapus Migrasi** pada kartu **Mulai Migrasi** (ASUMSI-2).
- Penjaga rute: bila status `removed` atau `accessible: false`, akses langsung ke `/migration/*` dialihkan ke beranda tanpa pesan galat.
- Panduan Admin (`guideContent.ts`): tambah langkah Resume, Selesaikan, dan Hapus.

## 6. Test

Backend (`MigrationCompleteTest`): jalur sukses untuk posting kas, stok, dan piutang; summary/cutover date/audit; rollback seluruh posting jika sinkronisasi PR gagal; blockers; kredensial Owner/izin; `remove` dari `not_started`/`completed`, penolakan dari `in_progress`; klik ganda finalisasi dan endpoint tulis setelah completed. Lengkapi kasus PR ambang, isolasi toko, pembayaran PO, dan laporan saldo awal.
Frontend: pemetaan `blockers` ke daftar prasyarat, status tombol Selesaikan, perilaku dialog otorisasi (galat tidak menutup dialog), pengalihan setelah Hapus, penjaga rute, `nav.test.ts` untuk grup hilang saat `accessible=false`.

## 7. Risiko

- Waktu posting stok besar dalam satu transaksi: ukur; potongan 200 baris sudah menjadi batas bawaan `openingBalance`.
- Dua admin menekan Selesaikan bersamaan: ditangani `lockForUpdate` + pengecekan status.
- Pembatas percobaan kredensial Owner bersama dengan alur PO (5 kali salah): pesan galat tetap generik.

## 8. Definisi selesai

- Selesaikan Migrasi memposting stok awal dan saldo Kas Besar secara atomik dengan otorisasi Owner, lalu PR otomatis dihitung ulang sekali.
- Setelah selesai semua tahap terkunci; Hapus Migrasi (otorisasi Owner) menghilangkan grup menu secara permanen.
- Seluruh test seri ini dijalankan atau ditandai 🟡 sesuai aturan; dokumen progres dan panduan diperbarui.

## 9. Catatan implementasi (1 Desember 2026)

- API `summary`, `complete`, dan `remove` tersambung ke `MigrationFinalizer`; posting kas, stok, dan piutang dilakukan dalam transaksi yang sama. Refresh PR otomatis penuh dan audit berada sebelum commit transaksi.
- Resume menampilkan ringkasan, blocker/peringatan, otorisasi Owner, snapshot selesai, serta penghapusan; rute awal untuk toko `not_started` diarahkan ke Resume agar aksi Mulai/Hapus tersedia. Navigasi setelah penghapusan melalui `HomeRedirect`.
- Tes backend migrasi terarah: 37 test/387 assertions lulus; Pint terkait lulus. Typecheck, seluruh test frontend (304/46), dan build lulus; build masih memberi peringatan chunk utama >500 kB. Uji klik, isolasi toko, refresh PR berdasarkan ambang, pembayaran PO, dan laporan saldo awal masih perlu diverifikasi.
- Keputusan mengizinkan penghapusan dari `not_started` masih ditandai sebagai asumsi sesuai Handoff #00; belum ada konfirmasi eksplisit pengguna yang tercatat.
