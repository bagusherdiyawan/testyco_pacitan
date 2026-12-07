<?php

namespace Tests\Feature;

use App\Filament\Pages\CatalogManagementPage;
use App\Filament\Pages\OrderDetailPage;
use App\Filament\Pages\PosCashierPage;
use App\Filament\Pages\RetailFrozenPage;
use App\Filament\Pages\StockControlPage;
use App\Filament\Pages\TeamAndStoresPage;
use App\Filament\Widgets\ExpiringStockWidget;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** Display and reload behaviour that used to disagree with the API's real response shape. */
class FilamentDisplayFixesTest extends TestCase
{
    /** @var array<int, string> */
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withSession(['api_token' => 'T']);
        Http::fake(fn (Request $r) => $this->api($r));
    }

    private function api(Request $r): mixed
    {
        $path = explode('?', explode('/api/v1/', $r->url())[1])[0];
        $this->requests[] = $r->method().' '.$path;
        $page = fn (array $rows) => Http::response(['data' => $rows, 'last_page' => 1]);

        return match ($path) {
            'organizations' => $page([
                ['id' => 'P1', 'name' => 'Mitra', 'type' => 'partner', 'active' => true],
                ['id' => 'C1', 'name' => 'Pusat', 'type' => 'center', 'active' => true],
            ]),
            'organizations/P1/inventory/expiring-soon' => Http::response(['message' => ''], 403),
            'organizations/C1/inventory/expiring-soon' => Http::response(['data' => [['store_name' => 'Gudang', 'product_name' => 'Ayam', 'batch_code' => 'B1', 'expires_on' => '2026-12-09', 'total_pieces' => 12]]]),
            'organizations/C1' => Http::response(['data' => ['id' => 'C1', 'type' => 'center', 'name' => 'Pusat']]),
            'organizations/P1' => Http::response(['data' => ['id' => 'P1', 'type' => 'partner', 'name' => 'Mitra']]),
            'organizations/C1/products' => $page([['id' => 'PR1', 'sku' => 'A', 'name' => 'Ayam', 'active' => true]]),
            'organizations/C1/retail-frozen/context' => Http::response(['organization_id' => 'C1', 'stores' => [], 'batches' => [], 'transactions' => [], 'customers' => [
                ['id' => 'CU1', 'name' => 'Toko Uji', 'phone' => '', 'address' => null, 'default_scheme' => 'consignment', 'credit_days' => 7, 'notes' => null, 'active' => true, 'version' => 1],
            ]]),
            'stores' => $page([['id' => 'S1', 'name' => 'Booth A', 'active' => true, 'organization_id' => 'C1']]),
            'stores/S1/pos/context' => Http::response(['data' => ['shift' => ['id' => 'SH', 'version' => 1, 'device_name' => 'Meja'], 'pending_intents' => []]]),
            'stores/S1/catalog' => $page([['id' => 'L1', 'sku' => 'A', 'name' => 'Ayam', 'retail_price' => 5000, 'active' => true]]),
            'stores/S1/operations-context' => Http::response(['data' => ['can_manage_stock' => true, 'can_process_stock' => true]]),
            'stores/S1/inventory/batches' => $page([['id' => 'B1', 'product_id' => 'L1', 'ready_pieces' => 5]]),
            'stores/S1/inventory/counts' => $page([
                ['id' => 'K1', 'status' => 'pending', 'version' => 1, 'bucket' => 'usable', 'counted_pieces' => 4, 'reason' => 'mine', 'can_cancel' => true, 'can_review' => false, 'batch' => ['name' => 'Ayam Original', 'batch_code' => 'B-MINE']],
                ['id' => 'K2', 'status' => 'pending', 'version' => 1, 'bucket' => 'usable', 'counted_pieces' => 9, 'reason' => 'theirs', 'can_cancel' => false, 'can_review' => true, 'batch' => ['name' => 'Ayam Original', 'batch_code' => 'B-THEIR']],
            ]),
            'orders/O1' => Http::response(['data' => ['id' => 'O1', 'status' => 'approved', 'version' => 1, 'kind' => 'wholesale', 'destination_name' => 'Booth', 'total_amount' => 200000, 'lines' => [
                ['id' => 'OL1', 'name' => 'Dimsum Ayam', 'quantity_packs' => 10, 'unit_price' => 20000],
            ]]]),
            'orders/O1/shipments' => Http::response(['data' => [
                ['id' => 'SHP1', 'dispatched_at' => '2026-12-04T22:52:05.000000Z', 'received_at' => null, 'lines' => [['supply_order_line_id' => 'OL1', 'batch_code' => 'PROD-1', 'quantity_packs' => 10]]],
            ]]),
            default => $page([]),
        };
    }

    public function test_expiring_widget_survives_an_organization_the_user_cannot_read(): void
    {
        $this->assertCount(1, (new ExpiringStockWidget)->getExpiringBatches());
    }

    public function test_opname_queue_offers_cancel_only_to_the_creator_and_shows_batch_names(): void
    {
        $page = Livewire::test(StockControlPage::class, ['store' => 'S1']);

        $page->assertSee('B-MINE')->assertSee('Ayam Original')->assertSee('Batalkan Pengajuan')->assertSee('Setujui');
        $this->assertSame(1, substr_count($page->html(), 'Batalkan Pengajuan'));
        $this->assertSame(1, substr_count($page->html(), 'Setujui'));
    }

    public function test_order_detail_shows_subtotals_and_shipment_names(): void
    {
        Livewire::test(OrderDetailPage::class, ['order' => 'O1'])
            ->assertSee('Rp 200.000')
            ->assertSee('Dalam perjalanan')
            ->assertSee('Dimsum Ayam · Batch PROD-1', false)
            ->assertSee('05 Dec 2026 05:52', false);
    }

    public function test_channel_prices_reload_the_catalog_without_failing(): void
    {
        $page = Livewire::test(CatalogManagementPage::class, ['organization' => 'C1']);
        $before = count(array_filter($this->requests, fn ($r) => $r === 'GET organizations/C1/products'));

        $page->mountAction(TestAction::make('channel_prices')->table('PR1'));
        $page->set('mountedActions.0.data.gofood', 5000)->callMountedAction()->assertHasNoActionErrors();

        $this->assertContains('POST organizations/C1/products/PR1/channel-prices', $this->requests);
        $this->assertGreaterThan($before, count(array_filter($this->requests, fn ($r) => $r === 'GET organizations/C1/products')));
    }

    public function test_editing_a_customer_without_changes_keeps_empty_fields_empty(): void
    {
        $page = Livewire::test(RetailFrozenPage::class, ['organization' => 'C1'])->call('selectTab', 'customers');
        $page->mountAction(TestAction::make('edit_customer')->table('CU1'));

        $this->assertSame('', $page->get('mountedActions.0.data.address') ?? '');
        $this->assertSame('', $page->get('mountedActions.0.data.phone') ?? '');
    }

    public function test_team_roles_follow_the_organization_type(): void
    {
        $partner = Livewire::test(TeamAndStoresPage::class, ['organization' => 'P1'])->instance()->assignableRoles();
        $center = Livewire::test(TeamAndStoresPage::class, ['organization' => 'C1'])->instance()->assignableRoles();

        $this->assertSame(['partner_lead', 'store_manager', 'cashier'], array_keys($partner));
        $this->assertSame(['admin', 'warehouse', 'store_manager', 'cashier'], array_keys($center));
    }

    public function test_platform_commission_is_capped_at_what_the_api_accepts(): void
    {
        Livewire::test(PosCashierPage::class, ['store' => 'S1'])->call('addToCart', 'L1')->set('channel', 'gofood')->assertSeeHtml('max="50"');
    }
}
