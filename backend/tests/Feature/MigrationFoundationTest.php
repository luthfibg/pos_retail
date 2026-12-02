<?php

namespace Tests\Feature;

use App\Services\PurchaseRequisitionService;
use App\Support\PermissionCatalog;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\SeededTestCase;

class MigrationFoundationTest extends SeededTestCase
{
    public function test_admin_can_start_migration_once_and_start_is_audited(): void
    {
        $admin = $this->signIn('Admin');

        $this->getJson('/api/migration/status')
            ->assertOk()
            ->assertJsonPath('data.status', 'not_started')
            ->assertJsonPath('data.accessible', true)
            ->assertJsonPath('data.stages.0.key', 'cash')
            ->assertJsonPath('data.stages.0.state', 'empty')
            ->assertJsonPath('data.stages.1.key', 'catalog')
            ->assertJsonPath('data.stages.2.key', 'stock')
            ->assertJsonPath('data.stages.3.key', 'receivables')
            ->assertJsonPath('data.stages.4.key', 'summary');

        $this->postJson('/api/migration/start')
            ->assertCreated()
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.accessible', true);

        $this->postJson('/api/migration/start')
            ->assertStatus(409)
            ->assertJsonValidationErrors(['status']);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'migration.start',
            'entity_type' => 'data_migration',
            'actor_id' => (int) $admin->getKey(),
            'store_id' => $this->storeId(),
        ]);
    }

    public function test_start_requires_migration_manage_permission(): void
    {
        $this->signIn('Kasir');

        $this->postJson('/api/migration/start')->assertForbidden();
        $this->assertSame(0, DB::table('data_migrations')->count());
    }

    public function test_status_accessibility_tracks_migration_status_and_permission(): void
    {
        $admin = $this->signIn('Admin');
        $storeId = $this->storeId();

        foreach ([
            'in_progress' => ['in_progress', true],
            'completed' => ['completed', false],
            'removed' => ['not_started', true],
        ] as $status => [$expectedStatus, $accessible]) {
            DB::table('data_migrations')->updateOrInsert(
                ['store_id' => $storeId],
                [
                    'status' => $status,
                    'started_by' => (int) $admin->getKey(),
                    'started_at' => now(),
                    'created_at' => now(),
                ],
            );

            $this->getJson('/api/migration/status')
                ->assertOk()
                ->assertJsonPath('data.status', $expectedStatus)
                ->assertJsonPath('data.accessible', $accessible);
        }

        $cashier = $this->makeUser('Kasir', 'kasir-migrasi-status');
        Sanctum::actingAs($cashier, ['*']);
        $this->getJson('/api/migration/status')
            ->assertOk()
            ->assertJsonPath('data.status', 'removed')
            ->assertJsonPath('data.accessible', false)
            ->assertJsonPath('data.started_at', null)
            ->assertJsonPath('data.stages', []);
    }

    public function test_status_hides_stage_details_from_users_without_migration_manage_permission(): void
    {
        $this->signIn('Admin');
        $this->postJson('/api/migration/start')->assertCreated();
        $this->putJson('/api/migration/cash', [
            'amount' => '123456.78',
            'note' => 'Catatan kas rahasia',
        ])->assertOk();

        $cashier = $this->makeUser('Kasir', 'kasir-migrasi-redacted');
        Sanctum::actingAs($cashier, ['*']);

        $this->getJson('/api/migration/status')
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.accessible', false)
            ->assertJsonPath('data.started_at', null)
            ->assertJsonPath('data.stages', [])
            ->assertJsonPath('data.can_complete', false)
            ->assertJsonPath('data.blockers', [])
            ->assertJsonMissing(['123456.78'])
            ->assertJsonMissing(['Catatan kas rahasia']);
    }

    public function test_status_does_not_expose_another_store_migration(): void
    {
        $this->signIn('Admin');
        $otherStoreId = (int) DB::table('stores')->insertGetId([
            'code' => 'MIG-OTHER',
            'name' => 'Toko lain',
            'timezone' => 'Asia/Jakarta',
            'currency' => 'IDR',
            'is_active' => 1,
        ]);
        DB::table('data_migrations')->insert([
            'store_id' => $otherStoreId,
            'status' => 'in_progress',
            'started_at' => now(),
            'created_at' => now(),
        ]);

        $this->withHeader('X-Store-Id', (string) $otherStoreId)
            ->getJson('/api/migration/status')
            ->assertOk()
            ->assertJsonPath('data.status', 'not_started')
            ->assertJsonPath('data.accessible', false)
            ->assertJsonPath('data.started_at', null);
    }

    public function test_automatic_pr_is_suspended_only_while_migration_is_in_progress(): void
    {
        $admin = $this->signIn('Admin');
        $storeId = $this->storeId();
        DB::table('products')->insert([
            'store_id' => $storeId,
            'sku' => 'MIGRATION-PR',
            'barcode' => 'MIGRATION-PR',
            'name' => 'Produk migrasi',
            'sell_price' => '5000.00',
            'unit_cost' => '2500.00',
            'restock_quantity' => '5.000',
            'status' => 'active',
        ]);

        DB::table('data_migrations')->insert([
            'store_id' => $storeId,
            'status' => 'in_progress',
            'started_by' => (int) $admin->getKey(),
            'started_at' => now(),
            'created_at' => now(),
        ]);

        app(PurchaseRequisitionService::class)->synchronizeAutomatic($admin, $storeId);
        $this->assertSame(0, DB::table('purchase_requisitions')->count());

        DB::table('data_migrations')->where('store_id', $storeId)->delete();
        app(PurchaseRequisitionService::class)->synchronizeAutomatic($admin, $storeId);

        $this->assertDatabaseHas('purchase_requisitions', [
            'store_id' => $storeId,
            'is_auto_generated' => 1,
            'status' => 'draft',
        ]);
    }

    public function test_owner_permission_catalog_includes_migration_authorization(): void
    {
        $this->assertContains('migration.authorize', PermissionCatalog::owner());
        $this->assertNotContains('migration.manage', PermissionCatalog::owner());
        $this->assertContains('migration.manage', array_keys(PermissionCatalog::all()));
    }

    public function test_permission_migration_grants_existing_admin_and_owner_roles(): void
    {
        $permissionIds = DB::table('permissions')
            ->whereIn('code', ['migration.manage', 'migration.authorize'])
            ->pluck('id');
        DB::table('user_permissions')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('role_permissions')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();

        $migration = require database_path('migrations/2026_11_30_000101_grant_migration_permissions.php');
        $migration->up();
        $migration->up();

        $adminRoleId = DB::table('roles')->where('name', 'Admin')->value('id');
        $ownerRoleId = DB::table('roles')->where('name', 'Owner')->value('id');
        $managePermissionId = DB::table('permissions')->where('code', 'migration.manage')->value('id');
        $authorizePermissionId = DB::table('permissions')->where('code', 'migration.authorize')->value('id');

        $this->assertDatabaseHas('role_permissions', [
            'role_id' => $adminRoleId,
            'permission_id' => $managePermissionId,
        ]);
        $this->assertDatabaseHas('role_permissions', [
            'role_id' => $ownerRoleId,
            'permission_id' => $authorizePermissionId,
        ]);
        $this->assertDatabaseHas('role_permissions', [
            'role_id' => $adminRoleId,
            'permission_id' => $authorizePermissionId,
        ]);
        $this->assertSame(
            1,
            DB::table('role_permissions')
                ->where('role_id', $adminRoleId)
                ->where('permission_id', $managePermissionId)
                ->count(),
        );
    }
}
