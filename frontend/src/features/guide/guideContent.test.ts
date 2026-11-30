import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { NAV_GROUPS, getVisibleNavGroups } from '@/components/layout/nav';
import { SECTIONS } from '@/features/settings/settingsSections';
import {
  GUIDE_GROUPS, GUIDE_ROLES, GUIDES, groupSections, guideForRoles, sectionFromHash, sectionMatches,
  type GuideBlock,
} from './guideContent';

const admin = GUIDES.Admin!;
const kasir = GUIDES.Kasir!;

/** Izin bawaan Kasir (PermissionCatalog::cashier() + izin stok dari matriks kewenangan stok). */
const KASIR_PERMISSIONS = new Set([
  'product.create', 'shelf_layout.view', 'inventory.view', 'customer.select', 'purchase_requisition.create',
  'goods_receipt.create', 'supplier_return.create', 'stock_transfer.create', 'sales.create', 'receipt.reprint',
  'shift.open', 'shift.close', 'float.propose', 'cash_deposit.create', 'reports.view',
]);

function textsOf(block: GuideBlock): string[] {
  const own = 'title' in block && block.title ? [block.title] : [];
  if (block.kind === 'steps' || block.kind === 'list') return [...own, ...block.items];
  if (block.kind === 'table') return [...own, ...block.head, ...block.rows.flat()];
  return [block.text];
}

/** Semua menu sidebar yang dilihat role ini, dengan menu opsional Inventory diaktifkan. */
function visiblePaths(role: string): string[] {
  const menus = { show_opening_balance: true, show_stock_transfer: true };
  const everything = role === 'Admin';
  const can = (permission: string) => everything || KASIR_PERMISSIONS.has(permission);
  return getVisibleNavGroups(can, everything, menus, [role], everything)
    .flatMap((group) => group.items.map((item) => item.to))
    .filter((path) => path !== '/guide');
}

for (const guide of Object.values(GUIDES)) {
  const allTexts = guide.sections.flatMap((section) => [section.title, ...section.blocks.flatMap(textsOf)]);

  describe(`struktur panduan ${guide.role}`, () => {
    it('id bagian unik dan grup valid', () => {
      const ids = guide.sections.map((section) => section.id);
      expect(new Set(ids).size).toBe(ids.length);
      const groups = new Set(GUIDE_GROUPS.map((group) => group.id));
      for (const section of guide.sections) expect(groups.has(section.group)).toBe(true);
    });

    it('setiap bagian punya isi dan tidak ada baris kosong atau ganda', () => {
      for (const section of guide.sections) {
        expect(section.blocks.length, section.id).toBeGreaterThan(0);
        for (const block of section.blocks) {
          if (block.kind === 'steps' || block.kind === 'list') {
            expect(block.items.length, section.id).toBeGreaterThan(0);
            expect(new Set(block.items).size, `${section.id}: item ganda`).toBe(block.items.length);
            for (const item of block.items) expect(item.trim(), section.id).not.toBe('');
          }
          if (block.kind === 'table') {
            const keys = block.rows.map((row) => row.join('|'));
            expect(new Set(keys).size, `${section.id}: baris ganda`).toBe(keys.length);
            for (const row of block.rows) expect(row.length, `${section.id}: ${row[0]}`).toBe(block.head.length);
          }
        }
      }
    });

    it('teks tetap singkat (tanpa kalimat deskriptif panjang)', () => {
      for (const text of allTexts) expect(text.length, text).toBeLessThanOrEqual(160);
    });

    it('memakai istilah “stok produk”, bukan “saldo produk”', () => {
      for (const text of allTexts) expect(text.toLowerCase(), text).not.toContain('saldo produk');
    });
  });
}

describe('sinkron dengan aplikasi', () => {
  const navPaths = new Set(NAV_GROUPS.flatMap((group) => group.items.map((item) => item.to)));
  const settingsIds = new Set<string>(SECTIONS.map((section) => section.id));

  for (const guide of Object.values(GUIDES)) {
    it(`${guide.role}: setiap tautan menu mengarah ke menu yang ada di sidebar`, () => {
      for (const section of guide.sections) {
        if (!section.menu) continue;
        const [path] = section.menu.to.split('#');
        expect(navPaths.has(path ?? ''), `${section.id}: ${section.menu.to}`).toBe(true);
      }
    });

    it(`${guide.role}: tautan bagian Pengaturan memakai id bagian yang ada`, () => {
      for (const section of guide.sections) {
        const hash = section.menu?.to.split('#')[1];
        if (hash) expect(settingsIds.has(hash), `${section.id}: #${hash}`).toBe(true);
      }
    });

    it(`${guide.role}: setiap menu sidebar dijelaskan oleh satu bagian panduan`, () => {
      const documented = new Set(guide.sections.flatMap((section) => (section.menu ? [section.menu.to.split('#')[0]] : [])));
      for (const path of visiblePaths(guide.role)) expect(documented.has(path), path).toBe(true);
    });
  }

  it('Admin: setiap bagian layar Pengaturan tercantum di panduan', () => {
    const overview = admin.sections.find((section) => section.id === 'pengaturan');
    const rows = overview?.blocks.flatMap((block) => (block.kind === 'table' ? block.rows.map((row) => row[0]?.toLowerCase()) : [])) ?? [];
    for (const section of SECTIONS) expect(rows, section.title).toContain(section.title.toLowerCase());
  });
});

describe('hotkey layar Kasir', () => {
  const hotkey = kasir.sections.find((section) => section.id === 'hotkey');
  const documentedKeys = new Set(
    hotkey?.blocks.flatMap((block) => (block.kind === 'table' && block.keys ? block.rows.map((row) => row[0] ?? '') : [])) ?? [],
  );

  it('panduan memuat ENTER, Ctrl + ENTER, F2, dan Shift + F2', () => {
    for (const key of ['ENTER', 'Ctrl + ENTER', 'F2', 'Shift + F2']) expect(documentedKeys.has(key), key).toBe(true);
  });

  it('setiap aria-keyshortcuts di PosPage tercantum di panduan', () => {
    const source = readFileSync(join(process.cwd(), 'src/features/sales/PosPage.tsx'), 'utf8');
    const labels: Record<string, string> = { 'Control+Enter': 'Ctrl + ENTER', 'Shift+F2': 'Shift + F2', F2: 'F2', Enter: 'ENTER' };
    const used = new Set<string>();
    for (const line of source.split('\n').filter((text) => text.includes('aria-keyshortcuts'))) {
      for (const token of Object.keys(labels)) if (line.includes(token)) used.add(labels[token]!);
    }
    expect(used.size).toBeGreaterThan(0);
    for (const key of used) expect(documentedKeys.has(key), `PosPage memakai ${key}`).toBe(true);
  });
});

describe('akses dan pencarian', () => {
  it('role yang punya panduan dikenali, role lain tidak', () => {
    expect(GUIDE_ROLES).toContain('Admin');
    expect(GUIDE_ROLES).toContain('Kasir');
    expect(guideForRoles(['Kasir', 'Admin'])?.role).toBe('Kasir');
    expect(guideForRoles(['Admin'])?.role).toBe('Admin');
    expect(guideForRoles(['Finance'])).toBeNull();
    expect(guideForRoles([])).toBeNull();
  });

  it('pencarian mencocokkan judul, kata kunci, dan isi; kosong = semua', () => {
    const opname = admin.sections.find((section) => section.id === 'stok-opname')!;
    expect(sectionMatches(opname, '')).toBe(true);
    expect(sectionMatches(opname, 'OPNAME')).toBe(true);
    expect(sectionMatches(opname, 'pemutihan')).toBe(true);
    expect(sectionMatches(opname, 'invoice')).toBe(false);
  });

  it('pencarian “invoice” menemukan Laporan Piutang', () => {
    const hits = admin.sections.filter((section) => sectionMatches(section, 'invoice')).map((section) => section.id);
    expect(hits).toContain('laporan-piutang');
  });

  it('pencarian “f2” menemukan hotkey Kasir', () => {
    const hits = kasir.sections.filter((section) => sectionMatches(section, 'f2')).map((section) => section.id);
    expect(hits).toContain('hotkey');
    expect(hits).toContain('kasir');
  });

  it('pengelompokan mengikuti urutan grup dan membuang grup kosong', () => {
    const groups = groupSections(admin.sections.filter((section) => section.group === 'keuangan'));
    expect(groups.map((group) => group.id)).toEqual(['keuangan']);
    expect(groupSections(admin.sections).map((group) => group.id)).toEqual(GUIDE_GROUPS.map((group) => group.id));
    expect(groupSections(kasir.sections).map((group) => group.id)).not.toContain('keuangan');
  });

  it('hash bagian hanya valid untuk id yang ada', () => {
    expect(sectionFromHash('#stok-opname', admin.sections)).toBe('stok-opname');
    expect(sectionFromHash('#hotkey', kasir.sections)).toBe('hotkey');
    expect(sectionFromHash('#hotkey', admin.sections)).toBeNull();
    expect(sectionFromHash('', admin.sections)).toBeNull();
  });
});
