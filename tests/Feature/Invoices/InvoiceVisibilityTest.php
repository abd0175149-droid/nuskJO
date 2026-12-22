<?php

namespace Tests\Feature\Invoices;

use App\Models\Invoice;
use App\Models\User;
use App\Support\InvoiceVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsInvoices;
use Tests\TestCase;

/**
 * «فاتورتي» = أنشأتها، أو أنا بائعها، أو لي حصة في عمولتها، أو أنا الموظف المسؤول عن عميلها.
 * ومن يملك invoices.view_all يرى الكل.
 */
class InvoiceVisibilityTest extends TestCase
{
    use BuildsInvoices, RefreshDatabase;

    private User $me;
    private User $colleague;

    protected function setUp(): void
    {
        parent::setUp();
        $this->me = User::factory()->withPermissions(['invoices.view'])->create();
        $this->colleague = User::factory()->withPermissions(['invoices.view'])->create();
    }

    private function assertSees(User $u, array $expected): void
    {
        $ids = Invoice::visibleTo($u)->orderBy('id')->pluck('id')->all();
        sort($expected);
        $this->assertSame($expected, $ids);
        foreach (Invoice::all() as $inv) {
            $this->assertSame(in_array($inv->id, $expected, true), InvoiceVisibility::allows($inv, $u), "allows() يخالف النطاق للفاتورة {$inv->id}");
        }
    }

    public function test_creator_sees_invoice_they_created_for_another_seller(): void
    {
        $this->employeeFor($this->me);
        $sellerEmp = $this->employeeFor($this->colleague);
        $mine = $this->rawInvoice(['created_by' => $this->me->id, 'sold_by' => $sellerEmp->id]);
        $this->rawInvoice(['created_by' => $this->colleague->id, 'sold_by' => $sellerEmp->id]);

        $this->assertSees($this->me, [$mine->id]);
    }

    public function test_seller_sees_invoice_created_by_someone_else(): void
    {
        $myEmp = $this->employeeFor($this->me);
        $sold = $this->rawInvoice(['created_by' => $this->colleague->id, 'sold_by' => $myEmp->id]);
        $this->rawInvoice(['created_by' => $this->colleague->id]);

        $this->assertSees($this->me, [$sold->id]);
    }

    public function test_commission_share_holder_sees_invoice(): void
    {
        $myEmp = $this->employeeFor($this->me);
        $colEmp = $this->employeeFor($this->colleague);
        $shared = $this->rawInvoice(['created_by' => $this->colleague->id, 'sold_by' => $colEmp->id]);
        $this->shareFor($shared, $myEmp, 40);
        $this->rawInvoice(['created_by' => $this->colleague->id, 'sold_by' => $colEmp->id]);

        $this->assertSees($this->me, [$shared->id]);
    }

    public function test_clients_responsible_employee_sees_invoice_a_colleague_entered(): void
    {
        $myEmp = $this->employeeFor($this->me);
        $colEmp = $this->employeeFor($this->colleague);
        $myClient = $this->rawClient(['employee_id' => $myEmp->id]);
        $theirClient = $this->rawClient(['employee_id' => $colEmp->id]);
        $onMine = $this->rawInvoice(['created_by' => $this->colleague->id, 'sold_by' => $colEmp->id, 'client_id' => $myClient->id]);
        $this->rawInvoice(['created_by' => $this->colleague->id, 'sold_by' => $colEmp->id, 'client_id' => $theirClient->id]);

        $this->assertSees($this->me, [$onMine->id]);

        $q = DB::table('invoices as i');
        InvoiceVisibility::constrain($q, $this->me, 'i');
        $this->assertSame([$onMine->id], $q->pluck('i.id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_stranger_sees_nothing(): void
    {
        $this->employeeFor($this->me);
        $colEmp = $this->employeeFor($this->colleague);
        $this->rawInvoice(['created_by' => $this->colleague->id, 'sold_by' => $colEmp->id]);

        $this->assertSees($this->me, []);
    }

    public function test_view_all_sees_everything(): void
    {
        $boss = User::factory()->withPermissions(['invoices.view', 'invoices.view_all'], 'supervisor')->create();
        $a = $this->rawInvoice(['created_by' => $this->colleague->id]);
        $b = $this->rawInvoice(['created_by' => $this->me->id]);

        $this->assertTrue(InvoiceVisibility::seesAll($boss));
        $this->assertSees($boss, [$a->id, $b->id]);
    }

    public function test_user_without_employee_record_does_not_match_sellerless_invoices(): void
    {
        // لا ملف موظف لي: فواتير بلا بائع وحصص employee_id فارغة لا تُطابقني
        $sellerless = $this->rawInvoice(['created_by' => $this->colleague->id, 'sold_by' => null]);
        $mine = $this->rawInvoice(['created_by' => $this->me->id, 'sold_by' => null]);

        $this->assertNull($this->me->employee);
        $this->assertSees($this->me, [$mine->id]);
        $this->assertFalse(InvoiceVisibility::allows($sellerless, $this->me));
    }

    public function test_constrain_works_on_aliased_query_builder(): void
    {
        $myEmp = $this->employeeFor($this->me);
        $sold = $this->rawInvoice(['created_by' => $this->colleague->id, 'sold_by' => $myEmp->id]);
        $this->rawInvoice(['created_by' => $this->colleague->id]);

        $q = DB::table('invoices as i');
        InvoiceVisibility::constrain($q, $this->me, 'i');

        $this->assertSame([$sold->id], $q->pluck('i.id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_authorize_aborts_with_404_for_foreign_invoice(): void
    {
        $foreign = $this->rawInvoice(['created_by' => $this->colleague->id]);

        try {
            InvoiceVisibility::authorize($foreign, $this->me);
            $this->fail('كان يجب أن يُرفض');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
    }
}
