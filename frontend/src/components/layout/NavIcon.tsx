import { HugeiconsIcon } from '@hugeicons/react';
import { navGroupIcon } from './navIcons';

/** Ikon dekoratif di sebelah label grup sidebar; teks label tetap menjadi nama yang dibaca pembaca layar. */
export function NavIcon({ label }: { label: string }) {
  const icon = navGroupIcon(label);
  if (!icon) return null;
  return (
    <span aria-hidden="true" className="flex shrink-0 items-center">
      <HugeiconsIcon icon={icon} size={18} color="currentColor" />
    </span>
  );
}
