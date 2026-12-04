<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Infrastructure\Backend;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Support\ArrayRecord;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

class OrganizationsDirectory extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'organizations';

    protected static ?string $navigationLabel = 'Organisasi & Mitra';

    protected static ?string $title = 'Organisasi, Katalog & Laporan';

    protected static string | UnitEnum | null $navigationGroup = 'Organisasi & Pengaturan';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.table-page';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create_partner')
                ->label('+ Tambah Mitra Baru')
                ->icon(Heroicon::OutlinedPlusCircle)
                ->color('primary')
                ->modalHeading('Daftarkan Organisasi Mitra Baru')
                ->modalDescription('Setelah mitra terdaftar, tambahkan toko dan pimpinan mitra di menu Tim & Toko.')
                ->modalSubmitActionLabel('Simpan Mitra')
                ->schema([
                    Grid::make(['default' => 1, 'sm' => 2])->schema([
                        TextInput::make('name')->label('Nama Mitra / Outlet')->placeholder('cth: Mitra Booth Ponorogo')->required()->maxLength(160),
                        TextInput::make('contact')->label('Kontak (WhatsApp / Telepon)')->placeholder('cth: 0812-3456-7890')->required()->maxLength(120),
                        Textarea::make('address')->label('Alamat Lengkap')->rows(2)->columnSpanFull()->maxLength(500),
                    ]),
                ])
                ->action(function (array $data): void {
                    try {
                        app(Backend::class)->request('POST', 'organizations', [
                            'name' => $data['name'],
                            'contact' => $data['contact'],
                            'address' => $data['address'] ?? '',
                        ]);
                        Notification::make()->title('Mitra baru dibuat. Tambahkan toko dan pimpinan mitra di menu Tim & Toko.')->success()->send();
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage() ?: 'Hanya pengelola pusat yang dapat menambahkan mitra.')->danger()->send();
                    }
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (): array {
                $rows = app(Backend::class)->all('organizations');
                $out = [];
                foreach ($rows as $row) {
                    if (! is_array($row) || ! isset($row['id'])) {
                        continue;
                    }
                    $id = (string) $row['id'];
                    $out[$id] = [
                        ArrayRecord::getKeyName() => $id,
                        'id' => $id,
                        'name' => (string) ($row['name'] ?? '-'),
                        'type' => ($row['type'] ?? '') === 'center' ? 'Pusat' : 'Mitra / Outlet',
                        'is_center' => ($row['type'] ?? '') === 'center',
                        'role' => (string) ($row['role'] ?? '-'),
                        'status_label' => ($row['active'] ?? false) ? 'Aktif' : 'Nonaktif',
                        'active' => (bool) ($row['active'] ?? false),
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('name')
                    ->label('Nama Organisasi')
                    ->weight('bold')
                    ->searchable(),
                TextColumn::make('type')
                    ->label('Tipe')
                    ->badge()
                    ->color(fn (array $record): string => $record['is_center'] ? 'primary' : 'gray'),
                TextColumn::make('role')
                    ->label('Peran')
                    ->badge()
                    ->color('info'),
                TextColumn::make('status_label')
                    ->label('Status')
                    ->badge()
                    ->color(fn (array $record): string => $record['active'] ? 'success' : 'danger'),
            ])
            ->recordActions([
                Action::make('team')
                    ->label('Tim & Toko')
                    ->url(fn (array $record): string => TeamAndStoresPage::getUrl(['organization' => $record['id']])),
                Action::make('erp')
                    ->label('ERP Produksi')
                    ->color('gray')
                    ->url(fn (array $record): string => ErpProductionBoard::getUrl(['organization' => $record['id']]))
                    ->visible(fn (array $record): bool => $record['is_center']),
                Action::make('catalog')
                    ->label('Katalog & Harga')
                    ->color('gray')
                    ->url(fn (array $record): string => CatalogManagementPage::getUrl(['organization' => $record['id']])),
                Action::make('sales_report')
                    ->label('Laporan Penjualan')
                    ->color('gray')
                    ->url(fn (array $record): string => SalesReportsPage::getUrl(['organization' => $record['id']])),
            ]);
    }
}
