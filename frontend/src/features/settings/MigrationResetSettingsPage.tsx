import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import { ErrorNotice } from '@/components/ui/ErrorNotice';
import { Field, inputCls } from '@/components/ui/Field';
import { migrationApi, settingsApi } from '@/lib/api/endpoints';

export function MigrationResetSettingsPage({ embedded = false }: { embedded?: boolean } = {}) {
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const [approverUsername, setApproverUsername] = useState('');
  const [approverPassword, setApproverPassword] = useState('');
  const statusQuery = useQuery({
    queryKey: ['migration', 'status'],
    queryFn: migrationApi.status,
  });
  const completed = statusQuery.data?.status === 'completed';
  const summaryQuery = useQuery({
    queryKey: ['migration', 'summary'],
    queryFn: migrationApi.summary,
    enabled: completed,
  });
  const ownerQuery = useQuery({
    queryKey: ['settings', 'purchase-order-owner'],
    queryFn: settingsApi.purchaseOrderOwner,
  });
  const reset = useMutation({
    mutationFn: () => migrationApi.reset({
      approver_username: approverUsername.trim(),
      ...(ownerQuery.data?.owner ? { approver_user_id: ownerQuery.data.owner.id } : {}),
      approver_password: approverPassword,
    }),
    onSuccess: async () => {
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: ['migration'] }),
        queryClient.invalidateQueries({ queryKey: ['settings', 'purchase-order-owner'] }),
      ]);
      navigate('/migration', { replace: true });
    },
  });

  const ownerConfigured = Boolean(ownerQuery.data?.owner);
  const authorized = approverUsername.trim() !== '' && approverPassword !== '';
  const resetAvailable = summaryQuery.data?.reset_available === true;

  return (
    <div className={embedded ? 'space-y-4' : 'space-y-4 p-4 sm:p-6'}>
      {!embedded && <h1 className="text-2xl font-semibold">Reset Migrasi Data</h1>}
      <ErrorNotice error={statusQuery.error ?? summaryQuery.error ?? ownerQuery.error ?? reset.error} />
      {statusQuery.isPending ? (
        <p className="text-sm text-slate-500">Memeriksa status migrasi…</p>
      ) : completed ? (
        summaryQuery.isPending ? (
          <p className="text-sm text-slate-500">Memeriksa dukungan reset…</p>
        ) : !resetAvailable ? (
          <p className="rounded-md border border-orange-200 bg-orange-50 p-3 text-sm text-orange-900">
            Reset otomatis tidak tersedia untuk migrasi ini karena data penelusuran reset belum lengkap.
          </p>
        ) : <div className="space-y-4">
          <div className="rounded-md border border-orange-200 bg-orange-50 p-3 text-sm text-orange-900">
            Reset akan membalik saldo kas dan stok secara tercatat, menghapus saldo piutang migrasi yang belum ditagih,
            lalu membuka kembali tahap migrasi. Reset ditolak bila hasil migrasi sudah dipakai atau ditautkan ke proses operasional.
          </div>
          <Field label="Username Owner">
            <input
              className={inputCls}
              autoComplete="username"
              required
              value={approverUsername}
              onChange={(event) => setApproverUsername(event.target.value)}
            />
          </Field>
          <Field label="Password Owner">
            <input
              className={inputCls}
              type="password"
              autoComplete="current-password"
              required
              value={approverPassword}
              onChange={(event) => setApproverPassword(event.target.value)}
            />
          </Field>
          {!ownerQuery.isLoading && ownerQuery.data && !ownerConfigured && (
            <p className="text-sm text-amber-800">Pilih akun Owner di Pengaturan toko sebelum reset.</p>
          )}
          <button
            type="button"
            disabled={reset.isPending || ownerQuery.isLoading || ownerQuery.isError || !ownerConfigured || !authorized}
            onClick={() => reset.mutate()}
            className="rounded-md bg-red-700 px-3 py-2 text-sm font-medium text-white hover:bg-red-800 disabled:opacity-60"
          >
            {reset.isPending ? 'Mereset…' : 'Reset dan buka kembali migrasi'}
          </button>
        </div>
      ) : (
        <p className="text-sm text-slate-600">
          Reset hanya tersedia setelah migrasi berhasil diselesaikan.
        </p>
      )}
    </div>
  );
}
