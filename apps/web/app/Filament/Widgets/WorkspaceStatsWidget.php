<?php

namespace App\Filament\Widgets;

use App\Modules\Identity\Infrastructure\Backend;
use App\Shared\Application\SalesDashboard;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class WorkspaceStatsWidget extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        $api = app(Backend::class);
        $dashboard = app(SalesDashboard::class);

        try {
            $orgs = $api->all('organizations');
            $stores = $api->all('stores');
        } catch (\Throwable) {
            return [
                Stat::make('Status API', 'Memuat...')
                    ->description('Hubungi server API jika tidak merespons'),
            ];
        }

        $activeOrgs = count(array_filter($orgs, fn ($o) => (bool) ($o['active'] ?? false)));
        $activeStores = count(array_filter($stores, fn ($s) => (bool) ($s['active'] ?? false)));
        $sales = $dashboard->build($orgs, null);

        $todayRev = $sales ? 'Rp'.number_format((int) ($sales['today']['revenue'] ?? 0), 0, ',', '.') : 'Rp0';
        $todayTx = $sales ? (int) ($sales['today']['transactions'] ?? 0).' transaksi' : 'Belum ada data POS';
        $weekRev = $sales
            ? 'Rp'.number_format((int) ($sales['totals']['cash'] ?? 0) + (int) ($sales['totals']['noncash'] ?? 0), 0, ',', '.')
            : 'Rp0';

        return [
            Stat::make('Organisasi & Mitra', (string) count($orgs))
                ->description($activeOrgs.' aktif di jaringan'),
            Stat::make('Toko & Booth', (string) count($stores))
                ->description($activeStores.' operasional siap transaksi'),
            Stat::make('Omzet Hari Ini (WIB)', $todayRev)
                ->description($sales ? $sales['organization']['name'].' · '.$todayTx : $todayTx),
            Stat::make('Total 7 Hari Terakhir', $weekRev)
                ->description($sales ? $sales['period'] : 'Pilih organisasi pelaporan'),
        ];
    }
}
