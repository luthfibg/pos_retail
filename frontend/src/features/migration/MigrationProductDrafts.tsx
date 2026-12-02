import { useRef, useState, type ChangeEvent, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ErrorNotice } from '@/components/ui/ErrorNotice';
import { Field, inputCls } from '@/components/ui/Field';
import { LocalDecimalInput } from '@/components/ui/LocalDecimalInput';
import { categoryApi, migrationApi, supplierApi } from '@/lib/api/endpoints';
import type {
  Category, MigrationProductDraft, MigrationProductDraftCsvProduct, MigrationProductDraftInput, Supplier,
} from '@/lib/api/types';
import { formatQty, formatRupiah } from '@/lib/format';
import { migrationProductDraftCsvHeader, parseMigrationProductDraftCsv } from './parseCsv';
import { parseStockBarcode } from './parseStockBarcode';

type StockFormLine = { qty: string; unitCost: string; expiryDate: string };
type ProductForm = {
  sku: string;
  barcode: string;
  name: string;
  unitName: string;
  trackExpiry: boolean;
  sellPrice: string;
  unitCost: string;
  minStock: string;
  criticalStock: string;
  restockQuantity: string;
  category: string;
  supplierIds: number[];
  draftSupplierIds: number[];
  stockLines: StockFormLine[];
};

const emptyForm = (): ProductForm => ({
  sku: '',
  barcode: '',
  name: '',
  unitName: 'pcs',
  trackExpiry: false,
  sellPrice: '',
  unitCost: '',
  minStock: '0',
  criticalStock: '0',
  restockQuantity: '0',
  category: '',
  supplierIds: [],
  draftSupplierIds: [],
  stockLines: [{ qty: '', unitCost: '', expiryDate: '' }],
});

function formFromDraft(draft: MigrationProductDraft): ProductForm {
  return {
    sku: draft.sku ?? '',
    barcode: draft.barcode ?? '',
    name: draft.name,
    unitName: draft.unit_name,
    trackExpiry: draft.track_expiry,
    sellPrice: draft.sell_price,
    unitCost: draft.unit_cost,
    minStock: draft.min_stock,
    criticalStock: draft.critical_stock,
    restockQuantity: draft.restock_quantity,
    category: draft.draft_category_id !== null
      ? `draft:${draft.draft_category_id}`
      : draft.category_id !== null ? `existing:${draft.category_id}` : '',
    supplierIds: draft.suppliers.flatMap((supplier) => supplier.supplier_id === null ? [] : [supplier.supplier_id]),
    draftSupplierIds: draft.suppliers.flatMap((supplier) => supplier.draft_supplier_id === null ? [] : [supplier.draft_supplier_id]),
    stockLines: draft.stock_lines.map((line) => ({
      qty: line.qty,
      unitCost: line.unit_cost ?? '',
      expiryDate: line.expiry_date ?? '',
    })),
  };
}

function toInput(form: ProductForm): MigrationProductDraftInput {
  const [categoryType, categoryValue] = form.category.split(':');
  const categoryId = categoryType === 'existing' && categoryValue ? Number(categoryValue) : null;
  const draftCategoryId = categoryType === 'draft' && categoryValue ? Number(categoryValue) : null;
  return {
    sku: form.sku.trim() || null,
    barcode: form.barcode.trim() || null,
    name: form.name.trim(),
    supplier_ids: form.supplierIds,
    draft_supplier_ids: form.draftSupplierIds,
    category_id: categoryId,
    draft_category_id: draftCategoryId,
    unit_name: form.unitName.trim(),
    track_expiry: form.trackExpiry,
    sell_price: form.sellPrice,
    unit_cost: form.unitCost || '0',
    min_stock: form.minStock || '0',
    critical_stock: form.criticalStock || '0',
    restock_quantity: form.restockQuantity || '0',
    stock_lines: form.stockLines.map((line) => ({
      qty: line.qty,
      unit_cost: line.unitCost || null,
      expiry_date: line.expiryDate || null,
    })),
  };
}

export function MigrationProductDrafts({
  editable,
  importDisabledReason,
}: {
  editable: boolean;
  importDisabledReason?: string;
}) {
  const queryClient = useQueryClient();
  const [form, setForm] = useState<ProductForm>(emptyForm);
  const [editingId, setEditingId] = useState<number | undefined>();
  const [csvProducts, setCsvProducts] = useState<MigrationProductDraftCsvProduct[]>([]);
  const [csvParseErrors, setCsvParseErrors] = useState<string[]>([]);
  const [csvFileName, setCsvFileName] = useState('');
  const [scanValue, setScanValue] = useState('');
  const [scanError, setScanError] = useState('');
  const [scanNotice, setScanNotice] = useState('');
  const csvInputRef = useRef<HTMLInputElement>(null);
  const scanInputRef = useRef<HTMLInputElement>(null);
  const nameInputRef = useRef<HTMLInputElement>(null);
  const draftsQuery = useQuery({
    queryKey: ['migration', 'product-drafts'],
    queryFn: migrationApi.productDrafts,
  });
  const catalogQuery = useQuery({
    queryKey: ['migration', 'catalog'],
    queryFn: migrationApi.catalogDrafts,
  });
  const categoriesQuery = useQuery({ queryKey: ['categories', 'migration'], queryFn: () => categoryApi.list(true) });
  const suppliersQuery = useQuery({
    queryKey: ['suppliers', 'migration'],
    queryFn: () => supplierApi.list({ active_only: true, per_page: 100 }),
  });
  const refresh = async () => Promise.all([
    queryClient.invalidateQueries({ queryKey: ['migration', 'product-drafts'] }),
    queryClient.invalidateQueries({ queryKey: ['migration', 'stock-lines'] }),
    queryClient.invalidateQueries({ queryKey: ['migration', 'stock-summary'] }),
    queryClient.invalidateQueries({ queryKey: ['migration', 'status'] }),
  ]);
  const save = useMutation({
    mutationFn: () => migrationApi.saveProductDraft(toInput(form), editingId),
    onSuccess: async () => {
      setForm(emptyForm());
      setEditingId(undefined);
      setScanValue('');
      setScanError('');
      setScanNotice('');
      await refresh();
      requestAnimationFrame(() => scanInputRef.current?.focus());
    },
  });
  const previewCsv = useMutation({ mutationFn: migrationApi.previewProductDraftImport });
  const importCsv = useMutation({
    mutationFn: migrationApi.importProductDrafts,
    onSuccess: async () => {
      setCsvProducts([]);
      setCsvParseErrors([]);
      setCsvFileName('');
      previewCsv.reset();
      await refresh();
    },
  });
  const remove = useMutation({ mutationFn: migrationApi.deleteProductDraft, onSuccess: refresh });
  const drafts = draftsQuery.data ?? [];
  const categories = categoriesQuery.data ?? [];
  const suppliers = suppliersQuery.data?.data ?? [];
  const editingPostedProduct = drafts.find((draft) => draft.id === editingId)?.product_id !== null
    && drafts.find((draft) => draft.id === editingId) !== undefined;
  const busy = save.isPending || remove.isPending || previewCsv.isPending || importCsv.isPending;
  const valid = form.name.trim() !== '' && form.unitName.trim() !== ''
    && form.sellPrice !== ''
    && form.stockLines.length > 0
    && form.stockLines.every((line) => line.qty !== '' && (!form.trackExpiry || line.expiryDate !== ''));

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (valid) save.mutate();
  }

  function updateLine(index: number, patch: Partial<StockFormLine>) {
    setForm((current) => ({
      ...current,
      stockLines: current.stockLines.map((line, lineIndex) => lineIndex === index ? { ...line, ...patch } : line),
    }));
  }

  function applyScannedBarcode() {
    const parsed = parseStockBarcode(scanValue);
    if (!parsed) return;
    if (parsed.kind === 'error') {
      setScanError(parsed.message);
      setScanNotice('');
      return;
    }

    const expiryDate = parsed.expiryDate;
    setForm((current) => ({
      ...current,
      barcode: parsed.barcode,
      trackExpiry: current.trackExpiry || expiryDate !== null,
      stockLines: expiryDate === null
        ? current.stockLines
        : current.stockLines.map((line, index) => index === 0
          ? { ...line, expiryDate }
          : line),
    }));
    setScanValue('');
    setScanError('');
    setScanNotice(expiryDate
      ? `Barcode produk dan tanggal kedaluwarsa ${expiryDate} diisi ke lot pertama.`
      : 'Barcode produk berhasil diisi.');
    requestAnimationFrame(() => nameInputRef.current?.focus());
  }

  async function selectCsvFile(event: ChangeEvent<HTMLInputElement>) {
    const file = event.target.files?.[0];
    if (!file) return;
    setCsvFileName(file.name);
    setCsvProducts([]);
    setCsvParseErrors([]);
    previewCsv.reset();
    importCsv.reset();
    try {
      const parsed = parseMigrationProductDraftCsv(await file.text());
      setCsvProducts(parsed.products);
      if (parsed.errors.length > 0) {
        setCsvParseErrors(parsed.errors.map((error) => `Baris ${error.line}: ${error.message}`));
        return;
      }
      if (parsed.products.length === 0) {
        setCsvParseErrors(['CSV tidak memiliki produk dan stok awal untuk diimpor.']);
        return;
      }
      previewCsv.mutate(parsed.products);
    } catch {
      setCsvParseErrors(['Berkas CSV tidak dapat dibaca.']);
    } finally {
      event.target.value = '';
    }
  }

  return (
    <div className="space-y-4">
      <div>
        <h3 className="font-medium">Produk baru + stok awal</h3>
      </div>
      <ErrorNotice error={draftsQuery.error ?? catalogQuery.error ?? categoriesQuery.error ?? suppliersQuery.error ?? save.error ?? remove.error ?? previewCsv.error ?? importCsv.error} />

      <div className="space-y-2 rounded-md bg-slate-50 p-3">
        <div>
          <h4 className="text-sm font-medium">Impor produk & stok awal dari CSV</h4>
        </div>
        <div className="flex flex-wrap items-center gap-3">
          <a
            href={`data:text/csv;charset=utf-8,%EF%BB%BF${encodeURIComponent(`${migrationProductDraftCsvHeader}\r\n`)}`}
            download="templat-produk-stok-awal.csv"
            className="text-sm text-slate-700 underline"
          >
            Unduh templat CSV produk & stok awal
          </a>
          <button
            type="button"
            disabled={!editable || busy || editingId !== undefined}
            onClick={() => csvInputRef.current?.click()}
            className="rounded-md border border-slate-300 bg-white px-3 py-2 text-sm hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
          >
            Pilih file CSV
          </button>
          <input
            ref={csvInputRef}
            type="file"
            accept=".csv,text/csv"
            className="sr-only"
            disabled={!editable || busy || editingId !== undefined}
            onChange={selectCsvFile}
          />
        </div>
        {importDisabledReason && <p role="status" className="text-xs text-slate-600">{importDisabledReason}</p>}
        {editable && editingId !== undefined && (
          <p role="status" className="text-xs text-slate-600">Simpan atau batalkan perubahan produk sebelum mengimpor CSV.</p>
        )}
        {csvFileName && <span className="ml-2 text-sm text-slate-500">{csvFileName}</span>}
        {csvParseErrors.length > 0 && <p role="alert" className="whitespace-pre-line text-sm text-red-700">{csvParseErrors.join('\n')}</p>}
        {previewCsv.isPending && <p className="text-sm text-slate-500">Memeriksa produk, supplier, kategori, dan lot…</p>}
        {previewCsv.data && (
          <div className="space-y-2">
            <p className="text-sm font-medium">
              {previewCsv.data.valid
                ? `${previewCsv.data.rows.length} produk siap disimpan.`
                : `${previewCsv.data.errors.length} masalah perlu diperbaiki sebelum impor.`}
            </p>
            <div className="max-h-60 overflow-auto rounded border border-slate-200 bg-white">
              <table className="w-full min-w-[32rem] text-left text-xs">
                <thead className="sticky top-0 bg-slate-100"><tr><th className="px-2 py-1">Baris</th><th className="px-2 py-1">Produk</th><th className="px-2 py-1">Lot</th><th className="px-2 py-1">Pemeriksaan</th></tr></thead>
                <tbody className="divide-y divide-slate-100">
                  {previewCsv.data.rows.map((row) => (
                    <tr key={`${row.line}-${row.sku ?? row.name}`}>
                      <td className="px-2 py-1">{row.line}</td>
                      <td className="px-2 py-1">{row.name}{row.sku ? ` · ${row.sku}` : ''}</td>
                      <td className="px-2 py-1">{row.stock_line_count}</td>
                      <td className="px-2 py-1">{row.errors.length ? row.errors.map((error) => `Baris ${error.line} · ${error.field}: ${error.message}`).join('; ') : 'Siap'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            {editable && (
              <button
                type="button"
                disabled={!previewCsv.data.valid || busy || editingId !== undefined || csvProducts.length === 0}
                onClick={() => importCsv.mutate(csvProducts)}
                className="rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white disabled:opacity-60"
              >
                {importCsv.isPending ? 'Mengimpor…' : 'Impor produk & stok awal'}
              </button>
            )}
          </div>
        )}
      </div>

      {editable && (
        <>
        <div className="grid gap-3 rounded-md bg-slate-50 p-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end">
          <Field label="Scan barcode untuk mengisi produk" error={scanError}>
            <input
              ref={scanInputRef}
              className={inputCls}
              autoFocus={!editingPostedProduct}
              disabled={editingPostedProduct}
              value={scanValue}
              placeholder="Pindai barcode, lalu tekan Enter"
              onChange={(event) => {
                setScanValue(event.target.value);
                setScanError('');
                setScanNotice('');
              }}
              onKeyDown={(event) => {
                if (event.key === 'Enter') {
                  event.preventDefault();
                  applyScannedBarcode();
                }
              }}
            />
          </Field>
          <button
            type="button"
            disabled={!scanValue.trim() || editingPostedProduct}
            onClick={applyScannedBarcode}
            className="rounded-md border border-slate-300 px-3 py-2 text-sm disabled:opacity-50"
          >
            Gunakan barcode
          </button>
          {scanNotice && <p role="status" className="text-sm text-emerald-700 sm:col-span-2">{scanNotice}</p>}
          <p className="text-xs text-slate-500 sm:col-span-2">Pemindaian mengisi identitas produk dan tidak mencari barcode di master data.</p>
        </div>
        <form onSubmit={submit} className="space-y-4">
          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <Field label="Nama produk">
              <input ref={nameInputRef} className={inputCls} required maxLength={200} value={form.name} onChange={(event) => setForm((current) => ({ ...current, name: event.target.value }))} />
            </Field>
            <Field label="SKU (opsional)">
              <input className={inputCls} disabled={editingPostedProduct} maxLength={40} value={form.sku} onChange={(event) => setForm((current) => ({ ...current, sku: event.target.value }))} />
            </Field>
            <Field label="Barcode (opsional)">
              <input className={inputCls} disabled={editingPostedProduct} maxLength={64} value={form.barcode} onChange={(event) => setForm((current) => ({ ...current, barcode: event.target.value }))} />
            </Field>
            <Field label="Satuan">
              <input className={inputCls} required maxLength={20} value={form.unitName} onChange={(event) => setForm((current) => ({ ...current, unitName: event.target.value }))} />
            </Field>
            <Field label="Harga jual">
              <LocalDecimalInput className={inputCls} kind="price" required min="0" value={form.sellPrice} onChange={(sellPrice) => setForm((current) => ({ ...current, sellPrice }))} />
            </Field>
            <Field label="HPP produk (opsional)">
              <LocalDecimalInput className={inputCls} kind="cost" min="0" value={form.unitCost} onChange={(unitCost) => setForm((current) => ({ ...current, unitCost }))} />
            </Field>
            <Field label="Kategori">
              <select className={inputCls} value={form.category} onChange={(event) => setForm((current) => ({ ...current, category: event.target.value }))}>
                <option value="">Tanpa kategori</option>
                {categories.map((category: Category) => <option key={`existing-${category.id}`} value={`existing:${category.id}`}>{category.name}</option>)}
                {(catalogQuery.data?.categories ?? [])
                  .map((category) => <option key={`draft-${category.id}`} value={`draft:${category.id}`}>{category.name} (draft)</option>)}
              </select>
            </Field>
            <label className="flex items-center gap-2 self-end pb-2 text-sm">
              <input type="checkbox" checked={form.trackExpiry} onChange={(event) => setForm((current) => ({ ...current, trackExpiry: event.target.checked, stockLines: current.stockLines.map((line) => ({ ...line, expiryDate: event.target.checked ? line.expiryDate : '' })) }))} />
              Lacak kedaluwarsa
            </label>
          </div>

          <div className="grid gap-3 sm:grid-cols-2">
            <Field label="Supplier (opsional)">
              <select multiple className={`${inputCls} min-h-28`} value={[
                ...form.supplierIds.map((id) => `existing:${id}`),
                ...form.draftSupplierIds.map((id) => `draft:${id}`),
              ]} onChange={(event) => {
                const values = Array.from(event.target.selectedOptions).map((option) => option.value);
                setForm((current) => ({
                  ...current,
                  supplierIds: values.filter((value) => value.startsWith('existing:')).map((value) => Number(value.slice(9))),
                  draftSupplierIds: values.filter((value) => value.startsWith('draft:')).map((value) => Number(value.slice(6))),
                }));
              }}>
                {suppliers.map((supplier: Supplier) => <option key={`existing-${supplier.id}`} value={`existing:${supplier.id}`}>{supplier.code} · {supplier.name}</option>)}
                {(catalogQuery.data?.suppliers ?? [])
                  .map((supplier) => <option key={`draft-${supplier.id}`} value={`draft:${supplier.id}`}>{supplier.code} · {supplier.name} (draft)</option>)}
              </select>
            </Field>
            <div className="grid gap-3 sm:grid-cols-3">
              <Field label="Stok minimum">
                <LocalDecimalInput className={inputCls} kind="quantity" min="0" value={form.minStock} onChange={(minStock) => setForm((current) => ({ ...current, minStock }))} />
              </Field>
              <Field label="Stok kritis">
                <LocalDecimalInput className={inputCls} kind="quantity" min="0" value={form.criticalStock} onChange={(criticalStock) => setForm((current) => ({ ...current, criticalStock }))} />
              </Field>
              <Field label="Jumlah restok">
                <LocalDecimalInput className={inputCls} kind="quantity" min="0" value={form.restockQuantity} onChange={(restockQuantity) => setForm((current) => ({ ...current, restockQuantity }))} />
              </Field>
            </div>
          </div>

          <div className="space-y-3 rounded-md bg-slate-50 p-3">
            <h4 className="text-sm font-medium">Lot stok awal</h4>
            {form.stockLines.map((line, index) => (
              <div key={index} className="grid gap-3 sm:grid-cols-3">
                <Field label="Qty">
                  <LocalDecimalInput className={inputCls} kind="quantity" required min="0.001" value={line.qty} onChange={(qty) => updateLine(index, { qty })} />
                </Field>
                <Field label="HPP lot (opsional)">
                  <LocalDecimalInput className={inputCls} kind="cost" min="0" value={line.unitCost} onChange={(unitCost) => updateLine(index, { unitCost })} />
                </Field>
                {form.trackExpiry && (
                  <Field label="Kedaluwarsa">
                    <input type="date" required className={inputCls} value={line.expiryDate} onChange={(event) => updateLine(index, { expiryDate: event.target.value })} />
                  </Field>
                )}
              </div>
            ))}
            <div className="flex flex-wrap gap-2">
              {form.trackExpiry && <button type="button" onClick={() => setForm((current) => ({ ...current, stockLines: [...current.stockLines, { qty: '', unitCost: '', expiryDate: '' }] }))} className="rounded-md border border-slate-300 px-3 py-2 text-sm">Tambah lot</button>}
              {form.stockLines.length > 1 && <button type="button" onClick={() => setForm((current) => ({ ...current, stockLines: current.stockLines.slice(0, -1) }))} className="rounded-md border border-slate-300 px-3 py-2 text-sm">Hapus lot terakhir</button>}
              <button type="submit" disabled={!valid || busy} className="rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white disabled:opacity-60">{save.isPending ? 'Menyimpan…' : editingId ? 'Simpan perubahan produk' : 'Simpan produk & stok awal'}</button>
              {editingId && <button type="button" onClick={() => { setForm(emptyForm()); setEditingId(undefined); }} className="rounded-md border border-slate-300 px-3 py-2 text-sm">Batal</button>}
            </div>
          </div>
        </form>
        </>
      )}

      {drafts.length > 0 && (
        <div className="overflow-x-auto rounded-md border border-slate-200">
          <table className="w-full min-w-[36rem] text-left text-sm">
            <thead className="bg-slate-50 text-xs text-slate-500"><tr><th className="px-3 py-2">Produk</th><th className="px-3 py-2">Harga jual</th><th className="px-3 py-2">Stok draft</th>{editable && <th className="px-3 py-2" />}</tr></thead>
            <tbody className="divide-y divide-slate-100">
              {drafts.map((draft) => (
                <tr key={draft.id}>
                  <td className="px-3 py-2"><strong>{draft.name}</strong><span className="block text-xs text-slate-500">{draft.sku ?? 'SKU otomatis'} · {draft.category_id || draft.draft_category_id ? 'berkategori' : 'tanpa kategori'}</span></td>
                  <td className="px-3 py-2 tabular-nums">{formatRupiah(draft.sell_price)}</td>
                  <td className="px-3 py-2">{draft.stock_lines.map((line) => `${formatQty(line.qty)} ${draft.unit_name}${line.expiry_date ? ` · ${line.expiry_date}` : ''}`).join(', ')}</td>
                  {editable && <td className="whitespace-nowrap px-3 py-2 text-right">
                    <button type="button" disabled={busy} onClick={() => { setEditingId(draft.id); setForm(formFromDraft(draft)); setScanError(''); setScanNotice(''); }} className="mr-3 underline">Ubah</button>
                    <button type="button" disabled={busy} onClick={() => remove.mutate(draft.id)} className="text-red-700 underline">Hapus</button>
                  </td>}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {!draftsQuery.isPending && drafts.length === 0 && <p className="text-sm text-slate-500">Belum ada produk draft.</p>}
    </div>
  );
}
