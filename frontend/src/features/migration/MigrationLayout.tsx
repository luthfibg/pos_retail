import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { NavLink, Navigate, Outlet, useLocation, useOutletContext } from 'react-router-dom';
import { ErrorNotice } from '@/components/ui/ErrorNotice';
import { migrationApi } from '@/lib/api/endpoints';
import type { MigrationStatus } from '@/lib/api/types';
import { firstIncompleteMigrationPath, migrationStageIndicator } from './migrationState';

export interface MigrationOutletContext {
  status: MigrationStatus;
  start: () => void;
  startPending: boolean;
  startError: unknown;
}

export function useMigrationContext(): MigrationOutletContext {
  return useOutletContext<MigrationOutletContext>();
}

export function MigrationLayout() {
  const queryClient = useQueryClient();
  const location = useLocation();
  const statusQuery = useQuery({
    queryKey: ['migration', 'status'],
    queryFn: migrationApi.status,
  });
  const startMutation = useMutation({
    mutationFn: migrationApi.start,
    onSuccess: async (status) => {
      queryClient.setQueryData(['migration', 'status'], status);
      await queryClient.invalidateQueries({ queryKey: ['migration', 'status'] });
    },
  });

  if (statusQuery.isPending) return <p className="p-6 text-sm text-slate-500">Memuat migrasi…</p>;
  if (statusQuery.isError) return <div className="p-6"><ErrorNotice error={statusQuery.error} /></div>;
  if (!statusQuery.data.accessible || statusQuery.data.status === 'removed') {
    return <Navigate to="/dashboard" replace />;
  }

  const status = statusQuery.data;

  return (
    <div className="space-y-5 p-4 sm:p-6">
      <header>
        <h1 className="text-2xl font-semibold">Migrasi Data</h1>
      </header>
      {status.status === 'completed' && (
        <div className="rounded-md border border-emerald-300 bg-emerald-50 px-3 py-2 text-sm font-medium text-emerald-900">
          Migrasi selesai
        </div>
      )}
      <nav role="tablist" aria-label="Tahap Migrasi Data" className="flex flex-wrap gap-2">
        {status.stages.map((stage, index) => {
          const to = `/migration/${stage.key}`;
          return (
            <NavLink
              key={stage.key}
              to={to}
              role="tab"
              aria-selected={location.pathname === to}
              className={({ isActive }) =>
                `flex items-center gap-2 rounded-md border px-3 py-2 text-sm ${isActive ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50'}`
              }
            >
              <span className="grid size-6 place-items-center rounded-full border text-xs">{index + 1}</span>
              <span>{stage.label}</span>
              <span className="text-xs">{migrationStageIndicator(stage.state)}</span>
            </NavLink>
          );
        })}
      </nav>
      <Outlet context={{
        status,
        start: () => startMutation.mutate(),
        startPending: startMutation.isPending,
        startError: startMutation.error,
      }} />
    </div>
  );
}

export function MigrationRedirect() {
  const statusQuery = useQuery({
    queryKey: ['migration', 'status'],
    queryFn: migrationApi.status,
  });

  if (statusQuery.isPending) return <p className="p-6 text-sm text-slate-500">Memuat migrasi…</p>;
  if (statusQuery.isError) return <div className="p-6"><ErrorNotice error={statusQuery.error} /></div>;
  if (!statusQuery.data.accessible || statusQuery.data.status === 'removed') {
    return <Navigate to="/dashboard" replace />;
  }

  return <Navigate to={firstIncompleteMigrationPath(statusQuery.data.stages)} replace />;
}
