<?php

namespace App\Services;

use App\Models\User;
use App\Support\Decimal;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class MigrationStockService
{
    public function __construct(
        private MigrationService $migration,
        private InventoryService $inventory,
        private AuditLogger $audit,
    ) {}

    /** @param array<string, mixed> $filters */
    public function list(int $storeId, array $filters, int $perPage): LengthAwarePaginator
    {
        $migrationId = DB::table('data_migrations')->where('store_id', $storeId)->value('id') ?? 0;
        $query = $this->lineQuery((int) $migrationId);

        if (! empty($filters['q'])) {
            $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string) $filters['q']);
            $query->where(function ($builder) use ($term): void {
                $builder->where('products.name', 'like', "%{$term}%")
                    ->orWhere('draft_products.name', 'like', "%{$term}%")
                    ->orWhere('products.sku', 'like', "%{$term}%")
                    ->orWhere('draft_products.sku', 'like', "%{$term}%")
                    ->orWhere('products.barcode', 'like', "{$term}%")
                    ->orWhere('draft_products.barcode', 'like', "{$term}%");
            });
        }

        return $query->orderBy('lines.id')->paginate($perPage)->through(
            fn (object $line): array => $this->presentLine($line),
        );
    }

    /** @return array<string, int|string> */
    public function summary(int $storeId): array
    {
        $migrationId = (int) (DB::table('data_migrations')->where('store_id', $storeId)->value('id') ?? 0);
        $lines = DB::table('data_migration_stock_lines')->where('migration_id', $migrationId);

        $lineCount = (int) (clone $lines)->count();
        $productKeys = DB::table('data_migration_stock_lines')
            ->where('migration_id', $migrationId)
            ->get(['product_id', 'draft_product_id'])
            ->map(static fn (object $line): string => $line->draft_product_id === null
                ? 'product:'.$line->product_id
                : 'draft:'.$line->draft_product_id)
            ->unique();
        $productCount = $productKeys->count();
        $inventoryValue = DB::table('data_migration_stock_lines as lines')
            ->leftJoin('products', 'products.id', '=', 'lines.product_id')
            ->leftJoin('data_migration_products as draft_products', 'draft_products.id', '=', 'lines.draft_product_id')
            ->where('lines.migration_id', $migrationId)
            ->selectRaw('COALESCE(SUM(ROUND(lines.qty * COALESCE(lines.unit_cost, products.unit_cost, draft_products.unit_cost), 2)), 0) as inventory_value')
            ->value('inventory_value');

        $activeProductsWithoutLines = DB::table('products')
            ->where('products.store_id', $storeId)
            ->where('products.status', 'active')
            ->whereNotExists(function ($query) use ($migrationId): void {
                $query->selectRaw('1')
                    ->from('data_migration_stock_lines as lines')
                    ->whereColumn('lines.product_id', 'products.id')
                    ->where('lines.migration_id', $migrationId);
            })
            ->count();

        return [
            'line_count' => $lineCount,
            'product_count' => $productCount,
            'inventory_value' => $this->normalizeMoney((string) ($inventoryValue ?? '0')),
            'active_products_without_lines' => (int) $activeProductsWithoutLines,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public function create(User $actor, int $storeId, array $items): array
    {
        return DB::transaction(function () use ($actor, $storeId, $items): array {
            $migration = $this->lockInProgressMigration($storeId);
            $items = array_values($items);
            $validation = $this->validateItems($storeId, (int) $migration->id, $items, 'items');

            if ($validation['errors'] !== []) {
                throw ValidationException::withMessages($validation['errors']);
            }

            $ids = $this->insertLines((int) $migration->id, $validation['items']);
            $this->resetConfirmation($actor, $migration, 'create', ['line_ids' => $ids]);

            return $this->linesByIds((int) $migration->id, $ids);
        });
    }

    /** @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    public function update(User $actor, int $storeId, int $lineId, array $changes): array
    {
        return DB::transaction(function () use ($actor, $storeId, $lineId, $changes): array {
            $migration = $this->lockInProgressMigration($storeId);
            $line = DB::table('data_migration_stock_lines')
                ->where('migration_id', $migration->id)
                ->where('id', $lineId)
                ->lockForUpdate()
                ->first();

            abort_if($line === null, 404);
            if ($changes === []) {
                throw ValidationException::withMessages([
                    'line' => ['Pilih minimal satu nilai untuk diubah.'],
                ]);
            }

            $item = [
                'product_id' => $line->product_id === null ? null : (int) $line->product_id,
                'draft_product_id' => $line->draft_product_id === null ? null : (int) $line->draft_product_id,
                'qty' => $changes['qty'] ?? (string) $line->qty,
                'unit_cost' => array_key_exists('unit_cost', $changes)
                    ? $changes['unit_cost']
                    : ($line->unit_cost === null ? null : (string) $line->unit_cost),
                'expiry_date' => array_key_exists('expiry_date', $changes)
                    ? $changes['expiry_date']
                    : $line->expiry_date,
                '_index' => 0,
            ];
            $validation = $this->validateItems(
                $storeId,
                (int) $migration->id,
                [$item],
                'items',
                [(int) $line->id],
            );

            if ($validation['errors'] !== []) {
                $errors = [];
                foreach ($validation['errors'] as $key => $messages) {
                    $errors[preg_replace('/^items\\.0\\./', '', $key)] = $messages;
                }

                throw ValidationException::withMessages($errors);
            }

            $normalized = $validation['items'][0];
            DB::table('data_migration_stock_lines')->where('id', $line->id)->update([
                'qty' => $normalized['qty'],
                'unit_cost' => $normalized['unit_cost'],
                'expiry_date' => $normalized['expiry_date'],
            ]);
            $this->resetConfirmation($actor, $migration, 'update', ['line_id' => (int) $line->id]);

            return $this->linesByIds((int) $migration->id, [(int) $line->id])[0];
        });
    }

    public function delete(User $actor, int $storeId, int $lineId): void
    {
        $this->deleteMany($actor, $storeId, [$lineId]);
    }

    /** @param list<int> $lineIds */
    public function deleteMany(User $actor, int $storeId, array $lineIds): void
    {
        DB::transaction(function () use ($actor, $storeId, $lineIds): void {
            $migration = $this->lockInProgressMigration($storeId);
            $ids = array_values(array_unique(array_map('intval', $lineIds)));
            $found = DB::table('data_migration_stock_lines')
                ->where('migration_id', $migration->id)
                ->whereIn('id', $ids)
                ->lockForUpdate()
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            abort_if(count($found) !== count($ids), 404);
            DB::table('data_migration_stock_lines')->whereIn('id', $ids)->delete();
            $this->resetConfirmation($actor, $migration, 'delete', ['line_ids' => $ids]);
        });
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public function importPreview(int $storeId, array $rows): array
    {
        return DB::transaction(function () use ($storeId, $rows): array {
            $migration = $this->lockInProgressMigration($storeId);
            $prepared = $this->prepareImportRows($storeId, (int) $migration->id, array_values($rows));

            return $this->presentImportPreview($rows, $prepared);
        });
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public function import(User $actor, int $storeId, array $rows): array
    {
        return DB::transaction(function () use ($actor, $storeId, $rows): array {
            $migration = $this->lockInProgressMigration($storeId);
            $prepared = $this->prepareImportRows($storeId, (int) $migration->id, array_values($rows));

            if ($prepared['errors'] !== []) {
                throw ValidationException::withMessages($prepared['errors']);
            }

            $ids = $this->insertLines((int) $migration->id, $prepared['items']);
            $this->resetConfirmation($actor, $migration, 'import', [
                'line_ids' => $ids,
                'source_lines' => count($rows),
            ]);

            return $this->linesByIds((int) $migration->id, $ids);
        });
    }

    /** @return array<string, mixed> */
    public function confirm(User $actor, int $storeId, bool $empty): array
    {
        return DB::transaction(function () use ($actor, $storeId, $empty): array {
            $migration = $this->lockInProgressMigration($storeId);
            $lineCount = DB::table('data_migration_stock_lines')
                ->where('migration_id', $migration->id)
                ->count();

            if ($lineCount === 0 && ! $empty) {
                throw ValidationException::withMessages([
                    'empty' => ['Isi minimal satu baris atau nyatakan tidak ada stok awal.'],
                ]);
            }
            if ($lineCount > 0 && $empty) {
                throw ValidationException::withMessages([
                    'empty' => ['Pernyataan tidak ada stok awal hanya dapat dipakai bila tabel kosong.'],
                ]);
            }

            if ($migration->stock_confirmed_at === null) {
                DB::table('data_migrations')->where('id', $migration->id)->update([
                    'stock_confirmed_at' => now(),
                ]);
                $this->audit->log(
                    'migration.stage_confirm',
                    'data_migration',
                    (int) $migration->id,
                    after: [
                        'stage' => 'stock',
                        'state' => 'confirmed',
                        'empty' => $lineCount === 0,
                        'line_count' => (int) $lineCount,
                    ],
                    actorId: (int) $actor->getKey(),
                    storeId: $storeId,
                );
            }

            return [
                'state' => 'confirmed',
                'confirmed_at' => now()->toISOString(),
                'summary' => $this->summary($storeId),
            ];
        });
    }

    /** @return array{documents: list<array<string, mixed>>, document_numbers: list<string>, line_count: int, inventory_value: string} */
    public function postStock(User $actor, int $storeId, int $migrationId): array
    {
        $migration = DB::table('data_migrations')
            ->where('id', $migrationId)
            ->where('store_id', $storeId)
            ->lockForUpdate()
            ->first();
        $this->migration->assertInProgress($storeId);

        if ($migration === null) {
            throw ValidationException::withMessages([
                'status' => ['Catatan migrasi toko tidak ditemukan.'],
            ])->status(409);
        }
        if ($migration->stock_confirmed_at === null) {
            throw ValidationException::withMessages([
                'status' => ['Tahap stok awal belum dikonfirmasi.'],
            ])->status(409);
        }

        $lines = DB::table('data_migration_stock_lines')
            ->where('migration_id', $migrationId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $items = $lines->map(fn (object $line, int $index): array => [
            'product_id' => $line->product_id === null ? null : (int) $line->product_id,
            'draft_product_id' => $line->draft_product_id === null ? null : (int) $line->draft_product_id,
            'qty' => (string) $line->qty,
            'unit_cost' => $line->unit_cost === null ? null : (string) $line->unit_cost,
            'expiry_date' => $line->expiry_date,
            '_index' => $index,
        ])->all();

        if ($items !== []) {
            $validation = $this->validateItems(
                $storeId,
                $migrationId,
                $items,
                'items',
                $lines->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            );
            if ($validation['errors'] !== []) {
                throw ValidationException::withMessages($validation['errors']);
            }
        }

        $summary = $this->summary($storeId);
        $documents = [];
        foreach (array_chunk($items, 200) as $chunk) {
            $postingItems = array_map(static function (array $item): array {
                if ($item['product_id'] === null) {
                    throw new LogicException('A migration product must be materialized before its opening stock is posted.');
                }
                $posting = [
                    'product_id' => $item['product_id'],
                    'qty' => $item['qty'],
                ];
                if ($item['unit_cost'] !== null) {
                    $posting['unit_cost'] = $item['unit_cost'];
                }
                if ($item['expiry_date'] !== null) {
                    $posting['expiry_date'] = $item['expiry_date'];
                }

                return $posting;
            }, $chunk);
            $documents[] = $this->inventory->openingBalance(
                $actor,
                $storeId,
                $postingItems,
                migrationId: $migrationId,
            );
        }

        return [
            'documents' => $documents,
            'document_numbers' => array_column($documents, 'document_no'),
            'line_count' => count($items),
            'inventory_value' => $summary['inventory_value'],
        ];
    }

    private function lineQuery(int $migrationId): Builder
    {
        return DB::table('data_migration_stock_lines as lines')
            ->leftJoin('products', 'products.id', '=', 'lines.product_id')
            ->leftJoin('data_migration_products as draft_products', 'draft_products.id', '=', 'lines.draft_product_id')
            ->where('lines.migration_id', $migrationId)
            ->select([
                'lines.id',
                'lines.product_id',
                'lines.draft_product_id',
                'lines.qty',
                'lines.unit_cost',
                'lines.expiry_date',
                'lines.created_at',
            ])
            ->selectRaw('COALESCE(draft_products.sku, products.sku) as sku')
            ->selectRaw('COALESCE(draft_products.barcode, products.barcode) as barcode')
            ->selectRaw('COALESCE(draft_products.name, products.name) as name')
            ->selectRaw('COALESCE(draft_products.unit_name, products.unit_name) as unit_name')
            ->selectRaw('COALESCE(draft_products.track_expiry, products.track_expiry, 0) as track_expiry')
            ->selectRaw('COALESCE(products.status, \'active\') as product_status')
            ->selectRaw('COALESCE(products.unit_cost, draft_products.unit_cost) as product_unit_cost')
            ->selectRaw('CAST(ROUND(lines.qty * COALESCE(lines.unit_cost, products.unit_cost, draft_products.unit_cost), 2) AS CHAR) as line_total');
    }

    /** @return array<string, mixed> */
    private function presentLine(object $line): array
    {
        return [
            'id' => (int) $line->id,
            'product_id' => $line->product_id === null ? null : (int) $line->product_id,
            'draft_product_id' => $line->draft_product_id === null ? null : (int) $line->draft_product_id,
            'qty' => (string) $line->qty,
            'unit_cost' => $line->unit_cost === null ? null : (string) $line->unit_cost,
            'expiry_date' => $line->expiry_date,
            'line_total' => $this->normalizeMoney((string) $line->line_total),
            'created_at' => $line->created_at,
            'product' => [
                'id' => $line->product_id === null ? -((int) $line->draft_product_id) : (int) $line->product_id,
                'sku' => $line->sku,
                'barcode' => $line->barcode,
                'name' => $line->name,
                'unit_name' => $line->unit_name,
                'track_expiry' => (bool) $line->track_expiry,
                'status' => $line->product_status,
                'unit_cost' => (string) $line->product_unit_cost,
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  list<int>  $ignoreLineIds
     * @return array{items: list<array<string, mixed>>, errors: array<string, list<string>>}
     */
    private function validateItems(
        int $storeId,
        int $migrationId,
        array $items,
        string $prefix,
        array $ignoreLineIds = [],
    ): array {
        $productIds = array_values(array_unique(array_filter(array_map(
            static fn (array $item): ?int => isset($item['product_id']) ? (int) $item['product_id'] : null,
            $items,
        ))));
        sort($productIds);
        $products = DB::table('products')
            ->where('store_id', $storeId)
            ->whereIn('id', $productIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'sku', 'barcode', 'name', 'unit_name', 'track_expiry', 'status', 'unit_cost'])
            ->keyBy('id');
        $draftProductIds = array_values(array_unique(array_filter(array_map(
            static fn (array $item): ?int => isset($item['draft_product_id']) ? (int) $item['draft_product_id'] : null,
            $items,
        ))));
        sort($draftProductIds);
        $draftProducts = DB::table('data_migration_products')
            ->where('migration_id', $migrationId)
            ->whereIn('id', $draftProductIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'product_id', 'sku', 'barcode', 'name', 'unit_name', 'track_expiry', 'unit_cost'])
            ->keyBy('id');
        $operationalProductIds = DB::table('inventory_movements')
            ->where('store_id', $storeId)
            ->whereIn('product_id', $productIds)
            ->where('movement_type', '<>', 'opening_balance')
            ->distinct()
            ->pluck('product_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $operationalProductIds = array_fill_keys($operationalProductIds, true);

        $existing = DB::table('data_migration_stock_lines')
            ->where('migration_id', $migrationId)
            ->when($ignoreLineIds !== [], fn ($query) => $query->whereNotIn('id', $ignoreLineIds))
            ->get(['id', 'product_id', 'draft_product_id', 'expiry_date']);
        $seen = [];
        foreach ($existing as $line) {
            $productKey = $line->draft_product_id === null
                ? 'product:'.$line->product_id
                : 'draft:'.$line->draft_product_id;
            $seen[$this->uniqueKey($productKey, $line->expiry_date)] = true;
        }

        $errors = [];
        $normalized = [];
        $today = now('Asia/Jakarta')->toDateString();

        foreach ($items as $index => $item) {
            $rowIndex = (int) ($item['_index'] ?? $index);
            $lineNumber = isset($item['line']) ? (int) $item['line'] : null;
            $productId = isset($item['product_id']) ? (int) $item['product_id'] : null;
            $draftProductId = isset($item['draft_product_id']) ? (int) $item['draft_product_id'] : null;
            $product = $productId === null ? null : $products->get($productId);
            $draftProduct = $draftProductId === null ? null : $draftProducts->get($draftProductId);
            if (($productId === null && $draftProductId === null) || ($productId !== null && $product === null) || ($draftProductId !== null && $draftProduct === null)) {
                $this->addError($errors, "{$prefix}.{$rowIndex}.product_id", 'Produk tidak ditemukan.', $lineNumber);

                continue;
            }
            if ($draftProduct !== null && $productId !== null && (int) $draftProduct->product_id !== $productId) {
                $this->addError($errors, "{$prefix}.{$rowIndex}.product_id", 'Referensi produk draft tidak sesuai.', $lineNumber);

                continue;
            }
            if ($draftProduct === null && $product->status !== 'active') {
                $this->addError($errors, "{$prefix}.{$rowIndex}.product_id", "Produk {$product->name} tidak aktif.", $lineNumber);
            }
            if ($productId !== null && isset($operationalProductIds[$productId])) {
                $this->addError(
                    $errors,
                    "{$prefix}.{$rowIndex}.product_id",
                    "Produk {$product->name} sudah memiliki pergerakan stok operasional.",
                    $lineNumber,
                );
            }
            $productName = $draftProduct?->name ?? $product?->name ?? 'produk';
            $trackExpiry = (bool) ($draftProduct?->track_expiry ?? $product?->track_expiry ?? false);

            $expiryDate = $item['expiry_date'] ?? null;
            $expiryDate = $expiryDate === '' ? null : $expiryDate;
            if ($trackExpiry && $expiryDate === null) {
                $this->addError($errors, "{$prefix}.{$rowIndex}.expiry_date", "Tanggal kedaluwarsa wajib untuk {$productName}.", $lineNumber);
            } elseif (! $trackExpiry && $expiryDate !== null) {
                $this->addError($errors, "{$prefix}.{$rowIndex}.expiry_date", "Produk {$productName} tidak melacak tanggal kedaluwarsa.", $lineNumber);
            }
            if ($expiryDate !== null && $expiryDate < $today) {
                $this->addError(
                    $errors,
                    "{$prefix}.{$rowIndex}.expiry_date",
                    'Barang sudah kedaluwarsa; tanggal harus hari ini atau setelahnya.',
                    $lineNumber,
                );
            }

            $productKey = $draftProductId === null ? 'product:'.$productId : 'draft:'.$draftProductId;
            $key = $this->uniqueKey($productKey, $expiryDate);
            if (isset($seen[$key])) {
                $this->addError($errors, "{$prefix}.{$rowIndex}.expiry_date", 'Produk dan tanggal kedaluwarsa sudah tercatat.', $lineNumber);
            }
            $seen[$key] = true;

            $unitCost = $item['unit_cost'] ?? null;
            if ($unitCost !== null && $unitCost !== '') {
                $unitCost = Decimal::fromUnits(Decimal::toUnits((string) $unitCost, 4), 4);
            } else {
                $unitCost = null;
            }

            $normalized[] = [
                'product_id' => $productId,
                'draft_product_id' => $draftProductId,
                'qty' => Decimal::qtyString(Decimal::qty((string) $item['qty'])),
                'unit_cost' => $unitCost,
                'expiry_date' => $expiryDate,
                '_index' => $rowIndex,
                'line' => $lineNumber,
                '_fallback_unit_cost' => (string) ($draftProduct?->unit_cost ?? $product?->unit_cost ?? '0'),
            ];
        }

        return ['items' => $normalized, 'errors' => $errors];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{items: list<array<string, mixed>>, errors: array<string, list<string>>, products: array<int, object>}
     */
    private function prepareImportRows(int $storeId, int $migrationId, array $rows): array
    {
        $skus = [];
        $barcodes = [];
        foreach ($rows as $row) {
            if (isset($row['sku']) && trim((string) $row['sku']) !== '') {
                $skus[] = trim((string) $row['sku']);
            }
            if (isset($row['barcode']) && trim((string) $row['barcode']) !== '') {
                $barcodes[] = trim((string) $row['barcode']);
            }
        }

        $products = DB::table('products')
            ->where('store_id', $storeId)
            ->where(function ($query) use ($skus, $barcodes): void {
                if ($skus !== []) {
                    $query->whereIn('sku', array_unique($skus));
                }
                if ($barcodes !== []) {
                    $method = $skus === [] ? 'whereIn' : 'orWhereIn';
                    $query->{$method}('barcode', array_unique($barcodes));
                }
            })
            ->get(['id', 'sku', 'barcode', 'name', 'unit_name', 'track_expiry', 'status', 'unit_cost'])
            ->keyBy('id');
        $bySku = $products->keyBy('sku');
        $byBarcode = $products->keyBy('barcode');
        $errors = [];
        $items = [];
        $matchedProducts = [];

        foreach ($rows as $index => $row) {
            $lineNumber = (int) $row['line'];
            $sku = isset($row['sku']) ? trim((string) $row['sku']) : '';
            $barcode = isset($row['barcode']) ? trim((string) $row['barcode']) : '';
            if (($sku === '') === ($barcode === '')) {
                $field = $sku === '' && $barcode === '' ? 'sku' : 'barcode';
                $this->addError($errors, "rows.{$index}.{$field}", 'Isi tepat satu kolom SKU atau barcode.', $lineNumber);

                continue;
            }

            $product = $sku !== '' ? $bySku->get($sku) : $byBarcode->get($barcode);
            if ($product === null) {
                $field = $sku !== '' ? 'sku' : 'barcode';
                $this->addError($errors, "rows.{$index}.{$field}", 'Produk tidak ditemukan di toko ini.', $lineNumber);

                continue;
            }

            $matchedProducts[(int) $product->id] = $product;
            $items[] = [
                'product_id' => (int) $product->id,
                'qty' => (string) $row['qty'],
                'unit_cost' => $row['unit_cost'] ?? null,
                'expiry_date' => $row['expiry_date'] ?? null,
                'line' => $lineNumber,
                '_index' => $index,
            ];
        }

        if ($items !== []) {
            $validation = $this->validateItems($storeId, $migrationId, $items, 'rows');
            $errors = array_merge($errors, $validation['errors']);
            $items = $validation['items'];
        }

        return ['items' => $items, 'errors' => $errors, 'products' => $matchedProducts];
    }

    /**
     * @param  list<array<string, mixed>>  $sourceRows
     * @param  array{items: list<array<string, mixed>>, errors: array<string, list<string>>, products: array<int, object>}  $prepared
     * @return array<string, mixed>
     */
    private function presentImportPreview(array $sourceRows, array $prepared): array
    {
        $sourceRows = array_values($sourceRows);
        $errors = [];
        foreach ($prepared['errors'] as $key => $messages) {
            if (! preg_match('/^rows\.(\d+)\.(\w+)$/', $key, $matches)) {
                continue;
            }
            $index = (int) $matches[1];
            $message = $messages[0] ?? 'Nilai tidak valid.';
            preg_match('/^Baris (\d+):/', $message, $lineMatch);
            $errors[] = [
                'index' => $index,
                'line' => (int) ($sourceRows[$index]['line'] ?? $lineMatch[1] ?? 0),
                'field' => $matches[2],
                'message' => $message,
            ];
        }

        $errorsByIndex = [];
        foreach ($errors as $error) {
            $errorsByIndex[$error['index']][] = [
                'field' => $error['field'],
                'message' => preg_replace('/^Baris \d+: /', '', $error['message']),
            ];
        }

        $rows = [];
        foreach ($sourceRows as $index => $row) {
            $sku = isset($row['sku']) ? trim((string) $row['sku']) : '';
            $barcode = isset($row['barcode']) ? trim((string) $row['barcode']) : '';
            $product = null;
            foreach ($prepared['products'] as $candidate) {
                if (($sku !== '' && $candidate->sku === $sku) || ($barcode !== '' && $candidate->barcode === $barcode)) {
                    $product = $candidate;

                    break;
                }
            }
            $rows[] = [
                'line' => (int) $row['line'],
                'sku' => $sku !== '' ? $sku : null,
                'barcode' => $barcode !== '' ? $barcode : null,
                'product' => $product === null ? null : [
                    'id' => (int) $product->id,
                    'sku' => $product->sku,
                    'barcode' => $product->barcode,
                    'name' => $product->name,
                    'unit_name' => $product->unit_name,
                    'track_expiry' => (bool) $product->track_expiry,
                    'unit_cost' => (string) $product->unit_cost,
                ],
                'qty' => (string) $row['qty'],
                'unit_cost' => isset($row['unit_cost']) ? (string) $row['unit_cost'] : null,
                'expiry_date' => $row['expiry_date'] ?? null,
                'errors' => $errorsByIndex[$index] ?? [],
            ];
        }

        return [
            'valid' => $errors === [],
            'rows' => $rows,
            'errors' => array_map(static fn (array $error): array => [
                'line' => $error['line'],
                'field' => $error['field'],
                'message' => $error['message'],
            ], $errors),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<int>
     */
    private function insertLines(int $migrationId, array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            $ids[] = (int) DB::table('data_migration_stock_lines')->insertGetId([
                'migration_id' => $migrationId,
                'product_id' => $item['product_id'],
                'draft_product_id' => $item['draft_product_id'] ?? null,
                'qty' => $item['qty'],
                'unit_cost' => $item['unit_cost'],
                'expiry_date' => $item['expiry_date'],
                'shelf_position_id' => null,
                'created_at' => now(),
            ]);
        }

        return $ids;
    }

    /** @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    private function linesByIds(int $migrationId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->lineQuery($migrationId)
            ->whereIn('lines.id', $ids)
            ->orderBy('lines.id')
            ->get()
            ->map(fn (object $line): array => $this->presentLine($line))
            ->all();
    }

    private function lockInProgressMigration(int $storeId): object
    {
        $migration = DB::table('data_migrations')
            ->where('store_id', $storeId)
            ->lockForUpdate()
            ->first();
        $this->migration->assertInProgress($storeId);

        if ($migration === null) {
            throw new LogicException('Migration status row disappeared while locked.');
        }

        return $migration;
    }

    /** @param array<string, mixed> $details */
    private function resetConfirmation(User $actor, object $migration, string $operation, array $details): void
    {
        DB::table('data_migrations')->where('id', $migration->id)->update([
            'stock_confirmed_at' => null,
        ]);
        $this->audit->log(
            'migration.stage_save',
            'data_migration',
            (int) $migration->id,
            before: [
                'stage' => 'stock',
                'state' => $migration->stock_confirmed_at === null ? 'draft' : 'confirmed',
            ],
            after: [
                'stage' => 'stock',
                'state' => 'draft',
                'operation' => $operation,
            ] + $details,
            actorId: (int) $actor->getKey(),
            storeId: (int) $migration->store_id,
        );
    }

    private function uniqueKey(string $productKey, ?string $expiryDate): string
    {
        return $productKey.'|'.($expiryDate ?? '<none>');
    }

    /** @param array<string, list<string>> $errors */
    private function addError(array &$errors, string $key, string $message, ?int $line = null): void
    {
        $errors[$key][] = $line === null ? $message : "Baris {$line}: {$message}";
    }

    private function normalizeMoney(string $value): string
    {
        if (! preg_match('/^-?\d+(?:\.\d+)?$/', $value)) {
            throw new LogicException('Inventory value query returned an invalid decimal.');
        }

        $parts = explode('.', $value, 2);
        $fraction = str_pad(substr($parts[1] ?? '', 0, 2), 2, '0');

        return $parts[0].'.'.$fraction;
    }
}
