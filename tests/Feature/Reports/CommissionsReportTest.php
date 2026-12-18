<?php

namespace Tests\Feature\Reports;

use App\Models\Employee;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsInvoices;
use Tests\TestCase;

/**
 * تقرير العمولات: المدير يرى ملخصاً لكل موظف ويفلتر، والموظف يرى حصصه وحده («عمولاتي»).
 * الفواتير المعتمدة غير المحذوفة فقط، والشهر بتاريخ الفاتورة.
 */
class CommissionsReportTest extends TestCase
{
    use BuildsInvoices, RefreshDatabase;

    private User $admin;
    private User $sara;
    private User $aseel;
    private Employee $saraEmp;
    private Employee $aseelEmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->sara = User::factory()->withPermissions(['reports.commissions'])->create(['name' => 'سارة']);
        $this->aseel = User::factory()->withPermissions(['reports.commissions'])->create(['name' => 'أسيل']);
        $this->saraEmp = $this->employeeFor($this->sara);
        $this->aseelEmp = $this->employeeFor($this->aseel);
    }

    /** فاتورة بعمولة 10% من ربح 200 = 20، مقسومة سارة 60% (12) وأسيل 40% (8) */
    private function commissioned(array $attrs = []): Invoice
    {
        $invoice = $this->rawInvoice($attrs + ['created_by' => $this->sara->id, 'sold_by' => $this->saraEmp->id, 'profit_jod' => 200]);
        DB::table('invoices')->where('id', $invoice->id)->update(['commission_percent' => 10, 'commission_base_profit_jod' => 200, 'commission_total_jod' => 20]);
        $this->shareFor($invoice, $this->saraEmp, 60, 12);
        $this->shareFor($invoice, $this->aseelEmp, 40, 8);

        return $invoice;
    }

    private function props(string $url, User $as): array
    {
        $props = [];
        $this->actingAs($as)->get($url)->assertOk()->assertInertia(function (Assert $page) use (&$props) {
            $page->component('Reports/Commissions', false);
            $props = $page->toArray()['props'];
        });

        return $props;
    }

    public function test_sales_sees_only_own_shares(): void
    {
        $inv = $this->commissioned();

        $p = $this->props('/reports/commissions?from=2026-12-01&to=2026-12-31', $this->aseel);

        $this->assertFalse($p['seesAll']);
        $this->assertNull($p['summary']);
        $this->assertSame([], $p['employees']);
        $this->assertCount(1, $p['rows']);
        $this->assertSame($inv->invoice_number, $p['rows'][0]['invoice_number']);
        $this->assertSame('أسيل', $p['rows'][0]['employee']);
        $this->assertEquals(40, $p['rows'][0]['share']);
        $this->assertEquals(8, $p['rows'][0]['amount']);
        $this->assertEquals(10, $p['rows'][0]['percent']);
        $this->assertEquals(8, $p['total']);

        // فلتر الموظف يُتجاهل لغير المدير
        $this->assertCount(1, $this->props("/reports/commissions?from=2026-12-01&to=2026-12-31&employee_id={$this->saraEmp->id}", $this->aseel)['rows']);
        $this->assertSame('أسيل', $this->props("/reports/commissions?from=2026-12-01&to=2026-12-31&employee_id={$this->saraEmp->id}", $this->aseel)['rows'][0]['employee']);
    }

    public function test_admin_sees_summary_per_employee_and_can_filter(): void
    {
        $this->commissioned();
        $this->commissioned();

        $p = $this->props('/reports/commissions?from=2026-12-01&to=2026-12-31', $this->admin);

        $this->assertTrue($p['seesAll']);
        $this->assertCount(4, $p['rows']);
        $this->assertEquals(40, $p['total']);
        $byName = collect($p['summary'])->keyBy('employee');
        $this->assertEquals(24, $byName['سارة']['amount']);
        $this->assertSame(2, $byName['سارة']['invoices']);
        $this->assertEquals(16, $byName['أسيل']['amount']);
        $this->assertNotEmpty($p['employees']);

        $filtered = $this->props("/reports/commissions?from=2026-12-01&to=2026-12-31&employee_id={$this->aseelEmp->id}", $this->admin);
        $this->assertCount(2, $filtered['rows']);
        $this->assertEquals(16, $filtered['total']);
    }

    public function test_excludes_unapproved_and_deleted_invoices(): void
    {
        $this->commissioned(['status' => 'pending']);
        $this->commissioned(['status' => 'editing']);
        $this->commissioned(['deleted_at' => now()]);
        $kept = $this->commissioned();

        $p = $this->props('/reports/commissions?from=2026-12-01&to=2026-12-31', $this->admin);

        $this->assertSame([$kept->invoice_number], array_values(array_unique(array_column($p['rows'], 'invoice_number'))));
    }

    public function test_period_uses_invoice_date(): void
    {
        $nov = $this->commissioned(['invoice_date' => '2026-11-29', 'approved_at' => '2026-12-02 10:00:00']);
        $dec = $this->commissioned(['invoice_date' => '2026-12-31']);

        $novRows = $this->props('/reports/commissions?from=2026-11-01&to=2026-11-30', $this->admin)['rows'];
        $decRows = $this->props('/reports/commissions?from=2026-12-01&to=2026-12-31', $this->admin)['rows'];

        $this->assertSame([$nov->invoice_number], array_values(array_unique(array_column($novRows, 'invoice_number'))));
        $this->assertSame([$dec->invoice_number], array_values(array_unique(array_column($decRows, 'invoice_number'))));
    }

    public function test_without_permission_forbidden(): void
    {
        $plain = User::factory()->withPermissions(['invoices.view'], 'viewer')->create();

        $this->actingAs($plain)->get('/reports/commissions')->assertForbidden();
    }
}
