import {
  DashboardSquare01Icon,
  DatabaseIcon,
  DatabaseImportIcon,
  HelpCircleIcon,
  Invoice01Icon,
  PackageIcon,
  Settings01Icon,
  ShoppingCart01Icon,
  Wallet01Icon,
} from '@hugeicons/core-free-icons';

/**
 * Ikon grup sidebar (Hugeicons gratis, gaya Stroke Rounded). Kunci = label grup di `nav.ts`.
 * Menu di dalam dropdown tidak diberi ikon. Nama ikon dicek dengan `node scripts/check-nav-icons.mjs`.
 */
export const NAV_GROUP_ICONS = {
  Dashboard: DashboardSquare01Icon,
  Pembelian: ShoppingCart01Icon,
  Inventory: PackageIcon,
  Penjualan: Invoice01Icon,
  Keuangan: Wallet01Icon,
  'Data Master': DatabaseIcon,
  'Migrasi Data': DatabaseImportIcon,
  Pengaturan: Settings01Icon,
  Panduan: HelpCircleIcon,
} as const;

export type NavGroupIconKey = keyof typeof NAV_GROUP_ICONS;

export function navGroupIcon(label: string): (typeof NAV_GROUP_ICONS)[NavGroupIconKey] | undefined {
  return label in NAV_GROUP_ICONS ? NAV_GROUP_ICONS[label as NavGroupIconKey] : undefined;
}
