import { ErrorNotice } from '@/components/ui/ErrorNotice';
import { useMigrationContext } from './MigrationLayout';

function Stage({ stageKey }: { stageKey: 'cash' | 'stock' | 'summary' }) {
  const { status, start, startPending, startError } = useMigrationContext();
  const stage = status.stages.find((item) => item.key === stageKey);
  if (!stage) return null;

  return (
    <section className="space-y-3 rounded-lg border border-slate-200 bg-white p-4">
      <h2 className="text-lg font-semibold">{stage.label}</h2>
      {status.status === 'not_started' ? (
        <>
          <ErrorNotice error={startError} />
          <button
            type="button"
            disabled={startPending}
            onClick={start}
            className="rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white disabled:opacity-60"
          >
            {startPending ? 'Memulai…' : 'Mulai Migrasi'}
          </button>
        </>
      ) : (
        <p className="text-sm text-slate-600">
          {status.status === 'completed' ? 'Tahap hanya-baca.' : 'Tahap migrasi.'}
        </p>
      )}
    </section>
  );
}

export function CashStage() {
  return <Stage stageKey="cash" />;
}

export function StockStage() {
  return <Stage stageKey="stock" />;
}

export function SummaryStage() {
  return <Stage stageKey="summary" />;
}
