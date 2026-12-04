<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Infrastructure\Backend;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\ArrayRecord;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

class SupplyOrdersBoard extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'orders';

    protected static ?string $navigationLabel = 'Kirim ke Booth & Mitra';

    protected static ?string $title = 'Pesanan & Pengiriman Stok';

    protected static string | UnitEnum | null $navigationGroup = 'Dapur Pusat & ERP';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.table-page';

    public function table(Table $table): Table
    {
        return $table
            ->records(function (): array {
                $rows = app(Backend::class)->all('supply/orders');
                $out = [];
                foreach ($rows as $row) {
                    if (! is_array($row) || ! isset($row['id'])) {
                        continue;
                    }
                    $id = (string) $row['id'];
                    $status = (string) ($row['status'] ?? '-');
                    $out[$id] = [
                        ArrayRecord::getKeyName() => $id,
                        'id' => $id,
                        'destination_name' => (string) ($row['destination_name'] ?? '-'),
                        'kind_label' => ($row['kind'] ?? '') === 'internal_transfer' ? 'Transfer Internal' : 'Pembelian Mitra',
                        'total_label' => 'Rp '.number_format((int) ($row['total_amount'] ?? 0), 0, ',', '.'),
                        'status' => $status,
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('destination_name')
                    ->label('Tujuan / Outlet')
                    ->weight('bold')
                    ->searchable(),
                TextColumn::make('kind_label')
                    ->label('Jenis Order')
                    ->badge()
                    ->color('gray'),
                TextColumn::make('total_label')
                    ->label('Nominal Total'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state): string => match (mb_strtolower($state)) {
                        'fulfilled', 'received', 'completed' => 'success',
                        'cancelled', 'rejected' => 'danger',
                        'dispatched', 'approved', 'in_transit' => 'info',
                        default => 'warning',
                    }),
            ])
            ->recordActions([
                Action::make('detail')
                    ->label('Detail & Pengiriman')
                    ->icon(Heroicon::OutlinedDocumentMagnifyingGlass)
                    ->url(fn (array $record): string => OrderDetailPage::getUrl(['order' => $record['id']])),
            ]);
    }
}
