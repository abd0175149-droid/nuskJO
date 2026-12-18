<?php

namespace Tests\Feature\Invoices;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\Offer;
use App\Models\User;
use App\Services\ReportBuilderService;
use App\Services\TravelersReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsInvoices;
use Tests\TestCase;

/**
 * الشاشات الأخرى تعرض فواتير الموظف وحده: الملخص اليومي، ومنشئ التقارير، والمسافرون بتاريخ ومسافرو اليوم،
 * وتبويب فواتير العرض. أما ما يُحسب من كل الفواتير (المتبقي FIFO، ومقاعد العرض) فيبقى على الكل.
 */
class ScopedScreensTest extends TestCase
{
    use BuildsInvoices, RefreshDatabase;

    private User $me;
    private User $colleague;
    private int $colEmp;

    protected function setUp(): void
    {
        parent::setUp();
        $perms = ['invoices.view', 'reports.view', 'reports.trip_date', 'offers.view'];
        $this->me = User::factory()->withPermissions($perms)->create(['name' => 'أنا']);
        $this->colleague = User::factory()->withPermissions($perms)->create(['name' => 'زميلي']);
        $this->employeeFor($this->me);
        $this->colEmp = $this->employeeFor($this->colleague)->id;
    }

    private function props(string $url, ?User $as = null): array
    {
        $props = [];
        $this->actingAs($as ?? $this->me)->get($url)->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    public function test_daily_summary_lists_invoices_sold_by_me_but_created_by_colleague(): void
    {
        $soldByMe = $this->rawInvoice(['created_by' => $this->colleague->id, 'sold_by' => $this->me->employee->id, 'invoice_date' => '2026-12-10']);
        $this->rawInvoice(['created_by' => $this->colleague->id, 'sold_by' => $this->colEmp, 'invoice_date' => '2026-12-10']);

        $props = $this->props('/reports/daily-summary?date=2026-12-10');

        $this->assertSame([$soldByMe->id], array_column($props['invoices'], 'id'));
    }

    public function test_builder_dataset_excludes_foreign_invoices(): void
    {
        $service = DB::table('services')->insertGetId(['name' => 'فندق', 'code' => 'HTL', 'created_at' => now(), 'updated_at' => now()]);
        $mine = $this->rawInvoice(['created_by' => $this->me->id]);
        $theirs = $this->rawInvoice(['created_by' => $this->colleague->id, 'sold_by' => $this->colEmp]);
        foreach ([$mine, $theirs] as $inv) {
            DB::table('invoice_items')->insert(['invoice_id' => $inv->id, 'item_type' => 'service', 'service_id' => $service, 'description' => 'x',
                'quantity' => 1, 'unit_price_sar' => 0, 'sell_price_jod' => 0, 'total_cost_sar' => 0, 'total_cost_jod' => 100, 'total_sell_jod' => 0,
                'created_at' => now()]);
        }

        $this->assertSame([$mine->id], array_column(ReportBuilderService::dataset($this->me)['facts'], 'ii'));
        $this->assertEqualsCanonicalizing([$mine->id, $theirs->id], array_column(ReportBuilderService::dataset(null)['facts'], 'ii'));
        $this->assertSame([$mine->id], array_column($this->props('/reports/builder')['data']['facts'], 'ii'));
    }

    public function test_trip_date_shows_only_visible_unless_trip_date_all(): void
    {
        $mine = $this->rawInvoice(['created_by' => $this->me->id, 'trip_date' => '2026-12-20']);
        $theirs = $this->rawInvoice(['created_by' => $this->colleague->id, 'sold_by' => $this->colEmp, 'trip_date' => '2026-12-20']);

        $scoped = $this->props('/reports/trip-date?date=2026-12-20');
        $this->assertSame([$mine->invoice_number], array_column($scoped['invoices'], 'invoice_number'));
        $this->assertSame([], $scoped['employees']);
        // فلتر الموظف يُتجاهل لمن لا يرى الكل
        $this->assertSame([$mine->invoice_number], array_column($this->props("/reports/trip-date?date=2026-12-20&employee_id={$this->colleague->id}")['invoices'], 'invoice_number'));

        $organiser = User::factory()->withPermissions(['reports.trip_date', 'reports.trip_date_all'], 'organiser')->create();
        $all = $this->props('/reports/trip-date?date=2026-12-20', $organiser);
        $this->assertEqualsCanonicalizing([$mine->invoice_number, $theirs->invoice_number], array_column($all['invoices'], 'invoice_number'));
        $this->assertNotSame([], $all['employees']);
    }

    public function test_trip_date_remaining_counts_colleague_invoices_of_same_client(): void
    {
        // دفعة العميل 100 تسدّد فاتورة الزميل الأقدم (100) أولاً، فيبقى على فاتورتي 50 كاملة
        $client = Client::factory()->create(['is_active' => true]);
        $this->rawInvoice(['created_by' => $this->colleague->id, 'sold_by' => $this->colEmp, 'client_id' => $client->id,
            'invoice_date' => '2026-12-01', 'trip_date' => '2026-12-25', 'total_sell_jod' => 100]);
        $mine = $this->rawInvoice(['created_by' => $this->me->id, 'client_id' => $client->id,
            'invoice_date' => '2026-12-05', 'trip_date' => '2026-12-20', 'total_sell_jod' => 50]);
        DB::table('receipts')->insert(['receipt_number' => 'RC-1', 'client_id' => $client->id, 'amount_jod' => 100, 'payment_method' => 'cash',
            'receipt_date' => '2026-12-06', 'created_by' => $this->colleague->id, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);

        $rows = $this->props('/reports/trip-date?date=2026-12-20')['invoices'];

        $this->assertSame([$mine->invoice_number], array_column($rows, 'invoice_number'));
        $this->assertEquals(50, $rows[0]['remaining']);
    }

    public function test_travelers_today_scoped_and_owner_reports_unscoped(): void
    {
        $today = now()->toDateString();
        $mine = $this->rawInvoice(['created_by' => $this->me->id, 'trip_date' => $today]);
        $theirs = $this->rawInvoice(['created_by' => $this->colleague->id, 'sold_by' => $this->colEmp, 'trip_date' => $today]);

        $rows = $this->actingAs($this->me)->getJson('/api/travelers-today')->assertOk()->json('rows');
        $this->assertSame([$mine->invoice_number], array_column($rows, 'invoice_number'));

        // المساعد الإداري (OwnerReports) يستدعيها بلا مشاهد: الكل
        $this->assertEqualsCanonicalizing([$mine->invoice_number, $theirs->invoice_number], array_column(TravelersReport::rowsForDate($today), 'invoice_number'));
    }

    public function test_offer_sales_tab_lists_only_visible_invoices_but_seat_counts_are_global(): void
    {
        $offer = Offer::factory()->create(['total_seats' => 20]);
        $mine = $this->rawInvoice(['created_by' => $this->me->id, 'offer_id' => $offer->id, 'offer_seats' => 2]);
        $this->rawInvoice(['created_by' => $this->colleague->id, 'sold_by' => $this->colEmp, 'offer_id' => $offer->id, 'offer_seats' => 3]);
        $this->rawInvoice(['created_by' => $this->colleague->id, 'sold_by' => $this->colEmp, 'offer_id' => $offer->id, 'offer_seats' => 4, 'status' => 'pending']);

        $sales = $this->props("/offers/{$offer->id}")['sales'];

        $this->assertSame([$mine->id], array_column($sales['invoices'], 'id'));
        $this->assertSame(5, $sales['seats']['approved']);
        $this->assertSame(4, $sales['seats']['pending']);
        $this->assertSame(Invoice::where('offer_id', $offer->id)->count(), 3);
    }
}
