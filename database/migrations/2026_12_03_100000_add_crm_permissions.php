<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * CRM step 1: Sales Executive role (no table change: users.role is a string) + CRM permissions.
     * Ops Managers get "CRM: all leads"; Sales Executives get "CRM: own leads". Only rows are added.
     */
    public function up(): void
    {
        DB::table('role_permissions')->insertOrIgnore([
            ['role' => 'manager', 'permission' => 'crm_manage'],
            ['role' => 'sales_executive', 'permission' => 'crm_access'],
        ]);
    }

    public function down(): void
    {
        DB::table('role_permissions')->whereIn('permission', ['crm_access', 'crm_manage'])->delete();
        DB::table('user_permissions')->whereIn('permission', ['crm_access', 'crm_manage'])->delete();
    }
};
