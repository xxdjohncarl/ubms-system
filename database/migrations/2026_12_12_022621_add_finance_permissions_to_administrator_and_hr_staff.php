<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $now = now();
            DB::table('permissions')->insertOrIgnore([
                [
                    'name' => 'finance.view',
                    'module' => 'finance',
                    'label' => 'View finance records and reports',
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'name' => 'finance.manage',
                    'module' => 'finance',
                    'label' => 'Manage finance expenses',
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);

            $permissionIds = DB::table('permissions')
                ->whereIn('name', ['finance.view', 'finance.manage'])
                ->pluck('id', 'name');
            $roleIds = DB::table('roles')
                ->whereIn('name', ['administrator', 'hr_staff'])
                ->pluck('id', 'name');

            $rolePermissions = [
                'administrator' => ['finance.view', 'finance.manage'],
                'hr_staff' => ['finance.view'],
            ];
            $assignments = [];

            foreach ($rolePermissions as $roleName => $permissionNames) {
                if (! $roleIds->has($roleName)) {
                    // Fresh installations create roles later through the role seeder.
                    continue;
                }

                foreach ($permissionNames as $permissionName) {
                    $assignments[] = [
                        'permission_id' => $permissionIds[$permissionName],
                        'role_id' => $roleIds[$roleName],
                    ];
                }
            }

            if ($assignments !== []) {
                DB::table('permission_role')->insertOrIgnore($assignments);
            }
        });
    }

    public function down(): void
    {
        // Keep permission grants in place when rolling back application code.
    }
};
