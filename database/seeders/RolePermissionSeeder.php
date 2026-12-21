<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\Permission;
use Illuminate\Database\Seeder;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        // sync() أدناه يمسح أي منح خصّصه المدير من صفحة الأدوار. الصلاحيات الجديدة على الإنتاج تصل بهجرات.
        if (app()->isProduction() && env('ALLOW_ROLE_SEED') !== '1') {
            throw new \RuntimeException('لا تشغّله على الإنتاج: sync() يمسح منح الأدوار المخصّصة (ALLOW_ROLE_SEED=1 لتجاوز ذلك عمداً)');
        }

        // إنشاء الأدوار
        $admin = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'مدير عام', 'description' => 'صلاحيات كاملة']);
        $sales = Role::firstOrCreate(['slug' => 'sales'], ['name' => 'موظف مبيعات', 'description' => 'إدخال عمليات']);
        $accountant = Role::firstOrCreate(['slug' => 'accountant'], ['name' => 'محاسب', 'description' => 'عمليات مالية محدودة']);
        $hrManager = Role::firstOrCreate(['slug' => 'hr_manager'], ['name' => 'مدير موارد بشرية', 'description' => 'إدارة الموظفين والحضور والرواتب']);

        // تنظيف الصلاحيات القديمة وغير المستخدمة
        $obsoleteModules = ['penalties', 'violations', 'violation_types', 'transfers', 'expenses'];
        Permission::whereIn('module', $obsoleteModules)->delete();
        // مسح صلاحية التعديل بعد الاعتماد القديمة إن وجدت
        Permission::where('slug', 'like', '%.edit_approved')->delete();

        // تعريف الصلاحيات لكل وحدة
        $modules = [
            'agents' => ['view', 'create', 'update', 'delete'],
            'clients' => ['view', 'view_all', 'create', 'update', 'delete'],
            'services' => ['view', 'create', 'update', 'delete'],
            'disbursements' => ['view', 'view_all', 'create', 'approve', 'reject'],
            'receipts' => ['view', 'view_all', 'create', 'approve', 'reject'],
            'invoices' => ['view', 'view_all', 'create', 'update', 'submit', 'approve', 'reject'],
            'reports' => ['view', 'employee_profit', 'trip_date', 'trip_date_all', 'commissions'],
            'whatsapp' => ['view', 'view_all', 'reply', 'assign', 'bot_toggle', 'settings', 'admin_chats', 'kill_switch', 'link_client', 'erase', 'media', 'quick_replies', 'export', 'auto_rules', 'block', 'channels', 'outbox'],
            'offers' => ['view', 'create', 'update', 'delete', 'view_cost'],
            'quotes' => ['view', 'price', 'export'],
            'settings' => ['view', 'update'],
            'users' => ['view', 'create', 'update', 'delete'],

            // HR Module
            'employees' => ['view', 'create', 'update', 'delete'],
            'attendance' => ['view', 'create', 'manual_edit'],
            'leaves' => ['view', 'create', 'approve', 'reject', 'delete'],
            'advances' => ['view', 'create', 'approve', 'reject', 'delete'],
            'payroll' => ['view', 'generate', 'approve', 'reject'],
            'hr_reports' => ['view'],

            // النسخ الاحتياطي (للمدير وحده افتراضياً؛ لا تُمنح لأي دور أدناه)
            'backups' => ['view', 'run', 'restore_ack'],
            'audit' => ['view', 'export'],
            // حالة النظام (E23): قراءة فقط، للمدير وحده افتراضياً
            'ops' => ['view'],

            // المحاسبة وإدارة الأدوار
            'accounting' => ['view', 'manage', 'close'],
            'roles' => ['manage'],

            // التكاملات الصادرة ورموز MCP (E40): للمدير وحده (على الإنتاج بالهجرة 2026_10_14_000040)
            'integrations' => ['manage'],
            'mcp' => ['use'],
        ];

        $moduleNames = [
            'agents' => 'الوكلاء', 'clients' => 'العملاء', 'services' => 'الخدمات',
            'disbursements' => 'سندات الصرف', 'receipts' => 'سندات القبض',
            'invoices' => 'الفواتير', 'reports' => 'التقارير', 'settings' => 'الإعدادات',
            'whatsapp' => 'الواتساب', 'offers' => 'العروض', 'quotes' => 'طلبات التسعير',
            'users' => 'المستخدمين', 'employees' => 'الموظفين', 'attendance' => 'الحضور',
            'leaves' => 'الإجازات', 'advances' => 'السلف', 'payroll' => 'الرواتب',
            'hr_reports' => 'تقارير HR', 'backups' => 'النسخ الاحتياطي', 'audit' => 'سجل التدقيق',
            'accounting' => 'المحاسبة', 'roles' => 'الأدوار والصلاحيات', 'ops' => 'التشغيل',
            'integrations' => 'التكاملات الصادرة', 'mcp' => 'خادم MCP للقراءة',
        ];

        $actionNames = [
            'view' => 'عرض', 'create' => 'إنشاء', 'update' => 'تعديل',
            'delete' => 'حذف', 'approve' => 'اعتماد', 'reject' => 'رفض',
            'submit' => 'إرسال', 'manual_edit' => 'تعديل يدوي', 'generate' => 'توليد',
            'employee_profit' => 'أرباح الموظفين', 'trip_date' => 'تقارير الرحلات',
            'reply' => 'الردّ على المحادثات', 'bot_toggle' => 'تشغيل/إيقاف البوت',
            'price' => 'التسعير والإرسال', 'view_cost' => 'عرض تكاليف',
            'run' => 'تشغيل نسخة الآن', 'restore_ack' => 'اعتماد مراجعة ما بعد الاستعادة',
            'manage' => 'إدارة', 'close' => 'إقفال الفترات والسنة',
            'admin_chats' => 'محادثات أرقام الإدارة', 'export' => 'تصدير', 'kill_switch' => 'إيقاف الإرسال الطارئ', 'link_client' => 'ربط المحادثة بعميل', 'erase' => 'طلبات حذف البيانات', 'media' => 'عرض وتنزيل مرفقات العملاء', 'quick_replies' => 'إدارة الردود الجاهزة', 'auto_rules' => 'إدارة الردود الحتمية',
            'block' => 'حظر',
            'channels' => 'إدارة أرقام', 'outbox' => 'طابور رسائل النظام في',
            'use' => 'رموز',
            // اطلاع الموظف على فواتيره والعمولة (2026-12-18): المدير يرى الكل، والموظف فواتيره وعمولاته
            'view_all' => 'عرض كل', 'trip_date_all' => 'عرض كل المسافرين في', 'commissions' => 'العمولات في',
        ];

        $allPermissions = [];
        foreach ($modules as $module => $actions) {
            foreach ($actions as $action) {
                $slug = "{$module}.{$action}";
                $name = ($actionNames[$action] ?? $action) . ' ' . ($moduleNames[$module] ?? $module);
                $perm = Permission::updateOrCreate(
                    ['slug' => $slug],
                    [
                        'name' => $name,
                        'module' => $module,
                    ]
                );
                $allPermissions[$slug] = $perm->id;
            }
        }

        // صلاحيات موظف المبيعات
        $salesPerms = [
            'agents.view', 'clients.view', 'services.view',
            'disbursements.view', 'disbursements.create',
            'receipts.view', 'receipts.create',
            'invoices.view', 'invoices.create', 'invoices.update', 'invoices.submit',
            'reports.view', 'reports.trip_date', 'reports.commissions',
            // الواتساب: الموظف يردّ ويسعّر ويُتمّ الحجز بعد تحويل البوت
            'whatsapp.view', 'whatsapp.reply', 'whatsapp.bot_toggle',
            'offers.view', 'quotes.view', 'quotes.price',
        ];

        // صلاحيات المحاسب
        $accountantPerms = [
            'agents.view', 'clients.view', 'services.view',
            'disbursements.view', 'disbursements.create',
            'receipts.view', 'receipts.create',
            'reports.view', 'accounting.view',
        ];

        // صلاحيات مدير الموارد البشرية
        $hrPerms = [
            'employees.view', 'employees.create', 'employees.update', 'employees.delete',
            'attendance.view', 'attendance.create', 'attendance.manual_edit',
            'leaves.view', 'leaves.create', 'leaves.approve', 'leaves.reject', 'leaves.delete',
            'advances.view', 'advances.create', 'advances.approve', 'advances.reject', 'advances.delete',
            'payroll.view', 'payroll.generate', 'payroll.approve', 'payroll.reject',
            'hr_reports.view',
        ];

        $salesIds = [];
        foreach ($salesPerms as $slug) {
            if (isset($allPermissions[$slug])) $salesIds[] = $allPermissions[$slug];
        }
        $sales->permissions()->sync($salesIds);

        $accountantIds = [];
        foreach ($accountantPerms as $slug) {
            if (isset($allPermissions[$slug])) $accountantIds[] = $allPermissions[$slug];
        }
        $accountant->permissions()->sync($accountantIds);

        $hrIds = [];
        foreach ($hrPerms as $slug) {
            if (isset($allPermissions[$slug])) $hrIds[] = $allPermissions[$slug];
        }
        $hrManager->permissions()->sync($hrIds);

        // ربط كافة الصلاحيات بـ دور المدير العام لضمان المزامنة الكاملة
        $admin->permissions()->sync(array_values($allPermissions));

        // ضمان ربط حساب المدير العام بدور الأدمن في قاعدة البيانات
        $adminUser = \App\Models\User::where('email', 'admin@nusuk-jo.com')->orWhere('id', 1)->first();
        if ($adminUser) {
            $adminUser->role_id = $admin->id;
            $adminUser->save();
        }
    }
}
