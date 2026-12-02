import { api, apiDownload } from './client';
import type {
  Category, CategoryInput, CashDeposit, CreditLimitRecord, Customer, CustomerInput, DepositStatus, FundAccount, LoginResponse, Me, Movement, MovementType, NotificationList, OpeningBalanceInput,
  FloatPolicies, FloatPolicyInput, FloatPolicyScope, OpeningBalanceResult, Paginated, ProductStock, StockCardMovement, Product, ProductInput, ProductStatus, Shift, ShiftStatus, Supplier, SupplierInput,
  PaymentMode, PostSaleResponse, Sale, SaleInput, SalePreview, SalePreviewInput, SaleSummary, DeferredPurchaseRequisitionItem,
  Discount, DiscountInput, DiscountTarget, DiscountUpdate, VatInput, VatSetting,
  GoodsReceipt, GoodsReceiptAttachment, GoodsReceiptItemInput, GoodsReceiptLocation, GoodsReceiptSummary, InventoryExpiryMonitoring, InventoryFifoMonitoring, PurchaseOrder, PurchaseOrderBatchInput, PurchaseOrderInput, PurchaseOrderSummary,
  PurchaseOrderRequisitionItem, PurchaseRequisition, PurchaseRequisitionInput, PurchaseRequisitionStatus, PurchaseRequisitionSummary,
  StockTransfer, StockTransferInput, StockTransferStatus, StockTransferSummary,
  DashboardReport, ProfitReport, FinancialReport, FinancialPurchaseOrder, BillingPeriod, Invoice, InvoiceSummary, InvoiceStatus,
  AnnualReceivableReport, AnnualReceivableReportYears, AnnualReceivableReportSetting,
  ManagedRole, ManagedUser, PlatformStore, PlatformStoreDetail, PlatformTenantInput,
  WarehouseSetting, InventoryMenuSetting, AdminModelId, AdminModelSetting, ApprovalAuthMode, ApprovalAuthSetting, StockMonitoringSetting,
  PurchaseOrderSupplierSelectionSetting, PurchaseOrderOwnerSetting,
  AuthorizationKeyStatus, AuthorizationKeyType, AuthorizationKeyHolder, StockAuthoritySetting, StockAuthorityUpdate,
  SupplierReturn, SupplierReturnInput, SupplierReturnSummary,
  BankAccount, BankAccountSummary,
  AvailableRegister, Register,
  Adjustment, AdjustmentInput, AdjustmentMeta, AdjustmentReasonCode, AdjustmentType,
  OpnameCategoryOption, OpnameReport, OpnameSession, OpnameSessionSummary, OpnameSessionStatus, OpnameScopeType,
  OpnameDisplaySetting, OpnameItem, OpnameProgressTree, PurchaseOrderResetPeriod, PurchaseOrderResetPreview, PurchaseOrderResetResult,
  OpnameCountLog,
  OpnameCountMode,
  OpnameCountResult,
  OpnameBatchCountResult,
  OpnameOfflineIndex,
  OpnameLockStatus,
  OpnameHistoryPeriod,
  OpnamePeriodGroup,
  OpnameFrequentVariance,
  OpnameLastStatus,
  MigrationStatus,
  MigrationCashInput,
  MigrationCatalogDraftCategory,
  MigrationCatalogDraftSupplier,
  MigrationCatalogDrafts,
  MigrationProductDraft,
  MigrationProductDraftInput,
  MigrationProductDraftCsvProduct,
  MigrationProductDraftCsvPreview,
  MigrationStockLine,
  MigrationStockLineInput,
  MigrationStockSummary,
  MigrationStockImportRow,
  MigrationStockImportPreview,
  MigrationReceivableCustomer,
  MigrationReceivableLine,
  MigrationReceivableSummary,
  MigrationReceivableImportRow,
  MigrationReceivableImportPreview,
  MigrationReceivableDraftInput,
  MigrationStage,
  MigrationSummary,
} from './types';

export const authApi = {
  login: (username: string, password: string) =>
    api<LoginResponse>('/auth/login', { method: 'POST', body: { username, password } }),
  logout: () => api<{ message: string }>('/auth/logout', { method: 'POST' }),
  me: () => api<Me>('/auth/me'),
};

export const migrationApi = {
  status: () => api<{ data: MigrationStatus }>('/migration/status').then((r) => r.data),
  summary: () => api<{ data: MigrationSummary }>('/migration/summary').then((r) => r.data),
  start: () => api<{ data: MigrationStatus }>('/migration/start', { method: 'POST' }).then((r) => r.data),
  complete: (credentials: {
    approver_user_id?: number;
    approver_username: string;
    approver_password?: string;
    approver_key?: string;
  }) => api<{ data: { status: 'completed'; completed_at: string; summary: NonNullable<MigrationSummary['snapshot']> } }>(
    '/migration/complete',
    { method: 'POST', body: credentials },
  ).then((r) => r.data),
  reset: (credentials: {
    approver_user_id?: number;
    approver_username: string;
    approver_password: string;
  }) => api<{ data: { status: 'in_progress' } }>('/migration/reset', { method: 'POST', body: credentials }).then((r) => r.data),
  saveCash: (input: MigrationCashInput) =>
    api<{ data: MigrationStage }>('/migration/cash', { method: 'PUT', body: input }).then((r) => r.data),
  confirmCash: () =>
    api<{ data: MigrationStage }>('/migration/cash/confirm', { method: 'POST' }).then((r) => r.data),
  catalogDrafts: () => api<{ data: MigrationCatalogDrafts }>('/migration/catalog').then((r) => r.data),
  saveCatalogSupplier: (input: Omit<MigrationCatalogDraftSupplier, 'id'>, id?: number) =>
    api<{ data: MigrationCatalogDraftSupplier }>(id ? `/migration/catalog/suppliers/${id}` : '/migration/catalog/suppliers', {
      method: id ? 'PATCH' : 'POST',
      body: input,
    }).then((r) => r.data),
  deleteCatalogSupplier: (id: number) =>
    api<{ data: { deleted: boolean } }>(`/migration/catalog/suppliers/${id}`, { method: 'DELETE' }).then((r) => r.data),
  saveCatalogCategory: (input: Omit<MigrationCatalogDraftCategory, 'id'>, id?: number) =>
    api<{ data: MigrationCatalogDraftCategory }>(id ? `/migration/catalog/categories/${id}` : '/migration/catalog/categories', {
      method: id ? 'PATCH' : 'POST',
      body: input,
    }).then((r) => r.data),
  deleteCatalogCategory: (id: number) =>
    api<{ data: { deleted: boolean } }>(`/migration/catalog/categories/${id}`, { method: 'DELETE' }).then((r) => r.data),
  confirmCatalog: () =>
    api<{ data: { state: 'confirmed'; confirmed_at: string } }>('/migration/catalog/confirm', { method: 'POST' }).then((r) => r.data),
  productDrafts: () => api<{ data: MigrationProductDraft[] }>('/migration/product-drafts').then((r) => r.data),
  previewProductDraftImport: (products: MigrationProductDraftCsvProduct[]) =>
    api<{ data: MigrationProductDraftCsvPreview }>('/migration/product-drafts/import-preview', {
      method: 'POST',
      body: { products },
    }).then((r) => r.data),
  importProductDrafts: (products: MigrationProductDraftCsvProduct[]) =>
    api<{ data: MigrationProductDraft[] }>('/migration/product-drafts/import', {
      method: 'POST',
      body: { products },
    }).then((r) => r.data),
  saveProductDraft: (input: MigrationProductDraftInput, id?: number) =>
    api<{ data: MigrationProductDraft }>(id ? `/migration/product-drafts/${id}` : '/migration/product-drafts', {
      method: id ? 'PATCH' : 'POST',
      body: input,
    }).then((r) => r.data),
  deleteProductDraft: (id: number) =>
    api<{ data: { deleted: boolean } }>(`/migration/product-drafts/${id}`, { method: 'DELETE' }).then((r) => r.data),
  stockLines: (filters: { q?: string; page?: number; per_page?: number } = {}) =>
    api<Paginated<MigrationStockLine>>('/migration/stock-lines', { query: filters }),
  stockSummary: () => api<{ data: MigrationStockSummary }>('/migration/stock/summary').then((r) => r.data),
  createStockLines: (items: MigrationStockLineInput[]) =>
    api<{ data: MigrationStockLine[] }>('/migration/stock-lines', { method: 'POST', body: { items } }).then((r) => r.data),
  updateStockLine: (id: number, input: Partial<Pick<MigrationStockLineInput, 'qty' | 'unit_cost' | 'expiry_date'>>) =>
    api<{ data: MigrationStockLine }>(`/migration/stock-lines/${id}`, { method: 'PATCH', body: input }).then((r) => r.data),
  deleteStockLine: (id: number) =>
    api<{ data: { deleted: number } }>(`/migration/stock-lines/${id}`, { method: 'DELETE' }).then((r) => r.data),
  deleteStockLines: (ids: number[]) =>
    api<{ data: { deleted: number } }>('/migration/stock-lines/delete', { method: 'POST', body: { ids } }).then((r) => r.data),
  previewStockImport: (rows: MigrationStockImportRow[]) =>
    api<{ data: MigrationStockImportPreview }>('/migration/stock-lines/import-preview', { method: 'POST', body: { rows } }).then((r) => r.data),
  importStock: (rows: MigrationStockImportRow[]) =>
    api<{ data: { items: MigrationStockLine[]; summary: MigrationStockSummary } }>('/migration/stock-lines/import', {
      method: 'POST',
      body: { rows },
    }).then((r) => r.data),
  confirmStock: (empty: boolean) =>
    api<{ data: { state: 'confirmed'; confirmed_at: string; summary: MigrationStockSummary } }>(
      '/migration/stock/confirm',
      { method: 'POST', body: { empty } },
    ).then((r) => r.data),
  receivableCustomers: (filters: { q: string; page?: number; per_page?: number }) =>
    api<Paginated<MigrationReceivableCustomer>>('/migration/receivable-customers', { query: filters }),
  receivableLines: (filters: { q?: string; page?: number; per_page?: number } = {}) =>
    api<Paginated<MigrationReceivableLine>>('/migration/receivable-lines', { query: filters }),
  receivableSummary: () =>
    api<{ data: MigrationReceivableSummary }>('/migration/receivables/summary').then((r) => r.data),
  createReceivableLines: (items: MigrationReceivableDraftInput[]) =>
    api<{ data: MigrationReceivableLine[] }>('/migration/receivable-lines', { method: 'POST', body: { items } }).then((r) => r.data),
  updateReceivableLine: (id: number, input: { amount: string } & Partial<CustomerInput>) =>
    api<{ data: MigrationReceivableLine }>(`/migration/receivable-lines/${id}`, { method: 'PATCH', body: input }).then((r) => r.data),
  deleteReceivableLine: (id: number) =>
    api<{ data: { deleted: number } }>(`/migration/receivable-lines/${id}`, { method: 'DELETE' }).then((r) => r.data),
  deleteReceivableLines: (ids: number[]) =>
    api<{ data: { deleted: number } }>('/migration/receivable-lines/delete', { method: 'POST', body: { ids } }).then((r) => r.data),
  previewReceivablesImport: (rows: MigrationReceivableImportRow[]) =>
    api<{ data: MigrationReceivableImportPreview }>('/migration/receivable-lines/import-preview', { method: 'POST', body: { rows } }).then((r) => r.data),
  importReceivables: (rows: MigrationReceivableImportRow[]) =>
    api<{ data: { items: MigrationReceivableLine[]; summary: MigrationReceivableSummary } }>(
      '/migration/receivable-lines/import',
      { method: 'POST', body: { rows } },
    ).then((r) => r.data),
  confirmReceivables: (empty: boolean) =>
    api<{ data: { state: 'confirmed'; confirmed_at: string; summary: MigrationReceivableSummary } }>(
      '/migration/receivables/confirm',
      { method: 'POST', body: { empty } },
    ).then((r) => r.data),
};

export const storeSettingsApi = {
  updateName: (name: string) =>
    api<{ data: { name: string } }>('/settings/store-name', { method: 'PATCH', body: { name } }).then((response) => response.data),
};

export const stockMonitoringApi = {
  get: () => api<{ data: StockMonitoringSetting }>('/settings/inventory/stock-monitoring').then((r) => r.data),
  update: (low_stock_threshold: string) =>
    api<{ data: StockMonitoringSetting }>('/settings/inventory/stock-monitoring', {
      method: 'PUT',
      body: { low_stock_threshold },
    }).then((r) => r.data),
  previewPurchaseOrderReset: (period: PurchaseOrderResetPeriod) =>
    api<{ data: PurchaseOrderResetPreview }>('/settings/inventory/stock-monitoring/purchase-order-reset/preview', {
      method: 'POST',
      body: { period },
    }).then((r) => r.data),
  resetPurchaseOrderWorkflow: (period: PurchaseOrderResetPeriod) =>
    api<{ data: PurchaseOrderResetResult }>('/settings/inventory/stock-monitoring/purchase-order-reset', {
      method: 'POST',
      body: { period },
    }).then((r) => r.data),
};

export const platformCliLoginApi = {
  exchange: (ticket: string, issuedFingerprint: string, clientFingerprint: string) =>
    api<{ token: string; token_type: 'Bearer' }>('/platform/cli-login/exchange', {
      method: 'POST',
      body: {
        ticket,
        issued_fingerprint: issuedFingerprint,
        client_fingerprint: clientFingerprint,
      },
    }),
};

export const platformStoreApi = {
  list: (filters: { q?: string; status?: 'active' | 'inactive'; page?: number; per_page?: number } = {}) =>
    api<Paginated<PlatformStore>>('/platform/stores', { query: { ...filters } }),
  get: (id: number) => api<{ data: PlatformStoreDetail }>(`/platform/stores/${id}`).then((r) => r.data),
  create: (input: PlatformTenantInput) =>
    api<{ data: PlatformStore & { initial_owner: { id: number; name: string; username: string; role: string } } }>(
      '/platform/stores',
      { method: 'POST', body: input },
    ).then((r) => r.data),
  setActive: (id: number, is_active: boolean, reason?: string) =>
    api<{ data: PlatformStore }>(`/platform/stores/${id}/status`, {
      method: 'PATCH',
      body: { is_active, reason },
    }).then((r) => r.data),
};

export const reportApi = {
  dashboard: (filters: { date_from: string; date_to: string; cashier_id?: number }) =>
    api<{ data: DashboardReport }>('/reports/dashboard', { query: filters }).then((r) => r.data),
  profit: (filters: { date_from: string; date_to: string }) =>
    api<{ data: ProfitReport }>('/reports/profit', { query: filters }).then((r) => r.data),
};

export const financialApi = {
  report: (filters: { date_from: string; date_to: string }) =>
    api<{ data: FinancialReport }>('/financial/report', { query: filters }).then((r) => r.data),
  purchaseOrders: (page = 1) =>
    api<Paginated<FinancialPurchaseOrder>>('/financial/purchase-orders', { query: { page, per_page: 25 } }),
  recordPurchaseOrderPayment: (id: number, input: { amount: string }) =>
    api<{ data: { id: number; po_id: number; amount: string; payment_status: 'partial' | 'paid' } }>(
      `/financial/purchase-orders/${id}/payments`,
      { method: 'POST', body: input },
    ).then((r) => r.data),
  recordExpense: (input: { category: 'operational' | 'payroll'; description: string; amount: string; paid_on: string }) =>
    api<{ data: { id: number; amount: string } }>('/financial/expenses', { method: 'POST', body: input }).then((r) => r.data),
};

export const billingApi = {
  annualReportYears: () =>
    api<{ data: AnnualReceivableReportYears }>('/annual-receivable-reports').then((r) => r.data),
  annualReport: (year: number) =>
    api<{ data: AnnualReceivableReport }>(`/annual-receivable-reports/${year}`).then((r) => r.data),
  annualReportSetting: () =>
    api<{ data: AnnualReceivableReportSetting }>('/settings/annual-receivable-report').then((r) => r.data),
  updateAnnualReportSetting: (print_on: string) =>
    api<{ data: AnnualReceivableReportSetting }>('/settings/annual-receivable-report', {
      method: 'PUT',
      body: { print_on },
    }).then((r) => r.data),
  periods: (page = 1, perPage = 25) =>
    api<Paginated<BillingPeriod>>('/billing-periods', { query: { page, per_page: perPage } }),
  currentPeriod: () => api<{ data: BillingPeriod | null }>('/billing-periods/current').then((r) => r.data),
  period: (id: number) => api<{ data: BillingPeriod }>(`/billing-periods/${id}`).then((r) => r.data),
  openPeriod: (input: { label?: string; scheduled_close_date?: string }) =>
    api<{ data: BillingPeriod }>('/billing-periods', { method: 'POST', body: input }).then((r) => r.data),
  updatePeriod: (id: number, input: { label?: string; period_month?: string; scheduled_close_date?: string | null }) =>
    api<{ data: BillingPeriod }>(`/billing-periods/${id}`, { method: 'PATCH', body: input }).then((r) => r.data),
  closePeriod: (id: number) =>
    api<{ data: BillingPeriod }>(`/billing-periods/${id}/close`, { method: 'POST' }).then((r) => r.data),
  cancelPeriod: (id: number, reason: string) =>
    api<{ data: BillingPeriod }>(`/billing-periods/${id}/cancel`, { method: 'POST', body: { reason } }).then((r) => r.data),
  generateInvoice: (periodId: number, input: { bill_to?: string }) =>
    api<{ data: Invoice }>(`/billing-periods/${periodId}/invoice`, { method: 'POST', body: input }).then((r) => r.data),
  invoices: (status: InvoiceStatus | '', page = 1) =>
    api<Paginated<InvoiceSummary>>('/invoices', { query: { status: status || undefined, page, per_page: 25 } }),
  invoice: (id: number) => api<{ data: Invoice }>(`/invoices/${id}`).then((r) => r.data),
  issueInvoice: (id: number) =>
    api<{ data: Invoice }>(`/invoices/${id}/issue`, { method: 'POST' }).then((r) => r.data),
  handOverInvoice: (id: number) =>
    api<{ data: Invoice }>(`/invoices/${id}/hand-over`, { method: 'POST' }).then((r) => r.data),
  recordPayment: (id: number, input: { amount: string; received_on?: string; reference?: string; note?: string }) =>
    api<{ data: Invoice }>(`/invoices/${id}/payments`, { method: 'POST', body: input }).then((r) => r.data),
};

export const userApi = {
  list: (filters: { q?: string; status?: 'active' | 'inactive'; role?: string; page?: number } = {}) =>
    api<Paginated<ManagedUser>>('/users', { query: { ...filters, per_page: 25 } }),
  roles: () => api<{ data: ManagedRole[] }>('/roles').then((r) => r.data),
  create: (input: { name: string; username: string; email?: string; password: string; role: string }) =>
    api<{ data: ManagedUser }>('/users', { method: 'POST', body: input }).then((r) => r.data),
  update: (id: number, input: { name?: string; email?: string | null; is_active?: boolean; role?: string }) =>
    api<{ data: ManagedUser }>(`/users/${id}`, { method: 'PATCH', body: input }).then((r) => r.data),
  resetPassword: (id: number, password: string) =>
    api<{ data: ManagedUser }>(`/users/${id}/reset-password`, { method: 'POST', body: { password } }).then((r) => r.data),
  changePassword: (input: { current_password: string; password: string }) =>
    api<{ message: string }>('/auth/change-password', { method: 'POST', body: input }),
};

export const authorizationKeyApi = {
  own: () => api<{ data: AuthorizationKeyStatus }>('/authorization-key').then((r) => r.data),
  setOwn: (input: { current_password: string; type: AuthorizationKeyType; key?: string; generate?: true }) =>
    api<{ data: AuthorizationKeyStatus }>('/authorization-key', { method: 'PUT', body: input }).then((r) => r.data),
  removeOwn: (current_password: string) =>
    api<{ data: AuthorizationKeyStatus }>('/authorization-key', { method: 'DELETE', body: { current_password } }).then((r) => r.data),
  holders: () => api<{ data: AuthorizationKeyHolder[] }>('/authorization-keys').then((r) => r.data),
  revoke: (userId: number, reason: string) =>
    api<{ data: AuthorizationKeyHolder[] }>(`/authorization-keys/${userId}`, { method: 'DELETE', body: { reason } }).then((r) => r.data),
  approvalAuth: () => api<{ data: ApprovalAuthSetting }>('/settings/approval-auth').then((r) => r.data),
  setApprovalAuth: (mode: ApprovalAuthMode, current_password: string) =>
    api<{ data: ApprovalAuthSetting }>('/settings/approval-auth', { method: 'PUT', body: { mode, current_password } }).then((r) => r.data),
};

export interface ProductFilters {
  q?: string;
  category_id?: number;
  status?: ProductStatus;
  page?: number;
  per_page?: number;
}

export const productApi = {
  list: (f: ProductFilters = {}) => api<Paginated<Product>>('/products', { query: { ...f } }),
  get: (id: number) => api<{ data: Product }>(`/products/${id}`).then((r) => r.data),
  byBarcode: (barcode: string) =>
    api<{ data: Product }>(`/products/by-barcode/${encodeURIComponent(barcode)}`).then((r) => r.data),
  create: (input: ProductInput) =>
    api<{ data: Product }>('/products', { method: 'POST', body: input }).then((r) => r.data),
  update: (
    id: number,
    input: Partial<Omit<ProductInput, 'sku' | 'barcode'>> & { status?: 'active' | 'inactive'; reason?: string },
  ) => api<{ data: Product }>(`/products/${id}`, { method: 'PATCH', body: input }).then((r) => r.data),
};

export const adjustmentApi = {
  meta: () => api<{ data: AdjustmentMeta }>('/inventory/adjustments/meta').then((r) => r.data),
  list: (filters: {
    q?: string;
    type?: AdjustmentType | '';
    reason_code?: AdjustmentReasonCode | '';
    source?: 'manual' | 'opname' | '';
    date_from?: string;
    date_to?: string;
    sort?: 'newest' | 'oldest';
    page?: number;
    per_page?: number;
  } = {}) => api<Paginated<Adjustment>>('/inventory/adjustments', { query: { ...filters } }),
  get: (id: number) => api<{ data: Adjustment }>(`/inventory/adjustments/${id}`).then((r) => r.data),
  create: (input: AdjustmentInput) =>
    api<{ data: Adjustment }>('/inventory/adjustments', { method: 'POST', body: input }).then((r) => r.data),
};

export const opnameApi = {
  list: (filters: {
    q?: string;
    status?: OpnameSessionStatus | '';
    result?: 'clean' | 'variance';
    scope_type?: OpnameScopeType;
    date_from?: string;
    date_to?: string;
    period?: string;
    sort?: 'newest' | 'oldest';
    page?: number;
    per_page?: number;
  } = {}) => api<Paginated<OpnameSessionSummary>>('/stock-opname-sessions', { query: { ...filters } }),
  periods: (filters: {
    group: OpnamePeriodGroup;
    date_from?: string;
    date_to?: string;
    status?: OpnameSessionStatus | '';
    result?: 'clean' | 'variance';
    scope_type?: OpnameScopeType;
    limit?: number;
    cursor?: string;
  }) => api<{ periods: OpnameHistoryPeriod[]; next_cursor?: string }>('/stock-opname-sessions/periods', { query: { ...filters } }),
  frequentVariance: (filters: {
    date_from?: string;
    date_to?: string;
    scope_type?: OpnameScopeType;
    status?: OpnameSessionStatus | '';
    result?: 'clean' | 'variance';
    limit?: number;
  } = {}) => api<{ items: OpnameFrequentVariance[] }>('/stock-opname-sessions/frequent-variance', { query: { ...filters } }),
  lastStatus: () => api<OpnameLastStatus>('/stock-opname/last-status'),
  exportSession: (id: number, part: 'summary' | 'detail', delimiter: 'comma' | 'semicolon') =>
    apiDownload(`/stock-opname-sessions/${id}/export?part=${part}&delimiter=${delimiter}`),
  exportPeriods: (group: OpnamePeriodGroup, delimiter: 'comma' | 'semicolon', date_from?: string, date_to?: string) =>
    apiDownload(`/stock-opname-sessions/periods/export?group=${group}&delimiter=${delimiter}${date_from ? `&date_from=${encodeURIComponent(date_from)}` : ''}${date_to ? `&date_to=${encodeURIComponent(date_to)}` : ''}`),
  get: (id: number) =>
    api<{ data: OpnameSession }>(`/stock-opname-sessions/${id}`).then((r) => r.data),
  report: (id: number) =>
    api<{ data: OpnameReport }>(`/stock-opname-sessions/${id}/report`).then((r) => r.data),
  tree: (id: number) =>
    api<OpnameProgressTree>(`/stock-opname-sessions/${id}/tree`),
  items: (id: number, filters: {
    category_id?: number;
    scope?: 'direct' | 'all';
    q?: string;
    only_uncounted?: boolean;
    only_counted?: boolean;
    only_changes?: boolean;
    include_sources?: boolean;
    sort?: '-counted_at';
    exclude_item_ids?: number[];
    page?: number;
    per_page?: number;
  } = {}) => {
    const { exclude_item_ids, ...query } = filters;
    return api<Paginated<OpnameItem>>(`/stock-opname-sessions/${id}/items`, {
      query: {
        ...query,
        ...(exclude_item_ids ? { 'exclude_item_ids[]': exclude_item_ids } : {}),
      },
    });
  },
  lookup: (id: number, q: string, mode: 'auto' | 'search' = 'auto') =>
    api<{ data: OpnameItem[] }>(`/stock-opname-sessions/${id}/lookup`, { query: { q, mode } }).then((r) => r.data),
  counts: (id: number, limit = 10) =>
    api<{ data: OpnameCountLog[] }>(`/stock-opname-sessions/${id}/counts`, { query: { limit } }).then((r) => r.data),
  storeCount: (id: number, input: {
    item_id: number;
    mode: OpnameCountMode;
    quantity?: number;
    good_quantity?: number;
    damaged_quantity?: number;
    client_request_id: string;
  }) =>
    api<OpnameCountResult>(`/stock-opname-sessions/${id}/counts`, { method: 'POST', body: input }),
  clearCount: (id: number, itemId: number, client_request_id: string) =>
    api<OpnameCountResult>(`/stock-opname-sessions/${id}/counts/${itemId}/clear`, {
      method: 'POST',
      body: { client_request_id },
    }),
  batchCounts: (id: number, operations: Array<{
    client_request_id: string;
    action: 'count' | 'clear';
    item_id: number;
    mode?: OpnameCountMode;
    quantity?: number;
    good_quantity?: number;
    damaged_quantity?: number;
    client_created_at: string;
  }>) => api<OpnameBatchCountResult>(`/stock-opname-sessions/${id}/counts/batch`, {
    method: 'POST',
    body: { operations },
  }),
  offlineIndex: (id: number, page = 1, perPage = 5000, etag?: string, onEtag?: (etag: string | null) => void) =>
    api<OpnameOfflineIndex | null>(`/stock-opname-sessions/${id}/offline-index`, {
      query: { page, per_page: perPage },
      headers: etag ? { 'If-None-Match': etag } : undefined,
      allowNotModified: true,
      onResponseHeaders: (headers) => onEtag?.(headers.get('ETag')),
    }),
  scopeOptions: () =>
    api<{ data: OpnameCategoryOption[]; total_products: number }>('/stock-opname/scope-options'),
  start: (input: {
    scope_type: OpnameScopeType;
    category_ids?: number[];
    name?: string;
    notes?: string;
    client_request_id: string;
  }) => api<{ data: OpnameSessionSummary }>('/stock-opname-sessions', { method: 'POST', body: input }).then((r) => r.data),
  cancel: (id: number, reason: string) =>
    api<{ data: OpnameSession }>(`/stock-opname-sessions/${id}/cancel`, {
      method: 'POST',
      body: { reason },
    }).then((r) => r.data),
  submit: (id: number, input: { client_request_id: string }) =>
    api<{ data: OpnameSession }>(`/stock-opname-sessions/${id}/submit`, { method: 'POST', body: input }).then((r) => r.data),
  approve: (id: number, input: {
    client_request_id: string;
    approver_username: string;
    owner_password: string;
    reconciliations: Array<{ item_id: number; action: 'write_off' | 'correction'; reason: string }>;
  }) =>
    api<{ data: OpnameSession }>(`/stock-opname-sessions/${id}/approve`, { method: 'POST', body: input }).then((r) => r.data),
  reject: (id: number, input: { client_request_id: string; owner_password: string; reason: string }) =>
    api<{ data: OpnameSession }>(`/stock-opname-sessions/${id}/reject`, { method: 'POST', body: input }).then((r) => r.data),
};

export const opnameLockApi = {
  status: () => api<OpnameLockStatus>('/stock-opname/lock-status'),
};

export const opnameSettingsApi = {
  get: () => api<{ data: OpnameDisplaySetting }>('/settings/opname').then((r) => r.data),
  update: (input: Partial<OpnameDisplaySetting>) =>
    api<{ data: OpnameDisplaySetting }>('/settings/opname', {
      method: 'PUT',
      body: input,
    }).then((r) => r.data),
};

export const categoryApi = {
  create: (input: CategoryInput) =>
    api<{ data: Category }>('/categories', { method: 'POST', body: input }).then((r) => r.data),
  update: (id: number, input: { name?: string; parent_id?: number | null; is_active?: boolean }) =>
    api<{ data: Category }>(`/categories/${id}`, { method: 'PATCH', body: input }).then((r) => r.data),
  list: (activeOnly = false) =>
    api<{ data: Category[] }>('/categories', { query: { active_only: activeOnly ? 1 : undefined } }).then((r) => r.data),
};

export const supplierApi = {
  create: (input: SupplierInput) =>
    api<{ data: Supplier }>('/suppliers', { method: 'POST', body: input }).then((r) => r.data),
  update: (
    id: number,
    input: Partial<Omit<SupplierInput, 'code'>> & { is_active?: boolean },
  ) => api<{ data: Supplier }>(`/suppliers/${id}`, { method: 'PATCH', body: input }).then((r) => r.data),
  list: (f: { q?: string; active_only?: boolean; page?: number; per_page?: number } = {}) =>
    api<Paginated<Supplier>>('/suppliers', { query: { ...f, active_only: f.active_only ? 1 : undefined } }),
};

export const purchaseRequisitionApi = {
  list: (f: { q?: string; status?: PurchaseRequisitionStatus; mine?: boolean; page?: number; per_page?: number } = {}) =>
    api<Paginated<PurchaseRequisitionSummary>>('/purchase-requisitions', {
      query: { ...f, mine: f.mine ? 1 : undefined },
    }),
  get: (id: number) => api<{ data: PurchaseRequisition }>(`/purchase-requisitions/${id}`).then((r) => r.data),
  purchaseOrderItems: (id: number) =>
    api<{ data: { pr_id: number; items: PurchaseOrderRequisitionItem[] } }>(`/purchase-requisitions/${id}/purchase-order-items`).then((r) => r.data),
  create: (input: PurchaseRequisitionInput) =>
    api<{ data: PurchaseRequisition }>('/purchase-requisitions', { method: 'POST', body: input }).then((r) => r.data),
  update: (id: number, input: PurchaseRequisitionInput) =>
    api<{ data: PurchaseRequisition }>(`/purchase-requisitions/${id}`, { method: 'PATCH', body: input }).then((r) => r.data),
  submit: (id: number) =>
    api<{ data: PurchaseRequisition }>(`/purchase-requisitions/${id}/submit`, { method: 'POST' }).then((r) => r.data),
  cancel: (id: number, reason?: string) =>
    api<{ data: PurchaseRequisition }>(`/purchase-requisitions/${id}/cancel`, {
      method: 'POST',
      body: reason ? { reason } : {},
    }).then((r) => r.data),
  deferItem: (id: number, itemId: number) =>
    api<{ data: DeferredPurchaseRequisitionItem }>(`/purchase-requisitions/${id}/items/${itemId}/defer`, {
      method: 'POST',
    }).then((r) => r.data),
  financeCheck: (id: number, input: { decision: 'pass' | 'return'; note?: string }) =>
    api<{ data: PurchaseRequisition }>(`/purchase-requisitions/${id}/finance-check`, {
      method: 'POST',
      body: input,
    }).then((r) => r.data),
  approve: (id: number, input: {
    decision: 'approve' | 'reject';
    note?: string;
    approver_username: string;
    approver_password: string;
  }) => api<{ data: PurchaseRequisition }>(`/purchase-requisitions/${id}/approve`, {
    method: 'POST',
    body: input,
  }).then((r) => r.data),
};

export const purchaseOrderApi = {
  /** Semua PO untuk pengelola (`purchase_order.create`); peran lain hanya melihat PO yang dapat diterima. */
  list: (f: { q?: string; status?: PurchaseOrderSummary['status']; page?: number; per_page?: number } = {}) =>
    api<Paginated<PurchaseOrderSummary>>('/purchase-orders', { query: { ...f } }),
  receivable: (f: { q?: string; page?: number; per_page?: number } = {}) =>
    api<Paginated<PurchaseOrderSummary>>('/purchase-orders', { query: { ...f, receivable: 1 } }),
  get: (id: number) => api<{ data: PurchaseOrder }>(`/purchase-orders/${id}`).then((r) => r.data),
  create: (input: PurchaseOrderInput) =>
    api<{ data: PurchaseOrder }>('/purchase-orders', { method: 'POST', body: input }).then((r) => r.data),
  /** Satu PO per supplier, dibuat atomik dalam satu permintaan. */
  createBatch: (input: PurchaseOrderBatchInput) =>
    api<{ data: PurchaseOrder[] }>('/purchase-orders/batch', { method: 'POST', body: input }).then((r) => r.data),
  submit: (id: number) =>
    api<{ data: PurchaseOrder }>(`/purchase-orders/${id}/submit`, { method: 'POST' }).then((r) => r.data),
  confirm: (id: number, input: {
    approver_username: string;
    approver_password?: string;
    approver_key?: string;
  }) => api<{ data: PurchaseOrder }>(`/purchase-orders/${id}/confirm`, {
    method: 'POST',
    body: input,
  }).then((r) => r.data),
  send: (id: number) =>
    api<{ data: PurchaseOrder }>(`/purchase-orders/${id}/send`, { method: 'POST' }).then((r) => r.data),
};

export const bankAccountApi = {
  list: () => api<{ data: BankAccountSummary[] }>('/bank-accounts').then((r) => r.data),
  listForSettings: () => api<{ data: BankAccount[] }>('/settings/bank-accounts').then((r) => r.data),
  create: (input: {
    bank_name: string;
    account_name: string;
    account_number: string;
  }) => api<{ data: BankAccount }>('/settings/bank-accounts', { method: 'POST', body: input }).then((r) => r.data),
  update: (id: number, input: Partial<Pick<BankAccount, 'bank_name' | 'account_name' | 'account_number' | 'is_active'>>) =>
    api<{ data: BankAccount }>(`/settings/bank-accounts/${id}`, { method: 'PATCH', body: input }).then((r) => r.data),
};

export const goodsReceiptApi = {
  receivingLocations: () =>
    api<{ data: GoodsReceiptLocation[] }>('/goods-receipts/receiving-locations').then((r) => r.data),
  list: (f: {
    q?: string;
    document_status?: GoodsReceipt['document_status'];
    page?: number;
    per_page?: number;
  } = {}) =>
    api<Paginated<GoodsReceiptSummary>>('/goods-receipts', { query: { ...f } }),
  get: (id: number) => api<{ data: GoodsReceipt }>(`/goods-receipts/${id}`).then((r) => r.data),
  uploadAttachment: (id: number, file: File) => {
    const body = new FormData();
    body.append('file', file);
    return api<{ data: GoodsReceiptAttachment }>(`/goods-receipts/${id}/attachments`, {
      method: 'POST',
      body,
    }).then((r) => r.data);
  },
  downloadAttachment: (receiptId: number, attachmentId: number) =>
    apiDownload(`/goods-receipts/${receiptId}/attachments/${attachmentId}`),
  create: (input: {
    po_id: number;
    receiving_location_id?: number;
    delivery_note_no?: string;
    invoice_no?: string;
    note?: string;
    post?: boolean;
    complete_po?: boolean;
    items: GoodsReceiptItemInput[];
  }) => api<{ data: GoodsReceipt }>('/goods-receipts', { method: 'POST', body: input }).then((r) => r.data),
  post: (id: number) =>
    api<{ data: GoodsReceipt }>(`/goods-receipts/${id}/post`, { method: 'POST' }).then((r) => r.data),
  cancel: (id: number, reason?: string) =>
    api<{ data: GoodsReceipt }>(`/goods-receipts/${id}/cancel`, { method: 'POST', body: reason ? { reason } : {} }).then((r) => r.data),
  verifyDocuments: (id: number, input: { delivery_note_no: string; invoice_no: string }) =>
    api<{ data: GoodsReceipt }>(`/goods-receipts/${id}/verify-documents`, { method: 'POST', body: input }).then((r) => r.data),
};

export const supplierReturnApi = {
  list: (f: { q?: string; return_type?: 'incoming' | 'outgoing'; supplier_id?: number; page?: number; per_page?: number } = {}) =>
    api<Paginated<SupplierReturnSummary>>('/supplier-returns', { query: { ...f } }),
  get: (id: number) => api<{ data: SupplierReturn }>(`/supplier-returns/${id}`).then((r) => r.data),
  create: (input: SupplierReturnInput) =>
    api<{ data: SupplierReturn }>('/supplier-returns', { method: 'POST', body: input }).then((r) => r.data),
};

export interface MovementFilters {
  product_id?: number;
  movement_type?: MovementType;
  date_from?: string; // YYYY-MM-DD (WIB)
  date_to?: string;
  include_opname_reconciliations?: boolean;
  page?: number;
  per_page?: number;
}

export const inventoryApi = {
  expiryMonitoring: (productIds?: number[]) =>
    api<{ data: InventoryExpiryMonitoring }>('/inventory/expiry-monitoring', {
      query: productIds ? { 'product_ids[]': productIds } : undefined,
    }).then((r) => r.data),
  fifoMonitoring: (productIds: number[]) =>
    api<{ data: InventoryFifoMonitoring }>('/inventory/fifo-monitoring', {
      query: { 'product_ids[]': productIds },
    }).then((r) => r.data),
  stockCardMovements: (productId: number, page = 1, perPage = 25) =>
    api<Paginated<StockCardMovement>>(`/inventory/products/${productId}/stock-movements`, {
      query: { page, per_page: perPage },
    }),
  productStock: (productId: number) =>
    api<{ data: ProductStock }>(`/inventory/products/${productId}/stock`).then((r) => r.data),
  movements: (f: MovementFilters = {}) => api<Paginated<Movement>>('/inventory/movements', { query: { ...f } }),
  openingBalance: (input: OpeningBalanceInput) =>
    api<{ data: OpeningBalanceResult }>('/inventory/opening-balances', { method: 'POST', body: input }).then((r) => r.data),
  transfers: (f: {
    status?: StockTransferStatus;
    q?: string;
    page?: number;
    per_page?: number;
  } = {}) => api<Paginated<StockTransferSummary>>('/inventory/transfers', { query: { ...f } }),
  transfer: (id: number) =>
    api<{ data: StockTransfer }>(`/inventory/transfers/${id}`).then((r) => r.data),
  createTransfer: (input: StockTransferInput) =>
    api<{ data: StockTransfer }>('/inventory/transfers', { method: 'POST', body: input }).then((r) => r.data),
  postTransfer: (id: number) =>
    api<{ data: StockTransfer }>(`/inventory/transfers/${id}/post`, { method: 'POST' }).then((r) => r.data),
  cancelTransfer: (id: number, reason?: string) =>
    api<{ data: StockTransfer }>(`/inventory/transfers/${id}/cancel`, {
      method: 'POST',
      body: reason ? { reason } : {},
    }).then((r) => r.data),
};

export const customerApi = {
  list: (f: { q?: string; archived?: boolean; page?: number; per_page?: number } = {}) =>
    api<Paginated<Customer>>('/customers', { query: { ...f, archived: f.archived ? 1 : undefined } }),
  get: (id: number) => api<{ data: Customer }>(`/customers/${id}`).then((r) => r.data),
  create: (input: CustomerInput) =>
    api<{ data: Customer }>('/customers', { method: 'POST', body: input }).then((r) => r.data),
  update: (id: number, input: Partial<CustomerInput>) =>
    api<{ data: Customer }>(`/customers/${id}`, { method: 'PATCH', body: input }).then((r) => r.data),
  archive: (id: number) => api<{ data: { archived: boolean } }>(`/customers/${id}`, { method: 'DELETE' }),
  restore: (id: number) => api<{ data: { archived: boolean } }>(`/customers/${id}/restore`, { method: 'POST' }),
  setLimit: (id: number, input: { limit_amount: string; note?: string }) =>
    api<{ data: Customer }>(`/customers/${id}/credit-limit`, { method: 'PUT', body: input }).then((r) => r.data),
  limitHistory: (id: number) =>
    api<{ data: CreditLimitRecord[] }>(`/customers/${id}/credit-limits`).then((r) => r.data),
};

export const notificationApi = {
  list: (f: { unread?: boolean; page?: number; per_page?: number } = {}) =>
    api<NotificationList>('/notifications', { query: { unread: f.unread ? 1 : undefined, page: f.page, per_page: f.per_page } }),
  read: (id: number) => api<{ data: { id: number; read: boolean } }>(`/notifications/${id}/read`, { method: 'POST' }),
  readAll: () => api<{ data: { marked: number } }>('/notifications/read-all', { method: 'POST' }),
};

export interface ShiftFilters {
  status?: ShiftStatus;
  cashier_id?: number;
  date_from?: string; // YYYY-MM-DD (WIB)
  date_to?: string;
  page?: number;
  per_page?: number;
}

export const shiftApi = {
  /** Shift aktif (open/counting) milik pengguna; data = null bila belum ada. */
  current: () => api<{ data: Shift | null }>('/shifts/current').then((r) => r.data),
  get: (id: number) => api<{ data: Shift }>(`/shifts/${id}`).then((r) => r.data),
  open: (input: { register_id: number; added_opening_cash?: string }) =>
    api<{ data: Shift }>('/shifts/open', { method: 'POST', body: input }).then((r) => r.data),
  availableRegisters: () => api<{ data: AvailableRegister[] }>('/registers/available').then((r) => r.data),
  startCount: (id: number) =>
    api<{ data: Shift }>(`/shifts/${id}/start-count`, { method: 'POST' }).then((r) => r.data),
  close: (id: number, input: { counted_cash: string; variance_note?: string }) =>
    api<{ data: Shift }>(`/shifts/${id}/close`, { method: 'POST', body: input }).then((r) => r.data),
  review: (id: number, input: { note?: string }) =>
    api<{ data: Shift }>(`/shifts/${id}/review`, { method: 'POST', body: input }).then((r) => r.data),
  list: (f: ShiftFilters = {}) => api<Paginated<Shift>>('/shifts', { query: { ...f } }),
};

export const registerApi = {
  list: () => api<{ data: Register[] }>('/registers').then((r) => r.data),
  get: (id: number) => api<{ data: Register }>(`/registers/${id}`).then((r) => r.data),
  create: (name: string) => api<{ data: Register }>('/registers', { method: 'POST', body: { name } }).then((r) => r.data),
  update: (id: number, input: { name?: string; is_active?: boolean; reason?: string }) =>
    api<{ data: Register }>(`/registers/${id}`, { method: 'PATCH', body: input }).then((r) => r.data),
  deactivate: (id: number, reason: string) =>
    api<{ data: Register }>(`/registers/${id}`, { method: 'DELETE', body: { reason } }).then((r) => r.data),
};

export const cashDepositApi = {
  list: (f: { status?: DepositStatus; shift_id?: number; page?: number; per_page?: number } = {}) =>
    api<Paginated<CashDeposit>>('/cash-deposits', { query: { ...f } }),
  get: (id: number) => api<{ data: CashDeposit }>(`/cash-deposits/${id}`).then((r) => r.data),
  submit: (id: number) =>
    api<{ data: CashDeposit }>(`/cash-deposits/${id}/submit`, { method: 'POST' }).then((r) => r.data),
  receive: (id: number, input: { received_amount: string; note?: string }) =>
    api<{ data: CashDeposit }>(`/cash-deposits/${id}/receive`, { method: 'POST', body: input }).then((r) => r.data),
  correct: (id: number, reason: string) =>
    api<{ data: CashDeposit }>(`/cash-deposits/${id}/correct`, { method: 'POST', body: { reason } }).then((r) => r.data),
  funds: () => api<{ data: FundAccount[] }>('/fund-accounts').then((r) => r.data),
};

export const floatPolicyApi = {
  list: () => api<{ data: FloatPolicies }>('/float-policies').then((r) => r.data),
  update: (scope: FloatPolicyScope, input: FloatPolicyInput) =>
    api<{ data: FloatPolicies['petty_cash'] }>('/float-policies/' + scope, { method: 'PUT', body: input }).then((r) => r.data),
};

export interface SaleFilters {
  q?: string; // awalan nomor struk
  shift_id?: number;
  customer_id?: number;
  payment_mode?: PaymentMode;
  date_from?: string; // YYYY-MM-DD (WIB)
  date_to?: string;
  page?: number;
  per_page?: number;
}

export const saleApi = {
  /**
   * Posting penjualan. `idempotency_key` ada di BODY (bukan header) dan dibuat sekali per keranjang;
   * kirim ulang kunci yang SAMA bila hasil tidak diketahui (jaringan putus). 201 = baru, 200 + replayed = ulangan.
   */
  post: (input: SaleInput) => api<PostSaleResponse>('/sales', { method: 'POST', body: input }),
  list: (f: SaleFilters = {}) => api<Paginated<SaleSummary>>('/sales', { query: { ...f } }),
  get: (id: number) => api<{ data: Sale }>(`/sales/${id}`).then((r) => r.data),
  /** Struk sama dengan receipt.is_copy = true (SALINAN); tercatat di log cetak. */
  reprint: (id: number) => api<{ data: Sale }>(`/sales/${id}/reprint`, { method: 'POST' }).then((r) => r.data),
  /** Pratinjau read-only: total, diskon, PPN, stok FEFO, dan batas kredit. */
  preview: (input: SalePreviewInput, signal?: AbortSignal) =>
    api<{ data: SalePreview }>('/sales/preview', { method: 'POST', body: input, signal }).then((r) => r.data),
};

export const discountApi = {
  list: (f: { target_type?: DiscountTarget; active_only?: boolean; page?: number; per_page?: number } = {}) =>
    api<Paginated<Discount>>('/discounts', { query: { ...f, active_only: f.active_only ? 1 : undefined } }),
  get: (id: number) => api<{ data: Discount }>(`/discounts/${id}`).then((r) => r.data),
  create: (input: DiscountInput) =>
    api<{ data: Discount }>('/discounts', { method: 'POST', body: input }).then((r) => r.data),
  update: (id: number, input: DiscountUpdate) =>
    api<{ data: Discount }>(`/discounts/${id}`, { method: 'PATCH', body: input }).then((r) => r.data),
};

export const settingsApi = {
  inventoryMenus: () => api<{ data: InventoryMenuSetting }>('/settings/inventory/menus').then((r) => r.data),
  saveInventoryMenus: (input: InventoryMenuSetting) =>
    api<{ data: InventoryMenuSetting }>('/settings/inventory/menus', { method: 'PUT', body: input }).then((r) => r.data),
  vat: () => api<{ data: VatSetting }>('/settings/vat').then((r) => r.data),
  saveVat: (input: VatInput) =>
    api<{ data: VatSetting }>('/settings/vat', { method: 'PUT', body: input }).then((r) => r.data),
  warehouse: () => api<{ data: WarehouseSetting }>('/settings/warehouse').then((r) => r.data),
  saveWarehouse: (enabled: boolean) =>
    api<{ data: WarehouseSetting }>('/settings/warehouse', { method: 'PUT', body: { enabled } }).then((r) => r.data),
  purchaseOrderSupplierSelection: () =>
    api<{ data: PurchaseOrderSupplierSelectionSetting }>('/settings/purchase-order-supplier-selection').then((r) => r.data),
  savePurchaseOrderSupplierSelection: (mode: PurchaseOrderSupplierSelectionSetting['mode']) =>
    api<{ data: PurchaseOrderSupplierSelectionSetting }>('/settings/purchase-order-supplier-selection', {
      method: 'PUT',
      body: { mode },
    }).then((r) => r.data),
  purchaseOrderOwner: () =>
    api<{ data: PurchaseOrderOwnerSetting }>('/settings/purchase-order-owner').then((r) => r.data),
  savePurchaseOrderOwner: (owner_user_id: number) =>
    api<{ data: PurchaseOrderOwnerSetting }>('/settings/purchase-order-owner', {
      method: 'PUT',
      body: { owner_user_id },
    }).then((r) => r.data),
  adminModel: () => api<{ data: AdminModelSetting }>('/settings/admin-model').then((r) => r.data),
  /** `confirm: true` wajib (konfirmasi eksplisit); backend menolak tanpa itu. */
  saveAdminModel: (model: AdminModelId) =>
    api<{ data: AdminModelSetting }>('/settings/admin-model', { method: 'PUT', body: { model, confirm: true } }).then((r) => r.data),
  stockAuthority: () => api<{ data: StockAuthoritySetting }>('/settings/stock-authority').then((r) => r.data),
  /** Daftar (bukan objek) karena kunci aturan mengandung titik. Hanya kirim aturan yang berubah. */
  saveStockAuthority: (rules: StockAuthorityUpdate[]) =>
    api<{ data: StockAuthoritySetting }>('/settings/stock-authority', { method: 'PUT', body: { rules } }).then((r) => r.data),
};
