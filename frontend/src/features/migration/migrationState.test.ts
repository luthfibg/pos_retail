import { describe, expect, it } from 'vitest';
import type { MigrationStage } from '@/lib/api/types';
import { firstIncompleteMigrationPath, migrationEntryPath, migrationStageIndicator } from './migrationState';

describe('migration stage navigation', () => {
  it('shows the status for each stage state', () => {
    expect(migrationStageIndicator('empty')).toBe('Kosong');
    expect(migrationStageIndicator('draft')).toBe('Draft');
    expect(migrationStageIndicator('confirmed')).toBe('✓');
  });

  it('opens the first stage not yet confirmed, or Kesimpulan when all are confirmed', () => {
    const stages: MigrationStage[] = [
      { key: 'cash', label: 'Saldo Awal', state: 'confirmed' },
      { key: 'stock', label: 'Stok Awal', state: 'draft' },
      { key: 'receivables', label: 'Piutang Debitur', state: 'empty' },
      { key: 'summary', label: 'Kesimpulan', state: 'empty' },
    ];
    expect(firstIncompleteMigrationPath(stages)).toBe('/migration/stock');
    expect(firstIncompleteMigrationPath(stages.map((stage) => stage.key === 'stock' ? { ...stage, state: 'confirmed' } : stage)))
      .toBe('/migration/receivables');
    expect(firstIncompleteMigrationPath(stages.map((stage) => ({ ...stage, state: 'confirmed' }))))
      .toBe('/migration/summary');
  });

  it('routes an unconfirmed catalog stage to its new tab', () => {
    expect(firstIncompleteMigrationPath([
      { key: 'cash', label: 'Saldo Awal', state: 'confirmed' },
      { key: 'catalog', label: 'Supplier & Kategori', state: 'draft' },
      { key: 'stock', label: 'Produk & Stok Awal', state: 'empty' },
    ])).toBe('/migration/catalog');
  });

  it('opens Kesimpulan before migration starts so start and remove actions are available', () => {
    const stages: MigrationStage[] = [
      { key: 'cash', label: 'Saldo Awal', state: 'empty' },
      { key: 'stock', label: 'Stok Awal', state: 'empty' },
      { key: 'receivables', label: 'Piutang Debitur', state: 'empty' },
      { key: 'summary', label: 'Kesimpulan', state: 'empty' },
    ];

    expect(migrationEntryPath('not_started', stages)).toBe('/migration/summary');
    expect(migrationEntryPath('in_progress', stages)).toBe('/migration/cash');
  });
});
