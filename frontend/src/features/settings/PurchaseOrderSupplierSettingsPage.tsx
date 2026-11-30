import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ErrorNotice } from '@/components/ui/ErrorNotice';
import { settingsApi } from '@/lib/api/endpoints';
import { SettingsTitle, pageClass } from './embedded';

const QUERY_KEY = ['settings', 'purchase-order-supplier-selection'];

export function PurchaseOrderSupplierSettingsPage({ embedded = false }: { embedded?: boolean } = {}) {
  const queryClient = useQueryClient();
  const query = useQuery({
    queryKey: QUERY_KEY,
    queryFn: settingsApi.purchaseOrderSupplierSelection,
  });
  const mutation = useMutation({
    mutationFn: settingsApi.savePurchaseOrderSupplierSelection,
    onSuccess: (setting) => {
      queryClient.setQueryData(QUERY_KEY, setting);
    },
  });

  if (query.isLoading || !query.data) {
    return (
      <div className={pageClass(embedded)}>
        <SettingsTitle embedded={embedded}>Pemasok pesanan pembelian</SettingsTitle>
        <ErrorNotice error={query.error} />
        {!query.error && <p className="text-sm text-slate-500">Memuat pengaturan…</p>}
      </div>
    );
  }

  const automatic = query.data.mode === 'product';

  return (
    <div className={pageClass(embedded, 'max-w-2xl')}>
      <div>
        <SettingsTitle embedded={embedded}>Pemasok pesanan pembelian</SettingsTitle>
        <p className="mt-1 text-sm text-slate-600">Tentukan cara memilih pemasok untuk setiap pesanan pembelian.</p>
      </div>
      <section className="space-y-4 rounded-lg border border-slate-200 bg-white p-5">
        <ErrorNotice error={mutation.error} />
        <div className="flex items-center justify-between gap-4">
          <div>
            <h2 className="font-medium">Pilih pemasok otomatis</h2>
            <p className="mt-1 text-sm text-slate-600">
              {automatic
                ? 'Pemasok mengikuti data pada barang. Jika satu barang memiliki beberapa pemasok, pilih salah satunya saat membuat pesanan.'
                : 'Pemasok dipilih dari daftar pemasok yang aktif.'}
            </p>
          </div>
          <button
            type="button"
            role="switch"
            aria-checked={automatic}
            aria-label="Memilih pemasok otomatis dari data barang"
            disabled={mutation.isPending}
            onClick={() => mutation.mutate(automatic ? 'manual' : 'product')}
            className={`relative h-7 w-12 shrink-0 rounded-full transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-slate-900 focus-visible:ring-offset-2 disabled:opacity-60 ${automatic ? 'bg-slate-900' : 'bg-slate-300'}`}
          >
            <span className={`pointer-events-none absolute left-1 top-1 h-5 w-5 rounded-full bg-white transition-transform ${automatic ? 'translate-x-5' : 'translate-x-0'}`} />
          </button>
        </div>
        {mutation.isPending && <p className="text-sm text-slate-500">Menyimpan…</p>}
      </section>
    </div>
  );
}
