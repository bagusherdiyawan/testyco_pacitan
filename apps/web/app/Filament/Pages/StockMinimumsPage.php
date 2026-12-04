<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Infrastructure\Backend;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\ArrayRecord;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use UnitEnum;

class StockMinimumsPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'stock-minimums';

    protected static ?string $navigationLabel = 'Stok Minimum';

    protected static ?string $title = 'Pengingat Stok Minimum Toko';

    protected static string | UnitEnum | null $navigationGroup = 'Operasional Toko & Kasir';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedBellAlert;

    protected static ?int $navigationSort = 8;

    protected string $view = 'filament.pages.stock-minimums';

    #[Url]
    public ?string $store = null;

    #[Url]
    public bool $low_only = false;

    /** @var array<int, array<string, mixed>> */
    public array $stores = [];

    /** @var array<string, mixed>|null */
    public ?array $report = null;

    public ?string $loadError = null;

    public function mount(): void
    {
        $this->loadReport();
    }

    public function selectStore(string $storeId): void
    {
        $this->store = $storeId;
        $this->resetPage();
        $this->loadReport();
    }

    public function toggleLowOnly(): void
    {
        $this->low_only = ! $this->low_only;
        $this->loadReport();
    }

    protected function loadReport(): void
    {
        $this->loadError = null;
        $api = app(Backend::class);
        try {
            $this->stores = $api->all('stores');
        } catch (\Throwable) {
            $this->stores = [];
            $this->report = null;
            $this->loadError = 'Gagal memuat daftar toko.';

            return;
        }

        $ids = array_column($this->stores, 'id');
        if (! $this->store || ! in_array($this->store, $ids, true)) {
            $this->store = (string) ($this->stores[0]['id'] ?? '');
        }
        if ($this->store === '') {
            return;
        }

        try {
            $this->report = $api->request('GET', "stores/{$this->store}/inventory/minimums", array_filter([
                'low_only' => $this->low_only ? '1' : null,
            ]))->json();
        } catch (\Throwable) {
            $this->report = null;
            $this->loadError = 'Gagal memuat data stok minimum toko ini.';
        }
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (): array {
                $out = [];
                foreach ($this->report['data'] ?? [] as $r) {
                    $id = (string) ($r['product_id'] ?? '');
                    if ($id === '') {
                        continue;
                    }
                    $isLow = (bool) ($r['is_low'] ?? false);
                    $min = $r['minimum_pieces'] ?? null;
                    $out[$id] = [
                        ArrayRecord::getKeyName() => $id,
                        'product_id' => $id,
                        'sku' => (string) ($r['sku'] ?? '-'),
                        'name' => (string) ($r['name'] ?? '-'),
                        'available' => (int) ($r['available_pieces'] ?? 0),
                        'detail' => 'Utuh '.($r['usable_pieces'] ?? 0).' · Terbuka '.($r['opened_pieces'] ?? 0).' · Siap '.($r['ready_pieces'] ?? 0),
                        'minimum_pieces' => $min,
                        'minimum_label' => $min === null ? 'Nonaktif' : $min.' biji',
                        'version' => (int) ($r['version'] ?? 0),
                        'status_label' => $isLow ? 'Stok Rendah (-'.($r['shortfall_pieces'] ?? 0).')' : ($min !== null ? 'Aman' : 'Belum Diatur'),
                        'status_color' => $isLow ? 'danger' : ($min !== null ? 'success' : 'gray'),
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('name')
                    ->label('Produk')
                    ->description(fn (array $record): string => $record['sku'].' · '.$record['detail'])
                    ->weight('bold')
                    ->searchable(),
                TextColumn::make('available')->label('Tersedia (biji)')->badge()->color('info'),
                TextColumn::make('minimum_label')->label('Ambang Minimum')->badge()->color('gray'),
                TextColumn::make('status_label')->label('Status')->badge()->color(fn (array $record): string => $record['status_color']),
            ])
            ->recordActions([
                Action::make('set_minimum')
                    ->label('Atur Ambang')
                    ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                    ->modalHeading(fn (array $record): string => 'Atur Stok Minimum · '.$record['name'])
                    ->schema(fn (array $record): array => [
                        TextInput::make('minimum_pieces')
                            ->label('Ambang Minimum (biji, kosongkan untuk menonaktifkan)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default($record['minimum_pieces']),
                        TextInput::make('reason')->label('Alasan Perubahan')->required(),
                    ])
                    ->action(function (array $record, array $data): void {
                        try {
                            $min = ($data['minimum_pieces'] === '' || $data['minimum_pieces'] === null) ? null : (int) $data['minimum_pieces'];
                            app(Backend::class)->request('POST', "stores/{$this->store}/inventory/minimums/{$record['product_id']}", [
                                'operation_id' => (string) Str::uuid(),
                                'version' => $record['version'],
                                'minimum_pieces' => $min,
                                'reason' => $data['reason'],
                            ]);
                            Notification::make()->title('Ambang stok minimum disimpan')->success()->send();
                            $this->loadReport();
                        } catch (\Throwable $e) {
                            Notification::make()->title('Gagal menyimpan ambang')->body($e->getMessage())->danger()->send();
                        }
                    })
                    ->visible(fn (): bool => (bool) ($this->report['can_manage'] ?? false)),
            ])
            ->emptyStateHeading('Tidak ada produk yang cocok dengan filter');
    }
}
