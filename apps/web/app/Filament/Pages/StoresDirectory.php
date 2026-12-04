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

class StoresDirectory extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'stores';

    protected static ?string $navigationLabel = 'Daftar Toko & Booth';

    protected static ?string $title = 'Daftar Toko, Booth & Gudang';

    protected static string | UnitEnum | null $navigationGroup = 'Operasional Toko & Kasir';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.table-page';

    public function table(Table $table): Table
    {
        return $table
            ->records(function (): array {
                $rows = app(Backend::class)->all('stores');
                $out = [];
                foreach ($rows as $row) {
                    if (! is_array($row) || ! isset($row['id'])) {
                        continue;
                    }
                    $id = (string) $row['id'];
                    $out[$id] = [
                        ArrayRecord::getKeyName() => $id,
                        'id' => $id,
                        'organization_id' => (string) ($row['organization_id'] ?? ''),
                        'name' => (string) ($row['name'] ?? '-'),
                        'region' => (string) ($row['region'] ?? '-'),
                        'role' => (string) ($row['role'] ?? '-'),
                        'status_label' => ($row['active'] ?? false) ? 'Aktif' : 'Nonaktif',
                        'active' => (bool) ($row['active'] ?? false),
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('name')
                    ->label('Nama Toko / Booth')
                    ->weight('bold')
                    ->searchable(),
                TextColumn::make('region')
                    ->label('Wilayah')
                    ->searchable(),
                TextColumn::make('role')
                    ->label('Peran Anda')
                    ->badge()
                    ->color('gray'),
                TextColumn::make('status_label')
                    ->label('Status')
                    ->badge()
                    ->color(fn (array $record): string => $record['active'] ? 'success' : 'danger'),
            ])
            ->recordActions([
                Action::make('ops')
                    ->label('Operasional')
                    ->icon(Heroicon::OutlinedClipboardDocumentList)
                    ->url(fn (array $record): string => StoreOperationsPage::getUrl(['store' => $record['id']])),
                Action::make('pos')
                    ->label('POS Kasir')
                    ->color('primary')
                    ->url(fn (array $record): string => PosCashierPage::getUrl(['store' => $record['id']])),
                Action::make('stock')
                    ->label('Stok & Kukus')
                    ->color('gray')
                    ->url(fn (array $record): string => StockControlPage::getUrl(['store' => $record['id']])),
            ]);
    }
}
