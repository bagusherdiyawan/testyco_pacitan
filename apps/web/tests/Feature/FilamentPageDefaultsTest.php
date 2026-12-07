<?php

namespace Tests\Feature;

use App\Filament\Pages\SalesReportsPage;
use App\Filament\Pages\StockControlPage;
use App\Filament\Pages\StockMinimumsPage;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class FilamentPageDefaultsTest extends TestCase
{
    public function test_stock_minimums_reads_the_inventory_minimums_endpoint(): void
    {
        Http::fake([
            '*/api/v1/stores/S1/inventory/minimums*' => Http::response(['data' => [], 'can_manage' => true]),
            '*/api/v1/stores*' => Http::response(['data' => [['id' => 'S1', 'name' => 'Gudang']], 'next_page_url' => null]),
        ]);
        $this->withSession(['api_token' => 'T']);

        Livewire::test(StockMinimumsPage::class)->assertSet('loadError', null)->assertSet('store', 'S1');

        Http::assertSent(fn ($r) => str_contains($r->url(), '/api/v1/stores/S1/inventory/minimums'));
    }

    public function test_reports_default_to_the_active_center_organization(): void
    {
        Http::fake([
            '*/api/v1/organizations/C1/*' => Http::response(['data' => []]),
            '*/api/v1/organizations*' => Http::response(['data' => [
                ['id' => 'P1', 'name' => 'Mitra', 'type' => 'partner', 'active' => true],
                ['id' => 'C1', 'name' => 'Pusat', 'type' => 'center', 'active' => true],
            ], 'next_page_url' => null]),
        ]);
        $this->withSession(['api_token' => 'T']);

        Livewire::test(SalesReportsPage::class)->assertSet('organization', 'C1');
    }

    public function test_stock_opname_sends_a_purpose_the_api_accepts(): void
    {
        Http::fake([
            '*/api/v1/stores/S1/operations-context' => Http::response(['data' => ['can_manage_stock' => true, 'can_process_stock' => true]]),
            '*/api/v1/stores/S1/inventory/batches*' => Http::response(['data' => [[
                'id' => 'B1', 'product_name' => 'Pentol', 'stock_revision' => 3, 'usable_pieces' => 50,
            ]], 'next_page_url' => null]),
            '*/api/v1/stores/S1/inventory/counts*' => Http::response(['data' => [], 'next_page_url' => null]),
            '*/api/v1/stores*' => Http::response(['data' => [['id' => 'S1', 'name' => 'Booth', 'active' => true]], 'next_page_url' => null]),
        ]);
        $this->withSession(['api_token' => 'T']);

        Livewire::test(StockControlPage::class)->callAction(TestAction::make('count')->table('B1'), [
            'purpose' => 'stocktake', 'bucket' => 'usable', 'counted_pieces' => 48, 'reason' => 'Hitung malam',
        ])->assertHasNoActionErrors();

        Http::assertSent(fn ($r) => $r->method() === 'POST'
            && str_ends_with($r->url(), '/api/v1/stores/S1/inventory/counts')
            && $r['purpose'] === 'stocktake' && $r['counted_pieces'] === 48);
    }
}
