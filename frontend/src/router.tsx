import { lazy, Suspense, type ReactNode } from 'react';
import { Navigate, createBrowserRouter } from 'react-router-dom';
import { RequireAnyPermission, RequireAnyRole, RequireAuth, RequirePermission, RequirePlatformOperator } from '@/features/auth/guards';
import { AppLayout } from '@/components/layout/AppLayout';
import { LoginPage } from '@/pages/LoginPage';
import { HomeRedirect } from '@/pages/HomeRedirect';
import { NotFound } from '@/pages/NotFound';
import { ProductsPage } from '@/features/inventory/ProductsPage';
import { CategoriesPage } from '@/features/master-data/CategoriesPage';
import { SuppliersPage } from '@/features/master-data/SuppliersPage';
import { OpeningBalancePage } from '@/features/inventory/OpeningBalancePage';
import { MovementsPage } from '@/features/inventory/MovementsPage';
import { AdjustmentOpnamePage, AdjustmentOpnameRedirect } from '@/features/inventory/AdjustmentOpnamePage';
import { CustomersPage } from '@/features/master-data/CustomersPage';
import { PosPage } from '@/features/sales/PosPage';
const SalesHistoryPage = lazy(() => import('@/features/sales/SalesHistoryPage').then((module) => ({ default: module.SalesHistoryPage })));
const CashierSettingsPage = lazy(() => import('@/features/settings/CashierSettingsPage').then((module) => ({ default: module.CashierSettingsPage })));
const SettingsPage = lazy(() => import('@/features/settings/SettingsPage').then((module) => ({ default: module.SettingsPage })));
const DiscountsPage = lazy(() => import('@/features/inventory/DiscountsPage').then((module) => ({ default: module.DiscountsPage })));
import { LEGACY_REDIRECTS, SETTINGS_PERMISSIONS } from '@/features/settings/settingsSections';
import { GUIDE_ROLES } from '@/features/guide/guideContent';
const GuidePage = lazy(() => import('@/features/guide/GuidePage').then((module) => ({ default: module.GuidePage })));
const ShiftPage = lazy(() => import('@/features/sales/ShiftPage').then((module) => ({ default: module.ShiftPage })));
const ShiftsAdminPage = lazy(() => import('@/features/finance/ShiftsAdminPage').then((module) => ({ default: module.ShiftsAdminPage })));
const DepositQueuePage = lazy(() => import('@/features/finance/DepositQueuePage').then((module) => ({ default: module.DepositQueuePage })));
const OpnameFinalHistoryPage = lazy(() => import('@/features/inventory/OpnameFinalHistoryPage').then((module) => ({ default: module.OpnameFinalHistoryPage })));
const OpnamePage = lazy(() => import('@/features/inventory/OpnamePage').then((module) => ({ default: module.OpnamePage })));
const OpnameProcessPage = lazy(() => import('@/features/inventory/OpnameProcessPage').then((module) => ({ default: module.OpnameProcessPage })));
const TransfersPage = lazy(() => import('@/features/inventory/TransfersPage').then((module) => ({ default: module.TransfersPage })));
const GoodsReceiptsPage = lazy(() => import('@/features/inventory/GoodsReceiptsPage').then((module) => ({ default: module.GoodsReceiptsPage })));
const SupplierReturnsPage = lazy(() => import('@/features/inventory/SupplierReturnsPage').then((module) => ({ default: module.SupplierReturnsPage })));
const PurchasingEntryPage = lazy(() => import('@/features/purchasing/PurchaseBoardPage').then((module) => ({ default: module.PurchasingEntryPage })));
const DashboardPage = lazy(() => import('@/features/dashboard/DashboardPage').then((module) => ({ default: module.DashboardPage })));
const BillingPage = lazy(() => import('@/features/finance/BillingPage').then((module) => ({ default: module.BillingPage })));
const FinancialPage = lazy(() => import('@/features/finance/FinancialPage').then((module) => ({ default: module.FinancialPage })));
const MigrationLayout = lazy(() => import('@/features/migration/MigrationLayout').then((module) => ({ default: module.MigrationLayout })));
const MigrationRedirect = lazy(() => import('@/features/migration/MigrationLayout').then((module) => ({ default: module.MigrationRedirect })));
const CashStage = lazy(() => import('@/features/migration/MigrationStages').then((module) => ({ default: module.CashStage })));
const CatalogStage = lazy(() => import('@/features/migration/MigrationCatalogStage').then((module) => ({ default: module.MigrationCatalogStage })));
const StockStage = lazy(() => import('@/features/migration/MigrationStages').then((module) => ({ default: module.StockStage })));
const ReceivablesStage = lazy(() => import('@/features/migration/MigrationReceivablesStage').then((module) => ({ default: module.MigrationReceivablesStage })));
const SummaryStage = lazy(() => import('@/features/migration/MigrationStages').then((module) => ({ default: module.SummaryStage })));
const PlatformStoresPage = lazy(() => import('@/features/platform/PlatformStoresPage').then((module) => ({ default: module.PlatformStoresPage })));

function LazyPage({ children }: { children: ReactNode }) {
  return <Suspense fallback={<div className="p-6 text-slate-500">Memuat layar…</div>}>{children}</Suspense>;
}

export const router = createBrowserRouter([
  { path: '/login', element: <LoginPage /> },
  {
    element: <RequireAuth />,
    children: [
      {
        element: <RequirePlatformOperator />,
        children: [{ path: 'platform/stores', element: <LazyPage><PlatformStoresPage /></LazyPage> }],
      },
      {
        element: <AppLayout />,
        children: [
          { index: true, element: <HomeRedirect /> },
          {
            element: <RequirePermission permission="sales.create" />,
            children: [
              { path: 'pos', element: <PosPage /> },
              { path: 'sales', element: <LazyPage><SalesHistoryPage /></LazyPage> },
            ],
          },
          {
            element: <RequirePermission permission="shift.open" />,
            children: [{ path: 'shift', element: <LazyPage><ShiftPage /></LazyPage> }],
          },
          {
            element: <RequireAnyRole roles={['Kasir']} />,
            children: [{ path: 'cashier-settings', element: <LazyPage><CashierSettingsPage /></LazyPage> }],
          },
          {
            element: <RequireAnyRole roles={GUIDE_ROLES} />,
            children: [{ path: 'guide', element: <LazyPage><GuidePage /></LazyPage> }],
          },
          {
            element: <RequirePermission permission="shift.review" />,
            children: [{ path: 'shifts', element: <LazyPage><ShiftsAdminPage /></LazyPage> }],
          },
          {
            element: <RequirePermission permission="cash_deposit.receive" />,
            children: [{ path: 'cash-deposits', element: <LazyPage><DepositQueuePage /></LazyPage> }],
          },
          {
            element: <RequirePermission permission="reports.view" />,
            children: [{ path: 'dashboard', element: <LazyPage><DashboardPage /></LazyPage> }],
          },
          {
            element: <RequirePermission permission="financial.report.view" />,
            children: [{ path: 'financial', element: <LazyPage><FinancialPage /></LazyPage> }],
          },
          {
            element: <RequireAnyPermission permissions={['billing_period.manage', 'invoice.generate']} />,
            children: [{ path: 'billing', element: <LazyPage><BillingPage /></LazyPage> }],
          },
          {
            element: <RequirePermission permission="inventory.view" />,
            children: [{ path: 'products', element: <ProductsPage /> }],
          },
          {
            element: <RequirePermission permission="discount.manage" />,
            children: [{ path: 'discounts', element: <LazyPage><DiscountsPage /></LazyPage> }],
          },
          {
            element: <RequirePermission permission="category.manage" />,
            children: [{ path: 'categories', element: <CategoriesPage /> }],
          },
          {
            element: <RequirePermission permission="supplier.manage" />,
            children: [{ path: 'suppliers', element: <SuppliersPage /> }],
          },
          {
            element: <RequirePermission permission="customer.select" />,
            children: [{ path: 'customers', element: <CustomersPage /> }],
          },
          {
            element: <RequirePermission permission="inventory.opening_balance" />,
            children: [{ path: 'inventory/opening', element: <OpeningBalancePage /> }],
          },
          {
            path: 'inventory/adjustments',
            element: <AdjustmentOpnamePage />,
            children: [
              { index: true, element: <AdjustmentOpnameRedirect /> },
              {
                path: 'adjustment',
                element: <RequirePermission permission="opname.view" />,
                children: [{ index: true, element: <LazyPage><OpnameFinalHistoryPage /></LazyPage> }],
              },
              {
                path: 'opname',
                element: <RequirePermission permission="opname.view" />,
                children: [
                  { index: true, element: <LazyPage><OpnamePage /></LazyPage> },
                  { path: ':sessionId', element: <LazyPage><OpnameProcessPage /></LazyPage> },
                ],
              },
            ],
          },
          {
            element: <RequirePermission permission="stock_transfer.create" />,
            children: [{ path: 'inventory/transfers', element: <LazyPage><TransfersPage /></LazyPage> }],
          },
          {
            element: <RequirePermission permission="inventory.view" />,
            children: [{ path: 'inventory/movements', element: <MovementsPage /> }],
          },
          {
            element: <RequirePermission permission="goods_receipt.create" />,
            children: [{ path: 'goods-receipts', element: <LazyPage><GoodsReceiptsPage /></LazyPage> }],
          },
          {
            element: <RequireAnyPermission permissions={['supplier_return.create', 'inventory.adjust.approve']} />,
            children: [{ path: 'supplier-returns', element: <LazyPage><SupplierReturnsPage /></LazyPage> }],
          },
          {
            element: <RequireAnyPermission permissions={[
              'purchase_requisition.create',
              'purchase_requisition.finance_check',
              'purchase_requisition.approve',
              'purchase_order.create',
              'purchase_order.send',
            ]} />,
            children: [{ path: 'purchase-requisitions', element: <LazyPage><PurchasingEntryPage /></LazyPage> }],
          },
          {
            element: <RequireAnyPermission permissions={SETTINGS_PERMISSIONS} />,
            children: [{ path: 'settings', element: <LazyPage><SettingsPage /></LazyPage> }],
          },
          {
            element: <RequirePermission permission="migration.manage" />,
            children: [{
              path: 'migration',
              element: <LazyPage><MigrationLayout /></LazyPage>,
              children: [
                { index: true, element: <LazyPage><MigrationRedirect /></LazyPage> },
                { path: 'cash', element: <LazyPage><CashStage /></LazyPage> },
                { path: 'catalog', element: <LazyPage><CatalogStage /></LazyPage> },
                { path: 'stock', element: <LazyPage><StockStage /></LazyPage> },
                { path: 'receivables', element: <LazyPage><ReceivablesStage /></LazyPage> },
                { path: 'summary', element: <LazyPage><SummaryStage /></LazyPage> },
              ],
            }],
          },
          // Rute lama (bookmark, tautan) dialihkan ke bagian yang sesuai di layar Pengaturan.
          ...Object.entries(LEGACY_REDIRECTS).map(([from, id]) => ({
            path: from.slice(1),
            element: <Navigate to={`/settings#${id}`} replace />,
          })),
          { path: '*', element: <NotFound /> },
        ],
      },
    ],
  },
]);
