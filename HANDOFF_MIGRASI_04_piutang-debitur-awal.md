# HANDOFF MIGRASI #4 — Tab 3 (Opsional): Piutang Debitur Awal — GERBANG KEPUTUSAN

Proyek: POS Retail SMK · Seri: Migrasi Data (Handoff #4 dari 5) · Dibuat: 30 November 2026 · Status: **JANGAN DIKODEKAN sebelum pengguna memutuskan** · Baca dulu: `HANDOFF_MIGRASI_00_gambaran-dan-urutan.md`

## 0. Mengapa dokumen ini bukan perintah kerja

Toko klien yang memakai kredit karyawan kemungkinan membawa **piutang lama** dari sistem sebelumnya. Model tagihan sekarang **tidak punya tempat** untuk itu:

- `receivable_invoices` adalah **satu invoice gabungan per periode tagihan** (`billing_period_id` unik) untuk HRD.
- `receivable_invoice_lines` mengikat setiap baris ke **`sale_id` yang unik** (penjualan nyata) dan `customer_id`.
- Piutang yang belum ditagih diturunkan dari penjualan kredit; tidak ada saldo awal per debitur.

Jadi migrasi piutang bukan sekadar form: perlu model data baru yang ikut masuk ke penagihan dan laporan piutang. Itu keputusan bisnis, bukan tebakan agent.

## 1. Tugas agent saat ini

1. Baca `BillingService`, `ReportService` (laporan piutang), `CustomerService` (batas kredit dan pemakaian), tabel `customers`, `customer_credit_limits`, `billing_periods`, `receivable_invoices`, `invoice_payments`.
2. Tulis **usulan tertulis** (maksimal dua halaman) ke pengguna yang menjawab: bagaimana saldo awal per debitur akan (a) tampil di Laporan Piutang, (b) ikut masuk invoice periode pertama, (c) memengaruhi **batas kredit** yang tersisa di kasir, (d) dibayar dan dilunasi. Sertakan perkiraan perubahan skema.
3. Jangan menulis migration, endpoint, atau UI sebelum usulan disetujui.

## 2. Opsi yang akan diusulkan (bahan, bukan keputusan)

- **A. Tabel saldo awal per debitur** (`customer_opening_receivables`: debitur, jumlah, tanggal cutover). Ikut sebagai baris tambahan di invoice periode pertama dan dihitung dalam pemakaian batas kredit. Paling lengkap, perubahan skema dan penagihan paling besar.
- **B. Penjualan kredit sintetis** per debitur pada tanggal cutover (memakai `sales`). Kompatibel dengan struktur invoice sekarang, tetapi mencemari laporan penjualan dan HPP; **tidak disarankan**.
- **C. Tidak dimigrasi**: piutang lama ditagih di luar sistem. Nol pekerjaan; batas kredit mulai dari nol.

Bila pengguna memilih A atau B, handoff ini diganti dokumen kerja lengkap bergaya #2/#3 (draft per debitur, impor CSV, konfirmasi tahap, `postReceivables` untuk Handoff #5) dan **daftar tahap di backend** (satu konstanta, lihat Handoff #1, 3.5) bertambah satu entri.

## 3. Sampai keputusan keluar

Tab 3 **tidak ditampilkan**. Resume (Handoff #5) tidak memiliki baris piutang. Jangan membuat placeholder tab yang tidak bisa dipakai.
