<?php

namespace Tests\Feature\Invoices;

use App\Models\Permission;
use App\Models\Role;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * مخطط العمولة وصلاحيات الاطلاع: الهجرة تضيف الأعمدة والجدول، وتمنح الصلاحيات الثلاث
 * دون أن تمسح منحاً مخصصاً للأدوار (لا sync على الإنتاج).
 */
class CommissionSchemaTest extends TestCase
{
    use RefreshDatabase;

    private const NEW = ['invoices.view_all', 'reports.trip_date_all', 'reports.commissions'];

    private function migration(): object
    {
        return require database_path('migrations/2026_12_18_000001_invoice_commissions_and_visibility.php');
    }

    public function test_migration_creates_commission_columns_and_table(): void
    {
        $this->assertTrue(Schema::hasColumns('invoices', [
            'commission_percent', 'commission_base_profit_jod', 'commission_total_jod', 'commission_set_by', 'commission_set_at',
        ]));
        $this->assertTrue(Schema::hasColumns('invoice_commissions', ['invoice_id', 'employee_id', 'share_percent', 'amount_jod']));
        $this->assertTrue(Schema::hasColumn('employees', 'default_commission_percent'));
    }

    public function test_permissions_granted_without_resetting_roles(): void
    {
        $admin = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'مدير']);
        $sales = Role::firstOrCreate(['slug' => 'sales'], ['name' => 'مبيعات']);
        $custom = Permission::create(['slug' => 'x.custom', 'name' => 'مخصص', 'module' => 'x']);
        $sales->permissions()->syncWithoutDetaching([$custom->id]);

        $this->migration()->up();

        $adminSlugs = $admin->fresh()->permissions->pluck('slug')->all();
        $salesSlugs = $sales->fresh()->permissions->pluck('slug')->all();
        foreach (self::NEW as $slug) {
            $this->assertContains($slug, $adminSlugs);
        }
        $this->assertContains('reports.commissions', $salesSlugs);
        $this->assertContains('x.custom', $salesSlugs);
        $this->assertNotContains('invoices.view_all', $salesSlugs);
        $this->assertNotContains('reports.trip_date_all', $salesSlugs);
    }

    public function test_seeder_declares_new_permissions(): void
    {
        $this->seed(RolePermissionSeeder::class);

        foreach (self::NEW as $slug) {
            $this->assertTrue(Permission::where('slug', $slug)->exists(), $slug);
        }
        $sales = Role::where('slug', 'sales')->first()->permissions->pluck('slug')->all();
        $this->assertContains('reports.commissions', $sales);
        $this->assertNotContains('invoices.view_all', $sales);
    }
}
