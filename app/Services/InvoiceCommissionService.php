<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Invoice;
use App\Models\User;
use App\Support\InvoiceVisibility;
use InvalidArgumentException;

/**
 * عمولة الفاتورة (قرار المالك 2026-12-18): يحدد المدير عند الاعتماد نسبة واحدة من صافي ربح الفاتورة،
 * ثم يوزّع مبلغها حصصاً على موظف أو أكثر (مجموعها 100%). رقم في التقارير فقط: لا قيد ولا رواتب.
 *
 * المبلغ لقطة وقت الاعتماد من profit_jod، فلا يتغير التقرير إلا بتعديل الفاتورة وإعادة اعتمادها.
 */
final class InvoiceCommissionService
{
    /** الحصص بعد الحساب: المجموع = round(max(ربح،0) × نسبة/100، 3)، وفارق التقريب لصاحب الحصة الأكبر */
    public static function compute(float $profitJod, float $percent, array $shares): array
    {
        $total = round(max($profitJod, 0) * $percent / 100, 3);
        $rows = array_map(fn ($s) => [
            'employee_id' => (int) $s['employee_id'],
            'share' => (float) $s['share'],
            'amount' => round($total * (float) $s['share'] / 100, 3),
        ], array_values($shares));

        $diff = round($total - array_sum(array_column($rows, 'amount')), 3);
        if ($rows && $diff != 0.0) {
            $largest = 0;
            foreach ($rows as $i => $r) {
                if ($r['share'] > $rows[$largest]['share']) {
                    $largest = $i;
                }
            }
            $rows[$largest]['amount'] = round($rows[$largest]['amount'] + $diff, 3);
        }

        return ['total' => $total, 'shares' => $rows];
    }

    /**
     * يتحقق من طلب الاعتماد: null = بلا عمولة. يقبل موظفاً غير نشط فقط إن كانت له حصة على هذه الفاتورة
     * (حصة مكتسبة تبقى بعد مغادرته)، والحصص الجديدة للموظفين النشطين وحدهم.
     *
     * @throws InvalidArgumentException برسالة عربية تُعرض للمدير
     */
    public static function validate(mixed $input, ?Invoice $invoice = null): ?array
    {
        if ($input === null) {
            return null;
        }
        if (!is_array($input)) {
            throw new InvalidArgumentException('بيانات العمولة غير صالحة.');
        }

        $percent = $input['percent'] ?? null;
        if (!is_numeric($percent) || (float) $percent <= 0 || (float) $percent > 100) {
            throw new InvalidArgumentException('نسبة العمولة يجب أن تكون أكبر من صفر ولا تتجاوز 100%.');
        }
        $shares = $input['shares'] ?? null;
        if (!is_array($shares) || $shares === []) {
            throw new InvalidArgumentException('اختر موظفاً واحداً على الأقل لعمولة الفاتورة.');
        }

        $out = [];
        foreach (array_values($shares) as $s) {
            $employeeId = is_array($s) ? ($s['employee_id'] ?? null) : null;
            $share = is_array($s) ? ($s['share'] ?? null) : null;
            if (!is_numeric($employeeId) || !is_numeric($share) || (float) $share <= 0 || (float) $share > 100) {
                throw new InvalidArgumentException('حصة كل موظف يجب أن تكون أكبر من صفر ولا تتجاوز 100%.');
            }
            if (isset($out[(int) $employeeId])) {
                throw new InvalidArgumentException('لا يتكرر الموظف في حصص العمولة.');
            }
            $out[(int) $employeeId] = ['employee_id' => (int) $employeeId, 'share' => round((float) $share, 2)];
        }

        if (abs(array_sum(array_column($out, 'share')) - 100) > 0.01) {
            throw new InvalidArgumentException('مجموع حصص العمولة يجب أن يكون 100%.');
        }

        $ids = array_keys($out);
        $known = Employee::whereIn('id', $ids)->pluck('is_active', 'id');
        $held = $invoice ? $invoice->commissions()->pluck('employee_id')->map(fn ($v) => (int) $v)->all() : [];
        foreach ($ids as $id) {
            if (!$known->has($id)) {
                throw new InvalidArgumentException('موظف غير موجود في حصص العمولة.');
            }
            if (!$known[$id] && !in_array($id, $held, true)) {
                throw new InvalidArgumentException('لا تُضاف حصة عمولة لموظف غير نشط.');
            }
        }

        return ['percent' => round((float) $percent, 2), 'shares' => array_values($out)];
    }

    /** يكتب العمولة على الفاتورة ويستبدل حصصها؛ يُستدعى داخل معاملة الاعتماد. null يمسحها */
    public static function apply(Invoice $invoice, ?array $commission, User $by): void
    {
        $invoice->commissions()->delete();

        if ($commission === null) {
            $invoice->forceFill([
                'commission_percent' => null, 'commission_base_profit_jod' => null, 'commission_total_jod' => null,
                'commission_set_by' => null, 'commission_set_at' => null,
            ])->save();

            return;
        }

        $profit = (float) $invoice->profit_jod;
        $calc = self::compute($profit, $commission['percent'], $commission['shares']);
        $invoice->forceFill([
            'commission_percent' => $commission['percent'],
            'commission_base_profit_jod' => round($profit, 3),
            'commission_total_jod' => $calc['total'],
            'commission_set_by' => $by->id,
            'commission_set_at' => now(),
        ])->save();

        foreach ($calc['shares'] as $row) {
            $invoice->commissions()->create([
                'employee_id' => $row['employee_id'], 'share_percent' => $row['share'], 'amount_jod' => $row['amount'],
            ]);
        }
    }

    /** ما تُفتح به نافذة الاعتماد: العمولة السابقة (إعادة اعتماد)، أو نسبة البائع المعتادة وحصته 100% */
    public static function prefill(Invoice $invoice): array
    {
        if ($invoice->commission_percent !== null) {
            return [
                'percent' => (float) $invoice->commission_percent,
                'shares' => $invoice->commissions()->get()->map(fn ($r) => [
                    'employee_id' => (int) $r->employee_id, 'share' => (float) $r->share_percent,
                ])->all(),
            ];
        }

        $seller = $invoice->sold_by ? Employee::find($invoice->sold_by) : null;
        if (!$seller || !$seller->is_active) {
            return ['percent' => null, 'shares' => []];
        }

        return [
            'percent' => $seller->default_commission_percent !== null ? (float) $seller->default_commission_percent : null,
            'shares' => [['employee_id' => (int) $seller->id, 'share' => 100.0]],
        ];
    }

    /** العمولة كما تُعرض: الكل لمن يرى كل الفواتير، وحصة المشاهد وحده لغيره (null إن لم تكن له حصة) */
    public static function present(Invoice $invoice, User $viewer): ?array
    {
        if ($invoice->commission_percent === null) {
            return null;
        }

        $rows = $invoice->commissions()->with('employee.user:id,name')->get()->map(fn ($r) => [
            'employee_id' => (int) $r->employee_id,
            'name' => $r->employee?->user?->name ?? ('موظف #'.$r->employee_id),
            'share' => (float) $r->share_percent,
            'amount' => (float) $r->amount_jod,
        ]);

        if (InvoiceVisibility::seesAll($viewer)) {
            return [
                'percent' => (float) $invoice->commission_percent,
                'base' => (float) $invoice->commission_base_profit_jod,
                'total' => (float) $invoice->commission_total_jod,
                'shares' => $rows->values()->all(),
            ];
        }

        $mine = $rows->where('employee_id', (int) $viewer->employee?->id)->values();
        if (!$viewer->employee || $mine->isEmpty()) {
            return null;
        }

        return ['percent' => (float) $invoice->commission_percent, 'base' => null, 'total' => null, 'shares' => $mine->all()];
    }
}
