<?php

namespace Tests\Feature\Invoices;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Rendering\HeadlessChromium;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsInvoices;
use Tests\TestCase;

/**
 * الموظف يرى فواتيره وحده في الصفحة والبحث، وفتح فاتورة غيره برقمها يُرفض (404) في كل مسار.
 */
class InvoiceEndpointsVisibilityTest extends TestCase
{
    use BuildsInvoices, RefreshDatabase;

    private User $me;
    private User $colleague;
    private Invoice $mine;
    private Invoice $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.env.invoice_whatsapp_send' => true]);
        HeadlessChromium::fake(fn (string $html, string $out) => file_put_contents($out, "%PDF-1.4\n%%EOF\n"));
        $perms = ['invoices.view', 'invoices.create', 'invoices.update', 'whatsapp.view', 'whatsapp.reply'];
        $this->me = User::factory()->withPermissions($perms)->create();
        $this->colleague = User::factory()->withPermissions($perms)->create();
        $this->employeeFor($this->me);
        $colEmp = $this->employeeFor($this->colleague);

        $this->mine = $this->rawInvoice(['created_by' => $this->me->id, 'client_id' => Client::factory()->create(['name' => 'عميلي سالم'])->id]);
        $this->foreign = $this->rawInvoice([
            'created_by' => $this->colleague->id, 'sold_by' => $colEmp->id, 'status' => 'pending',
            'client_id' => Client::factory()->create(['name' => 'عميل الزميل خالد'])->id,
        ]);
    }

    protected function tearDown(): void
    {
        HeadlessChromium::fake(null);
        parent::tearDown();
    }

    private function listedIds(string $url, ?User $as = null): array
    {
        $ids = [];
        $this->actingAs($as ?? $this->me)->get($url)->assertOk()
            ->assertInertia(function (Assert $page) use (&$ids) {
                $ids = collect($page->toArray()['props']['invoices']['data'])->pluck('id')->all();
            });

        return $ids;
    }

    public function test_index_lists_only_visible_invoices(): void
    {
        $this->assertSame([$this->mine->id], $this->listedIds('/invoices'));
    }

    public function test_index_search_by_client_name_does_not_leak(): void
    {
        // البحث بالعميل كان orWhereHas بلا تجميع: يجب ألا يتجاوز قيد الاطلاع ولا فلتر الحالة
        $this->assertSame([], $this->listedIds('/invoices?search='.urlencode('خالد')));
        $this->assertSame([], $this->listedIds('/invoices?search='.urlencode('خالد').'&status=pending'));
        $this->assertSame([$this->mine->id], $this->listedIds('/invoices?search='.urlencode('سالم')));
        // والبحث مع فلتر الحالة لا يعيد فاتورة بحالة أخرى عبر فرع العميل
        $this->assertSame([], $this->listedIds('/invoices?search='.urlencode('سالم').'&status=pending'));
    }

    public function test_details_print_pdf_return_404_for_foreign_invoice(): void
    {
        $this->actingAs($this->me)->getJson("/api/invoices/{$this->foreign->id}/details")->assertNotFound();
        $this->actingAs($this->me)->get("/invoices/{$this->foreign->id}/print")->assertNotFound();
        $this->actingAs($this->me)->get("/invoices/{$this->foreign->id}/pdf")->assertNotFound();

        $this->actingAs($this->me)->getJson("/api/invoices/{$this->mine->id}/details")->assertOk();
        $this->actingAs($this->me)->get("/invoices/{$this->mine->id}/print")->assertOk();
    }

    public function test_update_foreign_pending_invoice_is_refused(): void
    {
        $this->actingAs($this->me)->put("/invoices/{$this->foreign->id}", [
            'client_id' => $this->foreign->client_id, 'trip_date' => '2026-12-30', 'sell_price_jod' => 1,
            'items' => [['agent_id' => 1, 'description' => 'x', 'quantity' => 1, 'unit_price_jod' => 1]],
        ])->assertNotFound();

        $this->assertSame(300.0, (float) $this->foreign->fresh()->total_sell_jod);
    }

    public function test_whatsapp_targets_and_send_refuse_foreign_invoice(): void
    {
        $this->actingAs($this->me)->getJson("/api/invoices/{$this->foreign->id}/whatsapp-targets")->assertNotFound();
        $this->actingAs($this->me)->postJson("/api/invoices/{$this->foreign->id}/send-whatsapp", ['conversation_id' => 1, 'confirm_conversation_id' => 1],
            ['Idempotency-Key' => '1b6f0e2a-8c3d-4e5f-a6b7-c8d9e0f1a2b3'])->assertNotFound();
    }

    public function test_offer_preview_refuses_foreign_invoice_id(): void
    {
        // المعاينة تقرأ سطور الفاتورة المحفوظة (أسعار البيع وقتها): رقم فاتورة لغيره يُرفض
        $offer = \App\Models\Offer::factory()->create();
        $foreignOffer = $this->rawInvoice(['created_by' => $this->colleague->id, 'offer_id' => $offer->id, 'status' => 'pending']);

        $this->actingAs($this->me)->postJson('/invoices/offer-preview', ['offer_id' => $offer->id, 'invoice_id' => $foreignOffer->id, 'lines' => []])
            ->assertNotFound();
    }

    public function test_admin_still_opens_everything(): void
    {
        $admin = User::factory()->admin()->create();

        $this->assertEqualsCanonicalizing([$this->mine->id, $this->foreign->id], $this->listedIds('/invoices', $admin));
        $this->actingAs($admin)->getJson("/api/invoices/{$this->foreign->id}/details")->assertOk();
    }
}
