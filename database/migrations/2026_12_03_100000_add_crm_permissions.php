<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * CRM step 1: Sales Executive role (no table change: users.role is a string) + CRM permission.
     * Sales Executives get "CRM: own leads". All leads, assigning, import and Won are Admin only. Only a row is added.
     */
    public function up(): void
    {
        DB::table('role_permissions')->insertOrIgnore(['role' => 'sales_executive', 'permission' => 'crm_access']);
    }

    public function down(): void
    {
        DB::table('role_permissions')->where('permission', 'crm_access')->delete();
        DB::table('user_permissions')->where('permission', 'crm_access')->delete();
    }
};
