<?php

namespace Tests\Concerns;

use App\Models\Client;
use App\Models\Disbursement;
use App\Models\Receipt;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * فواتير وموظفون للاختبار بإدخال مباشر: بلا مسار الحفظ الكامل (البنود والقيود)،
 * فيُختبر الاطلاع والعمولة وحدهما.
 */
trait BuildsInvoices
{
    /** موظف مرتبط بالمستخدم (بائع أو صاحب حصة) */
    protected function employeeFor(User $user, array $attrs = []): Employee
    {
        return Employee::create($attrs + [
            'employee_number' => 'E-'.$user->id,
            'user_id' => $user->id,
            'hire_date' => '2024-01-01',
            'is_active' => true,
        ]);
    }

    /** فاتورة بحقول مختصرة: created_by وsold_by وstatus وprofit_jod... */
    protected function rawInvoice(array $attrs = []): Invoice
    {
        if (!array_key_exists('created_by', $attrs)) {
            $attrs['created_by'] = User::factory()->create()->id;
        }
        $id = DB::table('invoices')->insertGetId($attrs + [
            'invoice_number' => 'INV-T-'.uniqid(),
            'client_id' => Client::factory()->create(['is_active' => true])->id,
            'exchange_rate_snapshot' => 0.19,
            'invoice_date' => '2026-12-10',
            'trip_date' => '2026-12-20',
            'total_sell_jod' => 300,
            'total_cost_jod' => 100,
            'profit_jod' => 200,
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Invoice::withTrashed()->findOrFail($id);
    }

    /** حصة عمولة مباشرة (لاختبار الاطلاع دون مسار الاعتماد) */
    protected function shareFor(Invoice $invoice, Employee $employee, float $share = 100, float $amount = 0): void
    {
        DB::table('invoice_commissions')->insert([
            'invoice_id' => $invoice->id, 'employee_id' => $employee->id,
            'share_percent' => $share, 'amount_jod' => $amount,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** عميل بمنشئ وموظف مسؤول اختياريين */
    protected function rawClient(array $attrs = []): Client
    {
        return Client::factory()->create($attrs + ['is_active' => true, 'created_by' => null, 'employee_id' => null]);
    }

    /** سند قبض بإدخال مباشر (بلا قيد) */
    protected function rawReceipt(array $attrs = []): Receipt
    {
        $id = DB::table('receipts')->insertGetId($attrs + [
            'receipt_number' => 'REC-T-'.uniqid(),
            'client_id' => $attrs['client_id'] ?? $this->rawClient()->id,
            'amount_jod' => 50,
            'payment_method' => 'cash',
            'receipt_date' => '2026-12-10',
            'status' => 'pending',
            'created_by' => $attrs['created_by'] ?? User::factory()->create()->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return Receipt::findOrFail($id);
    }

    /** سند صرف بإدخال مباشر (بلا قيد)، على أول حساب في الشجرة أو حساب جديد */
    protected function rawDisbursement(array $attrs = []): Disbursement
    {
        $account = DB::table('accounts')->value('id') ?? DB::table('accounts')->insertGetId([
            'code' => '5999', 'name' => 'اختبار', 'type' => 'expense', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = DB::table('disbursements')->insertGetId($attrs + [
            'disbursement_number' => 'DSB-T-'.uniqid(),
            'account_id' => $account,
            'amount' => 40,
            'payment_method' => 'cash',
            'disbursement_date' => '2026-12-10',
            'description' => 'اختبار',
            'status' => 'pending',
            'created_by' => $attrs['created_by'] ?? User::factory()->create()->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return Disbursement::findOrFail($id);
    }
}
