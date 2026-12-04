<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\ErpHealthWidget;
use App\Filament\Widgets\ExpiringStockWidget;
use App\Filament\Widgets\QuickWorkflowWidget;
use App\Filament\Widgets\WorkspaceStatsWidget;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Dashboard;
use Filament\Support\Icons\Heroicon;

class WorkspaceOverview extends Dashboard
{
    protected static string $routePath = '/dashboard';

    protected static ?string $navigationLabel = 'Beranda';

    protected static ?string $title = 'Beranda Operasional TestyCo';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedHome;

    public function getWidgets(): array
    {
        return [
            QuickWorkflowWidget::class,
            ExpiringStockWidget::class,
            WorkspaceStatsWidget::class,
            ErpHealthWidget::class,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('pos')
                ->label('Buka Kasir Jualan')
                ->icon(Heroicon::OutlinedShoppingCart)
                ->url(PosCashierPage::getUrl()),
            Action::make('stock')
                ->label('Kukus & Tutup Hari')
                ->icon(Heroicon::OutlinedFire)
                ->color('warning')
                ->url(StockControlPage::getUrl()),
            Action::make('erp')
                ->label('Belanja & Masak')
                ->icon(Heroicon::OutlinedCog6Tooth)
                ->color('gray')
                ->url(ErpProductionBoard::getUrl()),
        ];
    }
}
