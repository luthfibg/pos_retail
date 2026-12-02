import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ErrorNotice } from '@/components/ui/ErrorNotice';
import { Field, inputCls } from '@/components/ui/Field';
import { migrationApi } from '@/lib/api/endpoints';
import { formatQty, formatRupiah } from '@/lib/format';
import { useMigrationContext } from './MigrationLayout';
import { MigrationProductDrafts } from './MigrationProductDrafts';

const PER_PAGE = 25;

export function MigrationStockStage() {
  const { status, start, startPending, startError } = useMigrationContext();
  const stage = status.stages.find((item) => item.key === 'stock');
  const queryClient = useQueryClient();
  const [query, setQuery] = useState('');
  const [page, setPage] = useState(1);
  const [editingConfirmed, setEditingConfirmed] = useState(false);
  const [emptyAssertion, setEmptyAssertion] = useState(false);
  const readOnly = status.status === 'completed';
  const locked = readOnly || (stage?.state === 'confirmed' && !editingConfirmed);

  const linesQuery = useQuery({
    queryKey: ['migration', 'stock-lines', query.trim(), page],
    queryFn: () => migrationApi.stockLines({ q: query.trim() || undefined, page, per_page: PER_PAGE }),
    enabled: Boolean(stage) && status.status !== 'not_started',
  });
  const summaryQuery = useQuery({
    queryKey: ['migration', 'stock-summary'],
    queryFn: migrationApi.stockSummary,
    enabled: Boolean(stage) && status.status !== 'not_started',
  });
  const confirmStage = useMutation({
    mutationFn: migrationApi.confirmStock,
    onSuccess: async () => {
      setEditingConfirmed(false);
      setEmptyAssertion(false);
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: ['migration', 'status'] }),
        queryClient.invalidateQueries({ queryKey: ['migration', 'stock-lines'] }),
        queryClient.invalidateQueries({ queryKey: ['migration', 'stock-summary'] }),
      ]);
    },
  });

  const lines = linesQuery.data?.data ?? [];
  const summary = summaryQuery.data;
  const lineCount = summary?.line_count ?? 0;
  const hasRows = lineCount > 0;
  const catalogConfirmed = status.stages.find((item) => item.key === 'catalog')?.state === 'confirmed';
  const busy = confirmStage.isPending;

  if (!stage) return null;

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
    <section className="space-y-4 rounded-lg border border-slate-200 bg-white p-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h2 className="text-lg font-semibold">{stage.label}</h2>
        {stage.state === 'confirmed' && !readOnly && !editingConfirmed && (
          <button
            type="button"
            onClick={() => setEditingConfirmed(true)}
            className="rounded-md border border-slate-300 px-3 py-2 text-sm hover:bg-slate-50"
          >
            Ubah
          </button>
        )}
      </div>

      <ErrorNotice error={linesQuery.error ?? summaryQuery.error ?? confirmStage.error} />

      <div className="grid gap-3 sm:grid-cols-4">
        <SummaryCard label="Jumlah baris lot" value={summary ? String(summary.line_count) : '…'} />
        <SummaryCard label="Jumlah produk" value={summary ? String(summary.product_count) : '…'} />
        <SummaryCard label="Nilai persediaan awal" value={summary ? formatRupiah(summary.inventory_value) : '…'} />
        <SummaryCard label="Produk master tanpa stok migrasi" value={summary ? String(summary.active_products_without_lines) : '…'} />
      </div>

      {summary && !readOnly && summary.active_products_without_lines > 0 && (
        <p role="status" className="rounded-md border border-orange-200 bg-orange-50 p-3 text-sm text-orange-800">
          Ada {summary.active_products_without_lines} produk aktif di master yang tidak tercatat melalui migrasi.
          Tahap ini hanya menerima produk baru beserta stok awal; periksa data tersebut sebelum menyelesaikan cutover.
        </p>
      )}

      <div className="space-y-3 rounded-md border border-slate-200 p-3">
        <MigrationProductDrafts
          editable={!locked && catalogConfirmed}
          importDisabledReason={
            readOnly
              ? 'Migrasi sudah selesai; data hanya dapat dilihat.'
              : !catalogConfirmed
                ? 'Konfirmasi tahap Supplier & Kategori terlebih dahulu (boleh dikosongkan) untuk mengaktifkan impor.'
                : locked
                  ? 'Klik Ubah pada tahap ini untuk mengaktifkan impor.'
                  : undefined
          }
        />
        {!catalogConfirmed && !locked && (
          <p className="rounded-md border border-orange-200 bg-orange-50 p-3 text-sm text-orange-800">
            Konfirmasi tahap Supplier & Kategori terlebih dahulu (boleh dikosongkan) sebelum menambahkan produk.
          </p>
        )}
      </div>

      <div className="flex flex-wrap items-end gap-3">
        <Field label="Cari produk">
          <input
            className={inputCls}
            value={query}
            onChange={(event) => {
              setQuery(event.target.value);
              setPage(1);
            }}
            placeholder="Nama, SKU, barcode"
          />
        </Field>
      </div>

      <div className="overflow-x-auto rounded-md border border-slate-200">
        <table className="w-full min-w-[48rem] text-left text-sm">
          <thead className="bg-slate-50 text-xs text-slate-500">
            <tr>
              <th className="px-3 py-2">Produk baru</th>
              <th className="px-3 py-2">Qty lot</th>
              <th className="px-3 py-2">HPP / unit</th>
              <th className="px-3 py-2">Kedaluwarsa</th>
              <th className="px-3 py-2">Nilai lot</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {linesQuery.isPending && <tr><td colSpan={5} className="px-3 py-6 text-center text-slate-500">Memuat stok awal…</td></tr>}
            {linesQuery.isError && <tr><td colSpan={5} className="px-3 py-6 text-center text-red-700">Daftar stok tidak dapat dimuat.</td></tr>}
            {!linesQuery.isPending && !linesQuery.isError && lines.length === 0 && (
              <tr><td colSpan={5} className="px-3 py-6 text-center text-slate-500">Belum ada lot stok awal.</td></tr>
            )}
            {lines.map((line) => (
              <tr key={line.id}>
                <td className="px-3 py-2">
                  <span className="font-medium">{line.product.name}</span>
                  <span className="block font-mono text-xs text-slate-500">
                    {line.product.sku ?? 'SKU otomatis'} · {line.product.barcode ?? 'barcode otomatis'}
                  </span>
                </td>
                <td className="px-3 py-2 tabular-nums">{formatQty(line.qty)} {line.product.unit_name}</td>
                <td className="px-3 py-2 tabular-nums">{formatRupiah(line.unit_cost ?? line.product.unit_cost)}</td>
                <td className="px-3 py-2">{line.expiry_date ?? '—'}</td>
                <td className="px-3 py-2 tabular-nums">{formatRupiah(line.line_total)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      <div className="flex items-center justify-between gap-3 text-sm">
        <span className="text-slate-500">{linesQuery.data?.total ?? 0} lot</span>
        <div className="flex gap-2">
          <button
            type="button"
            disabled={page <= 1}
            onClick={() => setPage((value) => value - 1)}
            className="rounded border border-slate-300 px-3 py-2 disabled:opacity-50"
          >
            Sebelumnya
          </button>
          <span className="self-center">{linesQuery.data?.current_page ?? 1} / {linesQuery.data?.last_page ?? 1}</span>
          <button
            type="button"
            disabled={page >= (linesQuery.data?.last_page ?? 1)}
            onClick={() => setPage((value) => value + 1)}
            className="rounded border border-slate-300 px-3 py-2 disabled:opacity-50"
          >
            Berikutnya
          </button>
        </div>
      </div>

      {!readOnly && stage.state !== 'confirmed' && (
        <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-3">
          <label className={`inline-flex items-center gap-2 text-sm ${hasRows ? 'text-slate-400' : 'text-slate-700'}`}>
            <input
              type="checkbox"
              checked={emptyAssertion}
              disabled={hasRows || busy}
              onChange={(event) => setEmptyAssertion(event.target.checked)}
            />
            Tidak ada produk dan stok awal
          </label>
          <button
            type="button"
            disabled={busy || (hasRows ? emptyAssertion : !emptyAssertion)}
            onClick={() => confirmStage.mutate(emptyAssertion)}
            className="rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white disabled:opacity-50"
          >
            {confirmStage.isPending ? 'Mengonfirmasi…' : 'Tandai tahap selesai'}
          </button>
        </div>
      )}
    </section>
  );
}

function SummaryCard({ label, value }: { label: string; value: string }) {
  return (
    <div className="rounded-md border border-slate-200 bg-slate-50 p-3">
      <p className="text-xs text-slate-500">{label}</p>
      <p className="mt-1 font-semibold tabular-nums">{value}</p>
    </div>
  );
}
