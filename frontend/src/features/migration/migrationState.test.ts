import { describe, expect, it } from 'vitest';
import type { MigrationStage } from '@/lib/api/types';
import { firstIncompleteMigrationPath, migrationStageIndicator } from './migrationState';

describe('migration stage navigation', () => {
  it('shows the status for each stage state', () => {
    expect(migrationStageIndicator('empty')).toBe('Kosong');
    expect(migrationStageIndicator('draft')).toBe('Draft');
    expect(migrationStageIndicator('confirmed')).toBe('✓');
  });

  it('opens the first stage not yet confirmed, or Resume when all are confirmed', () => {
    const stages: MigrationStage[] = [
      { key: 'cash', label: 'Saldo Awal', state: 'confirmed' },
      { key: 'stock', label: 'Stok Awal', state: 'draft' },
      { key: 'receivables', label: 'Piutang Debitur', state: 'empty' },
      { key: 'summary', label: 'Resume', state: 'empty' },
    ];
    expect(firstIncompleteMigrationPath(stages)).toBe('/migration/stock');
    expect(firstIncompleteMigrationPath(stages.map((stage) => stage.key === 'stock' ? { ...stage, state: 'confirmed' } : stage)))
      .toBe('/migration/receivables');
    expect(firstIncompleteMigrationPath(stages.map((stage) => ({ ...stage, state: 'confirmed' }))))
      .toBe('/migration/summary');
  });
});
