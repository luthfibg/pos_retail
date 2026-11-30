import { useEffect, useState, type FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { ErrorNotice } from '@/components/ui/ErrorNotice';
import { Field, inputCls } from '@/components/ui/Field';
import { LocalDecimalInput } from '@/components/ui/LocalDecimalInput';
import { migrationApi } from '@/lib/api/endpoints';
import { formatRupiah } from '@/lib/format';
import { buildMigrationCashInput, validateMigrationCash } from './migrationCashForm';
import { useMigrationContext } from './MigrationLayout';
import { MigrationStockStage } from './MigrationStockStage';

function Stage({ stageKey }: { stageKey: 'summary' }) {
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
  const { status, start, startPending, startError } = useMigrationContext();
  const stage = status.stages.find((item) => item.key === 'cash');
  const queryClient = useQueryClient();
  const [amount, setAmount] = useState(stage?.amount ?? '');
  const [note, setNote] = useState(stage?.note ?? '');
  const [editing, setEditing] = useState(stage?.state !== 'confirmed');

  useEffect(() => {
    setAmount(stage?.amount ?? '');
    setNote(stage?.note ?? '');
  }, [stage?.amount, stage?.note]);

  useEffect(() => {
    setEditing(status.status !== 'completed' && stage?.state !== 'confirmed');
  }, [stage?.state, status.status]);

  const save = useMutation({
    mutationFn: migrationApi.saveCash,
    onSuccess: async () => {
      setEditing(true);
      await queryClient.invalidateQueries({ queryKey: ['migration', 'status'] });
    },
  });
  const confirm = useMutation({
    mutationFn: migrationApi.confirmCash,
    onSuccess: async () => {
      setEditing(false);
      await queryClient.invalidateQueries({ queryKey: ['migration', 'status'] });
    },
  });

  if (!stage) return null;

  const values = { amount, note };
  const errors = validateMigrationCash(values);
  const input = buildMigrationCashInput(values);
  const hasUnsavedChanges = input === null
    || input.amount !== (stage.amount ?? null)
    || input.note !== (stage.note ?? null);
  const readOnly = status.status === 'completed';

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (input) save.mutate(input);
  }

  function reopen() {
    if (stage?.amount == null) return;
    save.mutate({ amount: stage.amount, note: stage.note ?? null });
  }

  if (status.status === 'not_started') {
    return (
      <section className="space-y-3 rounded-lg border border-slate-200 bg-white p-4">
        <h2 className="text-lg font-semibold">{stage.label}</h2>
        <ErrorNotice error={startError} />
        <button
          type="button"
          disabled={startPending}
          onClick={start}
          className="rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white disabled:opacity-60"
        >
          {startPending ? 'Memulai…' : 'Mulai Migrasi'}
        </button>
      </section>
    );
  }

  return (
    <section className="space-y-3 rounded-lg border border-slate-200 bg-white p-4">
      <h2 className="text-lg font-semibold">{stage.label}</h2>
      <ErrorNotice error={save.error ?? confirm.error} />
      {readOnly || (stage.state === 'confirmed' && !editing) ? (
        <div className="space-y-3">
          <dl className="space-y-2 text-sm">
            <div className="flex justify-between gap-4">
              <dt className="text-slate-600">Saldo Kas Besar</dt>
              <dd className="font-semibold tabular-nums">{formatRupiah(stage.amount)}</dd>
            </div>
            {stage.note && (
              <div className="flex justify-between gap-4">
                <dt className="text-slate-600">Catatan</dt>
                <dd className="text-right">{stage.note}</dd>
              </div>
            )}
          </dl>
          {!readOnly && (
            <button
              type="button"
              disabled={save.isPending}
              onClick={reopen}
              className="rounded-md border border-slate-300 px-3 py-2 text-sm hover:bg-slate-50 disabled:opacity-60"
            >
              Ubah
            </button>
          )}
        </div>
      ) : (
        <form className="space-y-3" onSubmit={submit}>
          <Field label="Saldo Kas Besar" error={errors.amount}>
            <LocalDecimalInput
              className={inputCls}
              kind="price"
              required
              min="0"
              aria-invalid={Boolean(errors.amount)}
              value={amount}
              onChange={setAmount}
            />
          </Field>
          <Field label="Catatan" error={errors.note}>
            <input
              className={inputCls}
              maxLength={255}
              value={note}
              onChange={(event) => setNote(event.target.value)}
            />
          </Field>
          <div className="flex flex-wrap gap-2">
            <button
              type="submit"
              disabled={!input || save.isPending || confirm.isPending}
              className="rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white disabled:opacity-60"
            >
              {save.isPending ? 'Menyimpan…' : 'Simpan'}
            </button>
            <button
              type="button"
              disabled={
                !stage.amount
                || hasUnsavedChanges
                || save.isPending
                || confirm.isPending
                || readOnly
              }
              onClick={() => confirm.mutate()}
              className="rounded-md border border-slate-300 px-3 py-2 text-sm hover:bg-slate-50 disabled:opacity-60"
            >
              {confirm.isPending ? 'Mengonfirmasi…' : 'Tandai tahap selesai'}
            </button>
          </div>
        </form>
      )}
    </section>
  );
}

export function StockStage() {
  return <MigrationStockStage />;
}

export function SummaryStage() {
  return <Stage stageKey="summary" />;
}
