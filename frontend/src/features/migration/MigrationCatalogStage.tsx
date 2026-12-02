import { useRef, useState, type ChangeEvent, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ErrorNotice } from '@/components/ui/ErrorNotice';
import { Field, inputCls } from '@/components/ui/Field';
import { migrationApi } from '@/lib/api/endpoints';
import type { MigrationCatalogDraftCategory, MigrationCatalogDraftSupplier } from '@/lib/api/types';
import { useMigrationContext } from './MigrationLayout';
import {
  parseMigrationCatalogCategoryCsv,
  parseMigrationCatalogSupplierCsv,
  type MigrationCatalogCategoryCsvRow,
  type MigrationCatalogSupplierCsvRow,
} from './parseCsv';

type SupplierForm = Omit<MigrationCatalogDraftSupplier, 'id'>;

const emptySupplier = (): SupplierForm => ({
  code: '',
  name: '',
  contact_name: null,
  phone: null,
  address: null,
});

export function MigrationCatalogStage() {
  const { status, start, startPending, startError } = useMigrationContext();
  const stage = status.stages.find((item) => item.key === 'catalog');
  const queryClient = useQueryClient();
  const [supplier, setSupplier] = useState<SupplierForm>(emptySupplier);
  const [supplierId, setSupplierId] = useState<number | undefined>();
  const [categoryName, setCategoryName] = useState('');
  const [categoryId, setCategoryId] = useState<number | undefined>();
  const [editing, setEditing] = useState(false);
  const [supplierCsvRows, setSupplierCsvRows] = useState<MigrationCatalogSupplierCsvRow[]>([]);
  const [supplierCsvErrors, setSupplierCsvErrors] = useState<string[]>([]);
  const [supplierCsvFileName, setSupplierCsvFileName] = useState('');
  const [supplierImportNotice, setSupplierImportNotice] = useState('');
  const [categoryCsvRows, setCategoryCsvRows] = useState<MigrationCatalogCategoryCsvRow[]>([]);
  const [categoryCsvErrors, setCategoryCsvErrors] = useState<string[]>([]);
  const [categoryCsvFileName, setCategoryCsvFileName] = useState('');
  const [categoryImportNotice, setCategoryImportNotice] = useState('');
  const supplierCsvInputRef = useRef<HTMLInputElement>(null);
  const categoryCsvInputRef = useRef<HTMLInputElement>(null);
  const draftsQuery = useQuery({
    queryKey: ['migration', 'catalog'],
    queryFn: migrationApi.catalogDrafts,
    enabled: status.status !== 'not_started',
  });
  const refresh = async () => Promise.all([
    queryClient.invalidateQueries({ queryKey: ['migration', 'catalog'] }),
    queryClient.invalidateQueries({ queryKey: ['migration', 'status'] }),
  ]);
  const saveSupplier = useMutation({
    mutationFn: () => migrationApi.saveCatalogSupplier(supplier, supplierId),
    onSuccess: async () => {
      setSupplier(emptySupplier());
      setSupplierId(undefined);
      setEditing(true);
      await refresh();
    },
  });
  const deleteSupplier = useMutation({
    mutationFn: migrationApi.deleteCatalogSupplier,
    onSuccess: refresh,
  });
  const saveCategory = useMutation({
    mutationFn: () => migrationApi.saveCatalogCategory({ name: categoryName.trim() }, categoryId),
    onSuccess: async () => {
      setCategoryName('');
      setCategoryId(undefined);
      setEditing(true);
      await refresh();
    },
  });
  const importSuppliers = useMutation({
    mutationFn: migrationApi.importCatalogSuppliers,
    onSuccess: async ({ imported_count }) => {
      setSupplierCsvRows([]);
      setSupplierCsvFileName('');
      setSupplierImportNotice(`${imported_count} supplier berhasil diimpor.`);
      await refresh();
    },
  });
  const importCategories = useMutation({
    mutationFn: migrationApi.importCatalogCategories,
    onSuccess: async ({ imported_count }) => {
      setCategoryCsvRows([]);
      setCategoryCsvFileName('');
      setCategoryImportNotice(`${imported_count} kategori berhasil diimpor.`);
      await refresh();
    },
  });
  const deleteCategory = useMutation({
    mutationFn: migrationApi.deleteCatalogCategory,
    onSuccess: refresh,
  });
  const confirm = useMutation({
    mutationFn: migrationApi.confirmCatalog,
    onSuccess: async () => {
      setEditing(false);
      await refresh();
    },
  });

  if (!stage) return null;
  const readOnly = status.status === 'completed';
  const locked = readOnly || (stage.state === 'confirmed' && !editing);
  const suppliers = draftsQuery.data?.suppliers ?? [];
  const categories = draftsQuery.data?.categories ?? [];
  const busy = saveSupplier.isPending || deleteSupplier.isPending || saveCategory.isPending
    || deleteCategory.isPending || importSuppliers.isPending || importCategories.isPending || confirm.isPending;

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

  function submitSupplier(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    saveSupplier.mutate();
  }

  function submitCategory(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    saveCategory.mutate();
  }

  async function selectSupplierCsv(event: ChangeEvent<HTMLInputElement>) {
    const file = event.target.files?.[0];
    if (!file) return;
    setSupplierCsvFileName(file.name);
    setSupplierCsvRows([]);
    setSupplierCsvErrors([]);
    setSupplierImportNotice('');
    importSuppliers.reset();
    try {
      const parsed = parseMigrationCatalogSupplierCsv(await file.text());
      setSupplierCsvRows(parsed.suppliers);
      if (parsed.errors.length > 0) {
        setSupplierCsvErrors(parsed.errors.map((error) => `Baris ${error.line}: ${error.message}`));
      } else if (parsed.suppliers.length === 0) {
        setSupplierCsvErrors(['CSV tidak memiliki supplier untuk diimpor.']);
      }
    } catch {
      setSupplierCsvErrors(['Berkas CSV supplier tidak dapat dibaca.']);
    } finally {
      event.target.value = '';
    }
  }

  async function selectCategoryCsv(event: ChangeEvent<HTMLInputElement>) {
    const file = event.target.files?.[0];
    if (!file) return;
    setCategoryCsvFileName(file.name);
    setCategoryCsvRows([]);
    setCategoryCsvErrors([]);
    setCategoryImportNotice('');
    importCategories.reset();
    try {
      const parsed = parseMigrationCatalogCategoryCsv(await file.text());
      setCategoryCsvRows(parsed.categories);
      if (parsed.errors.length > 0) {
        setCategoryCsvErrors(parsed.errors.map((error) => `Baris ${error.line}: ${error.message}`));
      } else if (parsed.categories.length === 0) {
        setCategoryCsvErrors(['CSV tidak memiliki kategori untuk diimpor.']);
      }
    } catch {
      setCategoryCsvErrors(['Berkas CSV kategori tidak dapat dibaca.']);
    } finally {
      event.target.value = '';
    }
  }

  function editSupplier(value: MigrationCatalogDraftSupplier) {
    setSupplierId(value.id);
    setSupplier({
      code: value.code,
      name: value.name,
      contact_name: value.contact_name,
      phone: value.phone,
      address: value.address,
    });
  }

  function editCategory(value: MigrationCatalogDraftCategory) {
    setCategoryId(value.id);
    setCategoryName(value.name);
  }

  return (
    <section className="space-y-4 rounded-lg border border-slate-200 bg-white p-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h2 className="text-lg font-semibold">{stage.label}</h2>
        {stage.state === 'confirmed' && editing && !readOnly && (
          <button
            type="button"
            onClick={() => {
              setEditing(false);
              setSupplier(emptySupplier());
              setSupplierId(undefined);
              setCategoryName('');
              setCategoryId(undefined);
            }}
            className="rounded-md border border-slate-300 px-3 py-2 text-sm hover:bg-slate-50"
          >
            Batal ubah
          </button>
        )}
        {stage.state === 'confirmed' && !readOnly && !editing && (
          <button type="button" onClick={() => setEditing(true)} className="rounded-md border border-slate-300 px-3 py-2 text-sm hover:bg-slate-50">Ubah</button>
        )}
      </div>
      <ErrorNotice error={
        draftsQuery.error ?? saveSupplier.error ?? deleteSupplier.error ?? saveCategory.error
          ?? deleteCategory.error ?? importSuppliers.error ?? importCategories.error ?? confirm.error
      } />
      <p className="text-sm text-slate-600">Supplier dan kategori boleh dikosongkan. Data di sini hanya menjadi draft sampai migrasi diselesaikan.</p>

      <div className="grid gap-4 lg:grid-cols-2">
        <div className="space-y-3 rounded-md border border-slate-200 p-3">
          <h3 className="font-medium">Supplier draft</h3>
          {!locked && (
            <form onSubmit={submitSupplier} className="grid gap-3 sm:grid-cols-2">
              <Field label="Kode">
                <input className={inputCls} required maxLength={30} value={supplier.code} onChange={(event) => setSupplier((value) => ({ ...value, code: event.target.value }))} />
              </Field>
              <Field label="Nama">
                <input className={inputCls} required maxLength={150} value={supplier.name} onChange={(event) => setSupplier((value) => ({ ...value, name: event.target.value }))} />
              </Field>
              <Field label="Kontak">
                <input className={inputCls} maxLength={120} value={supplier.contact_name ?? ''} onChange={(event) => setSupplier((value) => ({ ...value, contact_name: event.target.value || null }))} />
              </Field>
              <Field label="Telepon">
                <input className={inputCls} maxLength={40} value={supplier.phone ?? ''} onChange={(event) => setSupplier((value) => ({ ...value, phone: event.target.value || null }))} />
              </Field>
              <div className="sm:col-span-2">
                <Field label="Alamat">
                  <input className={inputCls} maxLength={255} value={supplier.address ?? ''} onChange={(event) => setSupplier((value) => ({ ...value, address: event.target.value || null }))} />
                </Field>
              </div>
              <div className="flex items-end gap-2">
                <button type="submit" disabled={busy} className="rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white disabled:opacity-60">{saveSupplier.isPending ? 'Menyimpan…' : supplierId ? 'Simpan perubahan' : 'Tambah supplier'}</button>
                {supplierId && <button type="button" onClick={() => { setSupplier(emptySupplier()); setSupplierId(undefined); }} className="rounded-md border border-slate-300 px-3 py-2 text-sm">Batal</button>}
              </div>
            </form>
          )}
          <div className="flex flex-wrap items-center gap-3">
            <a
              href={`data:text/csv;charset=utf-8,%EF%BB%BF${encodeURIComponent('code;name;contact_name;phone;address\r\n')}`}
              download="templat-supplier-migrasi.csv"
              className="text-sm text-slate-700 underline"
            >
              Unduh templat CSV supplier
            </a>
            <button
              type="button"
              disabled={locked || busy || supplierId !== undefined}
              onClick={() => supplierCsvInputRef.current?.click()}
              className="rounded-md border border-slate-300 px-3 py-2 text-sm hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
            >
              Pilih CSV supplier
            </button>
            <input ref={supplierCsvInputRef} type="file" accept=".csv,text/csv" className="sr-only" disabled={locked || busy || supplierId !== undefined} onChange={selectSupplierCsv} />
            {supplierCsvFileName && <span className="text-sm text-slate-500">{supplierCsvFileName}</span>}
          </div>
          {supplierCsvErrors.length > 0 && <p role="alert" className="whitespace-pre-line text-sm text-red-700">{supplierCsvErrors.join('\n')}</p>}
          {supplierImportNotice && <p role="status" className="text-sm text-emerald-700">{supplierImportNotice}</p>}
          {supplierCsvRows.length > 0 && supplierCsvErrors.length === 0 && (
            <div className="space-y-2">
              <p className="text-sm">{supplierCsvRows.length} supplier siap diimpor.</p>
              <div className="max-h-48 overflow-auto rounded border border-slate-200">
                <table className="w-full min-w-[44rem] text-left text-xs">
                  <thead className="sticky top-0 bg-slate-100"><tr><th className="px-2 py-1">Baris</th><th className="px-2 py-1">Kode</th><th className="px-2 py-1">Nama</th><th className="px-2 py-1">Kontak</th><th className="px-2 py-1">Telepon</th><th className="px-2 py-1">Alamat</th></tr></thead>
                  <tbody className="divide-y divide-slate-100">
                    {supplierCsvRows.map((row) => <tr key={row.line}><td className="px-2 py-1">{row.line}</td><td className="px-2 py-1 font-mono">{row.code}</td><td className="px-2 py-1">{row.name}</td><td className="px-2 py-1">{row.contact_name ?? '—'}</td><td className="px-2 py-1">{row.phone ?? '—'}</td><td className="px-2 py-1">{row.address ?? '—'}</td></tr>)}
                  </tbody>
                </table>
              </div>
              <button
                type="button"
                disabled={locked || busy || supplierId !== undefined}
                onClick={() => importSuppliers.mutate(supplierCsvRows.map((row) => ({
                  code: row.code,
                  name: row.name,
                  contact_name: row.contact_name,
                  phone: row.phone,
                  address: row.address,
                })))}
                className="rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white disabled:opacity-60"
              >
                {importSuppliers.isPending ? 'Mengimpor…' : 'Impor supplier'}
              </button>
            </div>
          )}
          {suppliers.length === 0 ? <p className="text-sm text-slate-500">Belum ada supplier draft.</p> : (
            <ul className="divide-y divide-slate-100">
              {suppliers.map((item) => (
                <li key={item.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                  <span><strong>{item.name}</strong><span className="ml-2 font-mono text-xs text-slate-500">{item.code}</span></span>
                  {!locked && <span className="shrink-0"><button type="button" onClick={() => editSupplier(item)} className="mr-3 underline">Ubah</button><button type="button" disabled={busy} onClick={() => deleteSupplier.mutate(item.id)} className="text-red-700 underline">Hapus</button></span>}
                </li>
              ))}
            </ul>
          )}
        </div>

        <div className="space-y-3 rounded-md border border-slate-200 p-3">
          <h3 className="font-medium">Kategori draft</h3>
          {!locked && (
            <form onSubmit={submitCategory} className="flex flex-wrap items-end gap-2">
              <Field label="Nama kategori">
                <input className={inputCls} required maxLength={120} value={categoryName} onChange={(event) => setCategoryName(event.target.value)} />
              </Field>
              <button type="submit" disabled={busy || !categoryName.trim()} className="rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white disabled:opacity-60">{saveCategory.isPending ? 'Menyimpan…' : categoryId ? 'Simpan perubahan' : 'Tambah kategori'}</button>
              {categoryId && <button type="button" onClick={() => { setCategoryName(''); setCategoryId(undefined); }} className="rounded-md border border-slate-300 px-3 py-2 text-sm">Batal</button>}
            </form>
          )}
          <div className="flex flex-wrap items-center gap-3">
            <a
              href={`data:text/csv;charset=utf-8,%EF%BB%BF${encodeURIComponent('name\r\n')}`}
              download="templat-kategori-migrasi.csv"
              className="text-sm text-slate-700 underline"
            >
              Unduh templat CSV kategori
            </a>
            <button
              type="button"
              disabled={locked || busy || categoryId !== undefined}
              onClick={() => categoryCsvInputRef.current?.click()}
              className="rounded-md border border-slate-300 px-3 py-2 text-sm hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
            >
              Pilih CSV kategori
            </button>
            <input ref={categoryCsvInputRef} type="file" accept=".csv,text/csv" className="sr-only" disabled={locked || busy || categoryId !== undefined} onChange={selectCategoryCsv} />
            {categoryCsvFileName && <span className="text-sm text-slate-500">{categoryCsvFileName}</span>}
          </div>
          {categoryCsvErrors.length > 0 && <p role="alert" className="whitespace-pre-line text-sm text-red-700">{categoryCsvErrors.join('\n')}</p>}
          {categoryImportNotice && <p role="status" className="text-sm text-emerald-700">{categoryImportNotice}</p>}
          {categoryCsvRows.length > 0 && categoryCsvErrors.length === 0 && (
            <div className="space-y-2">
              <p className="text-sm">{categoryCsvRows.length} kategori siap diimpor.</p>
              <div className="max-h-48 overflow-auto rounded border border-slate-200">
                <table className="w-full text-left text-xs">
                  <thead className="sticky top-0 bg-slate-100"><tr><th className="px-2 py-1">Baris</th><th className="px-2 py-1">Nama kategori</th></tr></thead>
                  <tbody className="divide-y divide-slate-100">
                    {categoryCsvRows.map((row) => <tr key={row.line}><td className="px-2 py-1">{row.line}</td><td className="px-2 py-1">{row.name}</td></tr>)}
                  </tbody>
                </table>
              </div>
              <button
                type="button"
                disabled={locked || busy || categoryId !== undefined}
                onClick={() => importCategories.mutate(categoryCsvRows.map((row) => ({ name: row.name })))}
                className="rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white disabled:opacity-60"
              >
                {importCategories.isPending ? 'Mengimpor…' : 'Impor kategori'}
              </button>
            </div>
          )}
          {categories.length === 0 ? <p className="text-sm text-slate-500">Belum ada kategori draft.</p> : (
            <ul className="divide-y divide-slate-100">
              {categories.map((item) => (
                <li key={item.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                  <span>{item.name}</span>
                  {!locked && <span className="shrink-0"><button type="button" onClick={() => editCategory(item)} className="mr-3 underline">Ubah</button><button type="button" disabled={busy} onClick={() => deleteCategory.mutate(item.id)} className="text-red-700 underline">Hapus</button></span>}
                </li>
              ))}
            </ul>
          )}
        </div>
      </div>

      {!readOnly && stage.state !== 'confirmed' && (
        <div className="flex justify-end border-t border-slate-100 pt-3">
          <button type="button" disabled={busy} onClick={() => confirm.mutate()} className="rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white disabled:opacity-60">
            {confirm.isPending ? 'Mengonfirmasi…' : 'Tandai tahap selesai'}
          </button>
        </div>
      )}
    </section>
  );
}
