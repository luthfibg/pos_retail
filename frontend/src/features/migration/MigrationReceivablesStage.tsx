import { useMemo, useState, type ChangeEvent, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ErrorNotice } from '@/components/ui/ErrorNotice';
import { Field, inputCls } from '@/components/ui/Field';
import { LocalDecimalInput } from '@/components/ui/LocalDecimalInput';
import { PhoneInput } from '@/components/ui/PhoneInput';
import { KtpInput } from '@/components/ui/KtpInput';
import { migrationApi } from '@/lib/api/endpoints';
import type {
  CustomerInput,
  MigrationReceivableCustomer,
  MigrationReceivableImportPreview,
  MigrationReceivableImportRow,
  MigrationReceivableLine,
} from '@/lib/api/types';
import { formatRupiah } from '@/lib/format';
import { buildCustomerCreate, emptyCustomer, validateCustomer, type CustomerFormValues } from '@/features/customers/customerForm';
import { useDebounce } from '@/hooks/useDebounce';
import { parseMigrationReceivableCsv } from './parseCsv';
import { useMigrationContext } from './MigrationLayout';

const PER_PAGE = 25;

export function MigrationReceivablesStage() {
  const { status, start, startPending, startError } = useMigrationContext();
  const stage = status.stages.find((item) => item.key === 'receivables');
  const queryClient = useQueryClient();
  const [query, setQuery] = useState('');
  const [customerSearch, setCustomerSearch] = useState('');
  const [page, setPage] = useState(1);
  const [selectedIds, setSelectedIds] = useState<number[]>([]);
  const [selectedCustomer, setSelectedCustomer] = useState<MigrationReceivableCustomer | null>(null);
  const [profileValues, setProfileValues] = useState<CustomerFormValues>(emptyCustomer);
  const [profileErrors, setProfileErrors] = useState<Partial<Record<keyof CustomerInput, string>>>({});
  const [amount, setAmount] = useState('');
  const [creditLimit, setCreditLimit] = useState('');
  const [editingId, setEditingId] = useState<number | null>(null);
  const [editingAmount, setEditingAmount] = useState('');
  const [editingCreditLimit, setEditingCreditLimit] = useState('');
  const [editingProfileId, setEditingProfileId] = useState<number | null>(null);
  const [editingProfileValues, setEditingProfileValues] = useState<CustomerFormValues>(emptyCustomer);
  const [editingProfileErrors, setEditingProfileErrors] = useState<Partial<Record<keyof CustomerInput, string>>>({});
  const [editingProfileAmount, setEditingProfileAmount] = useState('');
  const [editingProfileCreditLimit, setEditingProfileCreditLimit] = useState('');
  const [importRows, setImportRows] = useState<MigrationReceivableImportRow[]>([]);
  const [importPreview, setImportPreview] = useState<MigrationReceivableImportPreview | null>(null);
  const [csvError, setCsvError] = useState('');
  const [importFileName, setImportFileName] = useState('');
  const [emptyAssertion, setEmptyAssertion] = useState(false);
  const [editingConfirmed, setEditingConfirmed] = useState(false);
  const debouncedCustomerSearch = useDebounce(customerSearch.trim(), 250);
  const readOnly = status.status === 'completed';
  const locked = readOnly || (stage?.state === 'confirmed' && !editingConfirmed);

  const linesQuery = useQuery({
    queryKey: ['migration', 'receivable-lines', query.trim(), page],
    queryFn: () => migrationApi.receivableLines({ q: query.trim() || undefined, page, per_page: PER_PAGE }),
    enabled: Boolean(stage) && status.status !== 'not_started',
  });
  const summaryQuery = useQuery({
    queryKey: ['migration', 'receivables-summary'],
    queryFn: migrationApi.receivableSummary,
    enabled: Boolean(stage) && status.status !== 'not_started',
  });
  const customerQuery = useQuery({
    queryKey: ['migration', 'receivable-customers', debouncedCustomerSearch],
    queryFn: () => migrationApi.receivableCustomers({ q: debouncedCustomerSearch, per_page: 8 }),
    enabled: !locked && selectedCustomer === null && debouncedCustomerSearch.length > 0,
  });
  const refresh = async () => {
    await Promise.all([
      queryClient.invalidateQueries({ queryKey: ['migration', 'status'] }),
      queryClient.invalidateQueries({ queryKey: ['migration', 'receivable-lines'] }),
      queryClient.invalidateQueries({ queryKey: ['migration', 'receivables-summary'] }),
    ]);
  };
  const createLine = useMutation({
    mutationFn: migrationApi.createReceivableLines,
    onSuccess: async () => {
      setSelectedCustomer(null);
      setCustomerSearch('');
      setProfileValues(emptyCustomer());
      setProfileErrors({});
      setAmount('');
      setCreditLimit('');
      setEmptyAssertion(false);
      setEditingConfirmed(false);
      setPage(1);
      await refresh();
    },
  });
  const updateLine = useMutation({
    mutationFn: ({ id, input }: { id: number; input: { amount: string; credit_limit: string } & Partial<CustomerInput> }) => migrationApi.updateReceivableLine(id, input),
    onSuccess: async () => {
      setEditingId(null);
      setEditingAmount('');
      setEditingCreditLimit('');
      setEditingProfileId(null);
      setEditingProfileErrors({});
      setEditingConfirmed(false);
      await refresh();
    },
  });
  const deleteLines = useMutation({
    mutationFn: migrationApi.deleteReceivableLines,
    onSuccess: async () => {
      setSelectedIds([]);
      setEditingConfirmed(false);
      await refresh();
    },
  });
  const previewCsv = useMutation({
    mutationFn: migrationApi.previewReceivablesImport,
    onSuccess: setImportPreview,
  });
  const importCsv = useMutation({
    mutationFn: migrationApi.importReceivables,
    onSuccess: async () => {
      setImportRows([]);
      setImportPreview(null);
      setCsvError('');
      setImportFileName('');
      setEmptyAssertion(false);
      setEditingConfirmed(false);
      setPage(1);
      await refresh();
    },
  });
  const confirmStage = useMutation({
    mutationFn: migrationApi.confirmReceivables,
    onSuccess: async () => {
      setEditingConfirmed(false);
      setEmptyAssertion(false);
      await refresh();
    },
  });

  const lines = linesQuery.data?.data ?? [];
  const summary = summaryQuery.data;
  const pageIds = useMemo(() => lines.map((line) => line.id), [lines]);
  const allSelected = pageIds.length > 0 && pageIds.every((id) => selectedIds.includes(id));
  const hasRows = (summary?.line_count ?? 0) > 0;
  const busy = createLine.isPending || updateLine.isPending || deleteLines.isPending
    || previewCsv.isPending || importCsv.isPending || confirmStage.isPending;
  const lineError = createLine.error ?? updateLine.error ?? deleteLines.error;
  const customers = customerQuery.data?.data ?? [];

  function submitLine(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!/^\d{1,12}(?:\.\d{1,2})?$/.test(amount) || !/[1-9]/.test(amount)
      || !/^\d{1,12}(?:\.\d{1,2})?$/.test(creditLimit)) return;
    if (selectedCustomer) {
      createLine.mutate([{ customer_id: selectedCustomer.id, amount, credit_limit: creditLimit }]);
      return;
    }

    const errors = validateCustomer(profileValues);
    setProfileErrors(errors);
    const profile = buildCustomerCreate(profileValues);
    if (Object.keys(errors).length > 0 || !profile) return;
    createLine.mutate([{ ...profile, amount, credit_limit: creditLimit }]);
  }

  function submitProfileEdit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (editingProfileId === null || !/^\d{1,12}(?:\.\d{1,2})?$/.test(editingProfileAmount)
      || !/[1-9]/.test(editingProfileAmount) || !/^\d{1,12}(?:\.\d{1,2})?$/.test(editingProfileCreditLimit)) return;
    const errors = validateCustomer(editingProfileValues);
    setEditingProfileErrors(errors);
    const profile = buildCustomerCreate(editingProfileValues);
    if (Object.keys(errors).length > 0 || !profile) return;
    updateLine.mutate({ id: editingProfileId, input: { ...profile, amount: editingProfileAmount, credit_limit: editingProfileCreditLimit } });
  }

  async function selectCsvFile(event: ChangeEvent<HTMLInputElement>) {
    const file = event.target.files?.[0];
    if (!file) return;
    setImportPreview(null);
    setCsvError('');
    previewCsv.reset();
    importCsv.reset();
    setImportFileName(file.name);
    try {
      const parsed = parseMigrationReceivableCsv(await file.text());
      setImportRows(parsed.rows);
      if (parsed.errors.length > 0) {
        setCsvError(parsed.errors.map((error) => `Baris ${error.line}: ${error.message}`).join('\n'));
        return;
      }
      if (parsed.rows.length === 0) {
        setCsvError('CSV tidak memiliki baris saldo piutang untuk diimpor.');
        return;
      }
      previewCsv.mutate(parsed.rows);
    } catch {
      setCsvError('Berkas CSV tidak dapat dibaca.');
    } finally {
      event.target.value = '';
    }
  }

  if (!stage) return null;

  if (status.status === 'not_started') {
    return (
      <section className="space-y-3 rounded-lg border border-slate-200 bg-white p-4">
        <h2 className="text-lg font-semibold">{stage.label}</h2>
        <ErrorNotice error={startError} />
        <button type="button" disabled={startPending} onClick={start} className="rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white disabled:opacity-60">
          {startPending ? 'Memulai…' : 'Mulai Migrasi'}
        </button>
      </section>
    );
  }

  return (
    <section className="space-y-4 rounded-lg border border-slate-200 bg-white p-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h2 className="text-lg font-semibold">{stage.label}</h2>
        {stage.state === 'confirmed' && !readOnly && !editingConfirmed && (
          <button type="button" onClick={() => setEditingConfirmed(true)} className="rounded-md border border-slate-300 px-3 py-2 text-sm hover:bg-slate-50">Ubah</button>
        )}
        {stage.state === 'confirmed' && !readOnly && editingConfirmed && (
          <button type="button" onClick={() => setEditingConfirmed(false)} className="rounded-md border border-slate-300 px-3 py-2 text-sm hover:bg-slate-50">Batal ubah</button>
        )}
      </div>

      <ErrorNotice error={linesQuery.error ?? summaryQuery.error ?? customerQuery.error ?? lineError ?? previewCsv.error ?? importCsv.error ?? confirmStage.error} />

      <div className="grid gap-3 sm:grid-cols-2">
        <SummaryCard label="Jumlah debitur" value={summary ? String(summary.line_count) : '…'} />
        <SummaryCard label="Total saldo piutang awal" value={summary ? formatRupiah(summary.total) : '…'} />
      </div>

      {!locked && editingId === null && editingProfileId === null && (
        <div className="space-y-4 rounded-md border border-slate-200 p-3">
          <Field label="Pilih debitur terdaftar (opsional)">
            {selectedCustomer ? (
              <div className="flex min-h-11 items-center justify-between gap-2 rounded-md border border-slate-200 bg-slate-50 px-3 text-sm">
                <span>{selectedCustomer.customer_no} · {selectedCustomer.name}</span>
                <button type="button" onClick={() => setSelectedCustomer(null)} className="text-xs underline">Ganti</button>
              </div>
            ) : (
              <>
                <input
                  className={inputCls}
                  value={customerSearch}
                  disabled={busy}
                  placeholder="Cari nama atau nomor debitur aktif"
                  onChange={(event) => setCustomerSearch(event.target.value)}
                />
                {debouncedCustomerSearch && (
                  <ul className="mt-1 max-h-48 divide-y divide-slate-100 overflow-auto rounded-md border border-slate-200 bg-white">
                    {customerQuery.isFetching && customers.length === 0 && <li className="px-3 py-2 text-sm text-slate-500">Mencari…</li>}
                    {!customerQuery.isFetching && customers.length === 0 && <li className="px-3 py-2 text-sm text-slate-500">Debitur aktif tidak ditemukan.</li>}
                    {customers.map((customer) => (
                      <li key={customer.id}>
                        <button
                          type="button"
                          onClick={() => { setSelectedCustomer(customer); setCustomerSearch(''); }}
                          className="w-full px-3 py-2 text-left text-sm hover:bg-slate-50"
                        >
                          {customer.customer_no} · {customer.name}{customer.department ? ` · ${customer.department}` : ''}
                        </button>
                      </li>
                    ))}
                  </ul>
                )}
              </>
            )}
          </Field>
          <form onSubmit={submitLine} className="space-y-3">
            {!selectedCustomer && (
              <CustomerProfileFields values={profileValues} errors={profileErrors} disabled={busy} onChange={(values) => setProfileValues(values)} />
            )}
            <div className="flex flex-wrap items-end gap-3">
              <Field label="Saldo piutang">
                <LocalDecimalInput className={inputCls} kind="price" required min="0.01" value={amount} disabled={busy} onChange={setAmount} />
              </Field>
              <Field label="Batas kredit awal (0 = tanpa fasilitas)">
                <LocalDecimalInput className={inputCls} kind="price" required min="0" value={creditLimit} disabled={busy} onChange={setCreditLimit} />
              </Field>
              <button type="submit" disabled={busy || !/^\d{1,12}(?:\.\d{1,2})?$/.test(amount) || !/[1-9]/.test(amount) || !/^\d{1,12}(?:\.\d{1,2})?$/.test(creditLimit)} className="rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white disabled:opacity-60">
                {createLine.isPending ? 'Menyimpan…' : selectedCustomer ? 'Tambah saldo awal' : 'Simpan profil dan saldo'}
              </button>
            </div>
          </form>

          {editingId === null && (
            <div className="flex flex-wrap items-center gap-3 border-t border-slate-100 pt-3">
              <label className="inline-flex cursor-pointer items-center rounded-md border border-slate-300 px-3 py-2 text-sm hover:bg-slate-50">
                Impor CSV
                <input type="file" accept=".csv,text/csv" className="sr-only" onChange={selectCsvFile} />
              </label>
              <a
                href={`data:text/csv;charset=utf-8,%EF%BB%BF${encodeURIComponent('customer_no;ktp_no;name;phone;address;domicile;company_name;position;department;employment_type;employment_start_date;hrd_name;hrd_phone;supervisor_name;supervisor_phone;amount;credit_limit\r\n')}`}
                download="templat-piutang-awal.csv"
                className="text-sm text-slate-700 underline"
              >
                Unduh templat CSV
              </a>
              {importFileName && <span className="text-sm text-slate-500">{importFileName}</span>}
            </div>
          )}

          {editingId === null && (
            <p className="text-xs text-slate-500">
              Status kerja CSV: permanen atau kontrak. Tanggal mulai kerja menerima YYYY-MM-DD, DD/MM/YY, DD-MM-YY, DD/MM/YYYY, atau DD-MM-YYYY.
            </p>
          )}
          {csvError && <p role="alert" className="whitespace-pre-line text-sm text-red-700">{csvError}</p>}
          {previewCsv.isPending && <p className="text-sm text-slate-500">Memeriksa CSV…</p>}
          {importPreview && (
            <div className="space-y-2 border-t border-slate-100 pt-3">
              <p className="text-sm font-medium">{importPreview.valid ? `${importPreview.rows.length} baris siap disimpan.` : `${importPreview.errors.length} baris perlu diperbaiki.`}</p>
              <div className="max-h-60 overflow-auto rounded border border-slate-200">
                <table className="w-full text-left text-sm">
                  <thead className="bg-slate-50 text-xs text-slate-500"><tr><th className="px-2 py-2">Baris</th><th className="px-2 py-2">Debitur</th><th className="px-2 py-2 text-right">Saldo</th><th className="px-2 py-2 text-right">Batas kredit</th><th className="px-2 py-2">Hasil</th></tr></thead>
                  <tbody className="divide-y divide-slate-100">
                    {importPreview.rows.map((row) => (
                      <tr key={`${row.line}-${row.customer_no}`}>
                        <td className="px-2 py-2">{row.line}</td>
                        <td className="px-2 py-2">{row.customer ? `${row.customer.customer_no} · ${row.customer.name}` : `${row.profile.customer_no} · ${row.profile.name}`}</td>
                        <td className="px-2 py-2 text-right tabular-nums">{formatRupiah(row.amount)}</td>
                        <td className="px-2 py-2 text-right tabular-nums">{formatRupiah(row.credit_limit)}</td>
                        <td className="px-2 py-2">{row.errors.length ? row.errors.map((item) => item.message).join(' ') : row.is_new_customer ? 'Profil baru' : 'Debitur terdaftar'}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <button type="button" disabled={!importPreview.valid || busy} onClick={() => importCsv.mutate(importRows)} className="rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white disabled:opacity-60">
                {importCsv.isPending ? 'Menyimpan…' : 'Simpan impor'}
              </button>
            </div>
          )}
        </div>
      )}

      {!locked && editingProfileId !== null && (
        <form onSubmit={submitProfileEdit} className="space-y-3 rounded-md border border-slate-200 p-3">
          <h3 className="font-medium">Ubah profil debitur migrasi</h3>
          <CustomerProfileFields values={editingProfileValues} errors={editingProfileErrors} disabled={busy} onChange={setEditingProfileValues} />
          <div className="flex flex-wrap items-end gap-3">
            <Field label="Saldo piutang">
              <LocalDecimalInput className={inputCls} kind="price" required min="0.01" value={editingProfileAmount} disabled={busy} onChange={setEditingProfileAmount} />
            </Field>
            <Field label="Batas kredit awal (0 = tanpa fasilitas)">
              <LocalDecimalInput className={inputCls} kind="price" required min="0" value={editingProfileCreditLimit} disabled={busy} onChange={setEditingProfileCreditLimit} />
            </Field>
            <button type="submit" disabled={busy || !/^\d{1,12}(?:\.\d{1,2})?$/.test(editingProfileAmount) || !/[1-9]/.test(editingProfileAmount) || !/^\d{1,12}(?:\.\d{1,2})?$/.test(editingProfileCreditLimit)} className="rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white disabled:opacity-60">
              Simpan profil
            </button>
            <button type="button" disabled={busy} onClick={() => { setEditingProfileId(null); setEditingProfileErrors({}); }} className="rounded-md border border-slate-300 px-3 py-2 text-sm">
              Batal
            </button>
          </div>
        </form>
      )}

      <div className="flex flex-wrap items-end justify-between gap-3">
        <Field label="Cari baris">
          <input className={inputCls} value={query} disabled={busy} onChange={(event) => { setQuery(event.target.value); setPage(1); }} placeholder="Nama atau nomor debitur" />
        </Field>
        {!locked && selectedIds.length > 0 && (
          <button type="button" disabled={busy} onClick={() => deleteLines.mutate(selectedIds)} className="rounded-md border border-red-300 px-3 py-2 text-sm text-red-700 disabled:opacity-60">
            Hapus {selectedIds.length} baris
          </button>
        )}
      </div>

      <div className="overflow-x-auto rounded-md border border-slate-200">
        <table className="w-full text-left text-sm">
          <thead className="bg-slate-50 text-xs text-slate-500">
            <tr>
              {!locked && <th className="px-3 py-2"><input type="checkbox" aria-label="Pilih semua baris di halaman" checked={allSelected} onChange={() => setSelectedIds((ids) => allSelected ? ids.filter((id) => !pageIds.includes(id)) : [...new Set([...ids, ...pageIds])])} /></th>}
              <th className="px-3 py-2">Debitur</th><th className="px-3 py-2">Divisi/Bagian</th><th className="px-3 py-2 text-right">Saldo awal</th><th className="px-3 py-2 text-right">Batas kredit</th>{!locked && <th className="px-3 py-2">Tindakan</th>}
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {lines.map((line) => (
              <ReceivableRow
                key={line.id}
                line={line}
                locked={locked}
                selected={selectedIds.includes(line.id)}
                editing={editingId === line.id}
                editingAmount={editingAmount}
                editingCreditLimit={editingCreditLimit}
                onSelect={() => setSelectedIds((ids) => ids.includes(line.id) ? ids.filter((id) => id !== line.id) : [...ids, line.id])}
                onEdit={() => { setEditingProfileId(null); setEditingId(line.id); setEditingAmount(line.amount); setEditingCreditLimit(line.credit_limit); }}
                onEditProfile={() => {
                  setEditingId(null);
                  setEditingProfileId(line.id);
                  setEditingProfileAmount(line.amount);
                  setEditingProfileCreditLimit(line.credit_limit);
                  setEditingProfileValues({
                    customer_no: line.customer_no,
                    ktp_no: line.ktp_no ?? '',
                    name: line.name,
                    phone: line.phone ?? '',
                    address: line.address ?? '',
                    domicile: line.domicile ?? '',
                    company_name: line.company_name ?? '',
                    position: line.position ?? '',
                    department: line.department ?? '',
                    employment_type: line.employment_type ?? '',
                    employment_start_date: line.employment_start_date ?? '',
                    hrd_name: line.hrd_name ?? '',
                    hrd_phone: line.hrd_phone ?? '',
                    supervisor_name: line.supervisor_name ?? '',
                    supervisor_phone: line.supervisor_phone ?? '',
                  });
                  setEditingProfileErrors({});
                }}
                onAmountChange={setEditingAmount}
                onCreditLimitChange={setEditingCreditLimit}
                onSave={() => updateLine.mutate({ id: line.id, input: { amount: editingAmount, credit_limit: editingCreditLimit } })}
                onCancel={() => { setEditingId(null); setEditingAmount(''); setEditingCreditLimit(''); }}
                onDelete={() => deleteLines.mutate([line.id])}
                disabled={busy}
              />
            ))}
            {lines.length === 0 && <tr><td colSpan={locked ? 4 : 6} className="px-3 py-6 text-center text-slate-500">Belum ada saldo piutang awal.</td></tr>}
          </tbody>
        </table>
      </div>

      {(linesQuery.data?.last_page ?? 1) > 1 && (
        <div className="flex items-center justify-end gap-2 text-sm">
          <button type="button" disabled={page <= 1} onClick={() => setPage((value) => value - 1)} className="rounded border border-slate-300 px-3 py-1.5 disabled:opacity-50">Sebelumnya</button>
          <span>{page} / {linesQuery.data?.last_page}</span>
          <button type="button" disabled={page >= (linesQuery.data?.last_page ?? 1)} onClick={() => setPage((value) => value + 1)} className="rounded border border-slate-300 px-3 py-1.5 disabled:opacity-50">Berikutnya</button>
        </div>
      )}

      {!readOnly && stage.state !== 'confirmed' && !locked && (
        <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-3">
          {!hasRows && (
            <label className="flex items-center gap-2 text-sm text-slate-600">
              <input type="checkbox" checked={emptyAssertion} onChange={(event) => setEmptyAssertion(event.target.checked)} />
              Tidak ada piutang awal
            </label>
          )}
          <button
            type="button"
            disabled={busy || (!hasRows && !emptyAssertion)}
            onClick={() => confirmStage.mutate(!hasRows && emptyAssertion)}
            className="rounded-md border border-slate-300 px-3 py-2 text-sm hover:bg-slate-50 disabled:opacity-60"
          >
            {confirmStage.isPending ? 'Mengonfirmasi…' : 'Tandai tahap selesai'}
          </button>
        </div>
      )}
    </section>
  );
}

function ReceivableRow({
  line,
  locked,
  selected,
  editing,
  editingAmount,
  editingCreditLimit,
  onSelect,
  onEdit,
  onEditProfile,
  onAmountChange,
  onCreditLimitChange,
  onSave,
  onCancel,
  onDelete,
  disabled,
}: {
  line: MigrationReceivableLine;
  locked: boolean;
  selected: boolean;
  editing: boolean;
  editingAmount: string;
  editingCreditLimit: string;
  onSelect: () => void;
  onEdit: () => void;
  onEditProfile: () => void;
  onAmountChange: (value: string) => void;
  onCreditLimitChange: (value: string) => void;
  onSave: () => void;
  onCancel: () => void;
  onDelete: () => void;
  disabled: boolean;
}) {
  return (
    <tr>
      {!locked && <td className="px-3 py-2"><input type="checkbox" aria-label={`Pilih ${line.customer_no}`} checked={selected} onChange={onSelect} /></td>}
      <td className="px-3 py-2"><span className="block font-medium">{line.name}</span><span className="text-xs text-slate-500">{line.customer_no}</span></td>
      <td className="px-3 py-2">{line.department ?? '—'}</td>
      <td className="px-3 py-2 text-right tabular-nums">
        {editing ? <LocalDecimalInput className={`${inputCls} min-w-32`} kind="price" min="0.01" value={editingAmount} onChange={onAmountChange} /> : formatRupiah(line.amount)}
      </td>
      <td className="px-3 py-2 text-right tabular-nums">
        {editing ? <LocalDecimalInput className={`${inputCls} min-w-32`} kind="price" min="0" value={editingCreditLimit} onChange={onCreditLimitChange} /> : formatRupiah(line.credit_limit)}
      </td>
      {!locked && (
        <td className="px-3 py-2">
          {editing ? (
            <div className="flex gap-2">
              <button type="button" disabled={disabled || !/^\d{1,12}(?:\.\d{1,2})?$/.test(editingAmount) || !/[1-9]/.test(editingAmount) || !/^\d{1,12}(?:\.\d{1,2})?$/.test(editingCreditLimit)} onClick={onSave} className="text-sm underline disabled:opacity-50">Simpan</button>
              <button type="button" disabled={disabled} onClick={onCancel} className="text-sm underline">Batal</button>
            </div>
          ) : (
            <div className="flex gap-2">
              <button type="button" disabled={disabled} onClick={onEdit} className="text-sm underline">Ubah saldo</button>
              {line.is_new_customer && <button type="button" disabled={disabled} onClick={onEditProfile} className="text-sm underline">Ubah profil</button>}
              <button type="button" disabled={disabled} onClick={onDelete} className="text-sm text-red-700 underline">Hapus</button>
            </div>
          )}
        </td>
      )}
    </tr>
  );
}

function CustomerProfileFields({
  values,
  errors,
  disabled,
  onChange,
}: {
  values: CustomerFormValues;
  errors: Partial<Record<keyof CustomerInput, string>>;
  disabled: boolean;
  onChange: (values: CustomerFormValues) => void;
}) {
  const textFields: Array<{ key: Exclude<keyof CustomerFormValues, 'employment_type'>; label: string }> = [
    { key: 'customer_no', label: 'Nomor debitur' },
    { key: 'ktp_no', label: 'Nomor KTP' },
    { key: 'name', label: 'Nama lengkap' },
    { key: 'phone', label: 'Nomor telepon' },
    { key: 'address', label: 'Alamat sesuai KTP' },
    { key: 'domicile', label: 'Alamat domisili' },
    { key: 'company_name', label: 'Perusahaan' },
    { key: 'position', label: 'Jabatan' },
    { key: 'department', label: 'Departemen/Bagian' },
    { key: 'employment_start_date', label: 'Tanggal mulai bekerja' },
    { key: 'hrd_name', label: 'Nama HRD' },
    { key: 'hrd_phone', label: 'Telepon HRD' },
    { key: 'supervisor_name', label: 'Nama atasan langsung' },
    { key: 'supervisor_phone', label: 'Telepon atasan langsung' },
  ];

  function setText(field: Exclude<keyof CustomerFormValues, 'employment_type'>, value: string) {
    const next = { ...values };
    Object.assign(next, { [field]: value });
    onChange(next);
  }

  return (
    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
      {textFields.map(({ key, label }) => (
        <Field key={key} label={label} error={errors[key]}>
          {key === 'ktp_no' ? (
            <KtpInput value={values.ktp_no} disabled={disabled} onChange={(value) => setText(key, value)} />
          ) : key === 'phone' || key === 'hrd_phone' || key === 'supervisor_phone' ? (
            <PhoneInput value={values[key]} disabled={disabled} onChange={(value) => setText(key, value)} />
          ) : (
            <input
              type={key === 'employment_start_date' ? 'date' : 'text'}
              className={inputCls}
              value={values[key]}
              disabled={disabled}
              onChange={(event) => setText(key, event.target.value)}
            />
          )}
        </Field>
      ))}
      <Field label="Status karyawan" error={errors.employment_type}>
        <select
          className={inputCls}
          value={values.employment_type}
          disabled={disabled}
          onChange={(event) => {
            const value = event.target.value;
            onChange({ ...values, employment_type: value === 'permanent' || value === 'contract' ? value : '' });
          }}
        >
          <option value="">Pilih status</option>
          <option value="permanent">Permanen</option>
          <option value="contract">Kontrak</option>
        </select>
      </Field>
    </div>
  );
}

function SummaryCard({ label, value }: { label: string; value: string }) {
  return (
    <div className="rounded-md bg-slate-50 p-3">
      <dt className="text-sm text-slate-600">{label}</dt>
      <dd className="mt-1 font-semibold tabular-nums">{value}</dd>
    </div>
  );
}
