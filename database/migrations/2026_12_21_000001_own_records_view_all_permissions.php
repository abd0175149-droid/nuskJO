<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * الموظف يرى سنداته وعملاءه وحده (2026-12-21): صلاحيات «عرض كل» للمدير.
 * تُمنح بالإضافة (insertOrIgnore) لا بـ sync، فلا تُمسح منح الأدوار المخصصة على الإنتاج.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        ['slug' => 'receipts.view_all', 'name' => 'عرض كل سندات القبض', 'module' => 'receipts'],
        ['slug' => 'disbursements.view_all', 'name' => 'عرض كل سندات الصرف', 'module' => 'disbursements'],
        ['slug' => 'clients.view_all', 'name' => 'عرض كل العملاء', 'module' => 'clients'],
    ];

    public function up(): void
    {
        if (!Schema::hasTable('permissions')) {
            return;
        }
        $admin = Schema::hasTable('roles') ? DB::table('roles')->where('slug', 'admin')->value('id') : null;
        foreach (self::PERMISSIONS as $p) {
            DB::table('permissions')->updateOrInsert(
                ['slug' => $p['slug']],
                ['name' => $p['name'], 'module' => $p['module'], 'created_at' => now(), 'updated_at' => now()]
            );
            $id = DB::table('permissions')->where('slug', $p['slug'])->value('id');
            if ($id && $admin && Schema::hasTable('role_permissions')) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $admin, 'permission_id' => $id]);
            }
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('permissions')) {
            return;
        }
        $ids = DB::table('permissions')->whereIn('slug', array_column(self::PERMISSIONS, 'slug'))->pluck('id');
        if (Schema::hasTable('role_permissions')) {
            DB::table('role_permissions')->whereIn('permission_id', $ids)->delete();
        }
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
