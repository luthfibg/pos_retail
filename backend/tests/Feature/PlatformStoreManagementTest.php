<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PlatformCliLoginTicket;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\SeededTestCase;

class PlatformStoreManagementTest extends SeededTestCase
{
    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->createOperator();
    }

    private function asOperator(): void
    {
        Sanctum::actingAs($this->operator, ['*']);
    }

    private function createOperator(): User
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'Platform Operator',
            'username' => 'platform-operator',
            'password_hash' => Hash::make('operator-password-123'),
            'is_active' => 1,
        ]);
        DB::table('platform_operators')->insert(['user_id' => $id, 'is_active' => 1]);

        return User::findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function tenantPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'code' => 'CLIENT-01',
            'name' => 'Toko Klien Satu',
            'timezone' => 'Asia/Jakarta',
            'currency' => 'IDR',
            'owner' => [
                'name' => 'Pemilik Klien',
                'username' => 'owner-client-01',
                'email' => 'owner01@example.test',
                'password' => 'owner-password-123',
            ],
        ], $overrides);
    }

    private function encryptedCliTicket(int $userId, int $expiresAt, string $nonce): string
    {
        $encrypted = Crypt::encryptString(json_encode([
            'user_id' => $userId,
            'expires_at' => $expiresAt,
            'nonce' => $nonce,
        ], JSON_THROW_ON_ERROR));

        return rtrim(strtr($encrypted, '+/', '-_'), '=');
    }

    public function test_store_management_requires_a_platform_operator_not_a_store_admin(): void
    {
        $admin = $this->makeUser('Admin', 'store-admin');
        Sanctum::actingAs($admin, ['*']);
        $this->getJson('/api/platform/stores')->assertForbidden();
        $this->postJson('/api/platform/stores', $this->tenantPayload())->assertForbidden();
        $this->patchJson('/api/platform/stores/1', ['name' => 'Toko Baru'])->assertForbidden();
        $this->patchJson('/api/platform/stores/1/admins/1', [
            'name' => 'Admin Baru',
            'username' => 'admin-baru',
        ])->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/platform/stores')->assertUnauthorized();
    }

    public function test_platform_operator_can_sign_in_without_a_store_assignment(): void
    {
        $login = $this->postJson('/api/auth/login', [
            'username' => 'platform-operator',
            'password' => 'operator-password-123',
        ])->assertOk()->assertJsonPath('platform_operator', true);

        $this->withToken($login->json('token'))->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('platform_operator', true)
            ->assertJsonPath('store', null)
            ->assertJsonPath('roles', [])
            ->assertJsonPath('permissions', []);
    }

    public function test_operator_can_be_bootstrapped_with_a_hidden_password_prompt(): void
    {
        $this->artisan('platform:operator-create', [
            'username' => 'bootstrapped-operator',
            'name' => 'Bootstrapped Operator',
        ])
            ->expectsQuestion('Password operator (minimal 12 karakter)', 'bootstrap-password-123')
            ->expectsQuestion('Ulangi password operator', 'bootstrap-password-123')
            ->expectsOutputToContain("Operator platform 'bootstrapped-operator' berhasil dibuat")
            ->assertExitCode(0);

        $user = User::where('username', 'bootstrapped-operator')->firstOrFail();
        $this->assertTrue(Hash::check('bootstrap-password-123', $user->password_hash));
        $this->assertDatabaseHas('platform_operators', ['user_id' => $user->id, 'is_active' => 1]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'platform.operator_create',
            'entity_type' => 'platform_operator',
            'entity_id' => $user->id,
            'actor_id' => null,
        ]);
    }

    public function test_operator_can_recover_username_and_password_from_cli_and_old_tokens_are_revoked(): void
    {
        $login = $this->postJson('/api/auth/login', [
            'username' => 'platform-operator',
            'password' => 'operator-password-123',
        ])->assertOk();
        $this->assertSame(1, DB::table('personal_access_tokens')
            ->where('tokenable_id', $this->operator->id)
            ->count());

        $this->artisan('platform:operator-credentials-reset')
            ->expectsQuestion('Masukkan ID operator yang akan dipulihkan', (string) $this->operator->id)
            ->expectsQuestion('Username baru', 'recovered-operator')
            ->expectsQuestion('Password operator baru (minimal 12 karakter)', 'recovered-password-123')
            ->expectsQuestion('Ulangi password operator baru', 'recovered-password-123')
            ->expectsOutputToContain('Semua token lama telah dicabut')
            ->assertExitCode(0);

        $this->assertSame('recovered-operator', DB::table('users')->where('id', $this->operator->id)->value('username'));
        $this->assertTrue(Hash::check('recovered-password-123', DB::table('users')->where('id', $this->operator->id)->value('password_hash')));
        $this->assertSame(0, DB::table('personal_access_tokens')
            ->where('tokenable_id', $this->operator->id)
            ->count());
        $this->app['auth']->forgetGuards();
        $this->withToken($login->json('token'))->getJson('/api/auth/me')->assertUnauthorized();
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'platform.operator_credentials_reset',
            'entity_type' => 'platform_operator',
            'entity_id' => $this->operator->id,
            'actor_id' => null,
        ]);
        $audit = DB::table('audit_logs')->where('action', 'platform.operator_credentials_reset')->first();
        $this->assertStringNotContainsString('recovered-password-123', $audit->before_json.$audit->after_json);

        $this->postJson('/api/auth/login', [
            'username' => 'platform-operator',
            'password' => 'operator-password-123',
        ])->assertUnprocessable();
        $this->postJson('/api/auth/login', [
            'username' => 'recovered-operator',
            'password' => 'recovered-password-123',
        ])->assertOk()->assertJsonPath('platform_operator', true);
    }

    public function test_operator_cli_login_opens_ticket_that_exchanges_once_for_a_session(): void
    {
        $this->artisan('platform:operator-login', ['--no-browser' => true])
            ->expectsQuestion('Username operator', 'platform-operator')
            ->expectsQuestion('Password operator', 'operator-password-123')
            ->expectsOutputToContain('Tiket login satu kali telah disiapkan')
            ->assertExitCode(0);
        $this->assertSame(1, DB::table('platform_cli_login_tickets')->count());

        $tickets = app(PlatformCliLoginTicket::class);
        $ticket = $tickets->issue((int) $this->operator->id, now()->addMinutes(5)->timestamp);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{64}$/', $ticket);
        $ticketHash = hash('sha256', $ticket);
        $this->assertDatabaseHas('platform_cli_login_tickets', [
            'ticket_hash' => $ticketHash,
            'user_id' => $this->operator->id,
        ]);

        $exchange = $this->postJson('/api/platform/cli-login/exchange', ['ticket' => $ticket])
            ->assertOk()
            ->assertJsonPath('token_type', 'Bearer');
        $plainTextToken = $exchange->json('token');
        $this->assertNotEmpty($plainTextToken);
        $this->assertDatabaseMissing('platform_cli_login_tickets', ['ticket_hash' => $ticketHash]);

        $this->withToken($plainTextToken)->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('platform_operator', true)
            ->assertJsonPath('store', null);
        $this->postJson('/api/platform/cli-login/exchange', ['ticket' => $ticket])->assertUnauthorized();
    }

    public function test_encrypted_cli_tickets_from_the_previous_protocol_still_exchange(): void
    {
        $nonce = Str::random(64);
        $ticket = $this->encryptedCliTicket(
            (int) $this->operator->id,
            now()->addMinutes(5)->timestamp,
            $nonce,
        );

        $this->postJson('/api/platform/cli-login/exchange', ['ticket' => $ticket])
            ->assertOk()
            ->assertJsonPath('token_type', 'Bearer');
        $this->assertDatabaseHas('platform_cli_login_tickets', [
            'ticket_hash' => hash('sha256', $nonce),
            'user_id' => $this->operator->id,
        ]);
        $this->postJson('/api/platform/cli-login/exchange', ['ticket' => $ticket])->assertUnauthorized();
    }

    public function test_cli_login_rejects_non_operator_and_wrong_password_without_issuing_ticket(): void
    {
        $this->artisan('platform:operator-login', ['--no-browser' => true])
            ->expectsQuestion('Username operator', 'admin')
            ->expectsQuestion('Password operator', 'incorrect-password')
            ->expectsOutputToContain('Username atau password operator tidak valid.')
            ->assertExitCode(1);

        $this->artisan('platform:operator-login', ['--no-browser' => true])
            ->expectsQuestion('Username operator', 'platform-operator')
            ->expectsQuestion('Password operator', 'incorrect-password')
            ->expectsOutputToContain('Username atau password operator tidak valid.')
            ->assertExitCode(1);

        $this->assertSame(0, DB::table('platform_cli_login_tickets')->count());
    }

    public function test_cli_login_ticket_cannot_be_used_after_expiry_or_operator_deactivation(): void
    {
        $tickets = app(PlatformCliLoginTicket::class);
        $expiredTicket = $tickets->issue((int) $this->operator->id, now()->subSecond()->timestamp);
        $expiredHash = hash('sha256', $expiredTicket);
        $this->postJson('/api/platform/cli-login/exchange', ['ticket' => $expiredTicket])->assertUnauthorized();
        $this->assertDatabaseMissing('platform_cli_login_tickets', ['ticket_hash' => $expiredHash]);

        $revokedTicket = $tickets->issue((int) $this->operator->id, now()->addMinutes(5)->timestamp);
        $revokedHash = hash('sha256', $revokedTicket);
        DB::table('platform_operators')->where('user_id', $this->operator->id)->update(['is_active' => 0]);

        $this->postJson('/api/platform/cli-login/exchange', ['ticket' => $revokedTicket])->assertUnauthorized();
        $this->assertDatabaseMissing('platform_cli_login_tickets', ['ticket_hash' => $revokedHash]);
    }

    public function test_operator_creates_store_and_initial_admin_atomically_with_defaults(): void
    {
        $this->asOperator();
        $response = $this->postJson('/api/platform/stores', $this->tenantPayload())
            ->assertCreated()
            ->assertJsonPath('data.code', 'CLIENT-01')
            ->assertJsonPath('data.name', 'Toko Klien Satu')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.initial_owner.username', 'owner-client-01')
            ->assertJsonPath('data.initial_owner.role', 'Admin');

        $storeId = (int) $response->json('data.id');
        $ownerId = (int) $response->json('data.initial_owner.id');

        $this->assertDatabaseHas('user_roles', [
            'user_id' => $ownerId,
            'role_id' => DB::table('roles')->where('name', 'Admin')->value('id'),
            'store_id' => $storeId,
        ]);
        $this->assertDatabaseHas('settings', [
            'store_id' => $storeId,
            'setting_key' => 'warehouse_enabled',
        ]);
        $this->assertSame('false', DB::table('settings')->where('store_id', $storeId)
            ->where('setting_key', 'warehouse_enabled')->value('setting_value'));
        $this->assertSame(1, DB::table('locations')->where('store_id', $storeId)->where('type', 'store_floor')->where('is_active', 1)->count());
        $this->assertSame(1, DB::table('locations')->where('store_id', $storeId)->where('type', 'warehouse')->where('is_active', 0)->count());
        $this->assertSame(1, DB::table('registers')->where('store_id', $storeId)->count());
        // Kas Besar (main_cash) + satu Kas Kecil per kasir; dana pembelian (purchase_fund) sudah dihapus.
        $this->assertSame(2, DB::table('fund_accounts')->where('store_id', $storeId)->count());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'platform.store_create',
            'entity_type' => 'store',
            'entity_id' => $storeId,
            'actor_id' => $this->operator->id,
            'store_id' => null,
        ]);

        $this->app['auth']->forgetGuards();
        $login = $this->postJson('/api/auth/login', [
            'username' => 'owner-client-01',
            'password' => 'owner-password-123',
        ])->assertOk()->assertJsonPath('platform_operator', false);
        $this->withToken($login->json('token'))->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('store.id', $storeId)
            ->assertJsonPath('store.code', 'CLIENT-01')
            ->assertJsonPath('roles.0', 'Admin');
    }

    public function test_operator_can_update_store_name_and_admin_profile(): void
    {
        $this->asOperator();
        $created = $this->postJson('/api/platform/stores', $this->tenantPayload())
            ->assertCreated();
        $storeId = (int) $created->json('data.id');
        $adminId = (int) $created->json('data.initial_owner.id');

        $this->patchJson("/api/platform/stores/{$storeId}", ['name' => 'Toko Klien Diperbarui'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Toko Klien Diperbarui')
            ->assertJsonPath('data.code', 'CLIENT-01')
            ->assertJsonPath('data.timezone', 'Asia/Jakarta')
            ->assertJsonPath('data.currency', 'IDR');

        $this->patchJson("/api/platform/stores/{$storeId}/admins/{$adminId}", [
            'name' => 'Admin Diperbarui',
            'username' => 'admin-client-01',
            'email' => null,
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Admin Diperbarui')
            ->assertJsonPath('data.username', 'admin-client-01')
            ->assertJsonPath('data.email', null)
            ->assertJsonPath('data.is_active', true);

        $this->assertDatabaseHas('stores', [
            'id' => $storeId,
            'code' => 'CLIENT-01',
            'name' => 'Toko Klien Diperbarui',
            'timezone' => 'Asia/Jakarta',
            'currency' => 'IDR',
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $adminId,
            'name' => 'Admin Diperbarui',
            'username' => 'admin-client-01',
            'email' => null,
            'is_active' => 1,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'platform.store_update',
            'entity_type' => 'store',
            'entity_id' => $storeId,
            'actor_id' => $this->operator->id,
            'store_id' => null,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'platform.admin_profile_update',
            'entity_type' => 'user',
            'entity_id' => $adminId,
            'actor_id' => $this->operator->id,
            'store_id' => null,
        ]);
    }

    public function test_platform_updates_reject_immutable_fields_duplicate_admin_identity_and_foreign_admins(): void
    {
        $this->asOperator();
        $first = $this->postJson('/api/platform/stores', $this->tenantPayload())->assertCreated();
        $firstStoreId = (int) $first->json('data.id');
        $firstAdminId = (int) $first->json('data.initial_owner.id');
        $second = $this->postJson('/api/platform/stores', $this->tenantPayload([
            'code' => 'CLIENT-02',
            'owner' => [
                'name' => 'Admin Kedua',
                'username' => 'owner-client-02',
                'email' => 'owner02@example.test',
                'password' => 'owner-password-456',
            ],
        ]))->assertCreated();
        $secondAdminId = (int) $second->json('data.initial_owner.id');

        $this->patchJson("/api/platform/stores/{$firstStoreId}", [
            'name' => 'Nama Baru',
            'code' => 'CLIENT-CHANGED',
            'timezone' => 'UTC',
            'currency' => 'USD',
        ])->assertUnprocessable()->assertJsonValidationErrors(['code', 'timezone', 'currency']);
        $this->patchJson("/api/platform/stores/{$firstStoreId}/admins/{$firstAdminId}", [
            'name' => 'Admin Pertama',
            'username' => 'owner-client-02',
        ])->assertUnprocessable()->assertJsonValidationErrors(['username']);
        $this->patchJson("/api/platform/stores/{$firstStoreId}/admins/{$firstAdminId}", [
            'name' => 'Admin Pertama',
            'username' => 'owner-client-01',
            'is_active' => false,
            'password' => 'changed-password',
        ])->assertUnprocessable()->assertJsonValidationErrors(['is_active', 'password']);
        $this->patchJson("/api/platform/stores/{$firstStoreId}/admins/{$secondAdminId}", [
            'name' => 'Admin Asing',
            'username' => 'admin-asing',
        ])->assertNotFound();

        $this->assertDatabaseHas('stores', ['id' => $firstStoreId, 'name' => 'Toko Klien Satu']);
        $this->assertDatabaseHas('users', ['id' => $firstAdminId, 'username' => 'owner-client-01']);
        $this->assertDatabaseHas('users', ['id' => $secondAdminId, 'username' => 'owner-client-02']);
    }

    public function test_tenant_deactivation_blocks_store_access_without_deleting_data_and_can_be_reversed(): void
    {
        $this->asOperator();
        $storeId = (int) $this->postJson('/api/platform/stores', $this->tenantPayload())->assertCreated()->json('data.id');
        $this->app['auth']->forgetGuards();
        $ownerToken = $this->postJson('/api/auth/login', [
            'username' => 'owner-client-01',
            'password' => 'owner-password-123',
        ])->assertOk()->json('token');
        $this->assertNotEmpty($ownerToken);
        $this->asOperator();

        $this->patchJson("/api/platform/stores/{$storeId}/status", [
            'is_active' => false,
            'reason' => 'Akun tenant dinonaktifkan sementara',
        ])->assertOk()->assertJsonPath('data.is_active', false);

        Sanctum::actingAs(User::where('username', 'owner-client-01')->firstOrFail(), ['*']);
        $this->getJson('/api/auth/me')->assertForbidden();
        $this->getJson('/api/products')->assertForbidden();
        $this->assertDatabaseHas('stores', ['id' => $storeId, 'is_active' => 0]);
        $this->assertDatabaseHas('users', ['username' => 'owner-client-01', 'is_active' => 1]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'platform.store_status',
            'entity_id' => $storeId,
            'actor_id' => $this->operator->id,
            'store_id' => null,
        ]);

        $this->asOperator();
        $this->getJson('/api/platform/stores?status=inactive')->assertOk()->assertJsonPath('total', 1);
        $this->patchJson("/api/platform/stores/{$storeId}/status", ['is_active' => true])->assertOk();
        Sanctum::actingAs(User::where('username', 'owner-client-01')->firstOrFail(), ['*']);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('store.id', $storeId);
    }

    public function test_duplicate_tenant_or_owner_identity_is_rejected_without_partial_provisioning(): void
    {
        $this->asOperator();
        $this->postJson('/api/platform/stores', $this->tenantPayload())->assertCreated();

        $this->postJson('/api/platform/stores', $this->tenantPayload([
            'code' => 'CLIENT-02',
            'owner' => ['username' => 'owner-client-01'],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['owner.username']);

        $this->postJson('/api/platform/stores', $this->tenantPayload([
            'code' => 'CLIENT-01',
            'owner' => ['username' => 'owner-client-02'],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['code']);

        $this->assertSame(2, DB::table('stores')->count());
        $this->assertSame(1, DB::table('users')->where('username', 'owner-client-01')->count());
        // 13 pengaturan default dari TenantProvisioner::initialize().
        $this->assertSame(13, DB::table('settings')->where('store_id', DB::table('stores')->where('code', 'CLIENT-01')->value('id'))->count());
    }
}
