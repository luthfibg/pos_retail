<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $permissionId = DB::table('permissions')
            ->where('code', 'migration.authorize')
            ->value('id');
        $adminRoleId = DB::table('roles')
            ->where('name', 'Admin')
            ->value('id');

        if ($permissionId !== null && $adminRoleId !== null) {
            DB::table('role_permissions')->insertOrIgnore([
                'role_id' => (int) $adminRoleId,
                'permission_id' => (int) $permissionId,
            ]);
        }
    }

    public function down(): void
    {
        $permissionId = DB::table('permissions')
            ->where('code', 'migration.authorize')
            ->value('id');
        $adminRoleId = DB::table('roles')
            ->where('name', 'Admin')
            ->value('id');

        if ($permissionId !== null && $adminRoleId !== null) {
            DB::table('role_permissions')
                ->where('role_id', (int) $adminRoleId)
                ->where('permission_id', (int) $permissionId)
                ->delete();
        }
    }
};
