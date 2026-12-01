import type { MigrationStage, MigrationStageKey, MigrationStatusCode } from '@/lib/api/types';

const STAGE_PATH: Record<MigrationStageKey, string> = {
  cash: '/migration/cash',
  catalog: '/migration/catalog',
  stock: '/migration/stock',
  receivables: '/migration/receivables',
  summary: '/migration/summary',
};

export function migrationStageIndicator(state: MigrationStage['state']): string {
  if (state === 'confirmed') return '✓';
  return state === 'draft' ? 'Draft' : 'Kosong';
}

export function firstIncompleteMigrationPath(stages: MigrationStage[]): string {
  const stage = stages.find((item) => item.state !== 'confirmed');
  return stage ? STAGE_PATH[stage.key] : '/migration/summary';
}

export function migrationEntryPath(status: MigrationStatusCode, stages: MigrationStage[]): string {
  return status === 'not_started' ? '/migration/summary' : firstIncompleteMigrationPath(stages);
}
