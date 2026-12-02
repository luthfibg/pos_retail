<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $permissions = [
            'migration.manage' => [
                'description' => 'Mengelola migrasi data awal toko',
                'role' => 'Admin',
            ],
            'migration.authorize' => [
                'description' => 'Mengotorisasi penyelesaian dan penghapusan migrasi data',
                'role' => 'Owner',
            ],
        ];

        foreach ($permissions as $code => $permission) {
            DB::table('permissions')->updateOrInsert(
                ['code' => $code],
                ['module' => 'migration', 'description' => $permission['description']],
            );

            $roleId = DB::table('roles')->where('name', $permission['role'])->value('id');
            $permissionId = DB::table('permissions')->where('code', $code)->value('id');

            if ($roleId !== null && $permissionId !== null) {
                DB::table('role_permissions')->insertOrIgnore([
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                ]);
            }

            if ($code === 'migration.authorize') {
                $adminRoleId = DB::table('roles')->where('name', 'Admin')->value('id');
                if ($adminRoleId !== null) {
                    DB::table('role_permissions')->insertOrIgnore([
                        'role_id' => (int) $adminRoleId,
                        'permission_id' => (int) $permissionId,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        $permissionIds = DB::table('permissions')
            ->whereIn('code', ['migration.manage', 'migration.authorize'])
            ->pluck('id');

        DB::table('user_permissions')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('role_permissions')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();
    }
};
