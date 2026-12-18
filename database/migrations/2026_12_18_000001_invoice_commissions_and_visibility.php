<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * عمولة الفاتورة واطلاع الموظف على فواتيره (2026-12-18):
 *  - الفاتورة تحمل نسبة عمولة واحدة من صافي ربحها وقت الاعتماد، ومبلغها، ومن حددها ومتى.
 *  - invoice_commissions: حصص الموظفين من مبلغ العمولة (مجموعها 100%).
 *  - employees.default_commission_percent: النسبة المقترحة حين يكون الموظف بائع الفاتورة.
 *  - صلاحيات تُمنح بالإضافة (insertOrIgnore) لا بـ sync، فلا تُمسح منح الأدوار المخصصة على الإنتاج:
 *    invoices.view_all وreports.trip_date_all للمدير، وreports.commissions للمدير والمبيعات.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        ['slug' => 'invoices.view_all', 'name' => 'عرض كل الفواتير', 'module' => 'invoices', 'roles' => ['admin']],
        ['slug' => 'reports.trip_date_all', 'name' => 'عرض كل المسافرين في التقارير', 'module' => 'reports', 'roles' => ['admin']],
        ['slug' => 'reports.commissions', 'name' => 'العمولات في التقارير', 'module' => 'reports', 'roles' => ['admin', 'sales']],
    ];

    private const INVOICE_COLUMNS = [
        'commission_percent', 'commission_base_profit_jod', 'commission_total_jod', 'commission_set_by', 'commission_set_at',
    ];

    public function up(): void
    {
        if (!Schema::hasColumn('invoices', 'commission_percent')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->decimal('commission_percent', 5, 2)->nullable();
                $table->decimal('commission_base_profit_jod', 12, 3)->nullable();
                $table->decimal('commission_total_jod', 12, 3)->nullable();
                $table->unsignedBigInteger('commission_set_by')->nullable();
                $table->timestamp('commission_set_at')->nullable();
            });
        }

        if (!Schema::hasTable('invoice_commissions')) {
            Schema::create('invoice_commissions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
                $table->unsignedBigInteger('employee_id')->index();
                $table->decimal('share_percent', 5, 2);
                $table->decimal('amount_jod', 12, 3)->default(0);
                $table->timestamps();
                $table->unique(['invoice_id', 'employee_id']);
            });
        }

        if (!Schema::hasColumn('employees', 'default_commission_percent')) {
            Schema::table('employees', function (Blueprint $table) {
                $table->decimal('default_commission_percent', 5, 2)->nullable();
            });
        }

        if (Schema::hasTable('permissions')) {
            foreach (self::PERMISSIONS as $p) {
                DB::table('permissions')->updateOrInsert(
                    ['slug' => $p['slug']],
                    ['name' => $p['name'], 'module' => $p['module'], 'updated_at' => now()]
                );
                $id = DB::table('permissions')->where('slug', $p['slug'])->value('id');
                if (!$id || !Schema::hasTable('role_permissions')) {
                    continue;
                }
                foreach ($p['roles'] as $slug) {
                    $role = DB::table('roles')->where('slug', $slug)->value('id');
                    if ($role) {
                        DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $id]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('permissions')) {
            $ids = DB::table('permissions')->whereIn('slug', array_column(self::PERMISSIONS, 'slug'))->pluck('id');
            if (Schema::hasTable('role_permissions')) {
                DB::table('role_permissions')->whereIn('permission_id', $ids)->delete();
            }
            DB::table('permissions')->whereIn('id', $ids)->delete();
        }

        Schema::dropIfExists('invoice_commissions');

        if (Schema::hasColumn('employees', 'default_commission_percent')) {
            Schema::table('employees', fn (Blueprint $table) => $table->dropColumn('default_commission_percent'));
        }
        if (Schema::hasColumn('invoices', 'commission_percent')) {
            Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn(self::INVOICE_COLUMNS));
        }
    }
};
