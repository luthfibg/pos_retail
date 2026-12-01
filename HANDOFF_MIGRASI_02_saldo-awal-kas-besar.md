# HANDOFF MIGRASI #2 — Tab 1: Saldo Awal Kas Besar

Proyek: POS Retail SMK · Seri: Migrasi Data (Handoff #2 dari 5) · Dibuat: 30 November 2026 · Status: siap dikerjakan setelah Handoff #1 selesai · Baca dulu: `HANDOFF_MIGRASI_00_gambaran-dan-urutan.md`

## 0. Ringkasan

Tab pertama: admin mengisi **saldo awal Kas Besar** toko dan, bila perlu, saldo uang di tiap mesin kasir. Nilai Kas Besar wajib diisi; saldo tiap kasir opsional dan dapat dikosongkan. Draft dikonfirmasi lewat **Tandai tahap selesai**, lalu baru diposting ke ledger saat **Selesaikan Migrasi** (Handoff #5). Saldo kasir masuk ke akun Kas Kecil register masing-masing dan menjadi saldo pembukaan shift pertama bila belum ada riwayat shift.

## 1. Cakupan

**Termasuk:** kolom draft Kas Besar dan saldo opsional per register; endpoint simpan dan konfirmasi; pembantu posting `FinancialService::postOpeningCash` dan `postOpeningRegisterCash` (dipakai #5); aturan ledger; pengecualian di `FinancialService::report`; UI tab 1; test.

**Tidak termasuk:** memposting ke ledger saat tombol simpan (hanya saat Selesaikan, Handoff #5); saldo rekening bank (tidak dilacak sistem).

## 2. Pemeriksaan awal wajib

1. `fund_accounts` bertipe `main_cash` ("Kas Besar") dibuat `TenantProvisioner`; `FinancialService::mainCash()` privat. Verifikasi bahwa **tepat satu** Kas Besar aktif per toko dan putuskan cara `postOpeningCash` mengambilnya (metode baru di `FinancialService` supaya tidak membuka metode privat).
2. Terverifikasi: ledger `fund_ledger_entries(fund_account_id, entry_type, amount, ref_type, ref_id, occurred_at, created_by, note)` append-only; **belum ada** entri bertipe saldo awal; `report()` menghitung `cash_in` dari semua entri positif dalam periode.
3. Bagaimana kolom `occurred_at` diisi di tempat lain (UTC via `Carbon::now('UTC')`) dan bagaimana `boundaries()` mengubah periode WIB ke UTC.
4. Apakah ada test yang menegaskan jenis entri atau isi laporan yang terpengaruh perubahan `report()`.

## 3. Keputusan

- **Satu nilai** saldo awal Kas Besar per migrasi (`cash_amount` ≥ 0, maksimal 2 desimal, batas atas wajar). Nilai 0 sah **bila tahap dikonfirmasi**.
- Saldo Kasir disimpan per mesin/register (`cash_register_amounts`). Nominal kosong berarti saldo register itu tidak dimigrasikan; tiap nilai yang diisi (termasuk 0) dicatat pada akun Kas Kecil aktif milik register tersebut sebagai saldo pembukaan. Jika belum ada shift setelah cutover, saldo migrasi menjadi saldo pembukaan shift berikutnya; shift setelahnya tetap memakai `float_kept` terakhir.
- **Jenis entri ledger**: `entry_type = 'opening_balance'`, `ref_type = 'data_migration'`, `ref_id = id migrasi`, `amount` positif, `created_by` = pelaksana, `note` = catatan pengguna.
- **`occurred_at` = 1 detik sebelum awal hari cutover (00:00:00 WIB)**, dikonversi ke UTC. Alasan: `ledgerBalance('<', start)` mengabaikan entri yang tepat di `start`; dengan 1 detik lebih awal, saldo awal masuk ke `opening_balance` setiap laporan yang periodenya dimulai pada atau setelah tanggal cutover, sehingga `opening + in − out = closing` tetap benar.
- **`FinancialService::report` mengecualikan `entry_type = 'opening_balance'` dari `cash_in` dan `cash_out`** (tetap ikut `opening_balance`/`closing_balance`). Ini sabuk pengaman bila laporan mencakup hari sebelum cutover.
- Perubahan draft hanya saat `in_progress`; setelah konfirmasi, mengubah nilai otomatis mengembalikan tahap ke `draft`.

## 4. Bagian A — Backend

- Migration baru: tambah ke `data_migrations` kolom `cash_amount` DECIMAL(18,2) null, `cash_note` VARCHAR(255) null, `cash_confirmed_at` DATETIME(3) null, dan JSON `cash_register_amounts` untuk nominal per register.
- `MigrationCashService`: `save(User, storeId, amount, note, cash_registers)`, `confirm(User, storeId)`; keduanya `assertInProgress`; audit `migration.stage_confirm` (`stage: cash`). `confirm` menolak bila `cash_amount` masih null (isi 0 secara eksplisit).
- `FinancialService::postOpeningCash(User $actor, int $storeId, string $amount, string $cutoverDate, int $migrationId, ?string $note): ?int` — menulis satu entri bila `amount > 0` dan mengembalikan id entri (atau `null` bila 0). **Wajib dipanggil di dalam transaksi pemanggil.** Menolak bila entri `opening_balance` untuk toko ini sudah ada (cegah posting ganda).
- `FinancialService::postOpeningRegisterCash(...)` — menulis saldo positif ke akun Kas Kecil milik register yang dipilih, memakai tanggal cutover dan mencegah entri saldo awal ganda pada akun itu.
- Endpoint: `PUT /api/migration/cash` menerima `amount`, `note`, dan `cash_registers: [{ register_id, amount }]`; amount register nullable/kosong. `POST /api/migration/cash/confirm`. Respons tahap kas menyertakan daftar register dan nominalnya.
- 422 kunci: `amount`. 409 kunci: `status`.

## 5. Bagian B — Frontend (`/migration/cash`)

- Satu form: **Saldo Kas Besar** (wajib), input **Saldo Kasir** opsional per mesin kasir, **Catatan** opsional, tombol **Simpan** dan **Tandai tahap selesai**. Nilai kosong berarti tidak memigrasikan kasir tersebut.
- Setelah dikonfirmasi: tampil nilai dan tombol **Ubah** (mengembalikan ke draft). Pada status `completed`: hanya-baca.
- Indikator status tab 1 di `MigrationLayout` diperbarui dari `stages[].state`.
- Tipe/klien: `migrationApi.saveCash/confirmCash`. Hindari float: pakai util uang yang sudah ada (`moneyToCents`, `centsToMoney`).

## 6. Test

Backend (`MigrationCashTest`, `MigrationCompleteTest`, `ShiftTest`): simpan/ubah nominal per register dan nilai kosong; validasi presisi serta cakupan toko; konfirmasi dan pembukaan kembali draft; posting Kas Besar dan Kas Kecil saat finalisasi; saldo kasir tercermin pada register tersedia dan saldo pembukaan shift pertama; **laporan keuangan**: saldo awal Kas Besar tidak dihitung sebagai pemasukan.
Frontend: test pemformatan/validasi nilai uang dan pembantu status tahap.

## 7. Definisi selesai

- Admin dapat mengisi, mengubah, dan mengonfirmasi saldo awal Kas Besar serta saldo opsional per register di `/migration/cash`.
- `postOpeningCash` teruji dan siap dipakai Handoff #5; laporan keuangan tidak menghitung saldo awal sebagai pemasukan.
- Test dijalankan atau ditandai 🟡; progres dicatat.
