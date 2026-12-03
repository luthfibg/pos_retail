import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { RouterProvider } from 'react-router-dom';
import { AuthProvider } from '@/features/auth/AuthProvider';
import { parsePlatformCliLoginFragment } from '@/features/platform/cliLogin';
import { ApiError, tokenStore } from '@/lib/api/client';
import { platformCliLoginApi } from '@/lib/api/endpoints';
import { router } from './router';
import './index.css';

const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      staleTime: 15_000,
      refetchOnWindowFocus: false,
      // jangan ulangi permintaan yang ditolak server (4xx)
      retry: (count, err) => !(err instanceof ApiError && err.status < 500) && count < 2,
    },
  },
});

async function startApp() {
  if (window.location.pathname === '/platform/cli-login') {
    const hash = window.location.hash;
    window.history.replaceState(null, '', `${window.location.pathname}${window.location.search}`);
    tokenStore.clear();

    let ticket: string;
    let issuedFingerprint: string | null;
    try {
      ({ ticket, issuedFingerprint } = parsePlatformCliLoginFragment(hash));
    } catch (error) {
      sessionStorage.setItem('platform-cli-login-error', error instanceof Error ? error.message : 'Tautan login CLI tidak valid.');
      window.location.replace('/login');
      return;
    }

    try {
      let fingerprints: { issuedFingerprint: string; clientFingerprint: string } | undefined;
      if (issuedFingerprint !== null) {
        const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(ticket));
        const clientFingerprint = Array.from(new Uint8Array(digest), (byte) => byte.toString(16).padStart(2, '0'))
          .join('')
          .slice(0, 12);
        if (clientFingerprint !== issuedFingerprint) {
          throw new Error('Tiket pada tautan berbeda dari tiket yang diterbitkan CLI. Jalankan ulang platform:operator-login dan gunakan tab browser yang baru terbuka.');
        }
        fingerprints = { issuedFingerprint, clientFingerprint };
      }

      const { token } = await platformCliLoginApi.exchange(ticket, fingerprints);
      tokenStore.set(token);
      window.location.replace('/platform/stores');
      return;
    } catch (error) {
      const message = error instanceof ApiError
        ? `Login CLI gagal (HTTP ${error.status}): ${error.message}`
        : error instanceof Error
          ? `Login CLI gagal: ${error.message}`
          : 'Login CLI gagal. Browser tidak dapat menghubungi backend; periksa koneksi dan konfigurasi API.';
      sessionStorage.setItem('platform-cli-login-error', message);
      window.location.replace('/login');
      return;
    }
  }

  createRoot(document.getElementById('root')!).render(
    <StrictMode>
      <QueryClientProvider client={queryClient}>
        <AuthProvider>
          <RouterProvider router={router} />
        </AuthProvider>
      </QueryClientProvider>
    </StrictMode>,
  );
}

void startApp();
