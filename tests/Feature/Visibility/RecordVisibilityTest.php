<?php

namespace Tests\Feature\Visibility;

use App\Models\Client;
use App\Models\Disbursement;
use App\Models\Permission;
use App\Models\Receipt;
use App\Models\Role;
use App\Models\User;
use App\Support\RecordVisibility;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsInvoices;
use Tests\TestCase;

/**
 * سند القبض يراه منشئه والموظف المسؤول عن عميله، وسند الصرف (بلا عميل) يراه منشئه. والعميل يراه منشئه أو موظفه المسؤول أو من له عليه فاتورة يراها أو سند قبض أنشأه.
 * ومن يملك {module}.view_all يرى الكل.
 */
class RecordVisibilityTest extends TestCase
{
    use BuildsInvoices, RefreshDatabase;

    private const NEW = ['receipts.view_all', 'disbursements.view_all', 'clients.view_all'];

    private User $me;
    private User $colleague;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->me = User::factory()->withPermissions(['receipts.view', 'disbursements.view', 'clients.view'])->create();
        $this->colleague = User::factory()->withPermissions(['receipts.view', 'disbursements.view', 'clients.view'])->create();
        $this->admin = User::factory()->admin()->create();
    }

    private function assertVisible(string $model, User $u, array $expected): void
    {
        $ids = $model::visibleTo($u)->orderBy('id')->pluck('id')->all();
        sort($expected);
        $this->assertSame($expected, $ids);
        foreach ($model::all() as $m) {
            $this->assertSame(in_array($m->id, $expected, true), RecordVisibility::allows($m, $u), "allows() يخالف النطاق لـ {$model} {$m->id}");
        }
    }

    public function test_migration_grants_view_all_to_admin_only_and_keeps_custom_grants(): void
    {
        $adminRole = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'مدير']);
        $sales = Role::firstOrCreate(['slug' => 'sales'], ['name' => 'مبيعات']);
        $custom = Permission::create(['slug' => 'x.custom', 'name' => 'مخصص', 'module' => 'x']);
        $sales->permissions()->syncWithoutDetaching([$custom->id]);

        (require database_path('migrations/2026_12_21_000001_own_records_view_all_permissions.php'))->up();

        $adminSlugs = $adminRole->fresh()->permissions->pluck('slug')->all();
        $salesSlugs = $sales->fresh()->permissions->pluck('slug')->all();
        foreach (self::NEW as $slug) {
            $this->assertContains($slug, $adminSlugs);
            $this->assertNotContains($slug, $salesSlugs);
        }
        $this->assertContains('x.custom', $salesSlugs);
    }

    public function test_seeder_declares_view_all_for_admin_not_sales(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $sales = Role::where('slug', 'sales')->first()->permissions->pluck('slug')->all();
        foreach (self::NEW as $slug) {
            $this->assertTrue(Permission::where('slug', $slug)->exists(), $slug);
            $this->assertNotContains($slug, $sales);
        }
    }

    public function test_vouchers_are_visible_to_their_creator_only(): void
    {
        $myReceipt = $this->rawReceipt(['created_by' => $this->me->id]);
        $theirReceipt = $this->rawReceipt(['created_by' => $this->colleague->id]);
        $myDisb = $this->rawDisbursement(['created_by' => $this->me->id]);
        $theirDisb = $this->rawDisbursement(['created_by' => $this->colleague->id]);

        $this->assertVisible(Receipt::class, $this->me, [$myReceipt->id]);
        $this->assertVisible(Disbursement::class, $this->me, [$myDisb->id]);
        $this->assertVisible(Receipt::class, $this->admin, [$myReceipt->id, $theirReceipt->id]);
        $this->assertVisible(Disbursement::class, $this->admin, [$myDisb->id, $theirDisb->id]);
    }

    public function test_receipt_is_visible_to_the_clients_responsible_employee(): void
    {
        $myEmp = $this->employeeFor($this->me);
        $theirEmp = $this->employeeFor($this->colleague);
        $myClient = $this->rawClient(['employee_id' => $myEmp->id]);
        $theirClient = $this->rawClient(['employee_id' => $theirEmp->id]);
        $unassigned = $this->rawClient();

        $onMine = $this->rawReceipt(['created_by' => $this->colleague->id, 'client_id' => $myClient->id]);
        $this->rawReceipt(['created_by' => $this->colleague->id, 'client_id' => $theirClient->id]);
        $this->rawReceipt(['created_by' => $this->colleague->id, 'client_id' => $unassigned->id]);
        $myOwn = $this->rawReceipt(['created_by' => $this->me->id, 'client_id' => $theirClient->id]);

        $this->assertVisible(Receipt::class, $this->me, [$onMine->id, $myOwn->id]);
        $this->assertVisible(Receipt::class, $this->admin, Receipt::pluck('id')->all());
    }

    public function test_client_visibility_matrix(): void
    {
        $myEmp = $this->employeeFor($this->me);
        $theirEmp = $this->employeeFor($this->colleague);

        $created = $this->rawClient(['created_by' => $this->me->id]);
        $assigned = $this->rawClient(['created_by' => $this->colleague->id, 'employee_id' => $myEmp->id]);
        $sold = $this->rawClient(['created_by' => $this->colleague->id]);
        $this->rawInvoice(['client_id' => $sold->id, 'created_by' => $this->colleague->id, 'sold_by' => $myEmp->id]);
        $received = $this->rawClient(['created_by' => $this->colleague->id]);
        $this->rawReceipt(['client_id' => $received->id, 'created_by' => $this->me->id]);
        $stranger = $this->rawClient(['created_by' => $this->colleague->id, 'employee_id' => $theirEmp->id]);
        $this->rawInvoice(['client_id' => $stranger->id, 'created_by' => $this->colleague->id, 'sold_by' => $theirEmp->id]);
        $this->rawReceipt(['client_id' => $stranger->id, 'created_by' => $this->colleague->id]);
        $orphan = $this->rawClient();

        $this->assertVisible(Client::class, $this->me, [$created->id, $assigned->id, $sold->id, $received->id]);
        $this->assertVisible(Client::class, $this->admin, Client::pluck('id')->all());
        $this->assertNotContains($orphan->id, Client::visibleTo($this->colleague)->pluck('id')->all());
    }

    public function test_user_without_employee_does_not_match_unassigned_clients(): void
    {
        $mine = $this->rawClient(['created_by' => $this->me->id]);
        $this->rawClient();
        $this->rawClient(['created_by' => $this->colleague->id]);

        $this->assertVisible(Client::class, $this->me, [$mine->id]);
    }
}
