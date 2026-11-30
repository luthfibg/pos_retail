<?php

namespace App\Support;

/**
 * Daftar permission sistem (Paket 1 ditambah fitur lanjutan).
 * Admin memegang semua; Kasir memegang subset di cashier().
 * Catatan: `product.create` dan `reports.view` untuk Kasir dibatasi lebih lanjut di service
 * (produk baru berstatus pending_price; laporan hanya shift/stok sendiri).
 */
final class PermissionCatalog
{
    /** @return array<string, string> code => deskripsi */
    public static function all(): array
    {
        return [
            'user.manage' => 'Kelola pengguna',
            'role.manage' => 'Kelola role dan permission',
            'settings.manage' => 'Kelola pengaturan sistem',
            'audit_log.view' => 'Melihat audit log',
            'product.create' => 'Membuat produk baru (Kasir: status menunggu harga)',
            'product.update' => 'Mengubah data produk',
            'product.activate' => 'Mengaktifkan produk untuk dijual',
            'price.change' => 'Mengubah harga jual',
            'category.manage' => 'Kelola kategori produk',
            'supplier.manage' => 'Kelola supplier',
            'shelf_layout.manage' => 'Kelola denah rak',
            'shelf_layout.view' => 'Melihat denah rak',
            'inventory.view' => 'Melihat stok dan pergerakan stok',
            'inventory.opening_balance' => 'Memasukkan stok awal (dikendalikan matriks kewenangan stok)',
            'opname.view' => 'Melihat sesi stock opname',
            'opname.count' => 'Mencatat hitungan stock opname',
            'opname.create' => 'Memulai sesi stock opname',
            'opname.cancel' => 'Membatalkan sesi stock opname',
            'opname.settings.manage' => 'Mengubah pengaturan sesi stock opname',
            'opname.review' => 'Melihat pratinjau hasil stock opname',
            'opname.post' => 'Mengajukan atau memposting hasil stock opname',
            'opname.approve' => 'Menyetujui atau menolak hasil stock opname (Admin pada model sederhana atau Owner)',
            'opname.view_value' => 'Melihat nilai rupiah selisih stock opname',
            'discount.manage' => 'Kelola diskon',
            'customer.create' => 'Mendaftarkan debitur (khusus Admin)',
            'customer.archive' => 'Mengarsipkan debitur (khusus Admin)',
            'customer.update' => 'Mengubah data debitur (khusus Admin)',
            'customer.set_limit' => 'Menetapkan batas kredit debitur',
            'customer.select' => 'Memilih debitur di POS',
            'purchase_requisition.create' => 'Meneruskan PR stok otomatis',
            'purchase_requisition.finance_check' => 'Memeriksa Permintaan Pembelian',
            'purchase_requisition.approve' => 'Menyetujui PR (autentikasi ulang Owner)',
            'purchase_order.create' => 'Membuat Purchase Order',
            'purchase_order.send' => 'Mengirim PO ke supplier',
            'goods_receipt.create' => 'Mencatat penerimaan barang',
            'goods_receipt.verify_documents' => 'Memverifikasi surat jalan dan faktur',
            'supplier_return.create' => 'Mengelola retur supplier (dikendalikan matriks kewenangan stok)',
            'stock_transfer.create' => 'Membuat transfer stok',
            'inventory.adjust.approve' => 'Menyetujui write-off retur supplier',
            'sales.create' => 'Melakukan penjualan',
            'sales.credit_exception' => 'Memberi pengecualian kredit melebihi batas',
            'receipt.reprint' => 'Mencetak ulang struk (berlabel salinan)',
            'shift.open' => 'Membuka shift kas',
            'shift.close' => 'Menutup shift kas',
            'shift.review' => 'Meninjau shift dan selisih kas',
            'register.manage' => 'Mengelola mesin kasir toko',
            'float.propose' => 'Mengusulkan endapan kas',
            'float.configure' => 'Menetapkan kebijakan endapan kas',
            'cash_deposit.create' => 'Membuat setoran kasir',
            'cash_deposit.receive' => 'Menerima dan menghitung setoran',
            'billing_period.manage' => 'Mengatur periode tagihan',
            'billing_period.close' => 'Menutup periode tagihan',
            'invoice.generate' => 'Membuat invoice bulanan',
            'invoice.issue' => 'Menerbitkan invoice',
            'invoice.record_payment' => 'Mencatat pembayaran invoice dari HRD',
            'reports.view' => 'Melihat laporan',
            'reports.profit.view' => 'Melihat laporan laba',
            'financial.report.view' => 'Melihat laporan keuangan',
            'financial.transaction.create' => 'Mencatat pembayaran dan biaya keuangan',
            'migration.manage' => 'Mengelola migrasi data awal toko',
            'migration.authorize' => 'Mengotorisasi penyelesaian dan penghapusan migrasi data',
        ];
    }

    /** @return list<string> */
    public static function cashier(): array
    {
        return [
            'product.create',
            'shelf_layout.view',
            'inventory.view',
            'customer.select',
            'purchase_requisition.create',
            'goods_receipt.create',
            'stock_transfer.create',
            'sales.create',
            'receipt.reprint',
            'shift.open',
            'shift.close',
            'float.propose',
            'cash_deposit.create',
            'reports.view',
        ];
    }

    /**
     * Role sistem (global; penugasan per toko lewat user_roles). Model administrasi toko menentukan role mana yang dapat
     * ditugaskan (lihat AdminModelService). ASUMSI: pembagian di bawah mengikuti standar retail dan perlu dikonfirmasi klien.
     * `shift.review` dipakai juga sebagai tanda "boleh melihat data semua kasir" (struk, laporan, shift), sehingga dipegang
     * Owner, Finance, dan Accounting.
     *
     * @return array<string, array{description: string, codes: list<string>}>
     */
    public static function roles(): array
    {
        return [
            'Admin' => ['description' => 'Mengelola semua bagian toko pada pembagian tugas sederhana.', 'codes' => array_keys(self::all())],
            'Kasir' => ['description' => 'Melayani pelanggan dan menjalankan kegiatan kasir.', 'codes' => self::cashier()],
            'Owner' => ['description' => 'Pemilik toko: mengatur persetujuan dan aturan serta memantau kegiatan toko.', 'codes' => self::owner()],
            'Finance' => ['description' => 'Keuangan: memeriksa kasir jaga, menerima setoran, memeriksa permintaan pembelian, dan mengelola piutang.', 'codes' => self::finance()],
            'Purchasing' => ['description' => 'Pembelian: mengelola pemasok, pesanan pembelian, dan data barang.', 'codes' => self::purchasing()],
            'Accounting' => ['description' => 'Pembukuan: mengelola tagihan HRD, memeriksa dokumen penerimaan barang, dan melihat riwayat perubahan.', 'codes' => self::accounting()],
        ];
    }

    /** @return list<string> */
    public static function owner(): array
    {
        return [
            'user.manage', 'role.manage', 'settings.manage', 'audit_log.view',
            'product.activate', 'price.change', 'discount.manage',
            'shelf_layout.manage', 'shelf_layout.view', 'inventory.view', 'inventory.adjust.approve',
            'opname.view', 'opname.count', 'opname.create', 'opname.cancel', 'opname.settings.manage',
            'opname.review', 'opname.post', 'opname.approve', 'opname.view_value',
            'customer.select', 'customer.set_limit',
            'purchase_requisition.approve', 'sales.credit_exception', 'receipt.reprint',
            'migration.authorize',
            'shift.review', 'register.manage', 'float.configure', 'reports.view', 'reports.profit.view', 'financial.report.view',
        ];
    }

    /** @return list<string> */
    public static function finance(): array
    {
        return [
            'inventory.view', 'customer.select', 'customer.set_limit',
            'purchase_requisition.finance_check', 'shift.review', 'float.propose', 'cash_deposit.receive',
            'invoice.record_payment', 'financial.report.view', 'financial.transaction.create',
            'receipt.reprint', 'reports.view', 'reports.profit.view',
        ];
    }

    /** @return list<string> */
    public static function purchasing(): array
    {
        return [
            'product.create', 'product.update', 'category.manage', 'supplier.manage', 'shelf_layout.view', 'inventory.view',
            'purchase_requisition.create', 'purchase_order.create', 'purchase_order.send', 'reports.view',
        ];
    }

    /** @return list<string> */
    public static function accounting(): array
    {
        return [
            'inventory.view', 'opname.view', 'opname.view_value', 'goods_receipt.verify_documents', 'billing_period.manage', 'billing_period.close',
            'invoice.generate', 'invoice.issue', 'invoice.record_payment', 'audit_log.view', 'shift.review', 'reports.view',
            'reports.profit.view', 'financial.report.view', 'financial.transaction.create',
        ];
    }

    public static function module(string $code): string
    {
        return explode('.', $code, 2)[0];
    }
}
