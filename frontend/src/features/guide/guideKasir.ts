import type { GuideSection } from './guideContent';

/**
 * Panduan role Kasir. Aturan tulis sama dengan guideContent.ts: label dan langkah singkat, nama menu, tombol,
 * dan status persis seperti di layar. Hotkey layar Kasir bersumber dari PosPage.tsx; ubah keduanya bersamaan.
 */
export const KASIR_SECTIONS: GuideSection[] = [
  {
    id: 'mulai', group: 'mulai', title: 'Mulai',
    keywords: ['login', 'sandi', 'password', 'notifikasi', 'sidebar', 'menu', 'keluar'],
    blocks: [
      {
        kind: 'steps', title: 'Masuk dan keluar',
        items: [
          'Buka aplikasi, login dengan username dan sandi Kasir.',
          'Ganti sandi: tombol Ganti sandi di bawah sidebar.',
          'Keluar: tombol Keluar di bawah sidebar.',
        ],
      },
      {
        kind: 'table', title: 'Menu sidebar Kasir', head: ['Grup', 'Menu'],
        rows: [
          ['Dashboard', 'Dashboard'],
          ['Pembelian', 'Permintaan Pembelian'],
          ['Inventory', 'Penerimaan Barang, Stok Barang, Retur Barang, Pergerakan Stok'],
          ['Inventory (opsional)', 'Transfer Stok'],
          ['Penjualan', 'Kasir Jaga, Kasir, Data struk penjualan'],
          ['Data Master', 'Data Debitur'],
          ['Pengaturan', 'Pengaturan'],
          ['Panduan', 'Panduan'],
        ],
      },
      { kind: 'note', tone: 'info', text: 'Laporan keuangan, stok opname, harga, dan pengaturan toko dikelola Admin.' },
      {
        kind: 'list', title: 'Tanda di layar',
        items: [
          'Lonceng di kepala sidebar: notifikasi. Tandai semua terbaca tersedia di panel.',
          'Pengingat kedaluwarsa tampil di atas layar bila ada produk lewat atau mendekati kedaluwarsa. Tutup dengan ✕.',
        ],
      },
    ],
  },
  {
    id: 'alur-harian', group: 'mulai', title: 'Alur harian',
    keywords: ['alur', 'harian', 'rutinitas', 'checklist', 'shift'],
    blocks: [
      {
        kind: 'table', head: ['Kapan', 'Kerjakan'],
        rows: [
          ['Awal jaga', 'Kasir Jaga: pilih mesin kasir, cek Total saldo awal, Buka kasir jaga.'],
          ['Berjualan', 'Kasir: scan atau cari produk, pilih Tunai atau Kredit, Bayar (Ctrl + ENTER).'],
          ['Barang datang', 'Penerimaan Barang: Terima PO, isi jumlah bagus dan rusak.'],
          ['Stok menipis', 'Permintaan Pembelian: buka Permintaan otomatis, Ajukan ke Finance.'],
          ['Produk baru', 'Stok Barang: Produk baru. Harga dan status Aktif oleh Admin.'],
          ['Struk perlu dicetak ulang', 'Data struk penjualan: buka transaksi, Cetak SALINAN.'],
          ['Akhir jaga', 'Kasir Jaga: Mulai hitung kas, hitung uang laci, Tutup kasir jaga, Serahkan setoran.'],
        ],
      },
      { kind: 'note', tone: 'warn', text: 'Penjualan hanya bisa saat status kasir jaga Berjalan.' },
    ],
  },
  {
    id: 'dashboard', group: 'mulai', title: 'Dashboard',
    menu: { to: '/dashboard', label: 'Dashboard' },
    keywords: ['ringkasan', 'kartu', 'periode', 'tanggal'],
    blocks: [
      {
        kind: 'steps',
        items: [
          'Bawaan filter: tanggal 1 sampai akhir bulan berjalan.',
          'Ubah Tanggal awal dan Tanggal akhir bila perlu.',
          'Klik Terapkan.',
          'Klik kartu untuk membuka menunya.',
        ],
      },
      { kind: 'note', tone: 'info', text: 'Kartu hanya tampil untuk menu yang dapat Anda buka.' },
    ],
  },

  {
    id: 'permintaan-pembelian', group: 'pembelian', title: 'Permintaan Pembelian',
    menu: { to: '/purchase-requisitions', label: 'Permintaan Pembelian' },
    keywords: ['pr', 'permintaan', 'ajukan', 'finance', 'tunda', 'dikembalikan', 'stok menipis', 'otomatis'],
    blocks: [
      {
        kind: 'steps', title: 'Ajukan Permintaan',
        items: [
          'Buka Permintaan Pembelian. Daftar diperbarui otomatis tiap 30 detik; Perbarui daftar untuk memuat ulang.',
          'Filter Nomor Permintaan atau Status, klik Terapkan.',
          'Klik Detail pada Permintaan berstatus Draft.',
          'Periksa barang dan jumlah.',
          'Klik Ajukan ke Finance.',
        ],
      },
      {
        kind: 'steps', title: 'Permintaan Dikembalikan',
        items: [
          'Buka Detail Permintaan Dikembalikan; baca Riwayat pemeriksaan.',
          'Barang yang belum perlu: klik Tunda, lalu konfirmasi Tunda barang. Barang pindah ke Permintaan otomatis berikutnya.',
          'Klik Ajukan ke Finance untuk barang yang tersisa.',
        ],
      },
      {
        kind: 'list', title: 'Aturan',
        items: [
          'Permintaan otomatis berlabel Otomatis · pemantauan stok.',
          'Dibuat untuk produk Aktif dengan stok ≤ ambang dan Jumlah isi ulang > 0.',
          'Produk yang sudah tercakup Permintaan atau PO aktif tidak diminta ulang.',
          'Permintaan otomatis tidak dapat diubah atau dibatalkan manual.',
          'Retur barang rusak ikut membuat Permintaan otomatis.',
          'PO dibuat Admin atau Finance, bukan Kasir.',
        ],
      },
      {
        kind: 'table', title: 'Status Permintaan', head: ['Status', 'Arti'],
        rows: [
          ['Draft', 'Belum diajukan; Anda dapat mengajukan'],
          ['Belum Diperiksa', 'Menunggu pemeriksaan Finance'],
          ['Disetujui', 'Siap dibuat PO'],
          ['Dikembalikan', 'Dikembalikan dengan catatan'],
          ['Ditolak', 'Tidak dilanjutkan'],
          ['Selesai dipesan', 'Seluruh jumlah sudah dipesan'],
          ['Dibatalkan', 'Dibatalkan'],
        ],
      },
    ],
  },

  {
    id: 'penerimaan-barang', group: 'inventory', title: 'Penerimaan Barang',
    menu: { to: '/goods-receipts', label: 'Penerimaan Barang' },
    keywords: ['terima po', 'penerimaan', 'gr', 'surat jalan', 'faktur', 'rusak', 'kedaluwarsa', 'lampiran'],
    blocks: [
      {
        kind: 'steps', title: 'Terima PO',
        items: [
          'Bagian Pemesanan diterima: cari Nomor PO, klik Cari.',
          'Klik Terima PO pada PO yang barangnya tiba.',
          'Isi Nomor surat jalan dan Nomor faktur.',
          'Tiap barang: isi Barang bagus dan Barang rusak. Lihat Sisa pesanan PO.',
          'Isi Tanggal kedaluwarsa untuk produk berlacak kedaluwarsa.',
          'Isi Catatan penerimaan (opsional), klik Lanjutkan.',
          'Ada barang rusak: halaman Retur Barang terbuka untuk dicetak atau ditutup.',
        ],
      },
      {
        kind: 'steps', title: 'Data Penerimaan Barang',
        items: [
          'Cari Nomor penerimaan, klik Cari.',
          'Klik Detail / Proses untuk melihat dokumen.',
          'Tambah lampiran (JPEG, PNG, WebP, atau PDF; maks. 10 MB).',
          'Dokumen berstatus draft: klik Posting ke stok, lalu Konfirmasi posting.',
        ],
      },
      {
        kind: 'list', title: 'Aturan',
        items: [
          'Penerimaan satu kali per PO. Dokumen langsung diposting ke stok.',
          'Barang bagus + rusak tidak boleh melebihi Sisa pesanan PO.',
          'Barang bagus masuk stok jual. Barang rusak dicatat keluar dan menjadi retur.',
          'Tanggal kedaluwarsa wajib untuk produk berlacak dan tidak boleh sudah lewat.',
          'PO yang dapat diterima berstatus Disetujui, Dikirim, atau Sebagian diterima.',
        ],
      },
    ],
  },
  {
    id: 'stok-barang', group: 'inventory', title: 'Stok Barang',
    menu: { to: '/products', label: 'Stok Barang' },
    keywords: ['produk', 'sku', 'barcode', 'kartu stok', 'menunggu harga', 'kedaluwarsa', 'min stok', 'kritis'],
    blocks: [
      {
        kind: 'steps', title: 'Cari dan lihat stok',
        items: [
          'Cari nama, SKU, atau barcode.',
          'Filter Semua kategori dan Semua status.',
          'Klik Stok untuk kartu stok produk (barang bagus, barang rusak, riwayat masuk-keluar).',
          'Lihat riwayat pergerakan membuka Pergerakan Stok untuk produk itu.',
        ],
      },
      {
        kind: 'steps', title: 'Produk baru',
        items: [
          'Klik Produk baru.',
          'Isi Nama produk. SKU dan barcode boleh kosong (otomatis).',
          'Pilih Supplier (wajib), Kategori, Satuan.',
          'Isi Batas minimum, Batas kritis, Jumlah isi ulang.',
          'Centang Lacak tanggal kadaluarsa bila produk memiliki kedaluwarsa.',
          'Simpan. Klik Tambah lagi atau Selesai.',
        ],
      },
      {
        kind: 'list', title: 'Aturan',
        items: [
          'Produk baru berstatus Menunggu harga dan belum bisa dijual.',
          'Admin menetapkan harga dan mengaktifkan produk.',
          'SKU dan barcode tidak dapat diubah setelah dibuat.',
          'Mengubah data produk dan melihat Harga Modal hanya Admin.',
          'Jumlah isi ulang 0: Permintaan otomatis tidak dibuat.',
        ],
      },
      {
        kind: 'table', title: 'Tanda stok', head: ['Tanda', 'Arti'],
        rows: [
          ['Hampir habis', 'Stok ≤ Batas minimum'],
          ['Kritis', 'Stok di bawah Batas kritis'],
          ['Hampir kedaluwarsa', 'Mendekati tanggal kedaluwarsa'],
          ['Fast Moving / Slow Moving', 'Kecepatan perputaran stok'],
          ['Menunggu harga', 'Belum bisa dijual'],
        ],
      },
    ],
  },
  {
    id: 'retur-barang', group: 'inventory', title: 'Retur Barang',
    menu: { to: '/supplier-returns', label: 'Retur Barang' },
    keywords: ['retur', 'supplier', 'rusak', 'kembali'],
    blocks: [
      {
        kind: 'steps',
        items: [
          'Stok Barang: centang produk yang diretur (supplier harus sama).',
          'Klik Retur (jumlah produk terpilih). Form Buat Retur Barang terbuka.',
          'Pilih Supplier.',
          'Isi Jumlah barang (maks. sesuai stok tersedia).',
          'Isi Catatan bila perlu.',
          'Klik Buat Retur.',
          'Detail retur: Cetak atau Tutup.',
        ],
      },
      {
        kind: 'list', title: 'Aturan',
        items: [
          'Retur langsung mengurangi stok.',
          'Retur membuat Permintaan otomatis sesuai jumlah retur.',
          'Retur barang rusak dari Penerimaan Barang muncul otomatis di daftar.',
          'Cari retur lewat Nomor dokumen, klik Terapkan.',
        ],
      },
    ],
  },
  {
    id: 'transfer-stok', group: 'inventory', title: 'Transfer Stok',
    menu: { to: '/inventory/transfers', label: 'Transfer Stok' },
    keywords: ['transfer', 'lokasi', 'gudang', 'rak', 'pindah'],
    blocks: [
      { kind: 'note', tone: 'info', text: 'Menu hanya tampil jika tersedia untuk toko. Pengaturan tampil/sembunyi menu sudah dihapus.' },
      {
        kind: 'steps',
        items: [
          'Klik Buat transfer.',
          'Pilih Lokasi asal dan Lokasi tujuan.',
          'Isi produk dan jumlah, simpan sebagai Draft.',
          'Buka Detail, lalu posting.',
        ],
      },
      { kind: 'note', tone: 'info', text: 'Draft belum mengubah stok. Stok berubah setelah diposting.' },
    ],
  },
  {
    id: 'pergerakan-stok', group: 'inventory', title: 'Pergerakan Stok',
    menu: { to: '/inventory/movements', label: 'Pergerakan Stok' },
    keywords: ['riwayat', 'movement', 'masuk', 'keluar', 'kartu stok'],
    blocks: [
      {
        kind: 'steps',
        items: [
          'Filter produk, Semua jenis, Dari tanggal, Sampai tanggal.',
          'Baca Waktu (WIB), Jenis, Produk, Kedaluwarsa, Arah, Qty, Oleh.',
        ],
      },
      {
        kind: 'table', title: 'Jenis', head: ['Jenis', 'Sumber'],
        rows: [
          ['Penerimaan barang', 'Penerimaan Barang'],
          ['Penjualan, Pembatalan penjualan', 'Kasir'],
          ['Retur ke supplier', 'Retur Barang'],
          ['Penempatan rak, Transfer', 'Transfer Stok'],
          ['Adjustment, Penghapusan (write-off)', 'Stok opname oleh Admin'],
        ],
      },
    ],
  },

  {
    id: 'kasir-jaga', group: 'penjualan', title: 'Kasir Jaga',
    menu: { to: '/shift', label: 'Kasir Jaga' },
    keywords: ['shift', 'buka', 'tutup', 'hitung kas', 'saldo awal', 'endapan', 'setoran', 'laci', 'mesin kasir'],
    blocks: [
      {
        kind: 'steps', title: 'Buka kasir jaga',
        items: [
          'Buka Kasir Jaga. Form Belum ada kasir jaga berjalan tampil.',
          'Pilih Mesin kasir. Mesin yang tidak tersedia diberi alasan.',
          'Saldo awal terisi otomatis (dari endapan sebelumnya).',
          'Isi Penambahan saldo (Rp) bila menambah uang laci.',
          'Cek Total saldo awal, klik Buka kasir jaga.',
        ],
      },
      {
        kind: 'steps', title: 'Tutup kasir jaga',
        items: [
          'Klik Mulai hitung kas, lalu Mulai hitung. Penjualan baru diblokir.',
          'Hitung uang di laci, isi Total uang tunai terhitung (Rp).',
          'Isi Keterangan. Wajib bila ada selisih.',
          'Klik Tutup kasir jaga, lalu konfirmasi. Hitung ulang untuk memperbaiki angka.',
          'Layar Kasir jaga ditutup menampilkan ringkasan dan Endapan.',
        ],
      },
      {
        kind: 'steps', title: 'Serahkan setoran',
        items: [
          'Bagian Setoran akhir belum diserahkan: cek Setoran dan Endapan.',
          'Klik Serahkan setoran, lalu Konfirmasi penyerahan.',
          'Perbarui status setoran untuk melihat status terbaru.',
          'Klik Buka kasir jaga baru bila akan melanjutkan.',
        ],
      },
      {
        kind: 'list', title: 'Aturan',
        items: [
          'Penjualan hanya saat status Berjalan.',
          'Setoran akhir berstatus Draft harus diserahkan sebelum membuka kasir jaga berikutnya.',
          'Setoran = uang laci di atas endapan, dibulatkan ke bawah sesuai aturan Uang yang disisakan di laci.',
          'Endapan menjadi saldo awal kasir jaga berikutnya.',
          'Hitung uang tanpa melihat kas diharapkan (hitung buta).',
          'Admin memeriksa laporan kasir jaga; Finance atau Admin menerima setoran.',
        ],
      },
      {
        kind: 'table', title: 'Status kasir jaga', head: ['Status', 'Arti'],
        rows: [
          ['Berjalan', 'Dapat berjualan'],
          ['Penghitungan kas', 'Menghitung uang laci; penjualan diblokir'],
          ['Ditutup — menunggu pemeriksaan', 'Menunggu Admin'],
          ['Diperiksa', 'Selesai diperiksa'],
        ],
      },
      {
        kind: 'table', title: 'Status setoran', head: ['Status', 'Arti'],
        rows: [
          ['Draft — belum diserahkan', 'Serahkan setoran'],
          ['Diserahkan — menunggu Finance', 'Menunggu penerimaan'],
          ['Diterima Finance', 'Selesai'],
          ['Ada selisih — menunggu koreksi', 'Jumlah diterima berbeda'],
          ['Selisih dikoreksi', 'Selisih ditutup'],
        ],
      },
    ],
  },
  {
    id: 'kasir', group: 'penjualan', title: 'Kasir',
    menu: { to: '/pos', label: 'Kasir' },
    keywords: ['pos', 'jual', 'scan', 'barcode', 'keranjang', 'bayar', 'tunai', 'kredit', 'struk', 'kembalian', 'cetak', 'debitur'],
    blocks: [
      { kind: 'note', tone: 'warn', text: 'Buka kasir jaga dulu. Tanpa kasir jaga Berjalan, penjualan diblokir.' },
      {
        kind: 'steps', title: 'Jual tunai',
        items: [
          'Kolom Scan barcode atau cari produk sudah aktif.',
          'Scan barcode. Scan produk yang sama lagi menambah Qty 1.',
          'Atau ketik nama atau SKU, pilih dari daftar. Fokus pindah ke Qty baris itu.',
          'Ubah Qty bila perlu. Hapus baris dengan ✕.',
          'Tab Tunai: isi Uang diterima (Rp). Kembalian tampil otomatis.',
          'Klik Bayar (Ctrl + ENTER).',
          'Dialog Selesaikan transaksi: tekan ENTER atau klik Selesaikan transaksi.',
          'Dialog Cetak struk?: Cetak atau Lewati.',
          'Layar Transaksi tersimpan: klik Transaksi baru (ENTER).',
        ],
      },
      {
        kind: 'steps', title: 'Jual kredit potong gaji',
        items: [
          'Pilih tab Kredit potong gaji.',
          'Cari debitur lewat nama atau nomor debitur, pilih.',
          'Baca status kredit dan Sisa batas bulan ini.',
          'Scan atau cari produk seperti biasa.',
          'Klik Bayar (Ctrl + ENTER), lalu Selesaikan transaksi.',
        ],
      },
      {
        kind: 'steps', title: 'Kredit melebihi batas',
        items: [
          'Tombol berubah menjadi Minta pengecualian Admin.',
          'Tawarkan tunai dulu: klik Kembali ke tunai.',
          'Bila tetap kredit, Admin mengisi Username Admin dan Password Admin sendiri.',
          'Admin mengisi Catatan pengecualian (wajib), klik Setujui dan proses.',
        ],
      },
      {
        kind: 'steps', title: 'Koreksi keranjang',
        items: [
          'Hapus satu baris: ✕ pada baris, atau Shift + F2 untuk baris terakhir.',
          'Kosongkan semua: Kosongkan keranjang (F2).',
          'Ganti mode bayar lewat tab Tunai atau Kredit potong gaji.',
        ],
      },
      {
        kind: 'list', title: 'Aturan',
        items: [
          'Harga, diskon, PPN, dan total dihitung server. Total tampil setelah Menghitung total….',
          'Produk yang sedang diskon ditandai label Diskon (persen) di daftar pencarian dan di keranjang: harga asli dicoret, harga diskon dan jumlah hemat tampil. Struk mencantumkan persen dan nama diskon per barang.',
          'Produk Menunggu harga atau Nonaktif tidak dapat dijual.',
          'Maks. 100 baris per transaksi. Qty maks. 99.999, maks. 3 desimal.',
          'Peringatan Stok tidak cukup tampil pada baris yang melebihi stok.',
          'Uang diterima tidak boleh kurang dari total.',
          'Kredit hanya untuk debitur berstatus Kredit tersedia.',
          'Tombol Layar penuh menyembunyikan sidebar. Keluar layar penuh untuk kembali.',
          'Struk memakai ukuran kertas dari Pengaturan.',
        ],
      },
      {
        kind: 'steps', title: 'Koneksi terputus saat bayar',
        items: [
          'Pesan Hasil transaksi belum diketahui muncul; keranjang dikunci.',
          'Klik Kirim ulang. Aman, transaksi tidak ganda.',
          'Jangan membuat transaksi baru sebelum berhasil terkirim.',
        ],
      },
      {
        kind: 'list', title: 'Penjualan ditutup',
        items: [
          'Penjualan ditutup: opname. Seluruh toko sedang opname oleh Admin.',
          'Sebagian produk ditutup: opname. Produk tertentu belum dapat dijual.',
          'Penjualan dapat dilanjutkan setelah opname selesai.',
        ],
      },
    ],
  },
  {
    id: 'hotkey', group: 'penjualan', title: 'Hotkey layar Kasir',
    menu: { to: '/pos', label: 'Kasir' },
    keywords: ['hotkey', 'shortcut', 'keyboard', 'enter', 'ctrl', 'f2', 'shift', 'pintasan', 'tombol'],
    blocks: [
      {
        kind: 'table', title: 'Pintasan utama', keys: true, head: ['Tombol', 'Fungsi', 'Di mana'],
        rows: [
          ['Ctrl + ENTER', 'Bayar. Menjadi Minta pengecualian Admin bila kredit melebihi batas', 'Layar Kasir, keranjang berisi'],
          ['F2', 'Kosongkan keranjang', 'Layar Kasir, keranjang berisi'],
          ['Shift + F2', 'Hapus baris yang terakhir ditambahkan', 'Layar Kasir, keranjang berisi'],
        ],
      },
      {
        kind: 'table', title: 'ENTER menurut posisi kursor', keys: true, head: ['Tombol', 'Fungsi', 'Di mana'],
        rows: [
          ['ENTER', 'Tambah produk: barcode persis, atau hasil pertama pencarian', 'Kolom Scan barcode atau cari produk (terisi)'],
          ['ENTER', 'Lompat ke Qty barang yang terakhir ditambahkan', 'Kolom cari kosong, keranjang berisi'],
          ['ENTER', 'Pindah ke Uang diterima (Tunai) atau kembali ke kolom cari (Kredit)', 'Kolom Qty'],
          ['ENTER', 'Kembali ke kolom cari untuk produk berikutnya', 'Kolom Uang diterima'],
          ['ENTER', 'Simpan transaksi', 'Dialog Selesaikan transaksi'],
          ['ENTER', 'Cetak struk', 'Dialog Cetak struk?'],
          ['ENTER', 'Mulai transaksi baru', 'Layar Transaksi tersimpan'],
        ],
      },
      {
        kind: 'steps', title: 'Alur cepat tanpa mouse',
        items: [
          'Scan barcode, atau ketik nama lalu ENTER.',
          'ENTER pada kolom cari kosong untuk mengubah Qty; ketik Qty, ENTER.',
          'Tunai: ketik Uang diterima, ENTER.',
          'Ctrl + ENTER untuk Bayar.',
          'ENTER untuk menyimpan, ENTER untuk Cetak, ENTER untuk Transaksi baru.',
        ],
      },
      {
        kind: 'list', title: 'Catatan',
        items: [
          'Ctrl + ENTER dan F2 berlaku dari kolom mana pun di layar Kasir.',
          'Shift + F2 tidak berulang bila ditahan.',
          'F2, Shift + F2, dan Ctrl + ENTER tidak aktif saat transaksi diproses.',
          'Hotkey tidak aktif saat dialog Melebihi batas kredit terbuka.',
          'Dialog Selesaikan transaksi hanya menerima ENTER. Esc tidak menutupnya; klik Batal.',
          'Tombol layar menampilkan hotkeynya: Bayar (Ctrl + ENTER), Kosongkan keranjang (F2).',
        ],
      },
    ],
  },
  {
    id: 'data-struk', group: 'penjualan', title: 'Data struk penjualan',
    menu: { to: '/sales', label: 'Data struk penjualan' },
    keywords: ['struk', 'penjualan', 'salinan', 'cetak ulang', 'tunai', 'kredit'],
    blocks: [
      {
        kind: 'steps',
        items: [
          'Isi Nomor struk, Status Pembayaran (Tunai atau Kredit potong gaji), Transaksi dari dan sampai.',
          'Klik Terapkan filter. Bersihkan mengosongkan filter.',
          'Klik transaksi untuk Detail penjualan.',
          'Klik Cetak SALINAN untuk cetak ulang.',
        ],
      },
      {
        kind: 'list', title: 'Aturan',
        items: [
          'Cetak ulang selalu berlabel SALINAN dan tercatat.',
          'Struk tidak memiliki status atau pembatalan.',
          'Kasir hanya melihat struk transaksinya sendiri.',
          'Ukuran struk perangkat tampil di atas halaman; ubah di Pengaturan.',
        ],
      },
    ],
  },

  {
    id: 'data-debitur', group: 'master', title: 'Data Debitur',
    menu: { to: '/customers', label: 'Data Debitur' },
    keywords: ['debitur', 'karyawan', 'kredit', 'batas kredit', 'arsip'],
    blocks: [
      {
        kind: 'steps',
        items: [
          'Cari nama atau nomor induk.',
          'Pilih tab Debitur aktif atau Arsip.',
          'Klik Detail untuk melihat ringkasan dan status kredit.',
        ],
      },
      {
        kind: 'table', title: 'Status kredit', head: ['Status', 'Arti'],
        rows: [
          ['Batas belum diisi', 'Kredit belum dapat dipakai'],
          ['Kredit tersedia', 'Dapat memakai kredit sesuai sisa batas bulan ini'],
          ['Batas habis', 'Tawarkan tunai; pengecualian oleh Admin'],
          ['Diarsipkan', 'Tidak dapat dipilih untuk transaksi baru'],
        ],
      },
      {
        kind: 'list', title: 'Aturan',
        items: [
          'Kasir hanya mencari dan memilih debitur terdaftar.',
          'Pendaftaran, perubahan data, batas kredit, dan arsip oleh Admin.',
        ],
      },
    ],
  },

  {
    id: 'pengaturan', group: 'pengaturan', title: 'Pengaturan',
    menu: { to: '/cashier-settings', label: 'Pengaturan' },
    keywords: ['printer', 'struk', 'kertas', 'cetak uji', '58', '76', '80', 'thermal', 'dot matrix'],
    blocks: [
      {
        kind: 'steps', title: 'Printer struk',
        items: [
          'Buka Pengaturan.',
          'Pilih Jenis dan lebar kertas: 58 mm thermal, 76 mm dot matrix, atau 80 mm thermal.',
          'Klik Cetak uji.',
          'Printer siap bila teks terbaca dan tidak terpotong.',
        ],
      },
      {
        kind: 'list', title: 'Aturan',
        items: [
          'Pilihan tersimpan otomatis di browser perangkat ini.',
          'Dipakai untuk struk transaksi dan cetak ulang.',
          'Atur ulang di tiap perangkat kasir.',
        ],
      },
    ],
  },

  {
    id: 'istilah', group: 'referensi', title: 'Istilah',
    keywords: ['istilah', 'glosarium', 'arti'],
    blocks: [
      {
        kind: 'table', head: ['Istilah', 'Arti'],
        rows: [
          ['Kasir Jaga', 'Sesi kerja kasir pada satu mesin kasir (shift)'],
          ['Saldo awal', 'Uang di laci saat kasir jaga dibuka'],
          ['Endapan', 'Uang yang disisakan di laci saat kasir jaga ditutup'],
          ['Setoran', 'Uang laci di atas endapan yang diserahkan ke Finance'],
          ['Selisih', 'Uang terhitung dikurangi uang yang diharapkan'],
          ['Debitur', 'Karyawan pembeli kredit potong gaji'],
          ['Kredit potong gaji', 'Penjualan yang ditagihkan ke HRD, tanpa uang tunai'],
          ['Pengecualian', 'Persetujuan Admin untuk kredit melebihi batas'],
          ['Permintaan (PR)', 'Permintaan pembelian barang'],
          ['PO', 'Purchase Order ke supplier'],
          ['Penerimaan (GR)', 'Dokumen penerimaan barang dari PO'],
          ['Menunggu harga', 'Produk baru yang belum diberi harga Admin'],
          ['FEFO', 'Barang yang lebih dulu kedaluwarsa dijual lebih dulu'],
          ['SALINAN', 'Label cetak ulang struk'],
        ],
      },
    ],
  },
  {
    id: 'masalah', group: 'referensi', title: 'Jika bermasalah',
    keywords: ['masalah', 'error', 'tidak bisa', 'nonaktif', 'ditolak', 'troubleshooting'],
    blocks: [
      {
        kind: 'table', head: ['Gejala', 'Periksa'],
        rows: [
          ['Bayar nonaktif', 'Keranjang kosong, kasir jaga belum Berjalan, atau transaksi sedang diproses.'],
          ['Belum ada kasir jaga berjalan', 'Kasir Jaga: Buka kasir jaga.'],
          ['Kasir jaga sedang dihitung', 'Penjualan diblokir sampai kasir jaga ditutup.'],
          ['Produk tidak dapat dijual', 'Status Menunggu harga atau Nonaktif. Minta Admin.'],
          ['Stok tidak cukup', 'Kurangi Qty. Cek stok di Stok Barang.'],
          ['Uang diterima kurang', 'Isi nominal sama dengan atau lebih dari total.'],
          ['Kredit ditolak', 'Status kredit debitur: Batas belum diisi, Batas habis, Diarsipkan. Minta Admin.'],
          ['Penjualan ditutup: opname', 'Admin sedang opname. Tunggu sampai selesai.'],
          ['Hasil transaksi belum diketahui', 'Klik Kirim ulang. Jangan buat transaksi baru.'],
          ['Mesin kasir tidak tersedia', 'Dipakai kasir jaga lain. Pilih mesin lain atau minta Admin.'],
          ['Tidak dapat Buka kasir jaga baru', 'Serahkan setoran akhir yang masih Draft.'],
          ['Struk terpotong atau tidak tercetak', 'Pengaturan: Jenis dan lebar kertas, lalu Cetak uji.'],
          ['Terima PO ditolak', 'Bagus + rusak melebihi Sisa pesanan PO, atau Tanggal kedaluwarsa belum diisi.'],
          ['Tidak ada akses', 'Role Anda tidak berhak. Hubungi Admin.'],
        ],
      },
    ],
  },
];
