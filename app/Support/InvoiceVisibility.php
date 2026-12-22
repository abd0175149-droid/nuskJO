<?php

namespace App\Support;

use App\Models\Invoice;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * من يرى الفاتورة (2026-12-18، ووُسّع 2026-12-22): من يملك invoices.view_all يرى الكل، وغيره يرى «فاتورته» فقط:
 * أنشأها، أو هو بائعها (sold_by)، أو له حصة في عمولتها، أو هو الموظف المسؤول عن عميلها (clients.employee_id).
 * أي موظف يفوتر أي عميل، فيراها من أدخلها ومسؤول العميل والمدير.
 *
 * تُطبَّق صراحةً في كل شاشة وكل مسار برقم فاتورة، لا نطاقاً عاماً على Invoice: عدّ مقاعد العرض
 * والقيود والمصالحة وكشف العميل وتوزيع الدفعات (FIFO) يجب أن ترى كل الفواتير.
 * والفحص في الكود لا في وسيط perm: لأن الإنتاج يعمل بـ AUTHZ_MODE=log.
 */
final class InvoiceVisibility
{
    public static function seesAll(User $user): bool
    {
        return $user->can('invoices.view_all');
    }

    /** يقيّد استعلام فواتير (Eloquent أو Query Builder، والجدول قد يكون باسم مستعار) بما يراه المستخدم */
    public static function constrain(EloquentBuilder|QueryBuilder $query, User $user, string $table = 'invoices'): void
    {
        if (self::seesAll($user)) {
            return;
        }

        $employeeId = $user->employee?->id;
        $query->where(function ($q) use ($user, $employeeId, $table) {
            $q->where("{$table}.created_by", $user->id);
            // بلا ملف موظف لا يطابق بائعاً ولا حصة: لا مقارنة مع NULL تفتح فواتير بلا بائع
            if ($employeeId) {
                $q->orWhere("{$table}.sold_by", $employeeId)
                    ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('invoice_commissions')
                        ->whereColumn('invoice_commissions.invoice_id', "{$table}.id")
                        ->where('invoice_commissions.employee_id', $employeeId))
                    ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('clients')
                        ->whereColumn('clients.id', "{$table}.client_id")
                        ->where('clients.employee_id', $employeeId));
            }
        });
    }

    public static function allows(Invoice $invoice, User $user): bool
    {
        if (self::seesAll($user) || (int) $invoice->created_by === (int) $user->id) {
            return true;
        }
        $employeeId = $user->employee?->id;
        if (!$employeeId) {
            return false;
        }

        return (int) $invoice->sold_by === (int) $employeeId
            || $invoice->commissions()->where('employee_id', $employeeId)->exists()
            || \App\Models\Client::whereKey($invoice->client_id)->where('employee_id', $employeeId)->exists();
    }

    /** 404 لا 403: لا يكشف للموظف أن فاتورة بهذا الرقم موجودة */
    public static function authorize(Invoice $invoice, User $user): void
    {
        abort_unless(self::allows($invoice, $user), 404);
    }
}
