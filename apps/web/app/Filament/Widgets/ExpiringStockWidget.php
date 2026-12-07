<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\StockControlPage;
use App\Modules\Identity\Infrastructure\Backend;
use Filament\Widgets\Widget;
use Illuminate\Http\Exceptions\HttpResponseException;

class ExpiringStockWidget extends Widget
{
    protected string $view = 'filament.widgets.expiring-stock-widget';

    protected int | string | array $columnSpan = 'full';

    protected static ?int $sort = -5;

    protected static bool $isLazy = false;

    /** @return array<int, array<string, mixed>> */
    public function getExpiringBatches(): array
    {
        $api = app(Backend::class);
        try {
            $orgs = $api->all('organizations');
            $items = [];
            foreach ($orgs as $org) {
                if (! ($org['active'] ?? false) || empty($org['id'])) {
                    continue;
                }
                try {
                    $res = $api->request('GET', 'organizations/'.$org['id'].'/inventory/expiring-soon', ['days' => 7])->json();
                } catch (HttpResponseException $e) {
                    throw $e;
                } catch (\Throwable) {
                    // One organization the user cannot read (e.g. a partner) must not hide the others.
                    continue;
                }
                foreach ($res['data'] ?? [] as $row) {
                    $items[] = [...$row, 'organization_name' => $org['name'] ?? '-'];
                }
            }

            return array_slice($items, 0, 10);
        } catch (\Throwable) {
            return [];
        }
    }

    public function getStockControlUrl(?string $storeId = null): string
    {
        return StockControlPage::getUrl($storeId ? ['store' => $storeId] : []);
    }
}
