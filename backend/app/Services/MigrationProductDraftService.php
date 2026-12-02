<?php

namespace App\Services;

use App\Models\User;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MigrationProductDraftService
{
    public function __construct(
        private MigrationService $migration,
        private ProductService $products,
        private AuditLogger $audit,
    ) {}

    /** @return list<array<string, mixed>> */
    public function list(int $storeId): array
    {
        $migrationId = (int) (DB::table('data_migrations')->where('store_id', $storeId)->value('id') ?? 0);

        return DB::table('data_migration_products')
            ->where('migration_id', $migrationId)
            ->orderBy('id')
            ->get()
            ->map(function (object $product): array {
                $supplierRows = DB::table('data_migration_product_suppliers as draft_suppliers')
                    ->leftJoin('suppliers', 'suppliers.id', '=', 'draft_suppliers.supplier_id')
                    ->leftJoin('data_migration_suppliers as migration_suppliers', 'migration_suppliers.id', '=', 'draft_suppliers.draft_supplier_id')
                    ->where('draft_suppliers.migration_product_id', $product->id)
                    ->orderBy('draft_suppliers.id')
                    ->get([
                        'draft_suppliers.supplier_id',
                        'draft_suppliers.draft_supplier_id',
                        'suppliers.code as supplier_code',
                        'suppliers.name as supplier_name',
                        'migration_suppliers.code as draft_supplier_code',
                        'migration_suppliers.name as draft_supplier_name',
                    ]);

                return [
                    'id' => (int) $product->id,
                    'product_id' => $product->product_id === null ? null : (int) $product->product_id,
                    'sku' => $product->sku,
                    'barcode' => $product->barcode,
                    'name' => $product->name,
                    'category_id' => $product->category_id === null ? null : (int) $product->category_id,
                    'draft_category_id' => $product->draft_category_id === null ? null : (int) $product->draft_category_id,
                    'unit_name' => $product->unit_name,
                    'track_expiry' => (bool) $product->track_expiry,
                    'sell_price' => (string) $product->sell_price,
                    'unit_cost' => (string) $product->unit_cost,
                    'min_stock' => (string) $product->min_stock,
                    'critical_stock' => (string) $product->critical_stock,
                    'restock_quantity' => (string) $product->restock_quantity,
                    'suppliers' => $supplierRows->map(static fn (object $supplier): array => [
                        'supplier_id' => $supplier->supplier_id === null ? null : (int) $supplier->supplier_id,
                        'draft_supplier_id' => $supplier->draft_supplier_id === null ? null : (int) $supplier->draft_supplier_id,
                        'code' => $supplier->supplier_code ?? $supplier->draft_supplier_code,
                        'name' => $supplier->supplier_name ?? $supplier->draft_supplier_name,
                    ])->all(),
                    'stock_lines' => DB::table('data_migration_stock_lines')
                        ->where('draft_product_id', $product->id)
                        ->orderBy('id')
                        ->get(['id', 'qty', 'unit_cost', 'expiry_date'])
                        ->map(static fn (object $line): array => [
                            'id' => (int) $line->id,
                            'qty' => (string) $line->qty,
                            'unit_cost' => $line->unit_cost === null ? null : (string) $line->unit_cost,
                            'expiry_date' => $line->expiry_date,
                        ])->all(),
                ];
            })->all();
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function save(User $actor, int $storeId, array $data, ?int $draftId = null): array
    {
        return DB::transaction(function () use ($actor, $storeId, $data, $draftId): array {
            $migration = $this->lockInProgressMigration($storeId);
            if ($migration->catalog_confirmed_at === null) {
                throw ValidationException::withMessages([
                    'catalog' => ['Konfirmasi tahap Supplier & Kategori sebelum mengisi produk.'],
                ])->status(409);
            }

            $existing = null;
            if ($draftId !== null) {
                $existing = DB::table('data_migration_products')
                    ->where('migration_id', $migration->id)
                    ->where('id', $draftId)
                    ->lockForUpdate()
                    ->first();
                abort_if($existing === null, 404);
            }

            $normalized = $this->validateDraft($storeId, (int) $migration->id, $data, $draftId, $existing);
            $values = $normalized['product'] + ['updated_at' => now()];

            if ($existing === null) {
                $draftId = (int) DB::table('data_migration_products')->insertGetId([
                    'migration_id' => (int) $migration->id,
                    ...$values,
                    'created_at' => now(),
                ]);
            } else {
                DB::table('data_migration_products')->where('id', $draftId)->update($values);
                DB::table('data_migration_product_suppliers')->where('migration_product_id', $draftId)->delete();
                DB::table('data_migration_stock_lines')->where('draft_product_id', $draftId)->delete();
            }

            foreach ($normalized['suppliers'] as $supplier) {
                DB::table('data_migration_product_suppliers')->insert([
                    'migration_product_id' => $draftId,
                    'supplier_id' => $supplier['supplier_id'],
                    'draft_supplier_id' => $supplier['draft_supplier_id'],
                ]);
            }
            foreach ($normalized['stock_lines'] as $line) {
                DB::table('data_migration_stock_lines')->insert([
                    'migration_id' => (int) $migration->id,
                    'product_id' => $existing?->product_id,
                    'draft_product_id' => $draftId,
                    'qty' => $line['qty'],
                    'unit_cost' => $line['unit_cost'],
                    'expiry_date' => $line['expiry_date'],
                    'created_at' => now(),
                ]);
            }

            DB::table('data_migrations')->where('id', $migration->id)->update([
                'stock_confirmed_at' => null,
            ]);
            $this->audit->log(
                'migration.stage_save',
                'data_migration',
                (int) $migration->id,
                before: ['stage' => 'stock', 'state' => $migration->stock_confirmed_at === null ? 'draft' : 'confirmed'],
                after: ['stage' => 'stock', 'state' => 'draft', 'operation' => $existing === null ? 'product_create' : 'product_update', 'draft_product_id' => $draftId],
                actorId: (int) $actor->getKey(),
                storeId: $storeId,
            );

            return collect($this->list($storeId))->firstWhere('id', $draftId);
        });
    }

    /** @param list<array<string, mixed>> $products
     * @return array<string, mixed>
     */
    public function importPreview(int $storeId, array $products): array
    {
        return DB::transaction(function () use ($storeId, $products): array {
            $migration = $this->lockInProgressMigration($storeId);
            $this->assertCatalogConfirmed($migration);
            $prepared = $this->prepareCsvImport($storeId, (int) $migration->id, array_values($products));

            return [
                'valid' => $prepared['errors'] === [],
                'rows' => $prepared['rows'],
                'errors' => array_map(static fn (array $error): array => [
                    'line' => $error['line'],
                    'field' => $error['field'],
                    'message' => $error['message'],
                ], $prepared['errors']),
            ];
        });
    }

    /** @param list<array<string, mixed>> $products
     * @return list<array<string, mixed>>
     */
    public function import(User $actor, int $storeId, array $products): array
    {
        return DB::transaction(function () use ($actor, $storeId, $products): array {
            $migration = $this->lockInProgressMigration($storeId);
            $this->assertCatalogConfirmed($migration);
            $prepared = $this->prepareCsvImport($storeId, (int) $migration->id, array_values($products));

            if ($prepared['errors'] !== []) {
                $messages = [];
                foreach ($prepared['errors'] as $error) {
                    $messages["products.{$error['index']}.{$error['field']}"][] =
                        "Baris {$error['line']}: {$error['message']}";
                }

                throw ValidationException::withMessages($messages);
            }

            $saved = [];
            foreach ($prepared['products'] as $product) {
                $saved[] = $this->save($actor, $storeId, $product);
            }

            return $saved;
        });
    }

    public function delete(User $actor, int $storeId, int $draftId): void
    {
        DB::transaction(function () use ($actor, $storeId, $draftId): void {
            $migration = $this->lockInProgressMigration($storeId);
            $draft = DB::table('data_migration_products')
                ->where('migration_id', $migration->id)
                ->where('id', $draftId)
                ->lockForUpdate()
                ->first();
            abort_if($draft === null, 404);
            if ($draft->product_id !== null) {
                DB::table('product_suppliers')->where('product_id', $draft->product_id)->delete();
                DB::table('products')
                    ->where('store_id', $storeId)
                    ->where('id', $draft->product_id)
                    ->update(['status' => 'inactive', 'category_id' => null]);
            }

            DB::table('data_migration_products')->where('id', $draftId)->delete();
            DB::table('data_migrations')->where('id', $migration->id)->update([
                'stock_confirmed_at' => null,
            ]);
            $this->audit->log(
                'migration.stage_save',
                'data_migration',
                (int) $migration->id,
                before: ['stage' => 'stock', 'state' => $migration->stock_confirmed_at === null ? 'draft' : 'confirmed'],
                after: [
                    'stage' => 'stock',
                    'state' => 'draft',
                    'operation' => 'product_delete',
                    'draft_product_id' => $draftId,
                    'retained_inactive_product_id' => $draft->product_id === null ? null : (int) $draft->product_id,
                ],
                actorId: (int) $actor->getKey(),
                storeId: $storeId,
            );
        });
    }

    /** @return list<int> */
    public function postDrafts(User $actor, int $storeId, int $migrationId): array
    {
        $drafts = DB::table('data_migration_products')
            ->where('migration_id', $migrationId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $productIds = [];

        foreach ($drafts as $draft) {
            $categoryId = $draft->category_id === null ? null : (int) $draft->category_id;
            if ($draft->draft_category_id !== null) {
                $categoryId = DB::table('data_migration_categories')
                    ->where('migration_id', $migrationId)
                    ->where('id', $draft->draft_category_id)
                    ->value('category_id');
                if ($categoryId === null) {
                    throw ValidationException::withMessages([
                        'category_id' => ['Kategori draft belum tersedia untuk disimpan.'],
                    ])->status(409);
                }
                $categoryId = (int) $categoryId;
            }
            if ($categoryId !== null && ! DB::table('categories')
                ->where('store_id', $storeId)
                ->where('id', $categoryId)
                ->where('is_active', true)
                ->exists()) {
                throw ValidationException::withMessages([
                    'category_id' => ['Kategori produk tidak aktif atau tidak lagi tersedia.'],
                ])->status(409);
            }

            $supplierIds = [];
            $supplierDrafts = DB::table('data_migration_product_suppliers')
                ->where('migration_product_id', $draft->id)
                ->orderBy('id')
                ->get();
            foreach ($supplierDrafts as $supplier) {
                $supplierId = $supplier->supplier_id;
                if ($supplier->draft_supplier_id !== null) {
                    $supplierId = DB::table('data_migration_suppliers')
                        ->where('migration_id', $migrationId)
                        ->where('id', $supplier->draft_supplier_id)
                        ->value('supplier_id');
                }
                if ($supplierId === null) {
                    throw ValidationException::withMessages([
                        'supplier_ids' => ['Supplier draft belum tersedia untuk disimpan.'],
                    ])->status(409);
                }
                $supplierIds[] = (int) $supplierId;
            }

            $data = [
                'sku' => $draft->sku,
                'barcode' => $draft->barcode,
                'name' => $draft->name,
                'category_id' => $categoryId,
                'unit_name' => $draft->unit_name,
                'track_expiry' => (bool) $draft->track_expiry,
                'sell_price' => (string) $draft->sell_price,
                'unit_cost' => (string) $draft->unit_cost,
                'min_stock' => (string) $draft->min_stock,
                'critical_stock' => (string) $draft->critical_stock,
                'restock_quantity' => (string) $draft->restock_quantity,
                'supplier_ids' => $supplierIds,
            ];
            $product = $draft->product_id === null
                ? $this->products->createForMigration($actor, $storeId, $migrationId, $data)
                : $this->products->updateForMigration($actor, $storeId, $migrationId, (int) $draft->product_id, $data);
            $productId = (int) $product['id'];
            DB::table('data_migration_products')->where('id', $draft->id)->update([
                'product_id' => $productId,
                'sku' => $product['sku'],
                'barcode' => $product['barcode'],
            ]);
            DB::table('data_migration_stock_lines')
                ->where('migration_id', $migrationId)
                ->where('draft_product_id', $draft->id)
                ->update(['product_id' => $productId]);
            $productIds[] = $productId;
        }

        return array_values(array_unique($productIds));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{product: array<string, mixed>, suppliers: list<array{supplier_id: ?int, draft_supplier_id: ?int}>, stock_lines: list<array{qty: string, unit_cost: ?string, expiry_date: ?string}>}
     */
    private function validateDraft(int $storeId, int $migrationId, array $data, ?int $draftId, ?object $existing): array
    {
        $sku = trim((string) ($data['sku'] ?? ''));
        $barcode = trim((string) ($data['barcode'] ?? ''));
        if ($existing?->product_id !== null && ($sku !== (string) $existing->sku || $barcode !== (string) $existing->barcode)) {
            throw ValidationException::withMessages([
                'sku' => ['SKU dan barcode produk yang pernah diposting tidak dapat diubah.'],
            ]);
        }
        $this->assertProductCodeAvailable(
            $storeId,
            $migrationId,
            $sku,
            $barcode,
            $draftId,
            $existing?->product_id === null ? null : (int) $existing->product_id,
        );

        $categoryId = isset($data['category_id']) && $data['category_id'] !== '' ? (int) $data['category_id'] : null;
        $draftCategoryId = isset($data['draft_category_id']) && $data['draft_category_id'] !== '' ? (int) $data['draft_category_id'] : null;
        if ($categoryId !== null && $draftCategoryId !== null) {
            throw ValidationException::withMessages(['category_id' => ['Pilih satu kategori saja.']]);
        }
        if ($categoryId !== null && ! DB::table('categories')->where('store_id', $storeId)->where('id', $categoryId)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['category_id' => ['Kategori tidak ditemukan atau tidak aktif.']]);
        }
        if ($draftCategoryId !== null && ! DB::table('data_migration_categories')->where('migration_id', $migrationId)->where('id', $draftCategoryId)->exists()) {
            throw ValidationException::withMessages(['draft_category_id' => ['Kategori draft tidak ditemukan.']]);
        }

        $supplierIds = array_values(array_unique(array_map('intval', $data['supplier_ids'] ?? [])));
        $draftSupplierIds = array_values(array_unique(array_map('intval', $data['draft_supplier_ids'] ?? [])));
        $existingSuppliers = DB::table('suppliers')
            ->where('store_id', $storeId)
            ->where('is_active', true)
            ->whereIn('id', $supplierIds)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        if (count($existingSuppliers) !== count($supplierIds)) {
            throw ValidationException::withMessages(['supplier_ids' => ['Supplier tidak ditemukan atau tidak aktif.']]);
        }
        $existingDraftSuppliers = DB::table('data_migration_suppliers')
            ->where('migration_id', $migrationId)
            ->whereIn('id', $draftSupplierIds)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        if (count($existingDraftSuppliers) !== count($draftSupplierIds)) {
            throw ValidationException::withMessages(['draft_supplier_ids' => ['Supplier draft tidak ditemukan.']]);
        }

        $trackExpiry = (bool) ($data['track_expiry'] ?? false);
        $stockLines = [];
        $seenExpiry = [];
        foreach (array_values($data['stock_lines'] ?? []) as $index => $line) {
            $expiryDate = $line['expiry_date'] ?? null;
            $expiryDate = $expiryDate === '' ? null : $expiryDate;
            if ($trackExpiry && $expiryDate === null) {
                throw ValidationException::withMessages([
                    "stock_lines.{$index}.expiry_date" => ['Tanggal kedaluwarsa wajib untuk produk ini.'],
                ]);
            }
            if (! $trackExpiry && $expiryDate !== null) {
                throw ValidationException::withMessages([
                    "stock_lines.{$index}.expiry_date" => ['Tanggal kedaluwarsa hanya untuk produk yang melacak kedaluwarsa.'],
                ]);
            }
            if ($expiryDate !== null && $expiryDate < now('Asia/Jakarta')->toDateString()) {
                throw ValidationException::withMessages([
                    "stock_lines.{$index}.expiry_date" => ['Tanggal kedaluwarsa harus hari ini atau setelahnya.'],
                ]);
            }
            $key = $expiryDate ?? '<none>';
            if (isset($seenExpiry[$key])) {
                throw ValidationException::withMessages([
                    "stock_lines.{$index}.expiry_date" => ['Tanggal kedaluwarsa duplikat untuk produk ini.'],
                ]);
            }
            $seenExpiry[$key] = true;
            $unitCost = $line['unit_cost'] ?? null;
            $stockLines[] = [
                'qty' => Decimal::qtyString(Decimal::qty((string) $line['qty'])),
                'unit_cost' => $unitCost === null || $unitCost === ''
                    ? null
                    : Decimal::fromUnits(Decimal::toUnits((string) $unitCost, 4), 4),
                'expiry_date' => $expiryDate,
            ];
        }

        $suppliers = [];
        foreach ($supplierIds as $supplierId) {
            $suppliers[] = ['supplier_id' => $supplierId, 'draft_supplier_id' => null];
        }
        foreach ($draftSupplierIds as $supplierId) {
            $suppliers[] = ['supplier_id' => null, 'draft_supplier_id' => $supplierId];
        }

        return [
            'product' => [
                'sku' => $sku === '' ? null : $sku,
                'barcode' => $barcode === '' ? null : $barcode,
                'name' => trim((string) $data['name']),
                'category_id' => $categoryId,
                'draft_category_id' => $draftCategoryId,
                'unit_name' => trim((string) $data['unit_name']),
                'track_expiry' => $trackExpiry ? 1 : 0,
                'sell_price' => Decimal::moneyString(Decimal::money((string) $data['sell_price'])),
                'unit_cost' => Decimal::fromUnits(Decimal::toUnits((string) ($data['unit_cost'] ?? '0'), 4), 4),
                'min_stock' => Decimal::qtyString(Decimal::qty((string) ($data['min_stock'] ?? '0'))),
                'critical_stock' => Decimal::qtyString(Decimal::qty((string) ($data['critical_stock'] ?? '0'))),
                'restock_quantity' => Decimal::qtyString(Decimal::qty((string) ($data['restock_quantity'] ?? '0'))),
            ],
            'suppliers' => $suppliers,
            'stock_lines' => $stockLines,
        ];
    }

    private function assertProductCodeAvailable(
        int $storeId,
        int $migrationId,
        string $sku,
        string $barcode,
        ?int $ignoreDraftId,
        ?int $ignoreProductId,
    ): void {
        if ($sku !== '') {
            $inProducts = DB::table('products')
                ->where('store_id', $storeId)
                ->where('sku', $sku)
                ->when($ignoreProductId !== null, fn ($query) => $query->where('id', '<>', $ignoreProductId))
                ->exists();
            $inDrafts = DB::table('data_migration_products')
                ->where('migration_id', $migrationId)
                ->where('sku', $sku)
                ->when($ignoreDraftId !== null, fn ($query) => $query->where('id', '<>', $ignoreDraftId))
                ->exists();
            if ($inProducts || $inDrafts) {
                throw ValidationException::withMessages(['sku' => ['SKU sudah digunakan produk lain.']]);
            }
        }
        if ($barcode !== '') {
            $inProducts = DB::table('products')
                ->where('barcode', $barcode)
                ->when($ignoreProductId !== null, fn ($query) => $query->where('id', '<>', $ignoreProductId))
                ->exists();
            $inDrafts = DB::table('data_migration_products')
                ->where('migration_id', $migrationId)
                ->where('barcode', $barcode)
                ->when($ignoreDraftId !== null, fn ($query) => $query->where('id', '<>', $ignoreDraftId))
                ->exists();
            if ($inProducts || $inDrafts) {
                throw ValidationException::withMessages(['barcode' => ['Barcode sudah digunakan produk lain.']]);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $products
     * @return array{products: list<array<string, mixed>>, rows: list<array<string, mixed>>, errors: list<array{index: int, line: int, field: string, message: string}>}
     */
    private function prepareCsvImport(int $storeId, int $migrationId, array $products): array
    {
        $preparedProducts = [];
        $rows = [];
        $errors = [];
        $seenSkus = [];
        $seenBarcodes = [];

        foreach ($products as $index => $product) {
            $line = (int) $product['line'];
            $rowErrors = [];
            foreach (['sku', 'barcode'] as $field) {
                $value = strtolower(trim((string) ($product[$field] ?? '')));
                if ($value === '') {
                    continue;
                }
                $seen = $field === 'sku' ? $seenSkus : $seenBarcodes;
                if (isset($seen[$value])) {
                    $rowErrors[] = [
                        'index' => $index,
                        'line' => $line,
                        'field' => $field,
                        'message' => ucfirst($field).' duplikat dalam berkas.',
                    ];
                } else {
                    if ($field === 'sku') {
                        $seenSkus[$value] = true;
                    } else {
                        $seenBarcodes[$value] = true;
                    }
                }
            }

            try {
                $data = $this->resolveCsvReferences($storeId, $migrationId, $product);
                $this->validateDraft($storeId, $migrationId, $data, null, null);
                $preparedProducts[] = $data;
            } catch (ValidationException $exception) {
                foreach ($exception->errors() as $field => $messages) {
                    $stockLineIndex = null;
                    if (preg_match('/^stock_lines\.(\d+)\.(.+)$/', $field, $matches)) {
                        $stockLineIndex = (int) $matches[1];
                        $field = $matches[2];
                    }
                    $errorLine = $stockLineIndex === null
                        ? $line
                        : (int) ($product['stock_lines'][$stockLineIndex]['line'] ?? $line);
                    foreach ($messages as $message) {
                        $rowErrors[] = [
                            'index' => $index,
                            'line' => $errorLine,
                            'field' => $field,
                            'message' => $message,
                        ];
                    }
                }
            }

            foreach ($rowErrors as $error) {
                $errors[] = $error;
            }
            $rows[] = [
                'line' => $line,
                'sku' => ($product['sku'] ?? '') !== '' ? $product['sku'] : null,
                'name' => (string) $product['name'],
                'stock_line_count' => \count($product['stock_lines'] ?? []),
                'errors' => array_map(static fn (array $error): array => [
                    'line' => $error['line'],
                    'field' => $error['field'],
                    'message' => $error['message'],
                ], $rowErrors),
            ];
        }

        return ['products' => $preparedProducts, 'rows' => $rows, 'errors' => $errors];
    }

    /** @param array<string, mixed> $product
     * @return array<string, mixed>
     */
    private function resolveCsvReferences(int $storeId, int $migrationId, array $product): array
    {
        $categoryId = null;
        $draftCategoryId = null;
        $categoryName = trim((string) ($product['category_name'] ?? ''));
        if ($categoryName !== '') {
            $categories = DB::table('categories')
                ->where('store_id', $storeId)
                ->where('is_active', true)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($categoryName)])
                ->get(['id']);
            $draftCategories = DB::table('data_migration_categories')
                ->where('migration_id', $migrationId)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($categoryName)])
                ->get(['id']);
            if ($categories->count() + $draftCategories->count() !== 1) {
                throw ValidationException::withMessages([
                    'category_name' => [$categories->isEmpty() && $draftCategories->isEmpty()
                        ? 'Kategori tidak ditemukan atau tidak aktif.'
                        : 'Nama kategori cocok dengan lebih dari satu kategori.'],
                ]);
            }
            $categoryId = $categories->first()?->id === null ? null : (int) $categories->first()->id;
            $draftCategoryId = $draftCategories->first()?->id === null ? null : (int) $draftCategories->first()->id;
        }

        $supplierIds = [];
        $draftSupplierIds = [];
        foreach ($product['supplier_codes'] ?? [] as $supplierCode) {
            $code = trim((string) $supplierCode);
            $suppliers = DB::table('suppliers')
                ->where('store_id', $storeId)
                ->where('is_active', true)
                ->whereRaw('LOWER(code) = ?', [mb_strtolower($code)])
                ->get(['id']);
            $draftSuppliers = DB::table('data_migration_suppliers')
                ->where('migration_id', $migrationId)
                ->whereRaw('LOWER(code) = ?', [mb_strtolower($code)])
                ->get(['id']);
            if ($suppliers->count() + $draftSuppliers->count() !== 1) {
                throw ValidationException::withMessages([
                    'supplier_codes' => [$suppliers->isEmpty() && $draftSuppliers->isEmpty()
                        ? "Supplier dengan kode {$code} tidak ditemukan atau tidak aktif."
                        : "Kode supplier {$code} cocok dengan lebih dari satu supplier."],
                ]);
            }
            if ($suppliers->isNotEmpty()) {
                $supplierIds[] = (int) $suppliers->first()->id;
            } else {
                $draftSupplierIds[] = (int) $draftSuppliers->first()->id;
            }
        }

        return [
            'sku' => $product['sku'] ?? null,
            'barcode' => $product['barcode'] ?? null,
            'name' => $product['name'],
            'supplier_ids' => $supplierIds,
            'draft_supplier_ids' => $draftSupplierIds,
            'category_id' => $categoryId,
            'draft_category_id' => $draftCategoryId,
            'unit_name' => $product['unit_name'],
            'track_expiry' => $product['track_expiry'],
            'sell_price' => $product['sell_price'],
            'unit_cost' => $product['unit_cost'] ?? '0',
            'min_stock' => $product['min_stock'] ?? '0',
            'critical_stock' => $product['critical_stock'] ?? '0',
            'restock_quantity' => $product['restock_quantity'] ?? '0',
            'stock_lines' => array_map(static fn (array $line): array => [
                'qty' => $line['qty'],
                'unit_cost' => $line['unit_cost'] ?? null,
                'expiry_date' => $line['expiry_date'] ?? null,
            ], $product['stock_lines']),
        ];
    }

    private function assertCatalogConfirmed(object $migration): void
    {
        if ($migration->catalog_confirmed_at === null) {
            throw ValidationException::withMessages([
                'catalog' => ['Konfirmasi tahap Supplier & Kategori sebelum mengimpor produk.'],
            ])->status(409);
        }
    }

    private function lockInProgressMigration(int $storeId): object
    {
        $migration = DB::table('data_migrations')->where('store_id', $storeId)->lockForUpdate()->first();
        $this->migration->assertInProgress($storeId);
        abort_if($migration === null, 404);

        return $migration;
    }
}
