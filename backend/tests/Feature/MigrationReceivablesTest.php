<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\MigrationReceivableService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\SeededTestCase;

class MigrationReceivablesTest extends SeededTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->signIn('Admin');
    }

    private function customer(string $number, ?string $archivedAt = null): int
    {
        return DB::table('customers')->insertGetId([
            'store_id' => $this->storeId(),
            'customer_no' => $number,
            'name' => "Debitur {$number}",
            'department' => 'Produksi',
            'archived_at' => $archivedAt,
            'created_by' => $this->admin->id,
        ]);
    }

    /** @return array<string, string> */
    private function profile(string $number, string $suffix): array
    {
        return [
            'customer_no' => $number,
            'ktp_no' => str_pad($suffix, 16, '0', STR_PAD_LEFT),
            'name' => "Debitur {$number}",
            'phone' => '08123456789',
            'address' => 'Alamat KTP',
            'domicile' => 'Alamat domisili',
            'company_name' => 'Perusahaan',
            'position' => 'Staf',
            'department' => 'Produksi',
            'employment_type' => 'permanent',
            'employment_start_date' => '2020-01-15',
            'hrd_name' => 'Nama HRD',
            'hrd_phone' => '08123456780',
            'supervisor_name' => 'Nama Atasan',
            'supervisor_phone' => '08123456781',
        ];
    }

    private function startMigration(): int
    {
        $this->postJson('/api/migration/start')->assertCreated();

        return (int) DB::table('data_migrations')->where('store_id', $this->storeId())->value('id');
    }

    public function test_only_active_non_archived_customers_can_be_selected_and_stage_mutations_clear_confirmation(): void
    {
        $this->startMigration();
        $active = $this->customer('REC-ACTIVE');
        $archived = $this->customer('REC-ARCHIVED', now()->toDateTimeString());

        $this->getJson('/api/migration/receivable-customers?q=REC-')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $active);

        $this->postJson('/api/migration/receivable-lines', ['items' => [
            ['customer_id' => $active, 'amount' => '125.50', 'credit_limit' => '0'],
            ['customer_id' => $archived, 'amount' => '50.00', 'credit_limit' => '0'],
        ]])->assertUnprocessable()->assertJsonValidationErrors(['items.1.customer_id']);
        $this->assertSame(0, DB::table('data_migration_receivable_lines')->count());

        $lineId = $this->postJson('/api/migration/receivable-lines', [
            'customer_id' => $active,
            'amount' => '125.50',
            'credit_limit' => '0',
        ])->assertCreated()
            ->assertJsonPath('data.0.amount', '125.50')
            ->assertJsonPath('data.0.credit_limit', '0.00')
            ->json('data.0.id');
        $this->postJson('/api/migration/receivables/confirm')
            ->assertOk()
            ->assertJsonPath('data.state', 'confirmed');

        $this->patchJson("/api/migration/receivable-lines/{$lineId}", ['amount' => '200.00', 'credit_limit' => '125.00'])
            ->assertOk()
            ->assertJsonPath('data.amount', '200.00')
            ->assertJsonPath('data.credit_limit', '125.00');
        $this->getJson('/api/migration/status')
            ->assertOk()
            ->assertJsonPath('data.stages.3.state', 'draft');

        $this->deleteJson("/api/migration/receivable-lines/{$lineId}")
            ->assertOk()
            ->assertJsonPath('data.deleted', 1);
        $this->assertSame(0, DB::table('customer_opening_receivables')->count());
        $this->assertNotContains($archived, $this->getJson('/api/migration/receivable-customers?q=REC-')->json('data.*.id'));
    }

    public function test_import_preview_blocks_invalid_customers_and_import_is_all_or_nothing(): void
    {
        $this->startMigration();
        $active = $this->customer('REC-IMPORT-ACTIVE');
        $archived = $this->customer('REC-IMPORT-ARCHIVED', now()->toDateTimeString());
        $rows = [
            ['line' => 2, ...$this->profile('REC-IMPORT-ACTIVE', '1001'), 'amount' => '10.25', 'credit_limit' => '0'],
            ['line' => 8, ...$this->profile('REC-IMPORT-ARCHIVED', '1002'), 'amount' => '20.00', 'credit_limit' => '0'],
        ];

        $this->postJson('/api/migration/receivable-lines/import-preview', ['rows' => $rows])
            ->assertOk()
            ->assertJsonPath('data.valid', false)
            ->assertJsonPath('data.rows.0.customer.id', $active)
            ->assertJsonPath('data.rows.1.customer', null)
            ->assertJsonPath('data.errors.0.line', 8);

        $this->postJson('/api/migration/receivable-lines/import', ['rows' => $rows])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rows.1.customer_no']);
        $this->assertSame(0, DB::table('data_migration_receivable_lines')->count());

        $this->postJson('/api/migration/receivable-lines/import', ['rows' => [
            ['line' => 2, ...$this->profile('REC-IMPORT-ACTIVE', '1001'), 'amount' => '10.25', 'credit_limit' => '0'],
        ]])->assertCreated()
            ->assertJsonPath('data.summary.line_count', 1)
            ->assertJsonPath('data.summary.total', '10.25');
        $this->assertSame(0, DB::table('customer_opening_receivables')->count());
    }

    public function test_new_debtor_profile_stays_in_draft_until_atomic_receivable_posting(): void
    {
        $migrationId = $this->startMigration();
        $profile = $this->profile('REC-MIGRATED-NEW', '2001');
        $line = $this->postJson('/api/migration/receivable-lines', [
            'items' => [array_merge($profile, ['amount' => '275.50', 'credit_limit' => '450.00'])],
        ])->assertCreated()
            ->assertJsonPath('data.0.customer_id', null)
            ->assertJsonPath('data.0.is_new_customer', true)
            ->assertJsonPath('data.0.hrd_name', 'Nama HRD')
            ->assertJsonPath('data.0.supervisor_name', 'Nama Atasan')
            ->json('data.0');

        $csvProfile = $this->profile('REC-MIGRATED-CSV', '2002');
        $csvRows = [['line' => 2, ...$csvProfile, 'amount' => '75.00', 'credit_limit' => '0']];
        $this->postJson('/api/migration/receivable-lines/import-preview', ['rows' => $csvRows])
            ->assertOk()
            ->assertJsonPath('data.valid', true)
            ->assertJsonPath('data.rows.0.is_new_customer', true)
            ->assertJsonPath('data.rows.0.profile.hrd_name', 'Nama HRD');
        $this->postJson('/api/migration/receivable-lines/import', ['rows' => $csvRows])
            ->assertCreated()
            ->assertJsonPath('data.items.0.is_new_customer', true);

        $this->assertDatabaseMissing('customers', [
            'store_id' => $this->storeId(),
            'customer_no' => $profile['customer_no'],
        ]);
        $this->assertDatabaseMissing('customers', [
            'store_id' => $this->storeId(),
            'customer_no' => $csvProfile['customer_no'],
        ]);
        $this->assertDatabaseHas('data_migration_receivable_lines', [
            'id' => $line['id'],
            'customer_no' => $profile['customer_no'],
            'ktp_no' => $profile['ktp_no'],
            'hrd_phone' => $profile['hrd_phone'],
            'supervisor_phone' => $profile['supervisor_phone'],
        ]);

        $this->patchJson("/api/migration/receivable-lines/{$line['id']}", [
            'amount' => '300.00',
            'credit_limit' => '450.00',
            'name' => 'Nama Debitur Diperbarui',
            ...array_diff_key($profile, ['name' => true]),
        ])->assertOk()
            ->assertJsonPath('data.name', 'Nama Debitur Diperbarui')
            ->assertJsonPath('data.amount', '300.00');

        $this->postJson('/api/migration/receivables/confirm')->assertOk();
        $result = DB::transaction(fn () => app(MigrationReceivableService::class)->postReceivables(
            $this->admin,
            $this->storeId(),
            $migrationId,
            '2026-01-15',
        ));

        $customerId = (int) DB::table('customers')
            ->where('store_id', $this->storeId())
            ->where('customer_no', $profile['customer_no'])
            ->value('id');
        $this->assertGreaterThan(0, $customerId);
        $this->assertDatabaseHas('customers', [
            'id' => $customerId,
            'ktp_no' => $profile['ktp_no'],
            'hrd_name' => $profile['hrd_name'],
            'supervisor_name' => $profile['supervisor_name'],
            'name' => 'Nama Debitur Diperbarui',
        ]);
        $this->assertDatabaseHas('customer_opening_receivables', [
            'migration_id' => $migrationId,
            'customer_id' => $customerId,
            'amount' => '300.00',
            'cutover_date' => '2026-01-15',
        ]);
        $this->assertDatabaseHas('customer_credit_limits', [
            'customer_id' => $customerId,
            'limit_amount' => '450.00',
        ]);
        $this->assertSame(2, $result['customer_count']);
        $this->assertSame('375.00', $result['total']);
    }

    public function test_empty_stage_requires_explicit_confirmation_and_post_revalidates_archived_customers(): void
    {
        $migrationId = $this->startMigration();
        $customer = $this->customer('REC-POST');

        $this->postJson('/api/migration/receivables/confirm')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['empty']);
        $this->postJson('/api/migration/receivables/confirm', ['empty' => true])
            ->assertOk()
            ->assertJsonPath('data.state', 'confirmed');

        $this->postJson('/api/migration/receivable-lines', [
            'customer_id' => $customer,
            'amount' => '500.00',
            'credit_limit' => '0',
        ])->assertCreated();
        $this->getJson('/api/migration/status')
            ->assertOk()
            ->assertJsonPath('data.stages.3.state', 'draft');

        try {
            DB::transaction(fn () => app(MigrationReceivableService::class)->postReceivables(
                $this->admin,
                $this->storeId(),
                $migrationId,
                '2026-01-15',
            ));
            $this->fail('Posting must require a confirmed stage.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
        $this->postJson('/api/migration/receivables/confirm')
            ->assertOk()
            ->assertJsonPath('data.state', 'confirmed');
        DB::table('customers')->where('id', $customer)->update(['archived_at' => now()]);
        try {
            DB::transaction(fn () => app(MigrationReceivableService::class)->postReceivables(
                $this->admin,
                $this->storeId(),
                $migrationId,
                '2026-01-15',
            ));
            $this->fail('Posting must reject customers that are archived.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
        $this->assertSame(0, DB::table('customer_opening_receivables')->count());

        DB::table('customers')->where('id', $customer)->update(['archived_at' => null]);
        $result = DB::transaction(fn () => app(MigrationReceivableService::class)->postReceivables(
            $this->admin,
            $this->storeId(),
            $migrationId,
            '2026-01-15',
        ));
        $this->assertSame(1, $result['customer_count']);
        $this->assertSame('500.00', $result['total']);
        $this->assertDatabaseHas('customer_opening_receivables', [
            'migration_id' => $migrationId,
            'customer_id' => $customer,
            'amount' => '500.00',
            'cutover_date' => '2026-01-15',
        ]);

        try {
            DB::transaction(fn () => app(MigrationReceivableService::class)->postReceivables(
                $this->admin,
                $this->storeId(),
                $migrationId,
                '2026-01-15',
            ));
            $this->fail('Posting the same migration twice must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
        $this->assertSame(1, DB::table('customer_opening_receivables')->count());
    }
}
