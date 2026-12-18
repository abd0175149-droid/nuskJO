<?php

namespace Tests\Feature\Invoices;

use App\Models\Employee;
use App\Models\Invoice;
use App\Models\User;
use Database\Seeders\ChartOfAccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsInvoices;
use Tests\TestCase;

/**
 * الاعتماد يحمل العمولة: تُكتب داخل معاملة الاعتماد، وطلب بلا مفتاح commission (صفحة قديمة) يُرفض،
 * وعمولة غير صالحة لا تعتمد شيئاً، وإعادة الاعتماد بعد التعديل تحسب على الربح الجديد.
 */
class ApproveWithCommissionTest extends TestCase
{
    use BuildsInvoices, RefreshDatabase;

    private User $admin;
    private User $seller;
    private Employee $sellerEmp;
    private Employee $helperEmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ChartOfAccountsSeeder::class);
        $this->admin = User::factory()->admin()->create();
        $this->seller = User::factory()->withPermissions(['invoices.view', 'invoices.create'])->create(['name' => 'سارة']);
        $this->sellerEmp = $this->employeeFor($this->seller, ['default_commission_percent' => 10]);
        $this->helperEmp = $this->employeeFor(User::factory()->create(['name' => 'أسيل']));
    }

    private function pending(float $profit = 200): Invoice
    {
        return $this->rawInvoice([
            'created_by' => $this->seller->id, 'sold_by' => $this->sellerEmp->id, 'status' => 'pending',
            'total_sell_jod' => 300, 'total_cost_jod' => 300 - $profit, 'profit_jod' => $profit,
        ]);
    }

    private function split(): array
    {
        return ['percent' => 10, 'shares' => [['employee_id' => $this->sellerEmp->id, 'share' => 60], ['employee_id' => $this->helperEmp->id, 'share' => 40]]];
    }

    private function approve(Invoice $invoice, array $body)
    {
        return $this->actingAs($this->admin)->post("/invoices/{$invoice->id}/approve", $body);
    }

    public function test_approve_saves_commission_inside_transaction(): void
    {
        $invoice = $this->pending();

        $this->approve($invoice, ['commission' => $this->split()])->assertSessionHas('success');

        $invoice->refresh();
        $this->assertSame('approved', $invoice->status);
        $this->assertSame('20.000', (string) $invoice->commission_total_jod);
        $this->assertSame([12.0, 8.0], $invoice->commissions->map(fn ($r) => (float) $r->amount_jod)->all());
    }

    public function test_approve_without_commission_key_is_refused(): void
    {
        $invoice = $this->pending();

        $this->approve($invoice, [])->assertSessionHas('error', 'الصفحة قديمة: حدّثها ثم اعتمد الفاتورة من جديد');

        $this->assertSame('pending', $invoice->fresh()->status);
    }

    public function test_approve_with_null_commission_approves_without_rows(): void
    {
        $invoice = $this->pending();

        $this->approve($invoice, ['commission' => null])->assertSessionHas('success');

        $invoice->refresh();
        $this->assertSame('approved', $invoice->status);
        $this->assertNull($invoice->commission_percent);
        $this->assertCount(0, $invoice->commissions);
    }

    public function test_invalid_commission_does_not_approve(): void
    {
        $invoice = $this->pending();
        $bad = ['percent' => 10, 'shares' => [['employee_id' => $this->sellerEmp->id, 'share' => 90]]];

        $this->approve($invoice, ['commission' => $bad])->assertSessionHas('error', 'مجموع حصص العمولة يجب أن يكون 100%.');

        $this->assertSame('pending', $invoice->fresh()->status);
        $this->assertSame(0, DB::table('journal_entries')->where('reference_type', 'invoice')->where('reference_id', $invoice->id)->count());
        $this->assertSame(0, DB::table('invoice_commissions')->count());
    }

    public function test_reapproval_after_edit_replaces_rows_with_new_profit(): void
    {
        $invoice = $this->pending(200);
        $this->approve($invoice, ['commission' => $this->split()])->assertSessionHas('success');

        $this->actingAs($this->admin)->post("/invoices/{$invoice->id}/start-edit")->assertSessionHas('success');
        // كما يفعل update(): ربح جديد والفاتورة تعود معلّقة
        DB::table('invoices')->where('id', $invoice->id)->update(['profit_jod' => 400, 'total_cost_jod' => -100, 'status' => 'pending', 'approved_by' => null, 'approved_at' => null]);
        $prefill = $this->actingAs($this->admin)->getJson("/api/invoices/{$invoice->id}/details")->json('commission_prefill');
        $this->assertSame(10, (int) $prefill['percent']);
        $this->assertCount(2, $prefill['shares']);

        $this->approve($invoice, ['commission' => $prefill])->assertSessionHas('success');

        $invoice->refresh();
        $this->assertSame('40.000', (string) $invoice->commission_total_jod);
        $this->assertSame([24.0, 16.0], $invoice->commissions->map(fn ($r) => (float) $r->amount_jod)->all());
        $this->assertSame(2, DB::table('invoice_commissions')->where('invoice_id', $invoice->id)->count());
    }

    public function test_details_shows_own_share_only_to_sales_and_prefill_to_approver(): void
    {
        $invoice = $this->pending();
        $this->approve($invoice, ['commission' => $this->split()])->assertSessionHas('success');

        $asSeller = $this->actingAs($this->seller)->getJson("/api/invoices/{$invoice->id}/details")->assertOk();
        $this->assertSame([['employee_id' => $this->sellerEmp->id, 'name' => 'سارة', 'share' => 60, 'amount' => 12]], $asSeller->json('commission.shares'));
        $this->assertNull($asSeller->json('commission.total'));
        $this->assertArrayNotHasKey('commission_total_jod', $asSeller->json());
        $this->assertArrayNotHasKey('commission_prefill', $asSeller->json());

        $asAdmin = $this->actingAs($this->admin)->getJson("/api/invoices/{$invoice->id}/details")->assertOk();
        $this->assertCount(2, $asAdmin->json('commission.shares'));
        $this->assertEquals(20, $asAdmin->json('commission.total'));
        $this->assertSame(10, (int) $asAdmin->json('commission_prefill.percent'));
    }

    public function test_edit_snapshot_does_not_leak_commission_to_creator_without_share(): void
    {
        $creator = User::factory()->withPermissions(['invoices.view', 'invoices.create'])->create();
        $invoice = $this->rawInvoice(['created_by' => $creator->id, 'sold_by' => $this->sellerEmp->id, 'status' => 'pending']);
        $this->approve($invoice, ['commission' => ['percent' => 10, 'shares' => [['employee_id' => $this->sellerEmp->id, 'share' => 100]]]])->assertSessionHas('success');
        $this->actingAs($this->admin)->post("/invoices/{$invoice->id}/start-edit")->assertSessionHas('success');

        $original = $this->actingAs($creator)->getJson("/api/invoices/{$invoice->id}/details")->assertOk()->json('original_values');

        $this->assertArrayHasKey('profit_jod', $original);
        foreach (['commission_percent', 'commission_base_profit_jod', 'commission_total_jod', 'commission_set_by', 'commission_set_at'] as $col) {
            $this->assertArrayNotHasKey($col, $original);
        }
    }

    public function test_employee_update_requires_permission_even_in_log_mode(): void
    {
        config(['authz.mode' => 'log']);
        $payload = [
            'user_id' => $this->seller->id, 'hire_date' => '2024-01-01', 'contract_type' => 'full_time',
            'country' => 'JO', 'currency' => 'JOD', 'basic_salary' => 0, 'housing_allowance' => 0,
            'transport_allowance' => 0, 'other_allowance' => 0, 'default_commission_percent' => 100,
            'overtime_calc_method' => 'fixed', 'overtime_hourly_rate' => 0,
        ];

        $this->actingAs($this->seller)->get("/employees/{$this->sellerEmp->id}/edit")->assertForbidden();
        $this->actingAs($this->seller)->put("/employees/{$this->sellerEmp->id}", $payload)->assertForbidden();
        $this->assertEquals(10, $this->sellerEmp->fresh()->default_commission_percent);

        // الحمولة نفسها صالحة لمن يملك الصلاحية
        $this->actingAs($this->admin)->put("/employees/{$this->sellerEmp->id}", $payload)->assertSessionHasNoErrors();
        $this->assertEquals(100, $this->sellerEmp->fresh()->default_commission_percent);
    }

    public function test_employee_default_commission_percent_validated(): void
    {
        $this->actingAs($this->admin)->post('/employees', ['default_commission_percent' => 150])
            ->assertSessionHasErrors('default_commission_percent');
        $this->actingAs($this->admin)->post('/employees', ['default_commission_percent' => 12.5])
            ->assertSessionDoesntHaveErrors('default_commission_percent');

        $this->actingAs($this->admin)->put("/employees/{$this->sellerEmp->id}", ['default_commission_percent' => -1])
            ->assertSessionHasErrors('default_commission_percent');
    }
}
