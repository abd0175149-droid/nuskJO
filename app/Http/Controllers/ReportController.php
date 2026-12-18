<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Disbursement;
use App\Models\Receipt;
use App\Models\LedgerEntry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class ReportController extends Controller
{
    public function agentsBalances(Request $request)
    {
        abort_unless(auth()->user()->can('reports.view'), 403);

        // الرصيد بالدينار من الحساب المحاسبي (نفس مصدر كشف حساب الوكيل) — لا الرصيد المبسّط بالريال
        $agents = Agent::query()
            ->with('account:id,balance')
            ->when($request->search, fn ($q, $s) => $q->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%"))
            ->get(['id', 'name', 'code', 'country', 'currency', 'phone', 'is_active', 'account_id'])
            ->map(function ($a) {
                $a->balance_jod = round((float) ($a->account?->balance ?? 0), 3);
                unset($a->account);
                return $a;
            })
            ->sortByDesc('balance_jod')
            ->values();

        $total = round($agents->sum('balance_jod'), 3);

        return Inertia::render('Reports/AgentsBalances', [
            'title' => 'أرصدة الوكلاء',
            'agents' => $agents,
            'total' => $total,
            'filters' => $request->only(['search']),
        ]);
    }

    public function clientsBalances(Request $request)
    {
        abort_unless(auth()->user()->can('reports.view'), 403);

        // الرصيد بالدينار من الحساب المحاسبي (نفس مصدر كشف الحساب) — لا الرصيد المبسّط
        $clients = Client::query()
            ->with('account:id,balance')
            ->when($request->search, fn ($q, $s) => $q->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%"))
            ->get(['id', 'name', 'code', 'country', 'currency', 'credit_limit_jod', 'phone', 'is_active', 'account_id'])
            ->map(function ($c) {
                $c->balance_jod = round((float) ($c->account?->balance ?? 0), 3);
                unset($c->account);
                return $c;
            })
            ->sortByDesc('balance_jod')
            ->values();

        $total = round($clients->sum('balance_jod'), 3);

        return Inertia::render('Reports/ClientsBalances', [
            'title' => 'ذمم العملاء',
            'clients' => $clients,
            'total' => $total,
            'filters' => $request->only(['search']),
        ]);
    }

    /**
     * تقرير الزبائن المسافرين بتاريخ محدد (حسب تاريخ الرحلة على الفاتورة)
     */
    public function tripDate(Request $request)
    {
        abort_unless(auth()->user()->can('reports.trip_date'), 403);

        // ?: يعامل السلسلة الفارغة (?date=) كاليوم، لا كتاريخ فارغ
        $date = $request->date ?: now()->toDateString();
        $allDates = $request->boolean('all');              // عرض كل المسافرين بأي تاريخ
        // كل المسافرين لمن ينظّم الرحلات (reports.trip_date_all) أو يرى كل الفواتير؛ وغيره مسافرو فواتيره وحده بلا فلتر موظف
        $seesAll = $this->seesAllTravelers();
        $employeeId = $seesAll ? ($request->employee_id ?: null) : null;   // فلتر حسب منشئ الفاتورة (المستخدم)
        $remaining = $request->remaining ?: null;          // 'with' = عليه متبقٍ | 'without' = مسدّدة

        // فواتير تاريخ الرحلة (الصفوف المعروضة). من له صلاحية الصفحة يرى الكل ويفلتر حسب الموظف.
        $invoices = \App\Models\Invoice::query()
            ->with(['client:id,name,code,phone', 'items:id,invoice_id,agent_id,quantity', 'items.agent:id,name,code', 'creator:id,name'])
            ->where('status', 'approved')
            ->when(
                $allDates,
                fn ($q) => $q->whereNotNull('trip_date'),          // كل التواريخ (كل من له تاريخ رحلة)
                fn ($q) => $q->whereDate('trip_date', $date)       // تاريخ محدد
            )
            ->when($employeeId, fn ($q, $eid) => $q->where('created_by', $eid))
            ->when(!$seesAll, fn ($q) => $q->visibleTo(auth()->user()))
            ->orderByDesc('trip_date')
            ->orderBy('invoice_number')
            ->get();

        // المتبقي على كل فاتورة بتوزيع دفعات العميل على فواتيره من الأقدم للأحدث (FIFO)
        $remainingByInvoice = $this->invoiceRemainingFifo($invoices->pluck('client_id')->unique()->filter());

        $rows = $invoices->map(fn ($i) => [
                'invoice_number' => $i->invoice_number,
                'client'  => $i->client?->name,
                'phone'   => $i->client_phone ?: $i->client?->phone,
                'trip_date' => $i->trip_date?->toDateString(),
                'agents'  => $i->items->map(fn ($it) => $it->agent?->name)->filter()->unique()->values(),
                // فاتورة العرض: مقاعدها؛ بنودها متعددة لكل مسافر (تأشيرة وفندق ونقل) فلا تُجمع كمياتها
            'pax'     => $i->offer_id ? (int) $i->offer_seats : (int) $i->items->sum('quantity'),
                'total'   => round((float) $i->total_sell_jod, 3),
                'remaining' => $remainingByInvoice[$i->id] ?? round((float) $i->total_sell_jod, 3),
                'employee' => $i->creator?->name ?: '—',   // اسم حساب منشئ الفاتورة
                'status'  => $i->status,
            ]);

        // فلتر وجود مبلغ متبقٍ
        if ($remaining === 'with') {
            $rows = $rows->filter(fn ($r) => $r['remaining'] > 0.001)->values();
        } elseif ($remaining === 'without') {
            $rows = $rows->filter(fn ($r) => $r['remaining'] <= 0.001)->values();
        }

        // قائمة منشئي الفواتير (للفلترة حسب الموظف): لمن يرى كل المسافرين وحده
        $creators = !$seesAll ? collect() : \App\Models\User::whereIn('id', function ($q) {
                $q->select('created_by')->from('invoices')->whereNotNull('created_by');
            })
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])
            ->values();

        return Inertia::render('Reports/TripDate', [
            'title' => 'الزبائن المسافرون بتاريخ',
            'date' => $date,
            'invoices' => $rows->values(),
            'employees' => $creators,
            'totalPax' => (int) $rows->sum('pax'),
            'totalRemaining' => round((float) $rows->sum('remaining'), 3),
            'filters' => ['date' => $date, 'all' => $allDates, 'employee_id' => $employeeId, 'remaining' => $remaining],
        ]);
    }

    /**
     * حساب المتبقي لكل فاتورة معتمدة (FIFO) — يفوّض للخدمة المشتركة TravelersReport.
     */
    private function invoiceRemainingFifo($clientIds): array
    {
        return \App\Services\TravelersReport::remainingFifo(collect($clientIds));
    }

    /**
     * API: مسافرو اليوم — لبطاقة الصفحة الرئيسية ذاتية التحديث (JSON).
     */
    public function travelersToday()
    {
        abort_unless(auth()->user()->can('reports.trip_date'), 403);

        $date = now()->toDateString();
        $rows = \App\Services\TravelersReport::rowsForDate($date, auth()->user());

        return response()->json([
            'date' => $date,
            'rows' => $rows,
            'totalPax' => (int) array_sum(array_column($rows, 'pax')),
            'totalRemaining' => round((float) array_sum(array_column($rows, 'remaining')), 3),
            'updated_at' => now()->format('H:i:s'),
        ]);
    }

    /**
     * تقرير أرباح كل موظف — مجموع أرباح الفواتير المعتمدة لعملاء الموظف.
     * مستقل تماماً عن قائمة الدخل (المبنية على دفتر الأستاذ).
     */
    public function employeeProfit(Request $request)
    {
        abort_unless(auth()->user()->can('reports.employee_profit'), 403);

        $from = $request->from ?? now()->startOfMonth()->toDateString();
        $to   = $request->to ?? now()->toDateString();

        // تُنسب الأرباح لبائع الفاتورة (sold_by)، وإن لم يُحدَّد فلموظف العميل المسؤول
        $attributionKey = 'COALESCE(invoices.sold_by, clients.employee_id)';

        $rows = \App\Models\Invoice::query()
            ->join('clients', 'clients.id', '=', 'invoices.client_id')
            ->leftJoin('employees', function ($join) use ($attributionKey) {
                $join->on('employees.id', '=', DB::raw($attributionKey));
            })
            ->leftJoin('users', 'users.id', '=', 'employees.user_id')
            ->where('invoices.status', 'approved')
            ->whereBetween('invoices.invoice_date', [$from, $to . ' 23:59:59'])
            ->groupBy(DB::raw($attributionKey), 'users.name', 'employees.employee_number')
            ->selectRaw($attributionKey . ' as employee_id, users.name as employee_name, employees.employee_number as employee_number,
                COUNT(DISTINCT invoices.id) as invoices, COUNT(DISTINCT clients.id) as clients,
                ROUND(SUM(invoices.profit_jod), 3) as profit_jod, ROUND(SUM(invoices.total_sell_jod), 3) as sell_jod')
            ->orderByDesc('profit_jod')
            ->get()
            ->map(fn ($r) => [
                'employee_id' => $r->employee_id,
                'employee' => $r->employee_id ? ($r->employee_name ?: 'موظف #' . $r->employee_id) : 'غير مُسند لموظف',
                'employee_number' => $r->employee_number,
                'invoices' => (int) $r->invoices,
                'clients' => (int) $r->clients,
                'profit_jod' => (float) $r->profit_jod,
                'sell_jod' => (float) $r->sell_jod,
            ]);

        return Inertia::render('Reports/EmployeeProfit', [
            'title' => 'أرباح الموظفين',
            'rows' => $rows,
            'totalProfit' => round((float) $rows->sum('profit_jod'), 3),
            'filters' => ['from' => $from, 'to' => $to],
        ]);
    }

    /**
     * العمولات (قرار المالك 2026-12-18): حصص الموظفين من عمولات الفواتير المعتمدة، بشهر تاريخ الفاتورة.
     * من يرى كل الفواتير يرى ملخصاً لكل موظف ويفلتر؛ وغيره يرى حصصه وحده («عمولاتي»). رقم في التقرير فقط.
     */
    public function commissions(Request $request)
    {
        $user = auth()->user();
        abort_unless($user->can('reports.commissions'), 403);

        $from = $request->from ?: now()->startOfMonth()->toDateString();
        $to = $request->to ?: now()->toDateString();
        $seesAll = \App\Support\InvoiceVisibility::seesAll($user);
        $employeeId = $seesAll ? ($request->employee_id ?: null) : ($user->employee?->id ?? 0);

        $rows = DB::table('invoice_commissions as ic')
            ->join('invoices as i', 'i.id', '=', 'ic.invoice_id')
            ->leftJoin('clients as c', 'c.id', '=', 'i.client_id')
            ->leftJoin('employees as e', 'e.id', '=', 'ic.employee_id')
            ->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->where('i.status', 'approved')->whereNull('i.deleted_at')
            ->whereBetween('i.invoice_date', [$from, $to.' 23:59:59'])
            ->when($employeeId !== null, fn ($q) => $q->where('ic.employee_id', $employeeId))
            ->orderBy('i.invoice_date')->orderBy('i.id')->orderBy('ic.id')
            ->get([
                'i.id as invoice_id', 'i.invoice_number', 'i.invoice_date', 'c.name as client', 'ic.employee_id', 'u.name as employee',
                'i.commission_base_profit_jod as profit', 'i.commission_percent as percent', 'ic.share_percent as share', 'ic.amount_jod as amount',
            ])
            ->map(fn ($r) => [
                'invoice_id' => (int) $r->invoice_id,
                'invoice_number' => $r->invoice_number,
                'invoice_date' => substr((string) $r->invoice_date, 0, 10),
                'client' => $r->client,
                'employee_id' => (int) $r->employee_id,
                'employee' => $r->employee ?: ('موظف #'.$r->employee_id),
                'profit' => round((float) $r->profit, 3),
                'percent' => (float) $r->percent,
                'share' => (float) $r->share,
                'amount' => round((float) $r->amount, 3),
            ]);

        $summary = $seesAll ? $rows->groupBy('employee_id')->map(fn ($g) => [
            'employee_id' => $g->first()['employee_id'],
            'employee' => $g->first()['employee'],
            'invoices' => $g->pluck('invoice_id')->unique()->count(),
            'profit' => round($g->sum('profit'), 3),
            'amount' => round($g->sum('amount'), 3),
        ])->sortByDesc('amount')->values() : null;

        return Inertia::render('Reports/Commissions', [
            'title' => $seesAll ? 'العمولات' : 'عمولاتي',
            'rows' => $rows->values(),
            'summary' => $summary,
            'employees' => $seesAll ? \App\Models\Employee::with('user:id,name')->orderBy('id')->get()
                ->map(fn ($e) => ['id' => $e->id, 'name' => $e->user?->name ?? ('موظف #'.$e->id)])->values() : [],
            'filters' => ['from' => $from, 'to' => $to, 'employee_id' => $seesAll ? $employeeId : null],
            'seesAll' => $seesAll,
            'total' => round((float) $rows->sum('amount'), 3),
        ]);
    }

    /**
     * منشئ التقارير التفاعلي (تجميع الخدمات حسب الوكيل/العميل)
     */
    public function builder()
    {
        abort_unless(auth()->user()->can('reports.view'), 403);

        return Inertia::render('Reports/Builder', [
            'title' => 'منشئ التقارير',
            'data' => \App\Services\ReportBuilderService::dataset(auth()->user()),
        ]);
    }

    public function profitLoss(Request $request)
    {
        abort_unless(auth()->user()->can('reports.view'), 403);

        $from = $request->from ?? now()->startOfMonth()->toDateString();
        $to = $request->to ?? now()->toDateString();

        $invoicesJod = Invoice::where('status', 'approved')->whereBetween('invoice_date', [$from, $to])->sum('total_jod');
        $disbursementsJod = Disbursement::where('status', 'approved')->whereBetween('disbursement_date', [$from, $to])->sum('amount_jod');
        $receiptsJod = Receipt::where('status', 'approved')->whereBetween('receipt_date', [$from, $to])->sum('amount_jod');

        return Inertia::render('Reports/ProfitLoss', [
            'title' => 'الأرباح والخسائر',
            'data' => [
                'invoices_jod' => (float)$invoicesJod,
                'disbursements_jod' => (float)$disbursementsJod,
                'receipts_jod' => (float)$receiptsJod,
            ],
            'filters' => ['from' => $from, 'to' => $to],
        ]);
    }

    public function dailySummary(Request $request)
    {
        abort_unless(auth()->user()->can('reports.view'), 403);

        $date = $request->date ?? now()->toDateString();
        $user = auth()->user();

        $disbQuery = Disbursement::with('agent:id,name')->whereDate('disbursement_date', $date);
        $rectQuery = Receipt::with('client:id,name')->whereDate('receipt_date', $date);
        $invQuery = Invoice::with(['client:id,name'])->whereDate('invoice_date', $date);

        // الموظف يرى الملخص الخاص به فقط: السندات بمنشئها، والفواتير بقاعدة الاطلاع (أنشأها أو باعها أو له حصة)
        if (!$user->isAdmin()) {
            $disbQuery->where('created_by', $user->id);
            $rectQuery->where('created_by', $user->id);
        }
        $invQuery->visibleTo($user);

        $disbursements = $disbQuery->get();
        $receipts = $rectQuery->get();
        $invoices = $invQuery->get();

        return Inertia::render('Reports/DailySummary', [
            'title' => 'ملخص يومي',
            'date' => $date,
            'disbursements' => $disbursements,
            'receipts' => $receipts,
            'invoices' => $invoices,
            'totals' => [
                'disbursements_jod' => $disbursements->where('status', 'approved')->sum('amount_jod'),
                'receipts_jod' => $receipts->where('status', 'approved')->sum('amount_jod'),
                'invoices_jod' => $invoices->where('status', 'approved')->sum('total_sell_jod'),
            ],
        ]);
    }

    /** كل المسافرين: منظّم الرحلات (reports.trip_date_all) أو من يرى كل الفواتير */
    private function seesAllTravelers(): bool
    {
        return auth()->user()->can('reports.trip_date_all') || \App\Support\InvoiceVisibility::seesAll(auth()->user());
    }
}
