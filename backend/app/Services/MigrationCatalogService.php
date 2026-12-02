<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class MigrationCatalogService
{
    public function __construct(
        private MigrationService $migration,
        private AuditLogger $audit,
    ) {}

    /** @return array{suppliers: list<array<string, mixed>>, categories: list<array<string, mixed>>} */
    public function list(int $storeId): array
    {
        $migrationId = (int) (DB::table('data_migrations')->where('store_id', $storeId)->value('id') ?? 0);

        return [
            'suppliers' => DB::table('data_migration_suppliers')
                ->where('migration_id', $migrationId)
                ->orderBy('id')
                ->get()
                ->map(fn (object $row): array => [
                    'id' => (int) $row->id,
                    'code' => $row->code,
                    'name' => $row->name,
                    'contact_name' => $row->contact_name,
                    'phone' => $row->phone,
                    'address' => $row->address,
                ])->all(),
            'categories' => DB::table('data_migration_categories')
                ->where('migration_id', $migrationId)
                ->orderBy('id')
                ->get()
                ->map(fn (object $row): array => [
                    'id' => (int) $row->id,
                    'name' => $row->name,
                ])->all(),
        ];
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveSupplier(User $actor, int $storeId, array $data, ?int $draftId = null): array
    {
        return DB::transaction(function () use ($actor, $storeId, $data, $draftId): array {
            $migration = $this->lockInProgressMigration($storeId);
            $query = DB::table('data_migration_suppliers')
                ->where('migration_id', $migration->id);
            if ($draftId !== null) {
                $query->where('id', $draftId);
            }
            $current = $draftId === null ? null : $query->lockForUpdate()->first();
            abort_if($draftId !== null && $current === null, 404);
            $code = strtoupper(trim((string) $data['code']));
            $name = trim((string) $data['name']);
            $this->assertSupplierCodeAvailable(
                $storeId,
                (int) $migration->id,
                $code,
                $draftId,
                $current?->supplier_id === null ? null : (int) $current->supplier_id,
            );
            $values = [
                'code' => $code,
                'name' => $name,
                'contact_name' => $this->nullableText($data['contact_name'] ?? null),
                'phone' => $this->nullableText($data['phone'] ?? null),
                'address' => $this->nullableText($data['address'] ?? null),
                'updated_at' => now(),
            ];

            if ($current === null) {
                $draftId = (int) DB::table('data_migration_suppliers')->insertGetId([
                    'migration_id' => (int) $migration->id,
                    ...$values,
                    'created_at' => now(),
                ]);
            } else {
                DB::table('data_migration_suppliers')->where('id', $draftId)->update($values);
            }

            $this->resetConfirmation($actor, $migration, 'supplier', $draftId);

            foreach ($this->list($storeId)['suppliers'] as $supplier) {
                if ($supplier['id'] === $draftId) {
                    return $supplier;
                }
            }

            throw new LogicException('Saved supplier draft was not found.');
        });
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveCategory(User $actor, int $storeId, array $data, ?int $draftId = null): array
    {
        return DB::transaction(function () use ($actor, $storeId, $data, $draftId): array {
            $migration = $this->lockInProgressMigration($storeId);
            $query = DB::table('data_migration_categories')
                ->where('migration_id', $migration->id);
            if ($draftId !== null) {
                $query->where('id', $draftId);
            }
            $current = $draftId === null ? null : $query->lockForUpdate()->first();
            abort_if($draftId !== null && $current === null, 404);
            $name = trim((string) $data['name']);
            $this->assertCategoryNameAvailable(
                $storeId,
                (int) $migration->id,
                $name,
                $draftId,
                $current?->category_id === null ? null : (int) $current->category_id,
            );
            if ($current === null) {
                $draftId = (int) DB::table('data_migration_categories')->insertGetId([
                    'migration_id' => (int) $migration->id,
                    'name' => $name,
                    'created_at' => now(),
                ]);
            } else {
                DB::table('data_migration_categories')->where('id', $draftId)->update(['name' => $name]);
            }

            $this->resetConfirmation($actor, $migration, 'category', $draftId);

            return collect($this->list($storeId)['categories'])->firstWhere('id', $draftId);
        });
    }

    /** @param list<array<string, mixed>> $suppliers
     * @return array{imported_count: int}
     */
    public function importSuppliers(User $actor, int $storeId, array $suppliers): array
    {
        return DB::transaction(function () use ($actor, $storeId, $suppliers): array {
            $migration = $this->lockInProgressMigration($storeId);
            $firstDraftId = null;

            foreach ($suppliers as $supplier) {
                $code = strtoupper(trim((string) $supplier['code']));
                $name = trim((string) $supplier['name']);
                $this->assertSupplierCodeAvailable($storeId, (int) $migration->id, $code, null, null);
                $draftId = (int) DB::table('data_migration_suppliers')->insertGetId([
                    'migration_id' => (int) $migration->id,
                    'code' => $code,
                    'name' => $name,
                    'contact_name' => $this->nullableText($supplier['contact_name'] ?? null),
                    'phone' => $this->nullableText($supplier['phone'] ?? null),
                    'address' => $this->nullableText($supplier['address'] ?? null),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $firstDraftId ??= $draftId;
            }

            if ($firstDraftId === null) {
                throw new LogicException('No supplier drafts were provided for import.');
            }
            $this->resetConfirmation($actor, $migration, 'supplier_import', $firstDraftId, \count($suppliers));

            return ['imported_count' => \count($suppliers)];
        });
    }

    /** @param list<array<string, mixed>> $categories
     * @return array{imported_count: int}
     */
    public function importCategories(User $actor, int $storeId, array $categories): array
    {
        return DB::transaction(function () use ($actor, $storeId, $categories): array {
            $migration = $this->lockInProgressMigration($storeId);
            $firstDraftId = null;

            foreach ($categories as $category) {
                $name = trim((string) $category['name']);
                $this->assertCategoryNameAvailable($storeId, (int) $migration->id, $name, null, null);
                $draftId = (int) DB::table('data_migration_categories')->insertGetId([
                    'migration_id' => (int) $migration->id,
                    'name' => $name,
                    'created_at' => now(),
                ]);
                $firstDraftId ??= $draftId;
            }

            if ($firstDraftId === null) {
                throw new LogicException('No category drafts were provided for import.');
            }
            $this->resetConfirmation($actor, $migration, 'category_import', $firstDraftId, \count($categories));

            return ['imported_count' => \count($categories)];
        });
    }

    public function deleteSupplier(User $actor, int $storeId, int $draftId): void
    {
        DB::transaction(function () use ($actor, $storeId, $draftId): void {
            $migration = $this->lockInProgressMigration($storeId);
            $draft = DB::table('data_migration_suppliers')
                ->where('migration_id', $migration->id)
                ->where('id', $draftId)
                ->lockForUpdate()
                ->first();
            abort_if($draft === null, 404);
            if ($draft->supplier_id !== null) {
                throw ValidationException::withMessages([
                    'supplier' => ['Supplier yang sudah diposting tidak dapat dihapus dari draft migrasi.'],
                ])->status(409);
            }

            DB::table('data_migration_suppliers')->where('id', $draftId)->delete();
            $this->resetConfirmation($actor, $migration, 'supplier_delete', $draftId);
        });
    }

    public function deleteCategory(User $actor, int $storeId, int $draftId): void
    {
        DB::transaction(function () use ($actor, $storeId, $draftId): void {
            $migration = $this->lockInProgressMigration($storeId);
            $draft = DB::table('data_migration_categories')
                ->where('migration_id', $migration->id)
                ->where('id', $draftId)
                ->lockForUpdate()
                ->first();
            abort_if($draft === null, 404);
            if ($draft->category_id !== null) {
                throw ValidationException::withMessages([
                    'category' => ['Kategori yang sudah diposting tidak dapat dihapus dari draft migrasi.'],
                ])->status(409);
            }

            DB::table('data_migration_categories')->where('id', $draftId)->delete();
            $this->resetConfirmation($actor, $migration, 'category_delete', $draftId);
        });
    }

    /** @return array{state: string, confirmed_at: string} */
    public function confirm(User $actor, int $storeId): array
    {
        return DB::transaction(function () use ($actor, $storeId): array {
            $migration = $this->lockInProgressMigration($storeId);
            if ($migration->catalog_confirmed_at === null) {
                $confirmedAt = now();
                DB::table('data_migrations')->where('id', $migration->id)->update([
                    'catalog_confirmed_at' => $confirmedAt,
                ]);
                $this->audit->log(
                    'migration.stage_confirm',
                    'data_migration',
                    (int) $migration->id,
                    after: [
                        'stage' => 'catalog',
                        'state' => 'confirmed',
                        'supplier_count' => DB::table('data_migration_suppliers')->where('migration_id', $migration->id)->count(),
                        'category_count' => DB::table('data_migration_categories')->where('migration_id', $migration->id)->count(),
                    ],
                    actorId: (int) $actor->getKey(),
                    storeId: $storeId,
                );
            }

            return ['state' => 'confirmed', 'confirmed_at' => now()->toISOString()];
        });
    }

    /** @return array{supplier_ids: array<int, int>, category_ids: array<int, int>} */
    public function postDrafts(User $actor, int $storeId, int $migrationId): array
    {
        $migration = DB::table('data_migrations')
            ->where('id', $migrationId)
            ->where('store_id', $storeId)
            ->lockForUpdate()
            ->first();
        if ($migration === null || $migration->catalog_confirmed_at === null) {
            throw ValidationException::withMessages([
                'catalog' => ['Tahap Supplier & Kategori belum dikonfirmasi.'],
            ])->status(409);
        }

        $supplierIds = [];
        $suppliers = DB::table('data_migration_suppliers')
            ->where('migration_id', $migrationId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        foreach ($suppliers as $draft) {
            $values = [
                'store_id' => $storeId,
                'code' => $draft->code,
                'name' => $draft->name,
                'contact_name' => $draft->contact_name,
                'phone' => $draft->phone,
                'address' => $draft->address,
                'is_active' => 1,
                'updated_at' => now(),
            ];
            if ($draft->supplier_id === null) {
                $supplierId = (int) DB::table('suppliers')->insertGetId($values + ['created_at' => now()]);
                DB::table('data_migration_suppliers')->where('id', $draft->id)->update(['supplier_id' => $supplierId]);
                $this->audit->log(
                    'supplier.create',
                    'supplier',
                    $supplierId,
                    after: $values + ['migration_id' => $migrationId],
                    actorId: (int) $actor->getKey(),
                    storeId: $storeId,
                );
            } else {
                $supplierId = (int) $draft->supplier_id;
                DB::table('suppliers')->where('store_id', $storeId)->where('id', $supplierId)->update($values);
            }
            $supplierIds[(int) $draft->id] = $supplierId;
        }

        $categoryIds = [];
        $categories = DB::table('data_migration_categories')
            ->where('migration_id', $migrationId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        foreach ($categories as $draft) {
            $values = [
                'store_id' => $storeId,
                'parent_id' => null,
                'name' => $draft->name,
                'is_active' => 1,
            ];
            if ($draft->category_id === null) {
                $categoryId = (int) DB::table('categories')->insertGetId($values);
                DB::table('data_migration_categories')->where('id', $draft->id)->update(['category_id' => $categoryId]);
                $this->audit->log(
                    'category.create',
                    'category',
                    $categoryId,
                    after: $values + ['migration_id' => $migrationId],
                    actorId: (int) $actor->getKey(),
                    storeId: $storeId,
                );
            } else {
                $categoryId = (int) $draft->category_id;
                DB::table('categories')->where('store_id', $storeId)->where('id', $categoryId)->update($values);
            }
            $categoryIds[(int) $draft->id] = $categoryId;
        }

        return ['supplier_ids' => $supplierIds, 'category_ids' => $categoryIds];
    }

    private function lockInProgressMigration(int $storeId): object
    {
        $migration = DB::table('data_migrations')->where('store_id', $storeId)->lockForUpdate()->first();
        $this->migration->assertInProgress($storeId);
        abort_if($migration === null, 404);

        return $migration;
    }

    private function assertSupplierCodeAvailable(
        int $storeId,
        int $migrationId,
        string $code,
        ?int $ignoreId,
        ?int $ignoreSupplierId,
    ): void {
        $existing = DB::table('suppliers')
            ->where('store_id', $storeId)
            ->where('code', $code)
            ->when($ignoreSupplierId !== null, fn ($query) => $query->where('id', '<>', $ignoreSupplierId))
            ->exists();
        $draft = DB::table('data_migration_suppliers')
            ->where('migration_id', $migrationId)
            ->where('code', $code)
            ->when($ignoreId !== null, fn ($query) => $query->where('id', '<>', $ignoreId))
            ->exists();
        if ($existing || $draft) {
            throw ValidationException::withMessages([
                'code' => ['Kode supplier sudah digunakan di toko ini.'],
            ]);
        }
    }

    private function assertCategoryNameAvailable(
        int $storeId,
        int $migrationId,
        string $name,
        ?int $ignoreId,
        ?int $ignoreCategoryId,
    ): void {
        $existing = DB::table('categories')
            ->where('store_id', $storeId)
            ->whereNull('parent_id')
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($ignoreCategoryId !== null, fn ($query) => $query->where('id', '<>', $ignoreCategoryId))
            ->exists();
        $draft = DB::table('data_migration_categories')
            ->where('migration_id', $migrationId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($ignoreId !== null, fn ($query) => $query->where('id', '<>', $ignoreId))
            ->exists();
        if ($existing || $draft) {
            throw ValidationException::withMessages([
                'name' => ['Kategori dengan nama ini sudah ada.'],
            ]);
        }
    }

    private function nullableText(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }

    private function resetConfirmation(
        User $actor,
        object $migration,
        string $operation,
        int $draftId,
        ?int $draftCount = null,
    ): void
    {
        DB::table('data_migrations')->where('id', $migration->id)->update([
            'catalog_confirmed_at' => null,
            'stock_confirmed_at' => null,
        ]);
        /** @var array<string, mixed> $after */
        $after = ['stage' => 'catalog', 'state' => 'draft', 'operation' => $operation, 'draft_id' => $draftId];
        if ($draftCount !== null) {
            $after['draft_count'] = $draftCount;
        }
        $this->audit->log(
            'migration.stage_save',
            'data_migration',
            (int) $migration->id,
            before: ['stage' => 'catalog', 'state' => $migration->catalog_confirmed_at === null ? 'draft' : 'confirmed'],
            after: $after,
            actorId: (int) $actor->getKey(),
            storeId: (int) $migration->store_id,
        );
    }
}
