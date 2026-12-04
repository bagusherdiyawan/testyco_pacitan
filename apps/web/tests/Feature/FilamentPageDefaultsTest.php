<?php

namespace Tests\Feature;

use App\Filament\Pages\SalesReportsPage;
use App\Filament\Pages\StockMinimumsPage;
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
}
