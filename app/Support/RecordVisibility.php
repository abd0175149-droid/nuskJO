<?php

namespace App\Support;

use App\Models\Client;
use App\Models\Disbursement;
use App\Models\Receipt;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * من يرى السند والعميل (2026-12-21، يكمل InvoiceVisibility):
 *  - سند القبض: منشئه والموظف المسؤول عن عميله (2026-12-22: أي موظف يقبض من أي عميل).
 *  - سند الصرف: منشئه وحده (لا عميل له). ومن يملك receipts.view_all / disbursements.view_all يرى الكل.
 *  - العميل: منشئه، أو موظفه المسؤول، أو من له عليه فاتورة يراها، أو سند قبض أنشأه. وclients.view_all يرى الكل.
 *
 * تُطبَّق صراحةً في كل شاشة ومسار برقم، لا نطاقاً عاماً: القيود والأرصدة وFIFO وكشف العميل ترى كل السجلات.
 * والفحص في الكود لا في وسيط perm: لأن الإنتاج يعمل بـ AUTHZ_MODE=log.
 */
final class RecordVisibility
{
    public static function seesAll(User $user, string $module): bool
    {
        return $user->can("{$module}.view_all");
    }

    /** سندات: منشئها فقط */
    public static function constrainOwned(EloquentBuilder|QueryBuilder $query, User $user, string $module, string $table): void
    {
        if (!self::seesAll($user, $module)) {
            $query->where("{$table}.created_by", $user->id);
        }
    }

    /** سند القبض: منشئه، أو الموظف المسؤول عن عميله */
    public static function constrainReceipts(EloquentBuilder|QueryBuilder $query, User $user, string $table = 'receipts'): void
    {
        if (self::seesAll($user, 'receipts')) {
            return;
        }

        $employeeId = $user->employee?->id;
        $query->where(function ($q) use ($user, $employeeId, $table) {
            $q->where("{$table}.created_by", $user->id);
            // بلا ملف موظف لا مقارنة مع NULL تفتح سندات العملاء غير المُسندين
            if ($employeeId) {
                $q->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('clients')
                    ->whereColumn('clients.id', "{$table}.client_id")
                    ->where('clients.employee_id', $employeeId));
            }
        });
    }

    public static function constrainClients(EloquentBuilder|QueryBuilder $query, User $user, string $table = 'clients'): void
    {
        if (self::seesAll($user, 'clients')) {
            return;
        }

        $employeeId = $user->employee?->id;
        $query->where(function ($q) use ($user, $employeeId, $table) {
            $q->where("{$table}.created_by", $user->id);
            // بلا ملف موظف لا مقارنة مع NULL تفتح العملاء غير المُسندين
            if ($employeeId) {
                $q->orWhere("{$table}.employee_id", $employeeId);
            }
            $q->orWhereExists(function ($sub) use ($user, $table) {
                $sub->selectRaw('1')->from('invoices')
                    ->whereColumn('invoices.client_id', "{$table}.id")
                    ->whereNull('invoices.deleted_at');
                InvoiceVisibility::constrain($sub, $user);
            })->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('receipts')
                ->whereColumn('receipts.client_id', "{$table}.id")
                ->whereNull('receipts.deleted_at')
                ->where('receipts.created_by', $user->id));
        });
    }

    public static function allows(Model $model, User $user): bool
    {
        return match (true) {
            $model instanceof Receipt => Receipt::query()->whereKey($model->getKey())->visibleTo($user)->exists(),
            $model instanceof Disbursement => self::seesAll($user, 'disbursements') || (int) $model->created_by === (int) $user->id,
            $model instanceof Client => Client::query()->whereKey($model->getKey())->visibleTo($user)->exists(),
            default => false,
        };
    }

    /** 404 لا 403: لا يكشف للموظف أن سجلاً بهذا الرقم موجود */
    public static function authorize(Model $model, User $user): void
    {
        abort_unless(self::allows($model, $user), 404);
    }
}
