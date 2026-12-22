<?php

namespace Tests\Feature\Visibility;

use App\Models\Agent;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsInvoices;
use Tests\TestCase;

/**
 * العميل يظهر للموظف إن أنشأه أو كان مسؤوله أو له عليه فاتورة أو سند. غيرهم لا يظهر في القائمة ولا الصفحة
 * ولا تقرير الذمم. لكن نموذج الفاتورة يعرض كل العملاء النشطين: أي موظف يفوتر أي عميل.
 */
class OwnClientsTest extends TestCase
{
    use BuildsInvoices, RefreshDatabase;

    private User $me;
    private User $colleague;
    private Client $mine;
    private Client $theirs;

    protected function setUp(): void
    {
        parent::setUp();
        $perms = ['clients.view', 'clients.create', 'clients.update', 'clients.delete', 'invoices.view', 'invoices.create', 'invoices.update', 'reports.view'];
        $this->me = User::factory()->withPermissions($perms)->create();
        $this->colleague = User::factory()->withPermissions($perms)->create();
        $this->mine = $this->rawClient(['created_by' => $this->me->id, 'name' => 'عميلي', 'phone' => '0791111111']);
        $this->theirs = $this->rawClient(['created_by' => $this->colleague->id, 'name' => 'زبون الزميل', 'phone' => '0792222222']);
    }

    private function props(string $url, string $component, ?User $as = null): array
    {
        $props = [];
        $this->actingAs($as ?? $this->me)->get($url)->assertOk()->assertInertia(function (Assert $page) use (&$props, $component) {
            $page->component($component, false);
            $props = $page->toArray()['props'];
        });

        return $props;
    }

    private function invoicePayload(int $clientId, ?string $phone = null): array
    {
        $agent = Agent::query()->first() ?? Agent::create(['name' => 'وكيل', 'code' => 'AG-T1', 'is_active' => true]);

        return [
            'client_id' => $clientId, 'client_phone' => $phone, 'trip_date' => '2026-12-30', 'sell_price_jod' => 100,
            'items' => [['agent_id' => $agent->id, 'description' => 'تذكرة', 'quantity' => 1, 'unit_price_jod' => 60]],
        ];
    }

    public function test_index_lists_visible_clients_and_search_does_not_leak(): void
    {
        $this->assertSame([$this->mine->id], array_column($this->props('/clients', 'Clients/Index')['clients']['data'], 'id'));
        $this->assertSame([], $this->props('/clients?search='.urlencode('زبون الزميل'), 'Clients/Index')['clients']['data']);
        $this->assertSame([], $this->props('/clients?search=0792222222', 'Clients/Index')['clients']['data']);

        $admin = User::factory()->admin()->create();
        $this->assertCount(2, $this->props('/clients', 'Clients/Index', $admin)['clients']['data']);
    }

    public function test_by_id_routes_of_an_invisible_client_are_not_found(): void
    {
        $id = $this->theirs->id;
        $this->actingAs($this->me)->get("/clients/{$id}")->assertNotFound();
        $this->actingAs($this->me)->get("/clients/{$id}/print-statement")->assertNotFound();
        $this->actingAs($this->me)->put("/clients/{$id}", ['name' => 'تغيير', 'country' => 'JO', 'phone' => '0790000000'])->assertNotFound();
        $this->actingAs($this->me)->delete("/clients/{$id}")->assertNotFound();

        $this->assertSame('زبون الزميل', $this->theirs->fresh()->name);
        $this->assertNotNull(Client::find($id));
    }

    public function test_update_requires_permission_in_code_even_in_log_mode(): void
    {
        config(['authz.mode' => 'log']);
        $viewer = User::factory()->withPermissions(['clients.view', 'clients.create'], 'viewer')->create();
        $own = $this->rawClient(['created_by' => $viewer->id, 'name' => 'قبل']);
        $emp = $this->employeeFor($viewer);

        $this->actingAs($viewer)->put("/clients/{$own->id}", ['name' => 'بعد', 'country' => 'JO', 'employee_id' => $emp->id])->assertForbidden();
        $this->assertSame('قبل', $own->fresh()->name);
    }

    public function test_invoices_page_offers_every_active_client(): void
    {
        $inactive = $this->rawClient(['created_by' => $this->me->id, 'is_active' => false]);

        $ids = array_column($this->props('/invoices', 'Invoices/Index')['clients'], 'id');
        sort($ids);

        $this->assertSame([$this->mine->id, $this->theirs->id], $ids);
        $this->assertNotContains($inactive->id, $ids);
    }

    public function test_clients_balances_report_lists_visible_clients_only(): void
    {
        $clients = $this->props('/reports/clients-balances', 'Reports/ClientsBalances')['clients'];

        $this->assertSame([$this->mine->id], array_column($clients, 'id'));
    }

    public function test_lookup_by_full_phone_finds_a_colleagues_client_only_on_exact_match(): void
    {
        $this->actingAs($this->me)->getJson('/api/clients/by-phone?phone='.urlencode('+962 79 222 2222'))
            ->assertOk()->assertJson(['id' => $this->theirs->id, 'name' => 'زبون الزميل']);
        $this->actingAs($this->me)->getJson('/api/clients/by-phone?phone=2222')->assertNotFound();
        $this->actingAs($this->me)->getJson('/api/clients/by-phone?phone=0793333333')->assertNotFound();
    }

    public function test_invoice_for_a_colleagues_client_is_saved_without_phone_and_seen_by_creator_and_responsible(): void
    {
        $responsible = User::factory()->withPermissions(['invoices.view', 'clients.view'])->create();
        $this->theirs->update(['employee_id' => $this->employeeFor($responsible)->id]);
        $third = User::factory()->withPermissions(['invoices.view', 'clients.view'])->create();
        $this->employeeFor($third);
        $this->assertNotContains($this->theirs->id, Client::visibleTo($this->me)->pluck('id')->all());

        $this->actingAs($this->me)->post('/invoices', $this->invoicePayload($this->theirs->id))
            ->assertSessionHasNoErrors();

        $invoice = Invoice::sole();
        $this->assertSame($this->theirs->id, (int) $invoice->client_id);
        $this->assertTrue(\App\Support\InvoiceVisibility::allows($invoice, $this->me));
        $this->assertTrue(\App\Support\InvoiceVisibility::allows($invoice, $responsible));
        $this->assertFalse(\App\Support\InvoiceVisibility::allows($invoice, $third));
        // بعد الفاتورة يصير العميل ظاهراً لمن فوتره، ويبقى خافياً عن موظف ثالث
        $this->assertContains($this->theirs->id, Client::visibleTo($this->me)->pluck('id')->all());
        $this->assertNotContains($this->theirs->id, Client::visibleTo($third)->pluck('id')->all());
    }

    public function test_client_statement_prints_directly_and_accounting_pages_stay_closed_in_log_mode(): void
    {
        config(['authz.mode' => 'log']);
        $this->seed(\Database\Seeders\ChartOfAccountsSeeder::class);
        $mine = $this->rawClient(['created_by' => $this->me->id, 'name' => 'بكشف']);
        $theirs = $this->rawClient(['created_by' => $this->colleague->id, 'name' => 'كشف الزميل']);
        $this->assertNotNull($mine->fresh()->account_id);

        $this->actingAs($this->me)->get("/clients/{$mine->id}/print-statement")->assertOk();
        $this->actingAs($this->me)->get('/accounting/accounts/'.$theirs->fresh()->account_id.'/print')->assertForbidden();
        $this->actingAs($this->me)->get('/accounting/accounts/'.$theirs->fresh()->account_id.'/details')->assertForbidden();
        $this->actingAs($this->me)->get('/accounting/chart-of-accounts')->assertForbidden();
    }

    public function test_creating_a_client_with_a_colleagues_client_phone_is_refused(): void
    {
        $before = Client::count();
        $this->actingAs($this->me)->post('/clients', ['name' => 'مكرر', 'country' => 'JO', 'phone' => '+962792222222'])
            ->assertSessionHasErrors('phone');
        $this->assertSame($before, Client::count());

        // رقم عميل يراه الموظف (فرد من العائلة نفسها) مسموح، والمدير يرى الكل فلا يُمنع
        $this->actingAs($this->me)->post('/clients', ['name' => 'أخو عميلي', 'country' => 'JO', 'phone' => '0791111111'])
            ->assertSessionHasNoErrors();
        $this->actingAs(User::factory()->admin()->create())->post('/clients', ['name' => 'قريب', 'country' => 'JO', 'phone' => '0792222222'])
            ->assertSessionHasNoErrors();
        $this->assertSame($before + 2, Client::count());
    }

    public function test_changing_a_client_phone_to_a_colleagues_client_phone_is_refused(): void
    {
        $this->actingAs($this->me)->put("/clients/{$this->mine->id}", ['name' => 'عميلي', 'country' => 'JO', 'phone' => '0792222222'])
            ->assertSessionHasErrors('phone');
        $this->assertSame('0791111111', $this->mine->fresh()->phone);
    }
}
