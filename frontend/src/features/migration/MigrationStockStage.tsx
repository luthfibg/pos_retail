import { useMemo, useRef, useState, type ChangeEvent, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ApiError } from '@/lib/api/client';
import { migrationApi, productApi } from '@/lib/api/endpoints';
import type {
  MigrationStockImportPreview, MigrationStockImportRow, MigrationStockLine,
  Product,
} from '@/lib/api/types';
import { ErrorNotice } from '@/components/ui/ErrorNotice';
import { Field, inputCls } from '@/components/ui/Field';
import { LocalDecimalInput } from '@/components/ui/LocalDecimalInput';
import { ProductPicker } from '@/features/inventory/ProductPicker';
import type { ProductOption } from '@/features/inventory/openingForm';
import { formatQty, formatRupiah } from '@/lib/format';
import { useMigrationContext } from './MigrationLayout';
import {
  buildMigrationStockInput, mapMigrationImportErrors, validateMigrationStockDraft,
  type MigrationImportError, type MigrationStockDraft, type MigrationStockDraftErrors,
} from './migrationStockForm';
import { parseMigrationStockCsv } from './parseCsv';
import { parseStockBarcode } from './parseStockBarcode';
import { MigrationProductDrafts } from './MigrationProductDrafts';

const PER_PAGE = 25;

const emptyDraft = (): MigrationStockDraft => ({
  productId: null,
  qty: '',
  unitCost: '',
  expiryDate: '',
  trackExpiry: false,
});

function stockFormServerErrors(error: unknown): MigrationStockDraftErrors {
  if (!(error instanceof ApiError)) return {};
  const mapped: MigrationStockDraftErrors = {};
  for (const [key, messages] of Object.entries(error.errors ?? {})) {
    const field = key.replace(/^items\.0\./, '');
    if (['qty', 'unit_cost', 'expiry_date'].includes(field)) {
      mapped[field as keyof MigrationStockDraftErrors] = messages[0] ?? 'Nilai tidak valid.';
    } else if (field === 'product_id') {
      mapped.product = messages[0] ?? 'Produk tidak valid.';
    }
  }
  return mapped;
}

export function MigrationStockStage() {
  const { status, start, startPending, startError } = useMigrationContext();
  const stage = status.stages.find((item) => item.key === 'stock');
  const queryClient = useQueryClient();
  const [query, setQuery] = useState('');
  const [page, setPage] = useState(1);
  const [selectedIds, setSelectedIds] = useState<number[]>([]);
  const [draft, setDraft] = useState<MigrationStockDraft>(emptyDraft);
  const [selectedProduct, setSelectedProduct] = useState<ProductOption | null>(null);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [scanValue, setScanValue] = useState('');
  const [scanError, setScanError] = useState('');
  const [scanPending, setScanPending] = useState(false);
  const [unitCostEdited, setUnitCostEdited] = useState(false);
  const [draftErrors, setDraftErrors] = useState<MigrationStockDraftErrors>({});
  const [showDraftErrors, setShowDraftErrors] = useState(false);
  const [editingConfirmed, setEditingConfirmed] = useState(false);
  const [emptyAssertion, setEmptyAssertion] = useState(false);
  const [importRows, setImportRows] = useState<MigrationStockImportRow[]>([]);
  const [importPreview, setImportPreview] = useState<MigrationStockImportPreview | null>(null);
  const [importErrors, setImportErrors] = useState<MigrationImportError[]>([]);
  const [csvError, setCsvError] = useState('');
  const [importFileName, setImportFileName] = useState('');
  const scanInputRef = useRef<HTMLInputElement>(null);
  const qtyInputRef = useRef<HTMLInputElement>(null);
  const expiryInputRef = useRef<HTMLInputElement>(null);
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

  const refresh = async () => {
    await Promise.all([
      queryClient.invalidateQueries({ queryKey: ['migration', 'status'] }),
      queryClient.invalidateQueries({ queryKey: ['migration', 'stock-lines'] }),
      queryClient.invalidateQueries({ queryKey: ['migration', 'stock-summary'] }),
    ]);
  };

  const saveLine = useMutation({
    mutationFn: async ({ id, input, product }: {
      id: number | null;
      input: NonNullable<ReturnType<typeof buildMigrationStockInput>>;
      product: ProductOption | null;
      unitCostEdited: boolean;
    }) => {
      let targetId = id;
      let existingLineId: number | null = null;
      if (targetId === null && product) {
        const searchTerm = product.sku;
        if (searchTerm) {
          let page = 1;
          let lastPage = 1;
          while (page <= lastPage && existingLineId === null) {
            const existing = await migrationApi.stockLines({ q: searchTerm, page, per_page: 100 });
            existingLineId = existing.data.find((line) => (
              line.product_id === product.id && (line.expiry_date ?? '') === (input.expiry_date ?? '')
            ))?.id ?? null;
            lastPage = existing.last_page;
            page += 1;
          }
          targetId = existingLineId;
        }
      }

      if (existingLineId !== null) {
        return migrationApi.updateStockLine(existingLineId, unitCostEdited
          ? input
          : { qty: input.qty });
      }

      return targetId === null
        ? migrationApi.createStockLines([input]).then((rows) => rows[0])
        : migrationApi.updateStockLine(targetId, input);
    },
    onSuccess: async () => {
      setDraft(emptyDraft());
      setSelectedProduct(null);
      setEditingId(null);
      setScanValue('');
      setScanError('');
      setUnitCostEdited(false);
      setDraftErrors({});
      setShowDraftErrors(false);
      setEditingConfirmed(true);
      setEmptyAssertion(false);
      await refresh();
      requestAnimationFrame(() => scanInputRef.current?.focus());
    },
    onError: (error) => {
      setDraftErrors(stockFormServerErrors(error));
      setShowDraftErrors(true);
    },
  });
  const deleteLine = useMutation({
    mutationFn: migrationApi.deleteStockLine,
    onSuccess: async () => {
      setSelectedIds([]);
      setEditingConfirmed(true);
      await refresh();
    },
  });
  const deleteLines = useMutation({
    mutationFn: migrationApi.deleteStockLines,
    onSuccess: async () => {
      setSelectedIds([]);
      setEditingConfirmed(true);
      await refresh();
    },
  });
  const confirmStage = useMutation({
    mutationFn: migrationApi.confirmStock,
    onSuccess: async () => {
      setEditingConfirmed(false);
      setEmptyAssertion(false);
      await refresh();
    },
  });
  const previewCsv = useMutation({
    mutationFn: migrationApi.previewStockImport,
    onSuccess: (preview) => setImportPreview(preview),
  });
  const importCsv = useMutation({
    mutationFn: migrationApi.importStock,
    onSuccess: async () => {
      setImportRows([]);
      setImportPreview(null);
      setImportErrors([]);
      setCsvError('');
      setImportFileName('');
      setEditingConfirmed(true);
      await refresh();
    },
    onError: (error) => {
      if (error instanceof ApiError) {
        setImportErrors(mapMigrationImportErrors(error.errors, importRows));
      } else {
        setCsvError('Impor gagal. Periksa koneksi, lalu coba lagi.');
      }
    },
  });

  const lines = linesQuery.data?.data ?? [];
  const summary = summaryQuery.data;
  const pageIds = useMemo(() => lines.filter((line) => line.product_id !== null).map((line) => line.id), [lines]);
  const catalogConfirmed = status.stages.find((item) => item.key === 'catalog')?.state === 'confirmed';
  const allSelected = pageIds.length > 0 && pageIds.every((id) => selectedIds.includes(id));
  const draftInput = buildMigrationStockInput(draft);
  const localErrors = validateMigrationStockDraft(draft);
  const lineCount = summary?.line_count ?? 0;
  const hasRows = lineCount > 0;
  const busy = scanPending || saveLine.isPending || deleteLine.isPending || deleteLines.isPending || confirmStage.isPending;

  function resetDraft() {
    setDraft(emptyDraft());
    setSelectedProduct(null);
    setEditingId(null);
    setScanError('');
    setDraftErrors({});
    setShowDraftErrors(false);
    saveLine.reset();
    requestAnimationFrame(() => scanInputRef.current?.focus());
  }

  function edit(line: MigrationStockLine) {
    setEditingId(line.id);
    setSelectedProduct({
      id: line.product.id,
      sku: line.product.sku ?? '',
      name: line.product.name,
      unit_name: line.product.unit_name,
      track_expiry: line.product.track_expiry,
    });
    setUnitCostEdited(false);
    setDraft({
      productId: line.product_id,
      qty: line.qty,
      unitCost: line.unit_cost ?? line.product.unit_cost,
      expiryDate: line.expiry_date ?? '',
      trackExpiry: line.product.track_expiry,
    });
    setDraftErrors({});
    setShowDraftErrors(false);
    saveLine.reset();
  }

  function focusNextEntry(trackExpiry: boolean, expiryDate: string) {
    requestAnimationFrame(() => {
      if (trackExpiry && !expiryDate) expiryInputRef.current?.focus();
      else qtyInputRef.current?.focus();
    });
  }

  function submitDraft(event?: FormEvent<HTMLFormElement>) {
    event?.preventDefault();
    if (!draftInput) {
      setShowDraftErrors(true);
      setDraftErrors(localErrors);
      return;
    }
    saveLine.mutate({ id: editingId, input: draftInput, product: selectedProduct, unitCostEdited });
  }

  async function submitScannedBarcode() {
    if (scanPending || draft.productId !== null) return;
    const parsed = parseStockBarcode(scanValue);
    if (!parsed) return;
    if (parsed.kind === 'error') {
      setScanError(parsed.message);
      return;
    }

    setScanPending(true);
    setScanError('');
    let foundProduct = false;
    try {
      const candidates = [parsed.barcode];
      if (/^0\d{13}$/.test(parsed.barcode)) candidates.push(parsed.barcode.slice(1));
      let product: Product | null = null;
      for (const barcode of candidates) {
        try {
          product = await productApi.byBarcode(barcode);
          break;
        } catch (error) {
          if (!(error instanceof ApiError) || error.status !== 404) throw error;
        }
      }

      if (!product) {
        setScanError('Produk tidak ditemukan. Periksa barcode atau pilih produk secara manual.');
        return;
      }
      if (product.status !== 'active') {
        setScanError('Produk tidak aktif dan tidak dapat dimasukkan ke stok awal.');
        return;
      }
      if (parsed.expiryDate && !product.track_expiry) {
        setScanError('Barcode memuat tanggal kedaluwarsa, tetapi produk belum melacak kedaluwarsa. Periksa data produk.');
        return;
      }

      const expiryDate = parsed.expiryDate ?? '';
      setSelectedProduct({
        id: product.id,
        sku: product.sku,
        name: product.name,
        unit_name: product.unit_name,
        track_expiry: product.track_expiry,
      });
      setDraft({
        productId: product.id,
        qty: '',
        unitCost: product.unit_cost,
        expiryDate,
        trackExpiry: product.track_expiry,
      });
      setUnitCostEdited(false);
      setDraftErrors({});
      setShowDraftErrors(false);
      setScanValue('');
      foundProduct = true;
      focusNextEntry(product.track_expiry, expiryDate);
    } catch (error) {
      setScanError(error instanceof ApiError
        ? error.firstError()
        : 'Produk tidak dapat dicari. Periksa koneksi, lalu coba lagi.');
    } finally {
      setScanPending(false);
      if (!foundProduct) requestAnimationFrame(() => scanInputRef.current?.focus());
    }
  }

  async function selectCsvFile(event: ChangeEvent<HTMLInputElement>) {
    const file = event.target.files?.[0];
    if (!file) return;
    setImportPreview(null);
    setImportErrors([]);
    setCsvError('');
    previewCsv.reset();
    importCsv.reset();
    setImportFileName(file.name);
    try {
      const parsed = parseMigrationStockCsv(await file.text());
      setImportRows(parsed.rows);
      if (parsed.errors.length > 0) {
        setCsvError(parsed.errors.map((error) => `Baris ${error.line}: ${error.message}`).join('\n'));
        return;
      }
      if (parsed.rows.length === 0) {
        setCsvError('CSV tidak memiliki baris stok untuk diimpor.');
        return;
      }
      previewCsv.mutate(parsed.rows);
    } catch {
      setCsvError('Berkas CSV tidak dapat dibaca.');
    } finally {
      event.target.value = '';
    }
  }

  function toggleSelected(id: number) {
    setSelectedIds((ids) => ids.includes(id) ? ids.filter((item) => item !== id) : [...ids, id]);
  }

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
          <button type="button" onClick={() => setEditingConfirmed(true)} className="rounded-md border border-slate-300 px-3 py-2 text-sm hover:bg-slate-50">
            Ubah
          </button>
        )}
      </div>

      <ErrorNotice error={linesQuery.error ?? summaryQuery.error ?? saveLine.error ?? deleteLine.error ?? deleteLines.error ?? confirmStage.error ?? previewCsv.error ?? importCsv.error} />

      <div className="grid gap-3 sm:grid-cols-4">
        <SummaryCard label="Jumlah baris" value={summary ? String(summary.line_count) : '…'} />
        <SummaryCard label="Jumlah produk" value={summary ? String(summary.product_count) : '…'} />
        <SummaryCard label="Nilai persediaan awal" value={summary ? formatRupiah(summary.inventory_value) : '…'} />
        <SummaryCard label="Produk aktif tanpa stok awal" value={summary ? String(summary.active_products_without_lines) : '…'} />
      </div>

      {!locked && (
        <>
        <MigrationProductDrafts editable={catalogConfirmed} />
        {!catalogConfirmed && <p className="rounded-md border border-orange-200 bg-orange-50 p-3 text-sm text-orange-800">Selesaikan tahap Supplier & Kategori sebelum menambahkan produk baru. Supplier dan kategori boleh dikosongkan.</p>}
        <div className="space-y-4 rounded-md border border-slate-200 p-3">
          <h3 className="font-medium">{editingId === null ? 'Tambah produk' : 'Ubah baris stok'}</h3>
          <form onSubmit={submitDraft} className="grid gap-3 md:grid-cols-5">
            {editingId === null && (
              <Field label="Scan barcode (EAN / GS1)" error={scanError}>
                <input
                  ref={scanInputRef}
                  className={inputCls}
                  value={scanValue}
                  disabled={busy || draft.productId !== null}
                  placeholder="Pindai barcode, lalu tekan Enter"
                  autoFocus
                  onChange={(event) => {
                    setScanValue(event.target.value);
                    setScanError('');
                  }}
                  onKeyDown={(event) => {
                    if (event.key === 'Enter') {
                      event.preventDefault();
                      void submitScannedBarcode();
                    }
                  }}
                />
              </Field>
            )}
            <Field label="Produk" error={draftErrors.product ?? (showDraftErrors ? localErrors.product : undefined)}>
              {editingId === null ? (
                <ProductPicker
                  value={selectedProduct}
                  disabled={busy}
                  placeholder="Cari nama, SKU, atau barcode"
                  onChange={(product) => {
                    setSelectedProduct(product);
                    setScanError('');
                    setDraft((current) => {
                      const sameProduct = product?.id === current.productId;
                      return {
                        ...current,
                        productId: product?.id ?? null,
                        qty: sameProduct ? current.qty : '',
                        trackExpiry: product?.track_expiry ?? false,
                        unitCost: sameProduct ? current.unitCost : '',
                        expiryDate: sameProduct && product?.track_expiry ? current.expiryDate : '',
                      };
                    });
                    setUnitCostEdited(false);
                    if (!product) requestAnimationFrame(() => scanInputRef.current?.focus());
                  }}
                  onSelect={(product: Product) => {
                    setDraft((current) => ({
                      ...current,
                      unitCost: product.unit_cost,
                      trackExpiry: product.track_expiry,
                    }));
                    focusNextEntry(product.track_expiry, '');
                  }}
                />
              ) : (
                <div className="flex min-h-11 items-center rounded-md border border-slate-200 bg-slate-50 px-3 text-sm">
                  {selectedProduct?.sku} · {selectedProduct?.name}
                </div>
              )}
            </Field>
            {draft.trackExpiry ? (
              <Field label="Kedaluwarsa" error={draftErrors.expiry_date ?? (showDraftErrors ? localErrors.expiry_date : undefined)}>
                <input
                  ref={expiryInputRef}
                  type="date"
                  className={inputCls}
                  value={draft.expiryDate}
                  onChange={(event) => setDraft((current) => ({ ...current, expiryDate: event.target.value }))}
                  onKeyDown={(event) => {
                    if (event.key === 'Enter') {
                      event.preventDefault();
                      qtyInputRef.current?.focus();
                    }
                  }}
                />
              </Field>
            ) : <div />}
            <Field label="Qty" error={draftErrors.qty ?? (showDraftErrors ? localErrors.qty : undefined)}>
              <LocalDecimalInput
                elementRef={qtyInputRef}
                className={inputCls}
                kind="quantity"
                required
                value={draft.qty}
                onChange={(qty) => setDraft((current) => ({ ...current, qty }))}
                onKeyDown={(event) => {
                  if (event.key === 'Enter') {
                    event.preventDefault();
                    submitDraft();
                  }
                }}
              />
            </Field>
            <Field label="HPP per satuan" error={draftErrors.unit_cost ?? (showDraftErrors ? localErrors.unit_cost : undefined)}>
              <LocalDecimalInput
                className={inputCls}
                kind="cost"
                value={draft.unitCost}
                onChange={(unitCost) => {
                  setDraft((current) => ({ ...current, unitCost }));
                  setUnitCostEdited(true);
                }}
                onKeyDown={(event) => {
                  if (event.key === 'Enter') {
                    event.preventDefault();
                    submitDraft();
                  }
                }}
              />
            </Field>
            <div className="flex items-end gap-2">
              <button type="submit" disabled={busy || !draftInput} className="rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white disabled:opacity-60">
                {saveLine.isPending ? 'Menyimpan…' : 'Simpan (Enter)'}
              </button>
              {editingId !== null && <button type="button" disabled={busy} onClick={resetDraft} className="rounded-md border border-slate-300 px-3 py-2 text-sm">Batal</button>}
            </div>
          </form>

          {editingId === null && (
            <div className="flex flex-wrap items-center gap-3 border-t border-slate-100 pt-3">
              <label className="inline-flex cursor-pointer items-center rounded-md border border-slate-300 px-3 py-2 text-sm hover:bg-slate-50">
                Impor CSV stok produk terdaftar
                <input type="file" accept=".csv,text/csv" className="sr-only" onChange={selectCsvFile} />
              </label>
              <a
                href="data:text/csv;charset=utf-8,%EF%BB%BFsku%3Bqty%3Bunit_cost%3Bexpiry_date%0D%0A"
                download="templat-stok-awal.csv"
                className="text-sm text-slate-700 underline"
              >
                Unduh templat stok produk terdaftar
              </a>
              {importFileName && <span className="text-sm text-slate-500">{importFileName}</span>}
            </div>
          )}

          {csvError && <p role="alert" className="whitespace-pre-line text-sm text-red-700">{csvError}</p>}
          {previewCsv.isPending && <p className="text-sm text-slate-500">Memeriksa CSV…</p>}
          {importPreview && (
            <div className="space-y-2 border-t border-slate-100 pt-3">
              <p className="text-sm font-medium">
                {importPreview.valid ? `${importPreview.rows.length} baris siap disimpan.` : `${importPreview.errors.length} baris perlu diperbaiki.`}
              </p>
              <div className="max-h-60 overflow-auto rounded border border-slate-200">
                <table className="w-full text-left text-sm">
                  <thead className="bg-slate-50 text-xs text-slate-500"><tr><th className="px-2 py-2">Baris</th><th className="px-2 py-2">Produk</th><th className="px-2 py-2">Qty</th><th className="px-2 py-2">Hasil</th></tr></thead>
                  <tbody className="divide-y divide-slate-100">
                    {importPreview.rows.map((row) => (
                      <tr key={`${row.line}-${row.sku ?? row.barcode}`}>
                        <td className="px-2 py-2">{row.line}</td>
                        <td className="px-2 py-2">{row.product ? `${row.product.sku} · ${row.product.name}` : row.sku ?? row.barcode}</td>
                        <td className="px-2 py-2 tabular-nums">{row.qty}</td>
                        <td className="px-2 py-2">{row.errors.length ? row.errors.map((item) => item.message).join(' ') : 'Valid'}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              {importErrors.map((error) => <p key={`${error.line}-${error.field}`} role="alert" className="text-sm text-red-700">Baris {error.line}: {error.message}</p>)}
              <button
                type="button"
                disabled={!importPreview.valid || importCsv.isPending}
                onClick={() => importCsv.mutate(importRows)}
                className="rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white disabled:opacity-60"
              >
                {importCsv.isPending ? 'Menyimpan…' : 'Simpan impor'}
              </button>
            </div>
          )}
        </div>
        </>
      )}
      {locked && <MigrationProductDrafts editable={false} />}

      <div className="flex flex-wrap items-center gap-3">
        <Field label="Cari produk">
          <input className={inputCls} value={query} onChange={(event) => { setSelectedIds([]); setQuery(event.target.value); setPage(1); }} placeholder="Nama, SKU, barcode" />
        </Field>
        {!locked && (
          <button
            type="button"
            disabled={selectedIds.length === 0 || busy}
            onClick={() => deleteLines.mutate(selectedIds)}
            className="mt-5 rounded-md border border-slate-300 px-3 py-2 text-sm disabled:opacity-50"
          >
            Hapus pilihan ({selectedIds.length})
          </button>
        )}
      </div>

      <div className="overflow-x-auto rounded-md border border-slate-200">
        <table className="w-full min-w-[52rem] text-left text-sm">
          <thead className="bg-slate-50 text-xs text-slate-500">
            <tr>
              {!locked && <th className="w-10 px-3 py-2"><input aria-label="Pilih semua baris halaman" type="checkbox" checked={allSelected} onChange={(event) => setSelectedIds((ids) => event.target.checked ? [...new Set([...ids, ...pageIds])] : ids.filter((id) => !pageIds.includes(id)))} /></th>}
              <th className="px-3 py-2">Produk</th><th className="px-3 py-2">Qty</th><th className="px-3 py-2">HPP / unit</th><th className="px-3 py-2">Kedaluwarsa</th><th className="px-3 py-2">Nilai</th>
              {!locked && <th className="px-3 py-2" />}
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {linesQuery.isPending && <tr><td colSpan={locked ? 5 : 7} className="px-3 py-6 text-center text-slate-500">Memuat stok awal…</td></tr>}
            {linesQuery.isError && <tr><td colSpan={locked ? 5 : 7} className="px-3 py-6 text-center text-red-700">Daftar stok tidak dapat dimuat.</td></tr>}
            {!linesQuery.isPending && !linesQuery.isError && lines.length === 0 && (
              <tr><td colSpan={locked ? 5 : 7} className="px-3 py-6 text-center text-slate-500">Belum ada baris stok awal.</td></tr>
            )}
            {lines.map((line) => (
              <tr key={line.id}>
                {!locked && <td className="px-3 py-2">{line.product_id !== null && <input aria-label={`Pilih ${line.product.name}`} type="checkbox" checked={selectedIds.includes(line.id)} onChange={() => toggleSelected(line.id)} />}</td>}
                <td className="px-3 py-2"><span className="font-medium">{line.product.name}</span>{line.product_id === null && <span className="ml-2 rounded bg-blue-50 px-1.5 py-0.5 text-xs text-blue-700">draft</span>}<span className="block font-mono text-xs text-slate-500">{line.product.sku ?? 'SKU otomatis'} · {line.product.barcode ?? 'barcode otomatis'}</span></td>
                <td className="px-3 py-2 tabular-nums">{formatQty(line.qty)} {line.product.unit_name}</td>
                <td className="px-3 py-2 tabular-nums">{formatRupiah(line.unit_cost ?? line.product.unit_cost)}</td>
                <td className="px-3 py-2">{line.product.track_expiry ? line.expiry_date ?? '—' : '—'}</td>
                <td className="px-3 py-2 tabular-nums">{formatRupiah(line.line_total)}</td>
                {!locked && line.product_id !== null && (
                  <td className="px-3 py-2 text-right">
                    <button type="button" disabled={busy} onClick={() => edit(line)} className="mr-2 text-sm underline disabled:opacity-50">Ubah</button>
                    <button type="button" disabled={busy} onClick={() => deleteLine.mutate(line.id)} className="text-sm text-red-700 underline disabled:opacity-50">Hapus</button>
                  </td>
                )}
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      <div className="flex items-center justify-between gap-3 text-sm">
        <span className="text-slate-500">{linesQuery.data?.total ?? 0} baris</span>
        <div className="flex gap-2">
          <button type="button" disabled={page <= 1} onClick={() => { setSelectedIds([]); setPage((value) => value - 1); }} className="rounded border border-slate-300 px-3 py-2 disabled:opacity-50">Sebelumnya</button>
          <span className="self-center">{linesQuery.data?.current_page ?? 1} / {linesQuery.data?.last_page ?? 1}</span>
          <button type="button" disabled={page >= (linesQuery.data?.last_page ?? 1)} onClick={() => { setSelectedIds([]); setPage((value) => value + 1); }} className="rounded border border-slate-300 px-3 py-2 disabled:opacity-50">Berikutnya</button>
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
            Tidak ada stok awal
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
