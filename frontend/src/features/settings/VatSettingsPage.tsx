import { SettingsTitle, pageClass } from '@/features/settings/embedded';
import { useEffect, useState, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { settingsApi } from '@/lib/api/endpoints';
import { ApiError } from '@/lib/api/client';
import { Modal } from '@/components/ui/Modal';
import { Field, inputCls } from '@/components/ui/Field';
import { ErrorNotice } from '@/components/ui/ErrorNotice';
import { formatDate, formatQty } from '@/lib/format';
import { buildVatInput, isVatDirty, validateVat, valuesFromVat, type VatErrors, type VatFormValues } from '@/features/pricing/vatForm';

export function VatSettingsPage({ embedded = false }: { embedded?: boolean } = {}) {
  const qc = useQueryClient();
  const query = useQuery({ queryKey: ['settings', 'vat'], queryFn: settingsApi.vat });
  const saved = query.data;

  const [values, setValues] = useState<VatFormValues | null>(null);
  const [errors, setErrors] = useState<VatErrors>({});
  const [confirming, setConfirming] = useState(false);
  const [savedNotice, setSavedNotice] = useState(false);

  // isi form dari pengaturan tersimpan (sekali per versi data yang dimuat)
  useEffect(() => { if (saved) setValues(valuesFromVat(saved)); }, [saved]);

  const mutation = useMutation({
    mutationFn: () => {
      if (!values) throw new Error('Form belum siap.');
      return settingsApi.saveVat(buildVatInput(values));
    },
    onSuccess: (data) => {
      qc.setQueryData(['settings', 'vat'], data);
      setValues(valuesFromVat(data));
      setConfirming(false);
      setSavedNotice(true);
    },
    onError: () => setConfirming(false),
  });

  const is422 = mutation.error instanceof ApiError && mutation.error.status === 422;
  const serverErrors: VatErrors = {};
  if (mutation.error instanceof ApiError && is422) {
    const e = mutation.error.errors ?? {};
    if (e.rate?.[0]) serverErrors.rate = e.rate[0];
    if (e.price_includes_tax?.[0]) serverErrors.price_includes_tax = e.price_includes_tax[0];
  }

  if (query.isLoading || !saved || !values) {
    return (
      <div className={pageClass(embedded)}>
        <SettingsTitle embedded={embedded}>Pengaturan PPN</SettingsTitle>
        <ErrorNotice error={query.error} />
        {!query.error && <p className="text-slate-500">Memuat…</p>}
      </div>
    );
  }

  const dirty = isVatDirty(values, saved);
  const set = <K extends keyof VatFormValues>(k: K, v: VatFormValues[K]) => { setValues((s) => (s ? { ...s, [k]: v } : s)); setSavedNotice(false); };

  function review(e: FormEvent) {
    e.preventDefault();
    if (mutation.isPending || !values) return;
    mutation.reset();
    const found = validateVat(values);
    setErrors(found);
    if (Object.keys(found).length > 0 || !dirty) return;
    setConfirming(true);
  }

  return (
    <div className={pageClass(embedded, 'max-w-2xl')}>
      <div>
        <SettingsTitle embedded={embedded}>Pengaturan PPN</SettingsTitle>
        <p className="mt-1 text-sm text-slate-600">
          PPN dihitung saat kasir mencatat penjualan tunai maupun kredit. Tagihan HRD mengambil PPN dari struk agar tidak dihitung dua kali.
        </p>
      </div>

      <div role="note" className="rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
        {values.includes
          ? 'Harga jual yang dimasukkan sudah termasuk PPN.'
          : 'PPN akan ditambahkan ke harga jual yang dimasukkan.'}{' '}
        Sebelum mengaktifkan, pastikan toko terdaftar sebagai Pengusaha Kena Pajak (PKP) dan tarif PPN sudah benar. Kasir tidak dapat menyimpan transaksi jika pengaturan PPN belum lengkap.
        Pengaturan ini tidak mengubah harga pada data barang atau membulatkan jumlah pembayaran.
      </div>

      <div className="rounded-lg border border-slate-200 bg-white p-4 text-sm">
        <div className="font-medium">Pengaturan saat ini</div>
        {saved.enabled ? (
          <p className="mt-1 text-slate-700">
            PPN <span className="font-semibold">aktif</span>, tarif {saved.rate ? `${formatQty(saved.rate)}%` : '—'},{' '}
            {saved.price_includes_tax === null ? 'cara menghitung PPN belum dipilih' : saved.price_includes_tax ? 'harga jual sudah termasuk PPN' : 'PPN ditambahkan ke harga jual'}
            {saved.effective_from ? `, berlaku sejak ${formatDate(saved.effective_from)}` : ''}.
          </p>
        ) : (
          <p className="mt-1 text-slate-700">PPN <span className="font-semibold">nonaktif</span>. Jumlah penjualan mengikuti harga setelah diskon.</p>
        )}
      </div>

      <form onSubmit={review} noValidate className="space-y-4 rounded-lg border border-slate-200 bg-white p-5">
        {!is422 && <ErrorNotice error={mutation.error} />}
        {savedNotice && <p role="status" className="rounded-md bg-emerald-50 p-3 text-sm text-emerald-900">Pengaturan PPN tersimpan.</p>}

        <label className="flex items-center gap-2 text-sm font-medium">
          <input type="checkbox" checked={values.enabled} onChange={(e) => set('enabled', e.target.checked)} />
          Aktifkan PPN
        </label>

        {values.enabled && (
          <>
            <Field label="Tarif PPN (%)" error={errors.rate ?? serverErrors.rate} hint="mis. 11">
              <input className={`${inputCls} w-40 tabular-nums`} inputMode="decimal" value={values.rate} onChange={(e) => set('rate', e.target.value)} />
            </Field>

            <fieldset>
              <legend className="mb-1 text-sm font-medium">Cara memasukkan harga jual</legend>
              <label className="flex items-center gap-2 text-sm">
                <input type="radio" name="includes" checked={values.includes === true} onChange={() => set('includes', true)} />
                Harga sudah termasuk PPN
              </label>
              <label className="mt-1 flex items-center gap-2 text-sm">
                <input type="radio" name="includes" checked={values.includes === false} onChange={() => set('includes', false)} />
                Harga belum termasuk PPN; PPN ditambahkan setelahnya
              </label>
              {(errors.price_includes_tax ?? serverErrors.price_includes_tax) && (
                <p role="alert" className="mt-1 text-xs text-red-700">{errors.price_includes_tax ?? serverErrors.price_includes_tax}</p>
              )}
            </fieldset>
          </>
        )}

        <div className="flex items-center gap-3">
          <button type="submit" disabled={mutation.isPending || !dirty} className="rounded-md bg-slate-900 px-4 py-2 text-sm font-medium text-white disabled:opacity-50">
            Simpan
          </button>
          {!dirty && <span className="text-sm text-slate-500">Tidak ada perubahan.</span>}
        </div>
      </form>

      {confirming && (
        <Modal title="Simpan pengaturan PPN?" onClose={() => { if (!mutation.isPending) setConfirming(false); }}>
          <div className="space-y-2 p-5 text-sm">
            <p>
              {values.enabled
                ? `PPN akan diaktifkan dengan tarif ${values.rate.trim()}% (${values.includes ? 'harga sudah termasuk PPN' : 'ditambahkan di atas harga'}).`
                : 'PPN akan dinonaktifkan. Riwayat tarif tetap tersimpan.'}
            </p>
            <p className="text-slate-600">Tarif baru berlaku mulai hari ini untuk penjualan tunai dan tagihan HRD yang dibuat setelahnya. Struk yang sudah dibuat tidak berubah.</p>
          </div>
          <div className="flex justify-end gap-2 border-t border-slate-200 px-5 py-3">
            <button type="button" disabled={mutation.isPending} onClick={() => setConfirming(false)} className="rounded-md border border-slate-300 px-3 py-2 text-sm hover:bg-slate-50">Periksa lagi</button>
            <button type="button" disabled={mutation.isPending} onClick={() => { if (!mutation.isPending) mutation.mutate(); }} className="rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white disabled:opacity-60">
              {mutation.isPending ? 'Menyimpan…' : 'Simpan'}
            </button>
          </div>
        </Modal>
      )}
    </div>
  );
}
