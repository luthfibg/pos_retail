<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class MigrationGate
{
    public function status(int $storeId): string
    {
        $status = DB::table('data_migrations')
            ->where('store_id', $storeId)
            ->value('status');

        return \is_string($status) ? $status : 'not_started';
    }

    public function isInProgress(int $storeId): bool
    {
        return $this->status($storeId) === 'in_progress';
    }
}
