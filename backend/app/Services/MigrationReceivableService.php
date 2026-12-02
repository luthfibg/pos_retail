<?php

namespace App\Services;

use App\Models\User;
use App\Support\Decimal;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use LogicException;

class MigrationReceivableService
{
    public function __construct(
        private MigrationService $migration,
        private AuditLogger $audit,
        private CustomerService $customers,
    ) {}

    /** @param array<string, mixed> $filters */
    public function list(int $storeId, array $filters, int $perPage): LengthAwarePaginator
    {
        $migrationId = (int) (DB::table('data_migrations')->where('store_id', $storeId)->value('id') ?? 0);
        $query = $this->lineQuery($migrationId);

        if (! empty($filters['q'])) {
            $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string) $filters['q']);
            $query->where(function (Builder $builder) use ($term): void {
                $builder->where('customers.name', 'like', "%{$term}%")
                    ->orWhere('customers.customer_no', 'like', "{$term}%")
                    ->orWhere('lines.name', 'like', "%{$term}%")
                    ->orWhere('lines.customer_no', 'like', "{$term}%");
            });
        }

        return $query->orderBy('lines.id')->paginate($perPage)->through(
            fn (object $line): array => $this->presentLine($line),
        );
    }

    /** @param array<string, mixed> $filters
     */
    public function customers(int $storeId, array $filters, int $perPage): LengthAwarePaginator
    {
        $term = trim((string) ($filters['q'] ?? ''));
        $query = DB::table('customers')
            ->where('store_id', $storeId)
            ->whereNull('archived_at')
            ->when($term !== '', function (Builder $builder) use ($term): void {
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
                $builder->where(function (Builder $search) use ($escaped): void {
                    $search->where('name', 'like', "%{$escaped}%")
                        ->orWhere('customer_no', 'like', "{$escaped}%");
                });
            })
            ->orderBy('name')
            ->select(['id', 'customer_no', 'name', 'department']);

        return $query->paginate($perPage)->through(static fn (object $customer): array => [
            'id' => (int) $customer->id,
            'customer_no' => $customer->customer_no,
            'name' => $customer->name,
            'department' => $customer->department,
        ]);
    }

    /** @return array<string, int|string> */
    public function summary(int $storeId): array
    {
        $migrationId = (int) (DB::table('data_migrations')->where('store_id', $storeId)->value('id') ?? 0);
        $summary = DB::table('data_migration_receivable_lines')
            ->where('migration_id', $migrationId)
            ->selectRaw('COUNT(*) as line_count, COALESCE(SUM(amount), 0) as total')
            ->first();

        return [
            'line_count' => (int) ($summary->line_count ?? 0),
            'total' => Decimal::moneyString(Decimal::money((string) ($summary->total ?? '0'))),
        ];
    }

    /** @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public function create(User $actor, int $storeId, array $items): array
    {
        return DB::transaction(function () use ($actor, $storeId, $items): array {
            $migration = $this->lockInProgressMigration($storeId);
            $normalized = $this->validateItems($storeId, (int) $migration->id, array_values($items));
            if ($normalized['errors'] !== []) {
                throw ValidationException::withMessages($normalized['errors']);
            }

            $ids = $this->insertLines((int) $migration->id, $normalized['items']);
            $this->resetConfirmation($actor, $migration, 'create', ['line_ids' => $ids]);

            return $this->linesByIds((int) $migration->id, $ids);
        });
    }

    /** @return array<string, mixed> */
    public function update(User $actor, int $storeId, int $lineId, array $attributes): array
    {
        return DB::transaction(function () use ($actor, $storeId, $lineId, $attributes): array {
            $migration = $this->lockInProgressMigration($storeId);
            $line = DB::table('data_migration_receivable_lines')
                ->where('migration_id', $migration->id)
                ->where('id', $lineId)
                ->lockForUpdate()
                ->first();
            abort_if($line === null, 404);

            $updates = [
                'amount' => $this->normalizeAmount((string) $attributes['amount']),
                'credit_limit' => $this->normalizeCreditLimit((string) $attributes['credit_limit']),
            ];
            if ($line->customer_id === null) {
                $profile = array_intersect_key($attributes, array_flip($this->profileFields()));
                if ($profile !== []) {
                    $this->assertProfileAvailable($storeId, (int) $migration->id, $lineId, $profile);
                    $updates += $profile;
                }
            } elseif (array_intersect_key($attributes, array_flip($this->profileFields())) !== []) {
                throw ValidationException::withMessages([
                    'profile' => ['Data debitur master tidak dapat diubah dari halaman migrasi.'],
                ]);
            }
            DB::table('data_migration_receivable_lines')->where('id', $lineId)->update($updates);
            $this->resetConfirmation($actor, $migration, 'update', ['line_id' => $lineId]);

            return $this->linesByIds((int) $migration->id, [$lineId])[0];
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
            $found = DB::table('data_migration_receivable_lines')
                ->where('migration_id', $migration->id)
                ->whereIn('id', $ids)
                ->lockForUpdate()
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();
            abort_if(count($found) !== count($ids), 404);

            DB::table('data_migration_receivable_lines')->whereIn('id', $ids)->delete();
            $this->resetConfirmation($actor, $migration, 'delete', ['line_ids' => $ids]);
        });
    }

    /** @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    public function importPreview(int $storeId, array $rows): array
    {
        return DB::transaction(function () use ($storeId, $rows): array {
            $migration = $this->lockInProgressMigration($storeId);
            $prepared = $this->prepareImport($storeId, (int) $migration->id, array_values($rows));

            return $this->presentImportPreview($rows, $prepared);
        });
    }

    /** @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function import(User $actor, int $storeId, array $rows): array
    {
        return DB::transaction(function () use ($actor, $storeId, $rows): array {
            $migration = $this->lockInProgressMigration($storeId);
            $prepared = $this->prepareImport($storeId, (int) $migration->id, array_values($rows));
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
            $lineCount = (int) DB::table('data_migration_receivable_lines')
                ->where('migration_id', $migration->id)
                ->count();

            if ($lineCount === 0 && ! $empty) {
                throw ValidationException::withMessages([
                    'empty' => ['Isi minimal satu saldo atau nyatakan tidak ada piutang awal.'],
                ]);
            }
            if ($lineCount > 0 && $empty) {
                throw ValidationException::withMessages([
                    'empty' => ['Pernyataan tidak ada piutang awal hanya dapat dipakai bila tabel kosong.'],
                ]);
            }

            if ($migration->receivables_confirmed_at === null) {
                $confirmedAt = now();
                DB::table('data_migrations')->where('id', $migration->id)->update([
                    'receivables_confirmed_at' => $confirmedAt,
                ]);
                $this->audit->log(
                    'migration.stage_confirm',
                    'data_migration',
                    (int) $migration->id,
                    after: [
                        'stage' => 'receivables',
                        'state' => 'confirmed',
                        'empty' => $lineCount === 0,
                        'line_count' => $lineCount,
                        'total' => $this->summary($storeId)['total'],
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

    /** @return array{line_count: int, customer_count: int, total: string, cutover_date: string, credit_limits: list<array{customer_id: int, previous_record_id: int|null, migration_record_id: int, migration_limit: string}>} */
    public function postReceivables(User $actor, int $storeId, int $migrationId, string $cutoverDate): array
    {
        $migration = DB::table('data_migrations')
            ->where('id', $migrationId)
            ->where('store_id', $storeId)
            ->lockForUpdate()
            ->first();
        $this->migration->assertInProgress($storeId);

        if ($migration === null || $migration->receivables_confirmed_at === null) {
            throw ValidationException::withMessages([
                'status' => ['Tahap piutang awal belum dikonfirmasi.'],
            ])->status(409);
        }
        if (DB::table('customer_opening_receivables')->where('migration_id', $migrationId)->exists()) {
            throw ValidationException::withMessages([
                'status' => ['Saldo awal piutang migrasi ini sudah diposting.'],
            ])->status(409);
        }

        $lines = DB::table('data_migration_receivable_lines')
            ->where('migration_id', $migrationId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $customerIds = $lines->whereNotNull('customer_id')->pluck('customer_id')->map(fn ($id): int => (int) $id)->all();
        $customers = $this->eligibleCustomers($storeId, $customerIds)->keyBy('id');

        if ($customers->count() !== count($customerIds)) {
            throw ValidationException::withMessages([
                'status' => ['Ada debitur yang tidak lagi aktif atau tidak ditemukan di toko ini. Periksa kembali tahap piutang.'],
            ])->status(409);
        }

        $total = 0;
        $createdCustomers = [];
        $creditLimits = [];
        foreach ($lines as $line) {
            $amount = Decimal::money((string) $line->amount);
            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'status' => ['Nominal saldo piutang harus lebih dari nol.'],
                ])->status(409);
            }
            $total += $amount;
            $customerId = $line->customer_id === null
                ? $this->createCustomerFromProfile($actor, $storeId, $migrationId, $line, $createdCustomers)
                : (int) $line->customer_id;
            if ($line->customer_id !== null && ! $customers->has($customerId)) {
                throw ValidationException::withMessages([
                    'status' => ['Ada debitur yang tidak lagi aktif atau tidak ditemukan di toko ini. Periksa kembali tahap piutang.'],
                ])->status(409);
            }
            if ($line->customer_id === null) {
                DB::table('data_migration_receivable_lines')->where('id', $line->id)->update([
                    'customer_id' => $customerId,
                    'customer_created_by_migration' => true,
                ]);
            }
            DB::table('customer_opening_receivables')->insert([
                'store_id' => $storeId,
                'migration_id' => $migrationId,
                'customer_id' => $customerId,
                'amount' => Decimal::moneyString($amount),
                'cutover_date' => $cutoverDate,
                'created_at' => now(),
            ]);

            $previousLimit = DB::table('customer_credit_limits')
                ->where('customer_id', $customerId)
                ->orderByDesc('effective_from')
                ->orderByDesc('id')
                ->first(['id']);
            $this->customers->setLimit(
                $actor,
                $storeId,
                $customerId,
                (string) $line->credit_limit,
                'Batas kredit awal migrasi',
                false,
            );
            $migrationLimit = DB::table('customer_credit_limits')
                ->where('customer_id', $customerId)
                ->orderByDesc('effective_from')
                ->orderByDesc('id')
                ->first(['id', 'limit_amount']);
            if ($migrationLimit === null) {
                throw new LogicException('Customer credit limit disappeared while posting migration.');
            }
            $creditLimits[] = [
                'customer_id' => $customerId,
                'previous_record_id' => $previousLimit === null ? null : (int) $previousLimit->id,
                'migration_record_id' => (int) $migrationLimit->id,
                'migration_limit' => Decimal::moneyString(Decimal::money((string) $migrationLimit->limit_amount)),
            ];
        }

        return [
            'line_count' => $lines->count(),
            'customer_count' => $lines->count(),
            'total' => Decimal::moneyString($total),
            'cutover_date' => $cutoverDate,
            'credit_limits' => $creditLimits,
        ];
    }

    /** @return array{items: list<array<string, mixed>>, errors: array<string, list<string>>} */
    private function validateItems(int $storeId, int $migrationId, array $items): array
    {
        $customerIds = array_values(array_unique(array_map(
            static fn (array $item): int => (int) ($item['customer_id'] ?? 0),
            array_filter($items, static fn (array $item): bool => ! empty($item['customer_id'])),
        )));
        $customers = $this->eligibleCustomers($storeId, $customerIds)->keyBy('id');
        $existing = DB::table('data_migration_receivable_lines')
            ->where('migration_id', $migrationId)
            ->get(['customer_id', 'customer_no', 'ktp_no']);
        $seen = [];
        foreach ($existing as $line) {
            if ($line->customer_id !== null) {
                $seen['id:'.(int) $line->customer_id] = true;
            }
            if ($line->customer_no !== null) {
                $seen['no:'.strtolower($line->customer_no)] = true;
            }
            if ($line->ktp_no !== null) {
                $seen['ktp:'.$line->ktp_no] = true;
            }
        }

        $normalized = [];
        $errors = [];
        foreach ($items as $index => $item) {
            $amount = (string) $item['amount'];
            $line = isset($item['line']) ? (int) $item['line'] : null;

            if (! empty($item['customer_id'])) {
                $customerId = (int) $item['customer_id'];
                $customer = $customers->get($customerId);
                if ($customer === null) {
                    $this->addError($errors, "items.{$index}.customer_id", 'Debitur aktif tidak ditemukan di toko ini.', $line);

                    continue;
                }
                if (isset($seen['id:'.$customerId])) {
                    $this->addError($errors, "items.{$index}.customer_id", 'Debitur sudah memiliki baris saldo awal.', $line);

                    continue;
                }
                $seen['id:'.$customerId] = true;
                $profile = null;
            } else {
                $profile = array_intersect_key($item, array_flip($this->profileFields()));
                $profileErrors = Validator::make($profile, $this->profileRules())->errors()->messages();
                if ($profileErrors !== []) {
                    foreach ($profileErrors as $field => $messages) {
                        foreach ($messages as $message) {
                            $this->addError($errors, "items.{$index}.{$field}", $message, $line);
                        }
                    }

                    continue;
                }
                $numberKey = 'no:'.strtolower((string) $profile['customer_no']);
                $ktpKey = 'ktp:'.(string) $profile['ktp_no'];
                if (isset($seen[$numberKey]) || isset($seen[$ktpKey])) {
                    $this->addError($errors, "items.{$index}.customer_no", 'Nomor debitur atau KTP duplikat dalam data migrasi.', $line);

                    continue;
                }
                if ($this->masterProfileExists($storeId, $profile)) {
                    $this->addError($errors, "items.{$index}.customer_no", 'Nomor debitur atau KTP sudah digunakan di master debitur. Pilih debitur yang sudah ada.', $line);

                    continue;
                }
                $seen[$numberKey] = true;
                $seen[$ktpKey] = true;
                $customer = null;
                $customerId = null;
            }

            try {
                $money = $this->normalizeAmount($amount);
            } catch (\InvalidArgumentException) {
                $this->addError($errors, "items.{$index}.amount", 'Nominal harus lebih dari nol dan maksimal dua desimal.', $line);

                continue;
            }
            try {
                $creditLimit = $this->normalizeCreditLimit((string) ($item['credit_limit'] ?? ''));
            } catch (\InvalidArgumentException) {
                $this->addError($errors, "items.{$index}.credit_limit", 'Batas kredit wajib diisi, tidak boleh negatif, dan maksimal dua desimal.', $line);

                continue;
            }

            $normalized[] = [
                'customer_id' => $customerId,
                'profile' => $profile,
                'amount' => $money,
                'credit_limit' => $creditLimit,
                '_index' => (int) ($item['_index'] ?? $index),
                'line' => $line,
                'customer' => $customer,
            ];
        }

        return ['items' => $normalized, 'errors' => $errors];
    }

    /** @param list<array<string, mixed>> $rows
     * @return array{items: list<array<string, mixed>>, errors: array<string, list<string>>, customers: array<int, object>}
     */
    private function prepareImport(int $storeId, int $migrationId, array $rows): array
    {
        $customerNumbers = array_values(array_unique(array_map(
            static fn (array $row): string => trim((string) $row['customer_no']),
            $rows,
        )));
        $customers = DB::table('customers')
            ->where('store_id', $storeId)
            ->whereIn('customer_no', $customerNumbers)
            ->get(['id', 'customer_no', 'name', 'department', 'archived_at'])
            ->keyBy(static fn (object $customer): string => strtolower($customer->customer_no));

        $existing = DB::table('data_migration_receivable_lines')
            ->where('migration_id', $migrationId)
            ->get(['customer_id', 'customer_no', 'ktp_no']);
        $seen = [];
        foreach ($existing as $line) {
            if ($line->customer_id !== null) {
                $seen['id:'.(int) $line->customer_id] = true;
            }
            if ($line->customer_no !== null) {
                $seen['no:'.strtolower($line->customer_no)] = true;
            }
            if ($line->ktp_no !== null) {
                $seen['ktp:'.$line->ktp_no] = true;
            }
        }
        $errors = [];
        $items = [];
        $matched = [];

        foreach ($rows as $index => $row) {
            $line = (int) $row['line'];
            $number = trim((string) $row['customer_no']);
            $customer = $customers->get(strtolower($number));
            $profile = array_intersect_key($row, array_flip($this->profileFields()));
            $profileErrors = Validator::make($profile, $this->profileRules())->errors()->messages();
            if ($profileErrors !== []) {
                foreach ($profileErrors as $field => $messages) {
                    foreach ($messages as $message) {
                        $this->addError($errors, "rows.{$index}.{$field}", $message, $line);
                    }
                }

                continue;
            }

            if ($customer !== null && $customer->archived_at !== null) {
                $this->addError($errors, "rows.{$index}.customer_no", 'Nomor debitur sudah diarsipkan dan tidak dapat digunakan.', $line);

                continue;
            }
            if ($customer !== null) {
                $customerId = (int) $customer->id;
                $customerKey = 'id:'.$customerId;
                if (isset($seen[$customerKey])) {
                    $this->addError($errors, "rows.{$index}.customer_no", 'Debitur duplikat atau sudah memiliki saldo awal.', $line);

                    continue;
                }
                $seen[$customerKey] = true;
                $matched[$index] = $customer;
            } else {
                $numberKey = 'no:'.strtolower($number);
                $ktpKey = 'ktp:'.(string) $profile['ktp_no'];
                if (isset($seen[$numberKey]) || isset($seen[$ktpKey]) || $this->masterProfileExists($storeId, $profile)) {
                    $this->addError($errors, "rows.{$index}.customer_no", 'Nomor debitur atau KTP sudah digunakan atau duplikat dalam data migrasi.', $line);

                    continue;
                }
                $seen[$numberKey] = true;
                $seen[$ktpKey] = true;
            }

            try {
                $amount = $this->normalizeAmount((string) $row['amount']);
            } catch (\InvalidArgumentException) {
                $this->addError($errors, "rows.{$index}.amount", 'Nominal harus lebih dari nol dan maksimal dua desimal.', $line);

                continue;
            }
            try {
                $creditLimit = $this->normalizeCreditLimit((string) ($row['credit_limit'] ?? ''));
            } catch (\InvalidArgumentException) {
                $this->addError($errors, "rows.{$index}.credit_limit", 'Batas kredit wajib diisi, tidak boleh negatif, dan maksimal dua desimal.', $line);

                continue;
            }

            $items[] = [
                'customer_id' => $customer === null ? null : (int) $customer->id,
                'profile' => $customer === null ? $profile : null,
                'amount' => $amount,
                'credit_limit' => $creditLimit,
                '_index' => $index,
                'line' => $line,
                'customer' => $customer,
            ];
        }

        return ['items' => $items, 'errors' => $errors, 'customers' => $matched];
    }

    /** @param list<array<string, mixed>> $sourceRows
     * @param  array{items: list<array<string, mixed>>, errors: array<string, list<string>>, customers: array<int, object>}  $prepared
     * @return array<string, mixed>
     */
    private function presentImportPreview(array $sourceRows, array $prepared): array
    {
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
                'message' => preg_replace('/^Baris \d+: /', '', $message),
            ];
        }

        $errorsByIndex = [];
        foreach ($errors as $error) {
            $errorsByIndex[$error['index']][] = [
                'field' => $error['field'],
                'message' => $error['message'],
            ];
        }

        $rows = [];
        foreach (array_values($sourceRows) as $index => $row) {
            $number = trim((string) $row['customer_no']);
            $customer = $prepared['customers'][$index] ?? null;
            $rows[] = [
                'line' => (int) $row['line'],
                'customer_no' => $number,
                'customer' => $customer === null ? null : [
                    'id' => (int) $customer->id,
                    'customer_no' => $customer->customer_no,
                    'name' => $customer->name,
                    'department' => $customer->department,
                ],
                'is_new_customer' => $customer === null,
                'profile' => array_intersect_key($row, array_flip($this->profileFields())),
                'amount' => (string) $row['amount'],
                'credit_limit' => (string) $row['credit_limit'],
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

    /** @param list<int> $customerIds
     * @return Collection<int, object>
     */
    private function eligibleCustomers(int $storeId, array $customerIds)
    {
        if ($customerIds === []) {
            return collect();
        }

        return DB::table('customers')
            ->where('store_id', $storeId)
            ->whereNull('archived_at')
            ->whereIn('id', $customerIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'customer_no', 'name', 'department'])
            ->keyBy('id');
    }

    /** @return list<string> */
    private function profileFields(): array
    {
        return [
            'customer_no',
            'ktp_no',
            'name',
            'phone',
            'address',
            'domicile',
            'company_name',
            'position',
            'department',
            'employment_type',
            'employment_start_date',
            'hrd_name',
            'hrd_phone',
            'supervisor_name',
            'supervisor_phone',
        ];
    }

    /** @return array<string, list<string>> */
    private function profileRules(): array
    {
        return [
            'customer_no' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9._\-\/]+$/'],
            'ktp_no' => ['required', 'digits:16'],
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['required', 'string', 'max:30', 'regex:/^[+0-9()\-\s]{6,30}$/'],
            'address' => ['required', 'string', 'max:1000'],
            'domicile' => ['required', 'string', 'max:1000'],
            'company_name' => ['required', 'string', 'max:190'],
            'position' => ['required', 'string', 'max:100'],
            'department' => ['required', 'string', 'max:100'],
            'employment_type' => ['required', 'in:permanent,contract'],
            'employment_start_date' => ['required', 'date_format:Y-m-d'],
            'hrd_name' => ['required', 'string', 'max:150'],
            'hrd_phone' => ['required', 'string', 'max:30', 'regex:/^[+0-9()\-\s]{6,30}$/'],
            'supervisor_name' => ['required', 'string', 'max:150'],
            'supervisor_phone' => ['required', 'string', 'max:30', 'regex:/^[+0-9()\-\s]{6,30}$/'],
        ];
    }

    /** @param array<string, mixed> $profile */
    private function masterProfileExists(int $storeId, array $profile): bool
    {
        return DB::table('customers')
            ->where('store_id', $storeId)
            ->where(function (Builder $query) use ($profile): void {
                $query->where('customer_no', $profile['customer_no'])
                    ->orWhere('ktp_no', $profile['ktp_no']);
            })
            ->exists();
    }

    /** @param array<string, mixed> $profile */
    private function assertProfileAvailable(int $storeId, int $migrationId, int $lineId, array $profile): void
    {
        $validator = Validator::make($profile, $this->profileRules());
        if ($validator->fails()) {
            throw ValidationException::withMessages($validator->errors()->messages());
        }

        if ($this->masterProfileExists($storeId, $profile)) {
            throw ValidationException::withMessages([
                'customer_no' => ['Nomor debitur atau KTP sudah digunakan di master debitur.'],
            ]);
        }

        $duplicate = DB::table('data_migration_receivable_lines')
            ->where('migration_id', $migrationId)
            ->where('id', '!=', $lineId)
            ->where(function (Builder $query) use ($profile): void {
                $query->where('customer_no', $profile['customer_no'])
                    ->orWhere('ktp_no', $profile['ktp_no']);
            })
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages([
                'customer_no' => ['Nomor debitur atau KTP sudah digunakan di data migrasi ini.'],
            ]);
        }
    }

    /** @param array<string, int> $createdCustomers */
    private function createCustomerFromProfile(User $actor, int $storeId, int $migrationId, object $line, array &$createdCustomers): int
    {
        $profile = [];
        foreach ($this->profileFields() as $field) {
            $profile[$field] = $line->{$field};
        }
        $validator = Validator::make($profile, $this->profileRules());
        if ($validator->fails() || $this->masterProfileExists($storeId, $profile)) {
            throw ValidationException::withMessages([
                'status' => ['Profil debitur migrasi tidak valid atau nomor debitur/KTP sudah digunakan. Periksa kembali tahap piutang.'],
            ])->status(409);
        }

        $numberKey = 'no:'.strtolower((string) $profile['customer_no']);
        $ktpKey = 'ktp:'.(string) $profile['ktp_no'];
        if (isset($createdCustomers[$numberKey]) || isset($createdCustomers[$ktpKey])) {
            throw ValidationException::withMessages([
                'status' => ['Ada profil debitur duplikat pada tahap piutang. Periksa kembali data migrasi.'],
            ])->status(409);
        }

        $customerId = (int) DB::table('customers')->insertGetId(array_merge($profile, [
            'store_id' => $storeId,
            'created_by' => $actor->getKey(),
        ]));
        $createdCustomers[$numberKey] = $customerId;
        $createdCustomers[$ktpKey] = $customerId;
        $this->audit->log(
            'customer.create',
            'customer',
            $customerId,
            after: [
                'customer_no' => $profile['customer_no'],
                'name' => $profile['name'],
                'department' => $profile['department'],
                'source' => 'migration_receivables',
                'migration_id' => $migrationId,
            ],
            actorId: (int) $actor->getKey(),
            storeId: $storeId,
        );

        return $customerId;
    }

    private function lineQuery(int $migrationId): Builder
    {
        return DB::table('data_migration_receivable_lines as lines')
            ->leftJoin('customers', 'customers.id', '=', 'lines.customer_id')
            ->where('lines.migration_id', $migrationId)
            ->selectRaw('
                lines.id,
                lines.customer_id,
                lines.amount,
                lines.credit_limit,
                lines.created_at,
                COALESCE(customers.customer_no, lines.customer_no) as customer_no,
                COALESCE(customers.ktp_no, lines.ktp_no) as ktp_no,
                COALESCE(customers.name, lines.name) as name,
                COALESCE(customers.phone, lines.phone) as phone,
                COALESCE(customers.address, lines.address) as address,
                COALESCE(customers.domicile, lines.domicile) as domicile,
                COALESCE(customers.company_name, lines.company_name) as company_name,
                COALESCE(customers.position, lines.position) as position,
                COALESCE(customers.department, lines.department) as department,
                COALESCE(customers.employment_type, lines.employment_type) as employment_type,
                COALESCE(customers.employment_start_date, lines.employment_start_date) as employment_start_date,
                COALESCE(customers.hrd_name, lines.hrd_name) as hrd_name,
                COALESCE(customers.hrd_phone, lines.hrd_phone) as hrd_phone,
                COALESCE(customers.supervisor_name, lines.supervisor_name) as supervisor_name,
                COALESCE(customers.supervisor_phone, lines.supervisor_phone) as supervisor_phone
            ');
    }

    /** @return array<string, mixed> */
    private function presentLine(object $line): array
    {
        return [
            'id' => (int) $line->id,
            'customer_id' => $line->customer_id === null ? null : (int) $line->customer_id,
            'is_new_customer' => $line->customer_id === null,
            'customer_no' => $line->customer_no,
            'ktp_no' => $line->ktp_no,
            'name' => $line->name,
            'phone' => $line->phone,
            'address' => $line->address,
            'domicile' => $line->domicile,
            'company_name' => $line->company_name,
            'position' => $line->position,
            'department' => $line->department,
            'employment_type' => $line->employment_type,
            'employment_start_date' => $line->employment_start_date,
            'hrd_name' => $line->hrd_name,
            'hrd_phone' => $line->hrd_phone,
            'supervisor_name' => $line->supervisor_name,
            'supervisor_phone' => $line->supervisor_phone,
            'amount' => Decimal::moneyString(Decimal::money((string) $line->amount)),
            'credit_limit' => Decimal::moneyString(Decimal::money((string) $line->credit_limit)),
            'created_at' => $line->created_at,
        ];
    }

    /** @param list<array<string, mixed>> $items
     * @return list<int>
     */
    private function insertLines(int $migrationId, array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            $ids[] = (int) DB::table('data_migration_receivable_lines')->insertGetId(array_merge([
                'migration_id' => $migrationId,
                'customer_id' => $item['customer_id'],
            ], $item['profile'] ?? [], [
                'amount' => $item['amount'],
                'credit_limit' => $item['credit_limit'],
                'created_at' => now(),
            ]));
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
            'receivables_confirmed_at' => null,
        ]);
        $this->audit->log(
            'migration.stage_save',
            'data_migration',
            (int) $migration->id,
            before: [
                'stage' => 'receivables',
                'state' => $migration->receivables_confirmed_at === null ? 'draft' : 'confirmed',
            ],
            after: ['stage' => 'receivables', 'state' => 'draft', 'operation' => $operation] + $details,
            actorId: (int) $actor->getKey(),
            storeId: (int) $migration->store_id,
        );
    }

    private function normalizeAmount(string $amount): string
    {
        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $amount)) {
            throw new \InvalidArgumentException('Invalid receivable amount.');
        }

        $units = Decimal::money($amount);
        if ($units <= 0 || $units > Decimal::money('999999999999')) {
            throw new \InvalidArgumentException('Receivable amount is outside the allowed range.');
        }

        return Decimal::moneyString($units);
    }

    private function normalizeCreditLimit(string $amount): string
    {
        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $amount)) {
            throw new \InvalidArgumentException('Invalid credit limit.');
        }

        $units = Decimal::money($amount);
        if ($units < 0 || $units > Decimal::money('999999999999')) {
            throw new \InvalidArgumentException('Credit limit is outside the allowed range.');
        }

        return Decimal::moneyString($units);
    }

    /** @param array<string, list<string>> $errors */
    private function addError(array &$errors, string $key, string $message, ?int $line = null): void
    {
        $errors[$key][] = $line === null ? $message : "Baris {$line}: {$message}";
    }
}
