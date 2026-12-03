/**
 * Daftar bagian layar Pengaturan. Satu sumber untuk: isi layar, indeks kategori, izin akses, dan pengalihan rute lama.
 * Izin hanya untuk tampilan; backend tetap penentu akhir.
 */
export type SectionId = 'store-name' | 'admin-model' | 'warehouse' | 'stock-monitoring' | 'purchase-order-owner' | 'bank-accounts' | 'stock-authority' | 'opname' | 'registers' | 'vat' | 'float-policy' | 'users' | 'approval-auth' | 'annual-receivable' | 'migration-reset';
export type GroupId = 'store' | 'inventory' | 'sales' | 'cash' | 'accounts' | 'billing';

export interface SettingsSection {
  id: SectionId;
  group: GroupId;
  title: string;
  description: string;
  permission: string | string[];
  keywords: string[];
  /** Bagian kecil terbuka sejak awal; daftar besar (diskon, pengguna) tertutup sampai dibuka. */
  defaultOpen: boolean;
  disabled?: boolean;
}

export const GROUPS: ReadonlyArray<{ id: GroupId; label: string }> = [
  { id: 'store', label: 'Toko' },
  { id: 'inventory', label: 'Inventory' },
  { id: 'sales', label: 'Penjualan & harga' },
  { id: 'cash', label: 'Kas' },
  { id: 'accounts', label: 'Akun' },
  { id: 'billing', label: 'Piutang' },
];

export const SECTIONS: ReadonlyArray<SettingsSection> = [
  {
    id: 'store-name', group: 'store', title: 'Nama toko', permission: 'settings.manage', defaultOpen: true,
    description: 'Hanya nama tampilan yang berubah; kode, ID, mata uang, dan zona waktu tetap.',
    keywords: ['nama', 'identitas', 'retail', 'toko'],
  },
  {
    id: 'migration-reset', group: 'store', title: 'Reset migrasi data', permission: 'migration.manage', defaultOpen: true,
    description: 'Balikkan kas/stok dan hapus piutang migrasi yang belum ditagih; perlu autentikasi Owner dan ditolak bila datanya sudah dipakai.',
    keywords: ['migrasi', 'reset', 'saldo awal', 'stok awal'],
  },
  {
    id: 'admin-model', group: 'store', title: 'Pembagian tugas toko', permission: 'settings.manage', defaultOpen: false, disabled: true,
    description: 'Pilih apakah tugas toko dikelola Admin/Kasir atau dibagi ke peran khusus.',
    keywords: ['role', 'peran', 'owner', 'finance', 'purchasing', 'accounting', 'admin'],
  },
  {
    id: 'warehouse', group: 'store', title: 'Gudang', permission: 'settings.manage', defaultOpen: false, disabled: true,
    description: 'Aktifkan lokasi stok terpisah untuk penerimaan dan transfer; menonaktifkan fitur tidak menghapus riwayat.',
    keywords: ['lokasi', 'stok', 'transfer'],
  },
  {
    id: 'stock-monitoring', group: 'store', title: 'Pemantauan stok', permission: 'settings.manage', defaultOpen: true,
    description: 'Atur batas stok; sistem membuat atau memperbarui draf pembelian saat stok mencapai atau turun di bawah batas.',
    keywords: ['inventory', 'stok', 'minimum', 'menipis', 'pembelian', 'restock', 'isi ulang', 'permintaan otomatis'],
  },
  {
    id: 'purchase-order-owner', group: 'store', title: 'Pemilik toko untuk persetujuan pembelian', permission: 'settings.manage', defaultOpen: false,
    description: 'Pilih Owner yang menyetujui permintaan pembelian dan tercantum pada pesanan (PO).',
    keywords: ['nama owner', 'owner', 'nama', 'akun', 'persetujuan', 'pembelian', 'purchase order', 'po'],
  },
  {
    id: 'bank-accounts', group: 'store', title: 'Rekening bank', permission: 'settings.manage', defaultOpen: false,
    description: 'Kelola maksimal lima rekening untuk PO, termasuk yang nonaktif; saldo tidak dicatat atau diperiksa aplikasi.',
    keywords: ['bank', 'rekening', 'purchase order', 'pembelian', 'nomor rekening'],
  },
  {
    id: 'stock-authority', group: 'store', title: 'Akses untuk mengelola stok', permission: 'settings.manage', defaultOpen: false,
    description: 'Atur peran untuk tiap kegiatan stok; akses Gudang mengikuti status fitur dan izin khusus pengguna tetap berlaku.',
    keywords: ['inventory', 'opname', 'adjustment', 'penerimaan', 'transfer', 'stok eksisting toko', 'wewenang', 'role'],
  },
  {
    id: 'opname', group: 'inventory', title: 'Penghitungan stok', permission: 'opname.settings.manage', defaultOpen: true,
    description: 'Atur pengingat, tampilan jumlah stok sistem, dan syarat persetujuan hasil hitung.',
    keywords: ['inventory', 'stok', 'stock opname', 'hitung buta', 'selisih', 'ambang persetujuan'],
  },
  {
    id: 'vat', group: 'sales', title: 'PPN', permission: 'settings.manage', defaultOpen: true,
    description: 'Atur tarif, cara hitung, dan tanggal berlaku PPN; tagihan HRD mengikuti PPN pada struk.',
    keywords: ['pajak', 'pkp', 'tarif', 'invoice'],
  },
  {
    id: 'float-policy', group: 'cash', title: 'Uang yang disisakan di laci', permission: 'float.configure', defaultOpen: true,
    description: 'Tentukan uang yang disisakan di laci dan disetorkan saat kasir jaga ditutup.',
    keywords: ['endapan', 'laci', 'setoran', 'kas', 'shift'],
  },
  {
    id: 'registers', group: 'cash', title: 'Mesin kasir', permission: 'register.manage', defaultOpen: true,
    description: 'Kelola mesin dan laci kas; kasir menggunakan mesin yang kosong dan tiap mesin memiliki saldo sendiri.',
    keywords: ['register', 'laci', 'mesin', 'kasir jaga', 'shift'],
  },
  {
    id: 'users', group: 'accounts', title: 'Pengguna', permission: 'user.manage', defaultOpen: false,
    description: 'Kelola akun, peran, akses, dan status pengguna.',
    keywords: ['akun', 'sandi', 'password', 'role', 'kasir', 'username'],
  },
  {
    id: 'approval-auth', group: 'accounts', title: 'Cara mengonfirmasi persetujuan',
    permission: ['settings.manage', 'user.manage', 'purchase_requisition.approve', 'inventory.adjust.approve', 'sales.credit_exception'],
    defaultOpen: true,
    description: 'Atur metode persetujuan dan kunci pribadi; pengelola hanya melihat status kunci.',
    keywords: ['owner', 'admin', 'kunci', 'kode', 'passphrase', 'password', 'approval'],
  },
  {
    id: 'annual-receivable', group: 'billing', title: 'Laporan piutang tahunan', permission: 'settings.manage', defaultOpen: false,
    description: 'Tentukan bulan dan tanggal cetak laporan piutang tahunan.',
    keywords: ['piutang', 'tutup tahun', 'cetak', 'tanggal'],
  },
];

/** Izin yang membuka layar Pengaturan (salah satu cukup). */
export const SETTINGS_PERMISSIONS: string[] = Array.from(new Set(SECTIONS.flatMap((section) =>
  Array.isArray(section.permission) ? section.permission : [section.permission],
)));

/** Rute lama menuju bagian yang sesuai, agar bookmark dan tautan lama tetap bekerja. */
export const LEGACY_REDIRECTS: Record<string, SectionId> = {
  '/settings/admin-model': 'admin-model',
  '/settings/warehouse': 'warehouse',
  '/settings/stock-authority': 'stock-authority',
  '/settings/vat': 'vat',
  '/settings/float-policy': 'float-policy',
  '/users': 'users',
};

export function visibleSections(can: (permission: string) => boolean, query = ''): SettingsSection[] {
  const needle = query.trim().toLowerCase();
  return SECTIONS.filter((section) => {
    const permissions = Array.isArray(section.permission) ? section.permission : [section.permission];
    if (!permissions.some(can)) return false;
    if (needle === '') return true;
    return [section.title, section.description, ...section.keywords].some((text) => text.toLowerCase().includes(needle));
  });
}

export function groupSections(sections: SettingsSection[]): Array<{ id: GroupId; label: string; sections: SettingsSection[] }> {
  return GROUPS.flatMap((group) => {
    const inGroup = sections.filter((section) => section.group === group.id);
    return inGroup.length > 0 ? [{ ...group, sections: inGroup }] : [];
  });
}

export function sectionFromHash(hash: string, sections: SettingsSection[]): SectionId | null {
  const id = hash.replace(/^#/, '');
  return sections.find((section) => section.id === id)?.id ?? null;
}
