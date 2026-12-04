<?php

namespace App\Filament\Widgets;

use App\Modules\Identity\Infrastructure\Backend;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ErpHealthWidget extends StatsOverviewWidget
{
    protected ?string $heading = 'Kesehatan Produksi & Antrean Dapur Pusat';

    protected function getStats(): array
    {
        $api = app(Backend::class);
        try {
            $orgs = $api->all('organizations');
            $center = collect($orgs)->first(fn ($o) => ($o['type'] ?? null) === 'center' && ($o['active'] ?? false));
            if (! $center) {
                return [];
            }
            $orgId = (string) $center['id'];
            $lots = $api->request('GET', "organizations/{$orgId}/erp/context", ['section' => 'lots'])->json('data') ?? [];
            $prods = $api->request('GET', "organizations/{$orgId}/erp/context", ['section' => 'productions'])->json('data') ?? [];
            $orders = $api->all('supply/orders');
        } catch (\Throwable) {
            return [];
        }

        $quarantinedLots = count(array_filter($lots, fn ($l) => (int) ($l['quarantined_quantity'] ?? 0) > 0));
        $awaitingQcProds = count(array_filter($prods, fn ($p) => ($p['status'] ?? '') === 'awaiting_quality'));
        $plannedProds = count(array_filter($prods, fn ($p) => ($p['status'] ?? '') === 'planned'));
        $openOrders = count(array_filter($orders, fn ($o) => ! in_array($o['status'] ?? '', ['fulfilled', 'cancelled', 'rejected'], true)));

        return [
            Stat::make('Lot Bahan di Karantina QC', (string) $quarantinedLots)
                ->description($quarantinedLots > 0 ? 'Perlu pemeriksaan di menu QC Lot' : 'Semua lot sudah diperiksa')
                ->color($quarantinedLots > 0 ? 'warning' : 'success'),
            Stat::make('Hasil Produksi Menunggu QC', (string) $awaitingQcProds)
                ->description($awaitingQcProds > 0 ? 'Menunggu rilis Owner/Admin pusat' : 'Tidak ada antrean karantina hasil')
                ->color($awaitingQcProds > 0 ? 'warning' : 'success'),
            Stat::make('Rencana Produksi Berjalan', (string) $plannedProds)
                ->description('Siap dilaksanakan di dapur pusat'),
            Stat::make('Pesanan Mitra Aktif', (string) $openOrders)
                ->description('Menunggu proses/pengiriman pusat'),
        ];
    }
}
