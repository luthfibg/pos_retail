import { Field, inputCls } from '@/components/ui/Field';
import type { ApprovalAuthMode } from '@/lib/api/types';

export interface OwnerApprovalCredentials {
  approver_password: string;
  approver_key: string;
}

export function OwnerApprovalFields({
  mode,
  ownerName,
  ownerLoading,
  ownerConfigured,
  credentials,
  onChange,
}: {
  mode: ApprovalAuthMode;
  ownerName?: string;
  ownerLoading: boolean;
  ownerConfigured: boolean | undefined;
  credentials: OwnerApprovalCredentials;
  onChange: (field: keyof OwnerApprovalCredentials, value: string) => void;
}) {
  return (
    <section className="space-y-3 rounded-md border border-amber-300 bg-amber-50 p-3">
      <div>
        <h3 className="text-sm font-semibold">Persetujuan Owner</h3>
      </div>
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label="Nama Owner">
          <input
            className={inputCls}
            readOnly
            value={ownerName ?? ''}
            placeholder={ownerLoading ? 'Memuat nama Owner…' : 'Atur akun Owner di Pengaturan'}
          />
        </Field>
        {mode !== 'key' && (
          <Field label="Password Owner">
            <input
              className={inputCls}
              type="password"
              autoComplete="current-password"
              required
              value={credentials.approver_password}
              onChange={(event) => onChange('approver_password', event.target.value)}
            />
          </Field>
        )}
        {mode !== 'password' && (
          <Field label="Kunci otorisasi Owner">
            <input
              className={inputCls}
              type="password"
              autoComplete="off"
              required
              value={credentials.approver_key}
              onChange={(event) => onChange('approver_key', event.target.value)}
            />
          </Field>
        )}
      </div>
      {!ownerLoading && ownerConfigured === false && (
        <p className="text-sm text-amber-800">Pilih akun Owner yang berwenang di Pengaturan.</p>
      )}
    </section>
  );
}
