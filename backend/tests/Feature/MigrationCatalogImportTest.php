<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\SeededTestCase;

class MigrationCatalogImportTest extends SeededTestCase
{
    private function startMigration(): void
    {
        $this->signIn('Admin', 'migration-admin');
        $this->postJson('/api/migration/start')->assertCreated();
    }

    public function test_supplier_and_category_csv_batches_import_as_drafts(): void
    {
        $this->startMigration();
        $this->postJson('/api/migration/catalog/confirm')->assertOk();

        $this->postJson('/api/migration/catalog/suppliers/import', [
            'suppliers' => [
                ['code' => 'SUP-CSV-1', 'name' => 'Supplier Satu', 'contact_name' => null, 'phone' => null, 'address' => null],
                ['code' => 'SUP-CSV-2', 'name' => 'Supplier Dua', 'contact_name' => 'Kontak', 'phone' => '08123456789', 'address' => 'Alamat'],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('data.imported_count', 2);

        $this->postJson('/api/migration/catalog/categories/import', [
            'categories' => [
                ['name' => 'Makanan'],
                ['name' => 'Minuman'],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('data.imported_count', 2);

        $this->assertDatabaseCount('data_migration_suppliers', 2);
        $this->assertDatabaseCount('data_migration_categories', 2);
        $this->assertNull(DB::table('data_migrations')->where('store_id', $this->storeId())->value('catalog_confirmed_at'));
    }

    public function test_duplicate_supplier_or_category_rolls_back_the_whole_batch(): void
    {
        $this->startMigration();

        $this->postJson('/api/migration/catalog/suppliers/import', [
            'suppliers' => [
                ['code' => 'SUP-DUP', 'name' => 'Supplier Satu'],
                ['code' => 'sup-dup', 'name' => 'Supplier Duplikat'],
            ],
        ])->assertUnprocessable();

        $this->postJson('/api/migration/catalog/categories/import', [
            'categories' => [
                ['name' => 'Perawatan'],
                ['name' => 'perawatan'],
            ],
        ])->assertUnprocessable();

        $this->assertDatabaseCount('data_migration_suppliers', 0);
        $this->assertDatabaseCount('data_migration_categories', 0);
    }
}
