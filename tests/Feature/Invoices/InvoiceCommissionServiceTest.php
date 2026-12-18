<?php

namespace Tests\Feature\Invoices;

use App\Models\Employee;
use App\Models\User;
use App\Services\InvoiceCommissionService as Commission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Concerns\BuildsInvoices;
use Tests\TestCase;

/**
 * العمولة: نسبة واحدة من صافي الربح تُقسم حصصاً مجموعها 100%، وتُحفظ لقطةً وقت الاعتماد.
 */
class InvoiceCommissionServiceTest extends TestCase
{
    use BuildsInvoices, RefreshDatabase;

    private Employee $a;
    private Employee $b;
    private Employee $c;
    private Employee $gone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->employeeFor(User::factory()->create(['name' => 'سارة']), ['default_commission_percent' => 10]);
        $this->b = $this->employeeFor(User::factory()->create(['name' => 'أسيل']));
        $this->c = $this->employeeFor(User::factory()->create(['name' => 'دانة']));
        $this->gone = $this->employeeFor(User::factory()->create(['name' => 'غادر']), ['is_active' => false]);
    }

    private function amounts(array $out): array
    {
        return array_map(fn ($r) => $r['amount'], $out['shares']);
    }

    public function test_compute_splits_total_by_shares(): void
    {
        $out = Commission::compute(200, 10, [['employee_id' => $this->a->id, 'share' => 60], ['employee_id' => $this->b->id, 'share' => 40]]);

        $this->assertSame(20.0, $out['total']);
        $this->assertSame([12.0, 8.0], $this->amounts($out));
    }

    public function test_compute_rounding_remainder_goes_to_largest_share(): void
    {
        // 0.1 × ثلث = 0.0333… → 0.033 لكل منها، والفارق 0.001 لصاحب الحصة الأكبر (33.34)
        $out = Commission::compute(1, 10, [
            ['employee_id' => $this->a->id, 'share' => 33.33],
            ['employee_id' => $this->b->id, 'share' => 33.33],
            ['employee_id' => $this->c->id, 'share' => 33.34],
        ]);

        $this->assertSame(0.1, $out['total']);
        $this->assertSame([0.033, 0.033, 0.034], $this->amounts($out));
        $this->assertSame(0.1, round(array_sum($this->amounts($out)), 3));
    }

    public function test_compute_loss_gives_zero(): void
    {
        $out = Commission::compute(-50, 10, [['employee_id' => $this->a->id, 'share' => 100]]);

        $this->assertSame(0.0, $out['total']);
        $this->assertSame([0.0], $this->amounts($out));
    }

    public function test_validate_rejects_invalid_commissions(): void
    {
        $a = $this->a->id;
        $cases = [
            'نسبة صفر' => ['percent' => 0, 'shares' => [['employee_id' => $a, 'share' => 100]]],
            'نسبة فوق 100' => ['percent' => 101, 'shares' => [['employee_id' => $a, 'share' => 100]]],
            'بلا نسبة' => ['percent' => null, 'shares' => [['employee_id' => $a, 'share' => 100]]],
            'بلا حصص' => ['percent' => 10, 'shares' => []],
            'حصص مجموعها 90' => ['percent' => 10, 'shares' => [['employee_id' => $a, 'share' => 90]]],
            'حصة صفر' => ['percent' => 10, 'shares' => [['employee_id' => $a, 'share' => 100], ['employee_id' => $this->b->id, 'share' => 0]]],
            'موظف مكرر' => ['percent' => 10, 'shares' => [['employee_id' => $a, 'share' => 50], ['employee_id' => $a, 'share' => 50]]],
            'موظف غير نشط' => ['percent' => 10, 'shares' => [['employee_id' => $this->gone->id, 'share' => 100]]],
            'موظف غير موجود' => ['percent' => 10, 'shares' => [['employee_id' => 999999, 'share' => 100]]],
            'ليس مصفوفة' => 'abc',
        ];

        foreach ($cases as $label => $input) {
            try {
                Commission::validate($input);
                $this->fail("كان يجب رفض: {$label}");
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage(), $label);
            }
        }
    }

    public function test_validate_null_means_no_commission(): void
    {
        $this->assertNull(Commission::validate(null));
    }

    public function test_validate_normalizes_a_valid_commission(): void
    {
        $out = Commission::validate(['percent' => '12.5', 'shares' => [['employee_id' => (string) $this->a->id, 'share' => '60'], ['employee_id' => $this->b->id, 'share' => 40]]]);

        $this->assertSame(['percent' => 12.5, 'shares' => [['employee_id' => $this->a->id, 'share' => 60.0], ['employee_id' => $this->b->id, 'share' => 40.0]]], $out);
    }

    public function test_validate_keeps_existing_share_of_inactive_employee(): void
    {
        // حصة مكتسبة تبقى عند إعادة الاعتماد بعد مغادرة صاحبها، ولا تُضاف حصة جديدة لغير النشط
        $invoice = $this->rawInvoice(['status' => 'pending']);
        $this->shareFor($invoice, $this->gone, 100);

        $out = Commission::validate(['percent' => 10, 'shares' => [['employee_id' => $this->gone->id, 'share' => 100]]], $invoice);

        $this->assertSame($this->gone->id, $out['shares'][0]['employee_id']);
    }

    public function test_apply_replaces_previous_rows_and_sets_columns(): void
    {
        $by = User::factory()->admin()->create();
        $invoice = $this->rawInvoice(['profit_jod' => 200, 'status' => 'pending']);
        Commission::apply($invoice, ['percent' => 10, 'shares' => [['employee_id' => $this->a->id, 'share' => 100]]], $by);
        Commission::apply($invoice, ['percent' => 15, 'shares' => [['employee_id' => $this->b->id, 'share' => 60], ['employee_id' => $this->c->id, 'share' => 40]]], $by);

        $invoice->refresh();
        $this->assertSame('15.00', (string) $invoice->commission_percent);
        $this->assertSame('200.000', (string) $invoice->commission_base_profit_jod);
        $this->assertSame('30.000', (string) $invoice->commission_total_jod);
        $this->assertSame($by->id, (int) $invoice->commission_set_by);
        $this->assertNotNull($invoice->commission_set_at);
        $this->assertSame(
            [[$this->b->id, '60.00', '18.000'], [$this->c->id, '40.00', '12.000']],
            $invoice->commissions->map(fn ($r) => [(int) $r->employee_id, (string) $r->share_percent, (string) $r->amount_jod])->all()
        );

        Commission::apply($invoice, null, $by);
        $invoice->refresh();
        $this->assertNull($invoice->commission_percent);
        $this->assertNull($invoice->commission_total_jod);
        $this->assertCount(0, $invoice->commissions);
    }

    public function test_prefill_existing_then_seller_default_then_empty(): void
    {
        $by = User::factory()->admin()->create();

        $bySeller = $this->rawInvoice(['sold_by' => $this->a->id, 'status' => 'pending']);
        $this->assertSame(['percent' => 10.0, 'shares' => [['employee_id' => $this->a->id, 'share' => 100.0]]], Commission::prefill($bySeller));

        Commission::apply($bySeller, ['percent' => 12, 'shares' => [['employee_id' => $this->b->id, 'share' => 70], ['employee_id' => $this->a->id, 'share' => 30]]], $by);
        $this->assertSame(['percent' => 12.0, 'shares' => [['employee_id' => $this->b->id, 'share' => 70.0], ['employee_id' => $this->a->id, 'share' => 30.0]]], Commission::prefill($bySeller->fresh()));

        $noDefault = $this->rawInvoice(['sold_by' => $this->b->id, 'status' => 'pending']);
        $this->assertSame(['percent' => null, 'shares' => [['employee_id' => $this->b->id, 'share' => 100.0]]], Commission::prefill($noDefault));

        $this->assertSame(['percent' => null, 'shares' => []], Commission::prefill($this->rawInvoice(['sold_by' => null, 'status' => 'pending'])));
        $this->assertSame(['percent' => null, 'shares' => []], Commission::prefill($this->rawInvoice(['sold_by' => $this->gone->id, 'status' => 'pending'])));
    }

    public function test_present_hides_other_shares_from_non_view_all(): void
    {
        $admin = User::factory()->admin()->create();
        $invoice = $this->rawInvoice(['profit_jod' => 200]);
        Commission::apply($invoice, ['percent' => 10, 'shares' => [['employee_id' => $this->a->id, 'share' => 60], ['employee_id' => $this->b->id, 'share' => 40]]], $admin);
        $invoice->refresh();

        $all = Commission::present($invoice, $admin);
        $this->assertSame(10.0, $all['percent']);
        $this->assertSame(20.0, $all['total']);
        $this->assertSame(['سارة', 'أسيل'], array_column($all['shares'], 'name'));

        $sara = $this->a->user;
        $mine = Commission::present($invoice, $sara);
        $this->assertSame(10.0, $mine['percent']);
        $this->assertNull($mine['total']);
        $this->assertSame([['employee_id' => $this->a->id, 'name' => 'سارة', 'share' => 60.0, 'amount' => 12.0]], $mine['shares']);

        $this->assertNull(Commission::present($invoice, $this->c->user));
        $this->assertNull(Commission::present($this->rawInvoice(), $admin));
    }
}
