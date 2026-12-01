import { useEffect, useState, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useNavigate } from 'react-router-dom';
import { ErrorNotice } from '@/components/ui/ErrorNotice';
import { Field, inputCls } from '@/components/ui/Field';
import { LocalDecimalInput } from '@/components/ui/LocalDecimalInput';
import { Modal } from '@/components/ui/Modal';
import { useAuth } from '@/features/auth/AuthProvider';
import { migrationApi, settingsApi } from '@/lib/api/endpoints';
import type { ApprovalAuthMode, MigrationBlocker, MigrationCashRegister, MigrationSummary } from '@/lib/api/types';
import { formatQty, formatRupiah } from '@/lib/format';
import { buildMigrationCashInput, validateMigrationCash } from './migrationCashForm';
import { useMigrationContext } from './MigrationLayout';
import { migrationStageIndicator } from './migrationState';
import { OwnerApprovalFields } from './OwnerApprovalFields';
import { MigrationStockStage } from './MigrationStockStage';

type FinalizerAction = 'complete' | 'remove';
type OwnerCredentials = {
  approver_username: string;
  approver_password: string;
  approver_key: string;
};

const emptyOwnerCredentials = (): OwnerCredentials => ({
  approver_username: '',
  approver_password: '',
  approver_key: '',
});

function blockerPath(code: string): string | null {
  if (code === 'stage_cash_unconfirmed') return '/migration/cash';
  if (code === 'stage_stock_unconfirmed') return '/migration/stock';
  if (code === 'stage_receivables_unconfirmed') return '/migration/receivables';
  if (code === 'owner_not_set') return '/settings#purchase-order-owner';
  if (code === 'main_cash_missing' || code === 'store_location_missing') return '/settings';
  return null;
}

function SummaryValues({ summary }: { summary: MigrationSummary }) {
  const registersWithAmounts = summary.cash.registers.filter((register) => register.amount !== null);

  return (
    <dl className="grid gap-3 text-sm sm:grid-cols-3">
      <div className="rounded-md bg-slate-50 p-3">
        <dt className="text-slate-600">Saldo Kas Besar · {migrationStageIndicator(summary.cash.state)}</dt>
        <dd className="mt-1 font-semibold tabular-nums">{formatRupiah(summary.cash.amount)}</dd>
        {registersWithAmounts.map((register) => (
          <dd key={register.register_id} className="mt-1 text-slate-700">
            {register.name}: {formatRupiah(register.amount)}
          </dd>
        ))}
      </div>
      <div className="rounded-md bg-slate-50 p-3">
        <dt className="text-slate-600">Stok Awal · {migrationStageIndicator(summary.stock.state)}</dt>
        <dd className="mt-1 font-semibold">{formatQty(String(summary.stock.products))} produk · {formatRupiah(summary.stock.inventory_value)}</dd>
        <dd className="text-xs text-slate-500">{formatQty(String(summary.stock.lines))} baris stok · {formatQty(String(summary.stock.active_products_without_stock))} produk aktif tanpa stok migrasi</dd>
      </div>
      <div className="rounded-md bg-slate-50 p-3">
        <dt className="text-slate-600">Piutang Debitur · {migrationStageIndicator(summary.receivables.state)}</dt>
        <dd className="mt-1 font-semibold">{formatQty(String(summary.receivables.customers))} debitur · {formatRupiah(summary.receivables.total)}</dd>
        <dd className="text-xs text-slate-500">{formatQty(String(summary.receivables.lines))} baris piutang</dd>
      </div>
    </dl>
  );
}

function BlockerList({ items, title }: { items: MigrationBlocker[]; title: string }) {
  return (
    <section className="space-y-2 rounded-md border border-orange-200 bg-orange-50 p-3 text-orange-800">
      <h3 className="text-sm font-semibold">{title}</h3>
      {items.length > 0 ? (
        <ul className="list-inside list-disc space-y-1 text-sm">
          {items.map((item) => {
            const to = blockerPath(item.code);
            return (
              <li key={item.code}>
                {to ? <Link className="font-medium text-orange-900 underline hover:text-orange-950" to={to}>{item.message}</Link> : item.message}
              </li>
            );
          })}
        </ul>
      ) : (
        <p className="text-sm">Tidak ada.</p>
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
  const [cashRegisters, setCashRegisters] = useState<MigrationCashRegister[]>(stage?.cash_registers ?? []);
  const [editing, setEditing] = useState(stage?.state !== 'confirmed');

  useEffect(() => {
    setAmount(stage?.amount ?? '');
    setNote(stage?.note ?? '');
    setCashRegisters(stage?.cash_registers ?? []);
  }, [stage?.amount, stage?.note, stage?.cash_registers]);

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

  const values = {
    amount,
    note,
    registers: cashRegisters.map(({ register_id, amount: registerAmount }) => ({
      register_id,
      amount: registerAmount ?? '',
    })),
  };
  const errors = validateMigrationCash(values);
  const input = buildMigrationCashInput(values);
  const savedRegisterAmounts = stage.cash_registers ?? [];
  const registerAmountsMatch = input !== null
    && input.cash_registers.length === savedRegisterAmounts.length
    && input.cash_registers.every((register, index) =>
      register.register_id === savedRegisterAmounts[index]?.register_id
      && register.amount === savedRegisterAmounts[index]?.amount);
  const hasUnsavedChanges = input === null
    || input.amount !== (stage.amount ?? null)
    || input.note !== (stage.note ?? null);
  const isDirty = hasUnsavedChanges || !registerAmountsMatch;
  const readOnly = status.status === 'completed';

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (input) save.mutate(input);
  }

  function reopen() {
    if (stage?.amount == null) return;
    const savedValues = buildMigrationCashInput({
      amount: stage.amount,
      note: stage.note ?? '',
      registers: (stage.cash_registers ?? []).map((register) => ({
        register_id: register.register_id,
        amount: register.amount ?? '',
      })),
    });
    if (savedValues) save.mutate(savedValues);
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
            {(stage.cash_registers ?? []).map((register) => (
              <div key={register.register_id} className="flex justify-between gap-4">
                <dt className="text-slate-600">
                  Saldo Kasir · {register.name}{register.is_active ? '' : ' (nonaktif)'}
                </dt>
                <dd className="font-semibold tabular-nums">
                  {register.amount === null ? 'Tidak dimigrasikan' : formatRupiah(register.amount)}
                </dd>
              </div>
            ))}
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
          <div className="space-y-2">
            <div>
              <h3 className="text-sm font-medium text-slate-900">Saldo Kasir</h3>
              <p className="text-xs text-slate-500">
                Isi jumlah uang per mesin kasir. Kolom boleh dikosongkan jika saldonya tidak dimigrasikan.
              </p>
            </div>
            {cashRegisters.length === 0 ? (
              <p className="text-sm text-slate-500">Belum ada mesin kasir terdaftar.</p>
            ) : cashRegisters.map((register, index) => (
              <Field
                key={register.register_id}
                label={`${register.name}${register.is_active ? '' : ' (nonaktif)'}`}
                error={errors.registers?.[register.register_id]}
              >
                <LocalDecimalInput
                  className={inputCls}
                  kind="price"
                  min="0"
                  aria-invalid={Boolean(errors.registers?.[register.register_id])}
                  value={register.amount ?? ''}
                  onChange={(value) => setCashRegisters((current) => current.map((item, itemIndex) =>
                    itemIndex === index ? { ...item, amount: value || null } : item))}
                />
              </Field>
            ))}
          </div>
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
                || isDirty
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
  const { status, start, startPending, startError } = useMigrationContext();
  const { me } = useAuth();
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const [action, setAction] = useState<FinalizerAction | null>(null);
  const [credentials, setCredentials] = useState<OwnerCredentials>(emptyOwnerCredentials);
  const approvalMode: ApprovalAuthMode = me?.approval_auth_mode ?? 'password';
  const summaryQuery = useQuery({
    queryKey: ['migration', 'summary'],
    queryFn: migrationApi.summary,
  });
  const ownerQuery = useQuery({
    queryKey: ['settings', 'purchase-order-owner'],
    queryFn: settingsApi.purchaseOrderOwner,
  });
  const complete = useMutation({
    mutationFn: () => migrationApi.complete({
      approver_username: credentials.approver_username.trim(),
      ...(ownerQuery.data?.owner ? { approver_user_id: ownerQuery.data.owner.id } : {}),
      ...(approvalMode !== 'key' ? { approver_password: credentials.approver_password } : {}),
      ...(approvalMode !== 'password' ? { approver_key: credentials.approver_key } : {}),
    }),
    onSuccess: async () => {
      setAction(null);
      setCredentials(emptyOwnerCredentials());
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: ['migration', 'status'] }),
        queryClient.invalidateQueries({ queryKey: ['migration', 'summary'] }),
      ]);
    },
  });
  const remove = useMutation({
    mutationFn: () => migrationApi.remove({
      approver_username: credentials.approver_username.trim(),
      ...(ownerQuery.data?.owner ? { approver_user_id: ownerQuery.data.owner.id } : {}),
      ...(approvalMode !== 'key' ? { approver_password: credentials.approver_password } : {}),
      ...(approvalMode !== 'password' ? { approver_key: credentials.approver_key } : {}),
    }),
    onSuccess: async () => {
      setAction(null);
      setCredentials(emptyOwnerCredentials());
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: ['migration', 'status'] }),
        queryClient.invalidateQueries({ queryKey: ['migration', 'summary'] }),
      ]);
      navigate('/', { replace: true });
    },
  });

  const summary = summaryQuery.data;
  const busy = complete.isPending || remove.isPending;
  const ownerConfigured = Boolean(ownerQuery.data?.owner);
  const authorized = credentials.approver_username.trim() !== ''
    && (approvalMode === 'key' || credentials.approver_password !== '')
    && (approvalMode === 'password' || credentials.approver_key !== '');
  function updateCredential(field: keyof OwnerCredentials, value: string) {
    setCredentials((current) => ({ ...current, [field]: value }));
  }

  return (
    <section className="space-y-4 rounded-lg border border-slate-200 bg-white p-4">
      <h2 className="text-lg font-semibold">Kesimpulan Migrasi</h2>
      <ErrorNotice error={summaryQuery.error} />
      {status.status === 'not_started' ? (
        <div className="space-y-3">
          <p className="text-sm text-slate-600">Mulai migrasi untuk mengisi saldo kas, stok awal, dan piutang.</p>
          <ErrorNotice error={startError} />
          <div className="flex flex-wrap gap-2">
            <button
              type="button"
              disabled={startPending}
              onClick={start}
              className="rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white disabled:opacity-60"
            >
              {startPending ? 'Memulai…' : 'Mulai Migrasi'}
            </button>
            <button
              type="button"
              onClick={() => setAction('remove')}
              className="rounded-md border border-red-300 px-3 py-2 text-sm font-medium text-red-700 hover:bg-red-50"
            >
              Hapus Migrasi
            </button>
          </div>
        </div>
      ) : summaryQuery.isPending ? (
        <p className="text-sm text-slate-500">Memuat ringkasan…</p>
      ) : summary ? (
        <>
          {status.status === 'completed' ? (
            <>
              <p className="text-sm text-emerald-800">
                Selesai pada {summary.snapshot?.cutover_date ?? '—'}. Data hasil migrasi sudah diposting dan hanya-baca.
              </p>
              {summary.snapshot && (
                <dl className="grid gap-3 text-sm sm:grid-cols-3">
                  <div className="rounded-md bg-slate-50 p-3">
                    <dt className="text-slate-600">Kas diposting</dt>
                    <dd className="mt-1 font-semibold">{formatRupiah(summary.snapshot.cash.amount)}</dd>
                    {summary.snapshot.cash.registers?.map((register) => (
                      <dd key={register.register_id} className="mt-1 text-slate-700">
                        {register.name}: {formatRupiah(register.amount)}
                      </dd>
                    ))}
                  </div>
                  <div className="rounded-md bg-slate-50 p-3">
                    <dt className="text-slate-600">Stok diposting</dt>
                    <dd className="mt-1 font-semibold">{formatQty(String(summary.snapshot.stock.product_count))} produk · {formatRupiah(summary.snapshot.stock.inventory_value)}</dd>
                    <dd className="text-xs text-slate-500">{summary.snapshot.stock.document_numbers.join(', ') || 'Tanpa dokumen stok'}</dd>
                  </div>
                  <div className="rounded-md bg-slate-50 p-3">
                    <dt className="text-slate-600">Piutang diposting</dt>
                    <dd className="mt-1 font-semibold">{formatQty(String(summary.snapshot.receivables.customer_count))} debitur · {formatRupiah(summary.snapshot.receivables.total)}</dd>
                  </div>
                </dl>
              )}
              <button
                type="button"
                onClick={() => setAction('remove')}
                className="rounded-md border border-red-300 px-3 py-2 text-sm font-medium text-red-700 hover:bg-red-50"
              >
                Hapus Migrasi
              </button>
            </>
          ) : (
            <>
              <SummaryValues summary={summary} />
              <div className="flex flex-wrap gap-2">
                {status.stages.filter((stage) => stage.key !== 'summary').map((stage) => (
                  <Link key={stage.key} to={`/migration/${stage.key}`} className="rounded-md border border-slate-300 px-3 py-2 text-sm hover:bg-slate-50">
                    Buka {stage.label}
                  </Link>
                ))}
              </div>
              {(summary.blockers.length > 0 || summary.warnings.length > 0) && (
                <div className="grid gap-3 md:grid-cols-2">
                  <BlockerList items={summary.blockers} title="Belum selesai" />
                  <BlockerList items={summary.warnings} title="Peringatan" />
                </div>
              )}
              <button
                type="button"
                disabled={!summary.can_complete || busy}
                onClick={() => setAction('complete')}
                className="rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white disabled:opacity-60"
              >
                Selesaikan Migrasi
              </button>
            </>
          )}
        </>
      ) : null}
      {action && (
        <Modal
          title={action === 'complete' ? 'Selesaikan Migrasi' : 'Hapus Akses Migrasi'}
          onClose={() => !busy && setAction(null)}
        >
          <div className="space-y-4 p-5">
            <ErrorNotice error={ownerQuery.error ?? complete.error ?? remove.error} />
            <p className="text-sm text-slate-700">
              {action === 'complete'
                ? 'Saldo kas, stok, dan piutang akan diposting sebagai satu transaksi. Tindakan ini tidak dapat dibatalkan.'
                : 'Draft migrasi akan dihapus. Data yang sudah diposting setelah migrasi selesai tetap dipertahankan.'}
            </p>
            {action === 'complete' && summary && <SummaryValues summary={summary} />}
            <Field label="Username Owner">
              <input
                className={inputCls}
                autoComplete="username"
                required
                value={credentials.approver_username}
                onChange={(event) => updateCredential('approver_username', event.target.value)}
              />
            </Field>
            <OwnerApprovalFields
              mode={approvalMode}
              ownerName={ownerQuery.data?.owner?.name}
              ownerLoading={ownerQuery.isLoading}
              ownerConfigured={ownerQuery.data ? ownerConfigured : undefined}
              credentials={credentials}
              onChange={updateCredential}
            />
            <div className="flex justify-end gap-2">
              <button
                type="button"
                disabled={busy}
                onClick={() => setAction(null)}
                className="rounded-md border border-slate-300 px-3 py-2 text-sm"
              >
                Batal
              </button>
              <button
                type="button"
                disabled={busy || ownerQuery.isLoading || ownerQuery.isError || !ownerConfigured || !authorized}
                onClick={() => action === 'complete' ? complete.mutate() : remove.mutate()}
                className={`rounded-md px-3 py-2 text-sm font-medium text-white disabled:opacity-60 ${action === 'remove' ? 'bg-red-700' : 'bg-slate-900'}`}
              >
                {busy ? 'Memproses…' : action === 'complete' ? 'Konfirmasi Selesaikan' : 'Konfirmasi Hapus'}
              </button>
            </div>
          </div>
        </Modal>
      )}
    </section>
  );
}
