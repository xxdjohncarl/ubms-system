<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $technicianRole = DB::table('roles')->where('name', 'technician')->first();

            if ($technicianRole !== null) {
                DB::table('role_user')->where('role_id', $technicianRole->id)->delete();
                DB::table('permission_role')->where('role_id', $technicianRole->id)->delete();
                DB::table('roles')->where('id', $technicianRole->id)->delete();
            }

            DB::table('roles')->where('name', 'administrator')->update(['label' => 'Admin']);
            DB::table('roles')->where('name', 'hr_staff')->update(['label' => 'HR']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Technician role assignments cannot be restored safely; use a forward migration instead.',
        );
    }
};
