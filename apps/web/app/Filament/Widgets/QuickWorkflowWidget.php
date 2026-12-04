<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\ErpProductionBoard;
use App\Filament\Pages\OperatingExpensesPage;
use App\Filament\Pages\PosCashierPage;
use App\Filament\Pages\RetailFrozenPage;
use App\Filament\Pages\SalesReportsPage;
use App\Filament\Pages\StockControlPage;
use App\Filament\Pages\SupplyOrdersBoard;
use Filament\Widgets\Widget;

class QuickWorkflowWidget extends Widget
{
    protected string $view = 'filament.widgets.quick-workflow-widget';

    protected int | string | array $columnSpan = 'full';

    protected static ?int $sort = -10;

    protected static bool $isLazy = false;

    /** @return array<int, array<string, string>> */
    public function getSteps(): array
    {
        return [
            [
                'num' => '1',
                'title' => 'Belanja Bahan',
                'desc' => 'Catat belanja pasar/pemasok 1 klik, langsung masuk stok & kas',
                'url' => ErpProductionBoard::getUrl(['section' => 'purchases']),
                'cta' => 'Buka Belanja',
            ],
            [
                'num' => '2',
                'title' => 'Masak / Produksi',
                'desc' => 'Pilih resep & hasil masak — bahan otomatis terpotong FEFO',
                'url' => ErpProductionBoard::getUrl(['section' => 'productions']),
                'cta' => 'Buka Masak',
            ],
            [
                'num' => '3',
                'title' => 'Kirim & Titip Frozen',
                'desc' => 'Kirim stok ke booth/mitra atau titip jual ke reseller frozen',
                'url' => RetailFrozenPage::getUrl(),
                'cta' => 'Titip Frozen',
            ],
            [
                'num' => '4',
                'title' => 'Jualan & Tutup Hari',
                'desc' => 'Layani pembeli di kasir POS, kukus cepat & catat sisa kukus',
                'url' => PosCashierPage::getUrl(),
                'cta' => 'Buka Kasir',
            ],
        ];
    }

    /** @return array<int, array<string, string>> */
    public function getQuickLinks(): array
    {
        return [
            ['label' => 'Kasir Jualan (POS)', 'hint' => 'Buka shift & transaksi pembeli', 'url' => PosCashierPage::getUrl(), 'tone' => 'primary'],
            ['label' => 'Pre-Order & DP', 'hint' => 'Pesanan acara, box ultah & uang muka', 'url' => \App\Filament\Pages\PreordersPage::getUrl(), 'tone' => 'info'],
            ['label' => 'Masak / Kukus / Goreng', 'hint' => 'Auto-FEFO, Repack, Transfer & Tutup Hari', 'url' => StockControlPage::getUrl(), 'tone' => 'warning'],
            ['label' => 'Belanja & Masak Cepat', 'hint' => 'Input 1 klik untuk dapur pusat', 'url' => ErpProductionBoard::getUrl(), 'tone' => 'info'],
            ['label' => 'Kirim Booth & Mitra', 'hint' => 'Proses & kirim pesanan cabang', 'url' => SupplyOrdersBoard::getUrl(), 'tone' => 'gray'],
            ['label' => 'Titip Toko Frozen', 'hint' => 'Kirim reseller & rekonsiliasi mingguan', 'url' => RetailFrozenPage::getUrl(), 'tone' => 'success'],
            ['label' => 'Catat Biaya & Omzet', 'hint' => 'Pengeluaran harian & laporan laba', 'url' => OperatingExpensesPage::getUrl(), 'tone' => 'gray'],
            ['label' => 'Laporan Omzet & Laba', 'hint' => 'Pantau penjualan & arus kas', 'url' => SalesReportsPage::getUrl(), 'tone' => 'gray'],
        ];
    }
}
