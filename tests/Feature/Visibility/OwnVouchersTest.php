<?php

namespace Tests\Feature\Visibility;

use App\Models\Client;
use App\Models\Receipt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsInvoices;
use Tests\TestCase;

/**
 * سندات القبض والصرف: الموظف يرى ما أنشأه وحده في القائمة والبحث والطباعة والملخص اليومي،
 * ويسجّل سند قبض لأي عميل نشط، فيراه هو والموظف المسؤول عن العميل. ومن يملك view_all يرى الكل.
 */
class OwnVouchersTest extends TestCase
{
    use BuildsInvoices, RefreshDatabase;

    private User $me;
    private User $colleague;
    private Client $myClient;
    private Client $theirClient;

    protected function setUp(): void
    {
        parent::setUp();
        $perms = ['receipts.view', 'receipts.create', 'disbursements.view', 'disbursements.create', 'clients.view', 'reports.view'];
        $this->me = User::factory()->withPermissions($perms)->create();
        $this->colleague = User::factory()->withPermissions($perms)->create();
        $this->myClient = $this->rawClient(['created_by' => $this->me->id, 'name' => 'عميلي']);
        $this->theirClient = $this->rawClient(['created_by' => $this->colleague->id, 'name' => 'زبون الزميل']);
    }

    private function props(string $url, User $as, string $component): array
    {
        $props = [];
        $this->actingAs($as)->get($url)->assertOk()->assertInertia(function (Assert $page) use (&$props, $component) {
            $page->component($component, false);
            $props = $page->toArray()['props'];
        });

        return $props;
    }

    public function test_receipts_index_lists_own_only_and_search_does_not_leak(): void
    {
        $mine = $this->rawReceipt(['created_by' => $this->me->id, 'client_id' => $this->myClient->id]);
        $theirs = $this->rawReceipt(['created_by' => $this->colleague->id, 'client_id' => $this->theirClient->id]);

        $rows = $this->props('/receipts', $this->me, 'Receipts/Index')['receipts']['data'];
        $this->assertSame([$mine->id], array_column($rows, 'id'));

        $rows = $this->props('/receipts?search='.urlencode('زبون الزميل'), $this->me, 'Receipts/Index')['receipts']['data'];
        $this->assertSame([], $rows);
        $rows = $this->props('/receipts?search='.urlencode($theirs->receipt_number), $this->me, 'Receipts/Index')['receipts']['data'];
        $this->assertSame([], $rows);

        $admin = User::factory()->admin()->create();
        $this->assertCount(2, $this->props('/receipts', $admin, 'Receipts/Index')['receipts']['data']);
    }

    public function test_receipts_index_client_picker_holds_every_active_client(): void
    {
        $inactive = $this->rawClient(['created_by' => $this->me->id, 'is_active' => false]);

        $ids = array_column($this->props('/receipts', $this->me, 'Receipts/Index')['clients'], 'id');
        sort($ids);

        $this->assertSame([$this->myClient->id, $this->theirClient->id], $ids);
        $this->assertNotContains($inactive->id, $ids);
    }

    public function test_receipt_for_a_colleagues_client_is_saved_and_seen_by_creator_and_responsible_only(): void
    {
        $responsible = User::factory()->withPermissions(['receipts.view'])->create();
        $client = $this->rawClient(['created_by' => $this->colleague->id, 'employee_id' => $this->employeeFor($responsible)->id]);
        $third = User::factory()->withPermissions(['receipts.view'])->create();
        $this->employeeFor($third);

        $this->actingAs($this->me)->post('/receipts', [
            'client_id' => $client->id, 'amount_jod' => 10, 'payment_method' => 'cash',
        ])->assertSessionHasNoErrors();

        $receipt = Receipt::sole();
        $this->assertSame($client->id, (int) $receipt->client_id);
        $this->assertTrue(\App\Support\RecordVisibility::allows($receipt, $this->me));
        $this->assertTrue(\App\Support\RecordVisibility::allows($receipt, $responsible));
        $this->assertFalse(\App\Support\RecordVisibility::allows($receipt, $third));
        $this->assertFalse(\App\Support\RecordVisibility::allows($receipt, $this->colleague));
    }

    public function test_disbursements_index_lists_own_only_and_search_does_not_leak(): void
    {
        $mine = $this->rawDisbursement(['created_by' => $this->me->id, 'description' => 'دفعتي']);
        $theirs = $this->rawDisbursement(['created_by' => $this->colleague->id, 'description' => 'دفعة الزميل']);

        $rows = $this->props('/disbursements', $this->me, 'Disbursements/Index')['disbursements']['data'];
        $this->assertSame([$mine->id], array_column($rows, 'id'));

        $rows = $this->props('/disbursements?search='.urlencode('دفعة الزميل'), $this->me, 'Disbursements/Index')['disbursements']['data'];
        $this->assertSame([], $rows);
        $rows = $this->props('/disbursements?search='.urlencode($theirs->disbursement_number), $this->me, 'Disbursements/Index')['disbursements']['data'];
        $this->assertSame([], $rows);
    }

    public function test_printing_a_colleagues_voucher_is_not_found(): void
    {
        $receipt = $this->rawReceipt(['created_by' => $this->colleague->id, 'client_id' => $this->theirClient->id]);
        $disb = $this->rawDisbursement(['created_by' => $this->colleague->id]);

        $this->actingAs($this->me)->get("/receipts/{$receipt->id}/print")->assertNotFound();
        $this->actingAs($this->me)->get("/disbursements/{$disb->id}/print")->assertNotFound();
        $this->actingAs($this->colleague)->get("/receipts/{$receipt->id}/print")->assertOk();
    }

    public function test_daily_summary_scopes_vouchers_by_view_all_not_admin_flag(): void
    {
        $this->rawReceipt(['created_by' => $this->me->id, 'client_id' => $this->myClient->id, 'receipt_date' => '2026-12-10']);
        $this->rawReceipt(['created_by' => $this->colleague->id, 'client_id' => $this->theirClient->id, 'receipt_date' => '2026-12-10']);
        $this->rawDisbursement(['created_by' => $this->colleague->id, 'disbursement_date' => '2026-12-10']);
        $auditor = User::factory()->withPermissions(['reports.view', 'receipts.view_all', 'disbursements.view_all'], 'auditor')->create();

        $p = $this->props('/reports/daily-summary?date=2026-12-10', $this->me, 'Reports/DailySummary');
        $this->assertCount(1, $p['receipts']);
        $this->assertCount(0, $p['disbursements']);

        $p = $this->props('/reports/daily-summary?date=2026-12-10', $auditor, 'Reports/DailySummary');
        $this->assertCount(2, $p['receipts']);
        $this->assertCount(1, $p['disbursements']);
    }
}
