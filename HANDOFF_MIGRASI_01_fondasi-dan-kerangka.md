# HANDOFF MIGRASI #1 — Fondasi: Status, Izin, Penangguhan PR Otomatis, Grup Menu, Kerangka Tab

Proyek: POS Retail SMK · Seri: Migrasi Data (Handoff #1 dari 5) · Dibuat: 30 November 2026 · Status: siap dikerjakan · Baca dulu: `HANDOFF_MIGRASI_00_gambaran-dan-urutan.md`

## 0. Ringkasan

Membangun fondasi yang dipakai semua tahap berikutnya: catatan status migrasi per toko, izin, penangguhan PR otomatis selama migrasi, grup menu **Migrasi Data** (di bawah **Data Master**, di atas **Pengaturan**), dan **kerangka tab-progress** dengan satu halaman per tahap. Isi tahap (kas, stok, resume) **belum** dibangun di sini; tiap tab hanya halaman kerangka.

## 1. Cakupan

**Termasuk:** migration + model status; `MigrationService`/`MigrationGate`; izin; penjaga PR otomatis; `GET /api/migration/status`, `POST /api/migration/start`; grup menu, ikon, rute, kerangka tab, entri panduan; test.

**Tidak termasuk:** data kas/stok (Handoff #2, #3), Resume dan transisi `completed`/`removed` (Handoff #5), piutang (Handoff #4).

## 2. Pemeriksaan awal wajib

1. Pola route dan izin: `routes/api/*.php` dimuat dari `routes/api.php`; middleware `can:<izin>`. Lihat `routes/api/purchasing.php` sebagai contoh.
2. Cara Admin memperoleh izin baru (`PermissionCatalog`, seeder, test RBAC yang menghitung izin) dan cara `can()` di frontend memperlakukan Admin.
3. Nama pembantu uji di `tests/Concerns` dan `SeededTestCase` (admin `admin` / `sandi-admin-123`, `makeUser`, `storeId()`).
4. Ikon Hugeicons: nama diverifikasi dengan `node scripts/check-nav-icons.mjs` (butuh `npm install`; bila tidak ada jaringan, tandai 🟡).
5. `guideContent.test.ts` mewajibkan setiap menu Admin terdokumentasi di panduan.

## 3. Bagian A — Backend

### 3.1 Tabel `data_migrations` (migration baru)
Satu baris per toko (`store_id` unik): `id`, `store_id`, `status` enum(`in_progress`,`completed`,`removed`), `started_by` dan `started_at` (**nullable**, karena Hapus Migrasi dari `not_started` membuat baris tanpa pernah mulai), `completed_by`, `completed_at`, `cutover_date` (date, null), `removed_by`, `removed_at`, `summary` (JSON, null), `created_at`. **Tidak ada baris = `not_started`.** Kolom dan tabel tahap ditambah migration masing-masing handoff berikutnya.

### 3.2 `MigrationGate` (hanya baca, tanpa dependensi ke service lain)
`isInProgress(int $storeId): bool` dan `status(int $storeId): string`. Dipisah dari `MigrationService` agar `PurchaseRequisitionService` bisa memakainya tanpa dependensi melingkar. Boleh memoize per permintaan.

### 3.3 Penjaga PR otomatis
Di awal `PurchaseRequisitionService::synchronizeAutomatic(...)`: bila `MigrationGate::isInProgress($storeId)`, `return null`. Itu satu-satunya pintu semua pemicu PR otomatis, jadi tidak ada pemanggil yang diubah.

### 3.4 `MigrationService`
- `status(User, int $storeId): array` menyusun respons status (3.5).
- `start(User, int $storeId): array`: hanya dari `not_started`; membuat baris `in_progress`; audit `migration.start`. Dari status lain: 409 `status`.
- Pembantu `assertInProgress($storeId)` dan `assertWritable($storeId)` untuk handoff berikutnya (409 `status` bila tidak `in_progress`).

### 3.5 Bentuk respons `GET /api/migration/status`
```json
{ "data": {
  "status": "in_progress",
  "accessible": true,
  "started_at": "2026-11-30 03:00:00.000",
  "completed_at": null,
  "stages": [
    { "key": "cash",  "label": "Saldo Awal", "state": "empty" },
    { "key": "stock", "label": "Stok Awal",  "state": "empty" },
    { "key": "summary", "label": "Resume",   "state": "empty" }
  ],
  "can_complete": false,
  "blockers": []
} }
```
- `accessible`: `true` bila status ∈ {`not_started`, `in_progress`, `completed`} **dan** pengguna punya `migration.manage`; selain itu `false`. Endpoint ini **boleh dipanggil kapan saja** oleh pengguna login (frontend memakainya untuk menu) dan tidak boleh membocorkan data selain status.
- `stages[].state`: `empty` | `draft` | `confirmed`. Pada #1 semua `empty`; handoff #2/#3 mengisinya. Daftar tahap dibangun dari satu konstanta di backend agar Handoff #4 (piutang) cukup menambah satu entri.
- `can_complete` dan `blockers[]` diisi Handoff #5; di #1 selalu `false` dan `[]`.

### 3.6 Izin, route, audit
- Tambah `migration.manage` dan `migration.authorize` di `PermissionCatalog` (deskripsi Indonesia); `authorize` masuk `owner()`. Perbarui test RBAC/katalog.
- `routes/api/migration.php`: `GET status` (auth saja), `POST start` (`can:migration.manage`).

## 4. Bagian B — Frontend

### 4.1 Menu
- `nav.ts`: tambah grup `{ label: 'Migrasi Data', items: [{ to: '/migration', label: 'Migrasi Data', permission: 'migration.manage' }] }` **tepat setelah `Data Master` dan sebelum `Pengaturan`**. Perbarui komentar urutan di atas `NAV_GROUPS`.
- `getVisibleNavGroups`: tambah parameter ke-5 `migrationAccessible = false`; item `/migration` disaring bila `false`.
- `AppLayout.tsx`: ambil `migrationApi.status` (`queryKey: ['migration', 'status']`) dan teruskan `data?.accessible`. Pola sama dengan `inventoryMenus`; kegagalan memuat tidak boleh mematikan menu lain.
- `navIcons.ts`: ikon untuk `'Migrasi Data'` (verifikasi nama dengan skrip).

### 4.2 Rute per tahap
Bungkus dengan penjaga izin seperti rute `inventory/opening` di `router.tsx`:
`/migration` (redirect ke tahap pertama yang belum `confirmed`, atau ke `/migration/summary` bila semua selesai), `/migration/cash`, `/migration/stock`, `/migration/summary`. Muat malas (`LazyPage`). Setiap tahap punya URL sendiri sehingga bisa dibuka langsung.

### 4.3 Kerangka tab-progress (`features/migration/`)
- `MigrationLayout.tsx`: judul, deretan tab bernomor dengan indikator status (kosong / draft / ✓ terkonfirmasi) memakai pola `role="tab"` + `aria-selected` dari `PurchaseBoardPage.tsx`, tiap tab berupa `NavLink`. Tab tetap bebas diklik (tidak dikunci berurutan); Resume yang menegakkan kelengkapan.
- Status `not_started`: tiap tahap menampilkan satu kartu dengan tombol **Mulai Migrasi** (`POST /api/migration/start`), tanpa teks panjang. Status `completed`: tampilkan pita **Migrasi selesai** dan semua tahap hanya-baca (diisi di #5).
- Halaman tahap `CashStage`, `StockStage`, `SummaryStage`: kerangka kosong yang mengambil status; isi di handoff berikutnya.
- Tipe dan klien: `MigrationStatus`, `MigrationStage` di `lib/api/types.ts`; `migrationApi.status/start` di `endpoints.ts`.

### 4.3.1 Komponen bersama otorisasi Owner
Ekstrak blok "Persetujuan Owner" (nama Owner, password/kunci sesuai `approval_auth_mode`, pesan akun Owner belum diatur) dari `PurchaseOrderCreateDialog` ke komponen reusable. PO memakainya kembali (perilaku PO tidak boleh berubah). Dipakai Handoff #5.

### 4.4 Panduan
Tambah entri Admin untuk `/migration` di `guideContent.ts` (langkah singkat: Mulai Migrasi, urutan tab, aturan bahwa data diposting saat Selesaikan). Tanpa teks edukatif di UI.

## 5. Test

Backend (`MigrationFoundationTest`): penjaga PR (produk dengan `restock_quantity > 0` dan stok 0 **tidak** membuat PR otomatis saat `in_progress`, **membuat** saat bukan `in_progress`); `start` dari `not_started` berhasil, ulang → 409; tanpa `migration.manage` → 403; status tidak bocor lintas toko; `accessible` benar untuk tiap status; audit `migration.start` tercatat.
Frontend: `nav.test.ts` (urutan grup, tersembunyi bila `accessible=false`), `nav.roles.test.ts`, `navIcons.test.ts`, test pembantu status tahap, `guideContent.test.ts` tetap hijau.

## 6. Definisi selesai

- Grup **Migrasi Data** tampil di antara Data Master dan Pengaturan hanya untuk pemegang izin saat `accessible`.
- Tiga rute tahap terbuka dan menampilkan kerangka tab-progress.
- Selama `in_progress`, membuat produk atau mengubah stok tidak memicu PR otomatis.
- Test backend dan frontend ditulis dan dijalankan (atau ditandai 🟡 sesuai aturan); progres dicatat di dokumen progres.
