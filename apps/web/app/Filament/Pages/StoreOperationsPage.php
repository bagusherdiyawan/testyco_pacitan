<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Infrastructure\Backend;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\ArrayRecord;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use UnitEnum;

class StoreOperationsPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'store-operations';

    protected static ?string $navigationLabel = 'Operasional & Stok Toko';

    protected static ?string $title = 'Operasional & Stok Toko';

    protected static string | UnitEnum | null $navigationGroup = 'Operasional Toko & Kasir';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.store-operations';

    #[Url]
    public ?string $store = null;

    /** @var array<int, array<string, mixed>> */
    public array $stores = [];

    /** @var array<string, mixed>|null */
    public ?array $context = null;

    /** @var array<int, array<string, mixed>> */
    public array $batches = [];

    /** @var array<int, array<string, mixed>> */
    public array $orders = [];

    /** @var array<int, array<string, mixed>> */
    public array $supplyCatalog = [];

    /** @var array<int, array<string, mixed>> */
    public array $localCatalog = [];

    public ?string $loadError = null;

    public function mount(): void
    {
        $this->loadStore();
    }

    public function selectStore(string $storeId): void
    {
        $this->store = $storeId;
        $this->resetPage();
        $this->loadStore();
    }

    protected function loadStore(): void
    {
        $this->loadError = null;
        $api = app(Backend::class);
        try {
            $this->stores = $api->all('stores');
        } catch (\Throwable) {
            $this->stores = [];
            $this->context = null;
            $this->loadError = 'Gagal memuat daftar toko dari API.';

            return;
        }

        $ids = array_column($this->stores, 'id');
        if (! $this->store || ! in_array($this->store, $ids, true)) {
            $active = collect($this->stores)->first(fn ($s) => (bool) ($s['active'] ?? false));
            $this->store = (string) ($active['id'] ?? $this->stores[0]['id'] ?? '');
        }
        if ($this->store === '') {
            $this->context = null;

            return;
        }

        try {
            $this->context = $api->request('GET', "stores/{$this->store}/operations-context")->json('data');
            $this->batches = $api->all("stores/{$this->store}/inventory/batches");
            $this->orders = ($this->context['can_order'] ?? false) ? $api->all("stores/{$this->store}/orders") : [];
            $this->supplyCatalog = ($this->context['can_order'] ?? false) ? $api->all("stores/{$this->store}/supply-catalog") : [];
            $this->localCatalog = ($this->context['can_intake'] ?? false) || ($this->context['can_order'] ?? false) ? $api->all("stores/{$this->store}/catalog") : [];
        } catch (\Throwable) {
            $this->context = null;
            $this->batches = [];
            $this->orders = [];
            $this->loadError = 'Gagal memuat data operasional toko ini.';
        }
    }

    /**
     * Store SKUs that can receive a center SKU: same pack size and condition; an internal transfer keeps the SKU.
     *
     * @return array<string, string>
     */
    public function localCandidates(?string $supplierId): array
    {
        $supplier = collect($this->supplyCatalog)->firstWhere('id', $supplierId);
        if (! $supplier) {
            return [];
        }
        $internal = ($this->context['order_kind'] ?? null) === 'internal_transfer';

        return collect($this->localCatalog)
            ->filter(fn (array $l): bool => (int) ($l['pack_size'] ?? 0) === (int) ($supplier['pack_size'] ?? 0)
                && ($l['condition'] ?? null) === ($supplier['condition'] ?? null)
                && (! $internal || $l['id'] === $supplier['id']))
            ->mapWithKeys(fn (array $l): array => [$l['id'] => ($l['sku'] ?? '').' · '.($l['name'] ?? '')])
            ->all();
    }

    public function defaultLocalProduct(?string $supplierId): ?string
    {
        $ids = array_keys($this->localCandidates($supplierId));
        if (in_array($supplierId, $ids, true) || count($ids) === 1) {
            return in_array($supplierId, $ids, true) ? $supplierId : $ids[0];
        }
        $sku = collect($this->supplyCatalog)->firstWhere('id', $supplierId)['sku'] ?? null;

        return collect($this->localCatalog)->first(fn (array $l): bool => in_array($l['id'], $ids, true) && ($l['sku'] ?? null) === $sku)['id'] ?? null;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('pos')
                ->label('Buka POS Kasir')
                ->icon(Heroicon::OutlinedShoppingCart)
                ->url(fn (): string => PosCashierPage::getUrl(['store' => $this->store]))
                ->visible(fn (): bool => (bool) ($this->context['can_pos'] ?? false)),
            Action::make('stock_control')
                ->label('Buka, Kukus & Opname')
                ->icon(Heroicon::OutlinedFire)
                ->color('gray')
                ->url(fn (): string => StockControlPage::getUrl(['store' => $this->store]))
                ->visible(fn (): bool => (bool) (($this->context['can_manage_stock'] ?? false) || ($this->context['can_process_stock'] ?? false))),
            Action::make('new_order')
                ->label('+ Ajukan Stok ke Pusat')
                ->icon(Heroicon::OutlinedTruck)
                ->color('gray')
                ->modalHeading('Buat Pengajuan Stok ke Pusat')
                ->schema(function (): array {
                    $opts = [];
                    foreach ($this->supplyCatalog as $p) {
                        $opts[$p['id']] = ($p['name'] ?? '').' · '.($p['sku'] ?? '').' (isi '.($p['pack_size'] ?? 1).' · Rp '.number_format((int) ($p['wholesale_price'] ?? 0), 0, ',', '.').')';
                    }

                    return [
                        Select::make('delivery_mode')
                            ->label('Metode Pengiriman')
                            ->options(['delivery' => 'Dikirim Pusat', 'pickup' => 'Ambil Sendiri di Gudang'])
                            ->default('delivery')
                            ->required(),
                        Repeater::make('lines')
                            ->label('Daftar Produk Diminta')
                            ->schema([
                                Select::make('supplier_product_id')
                                    ->label('Produk Pusat')
                                    ->options($opts)
                                    ->searchable()
                                    ->live()
                                    ->afterStateUpdated(fn (?string $state, Set $set) => $set('local_product_id', $this->defaultLocalProduct($state)))
                                    ->required(),
                                Select::make('local_product_id')
                                    ->label('SKU Tujuan di Toko')
                                    ->options(fn (Get $get): array => $this->localCandidates($get('supplier_product_id')))
                                    ->helperText('Hanya SKU toko dengan isi kemasan dan kondisi yang sama.')
                                    ->required(),
                                TextInput::make('quantity_packs')
                                    ->label('Jumlah Kemasan (Pack)')
                                    ->numeric()
                                    ->integer()
                                    ->minValue(1)
                                    ->required(),
                            ])
                            ->columns(3)
                            ->minItems(1)
                            ->defaultItems(1)
                            ->addActionLabel('+ Tambah Produk'),
                        TextInput::make('note')->label('Catatan Pengajuan')->maxLength(500),
                    ];
                })
                ->action(function (array $data): void {
                    if (! $this->store) {
                        return;
                    }
                    $lines = [];
                    foreach ($data['lines'] ?? [] as $line) {
                        $lines[] = [
                            'supplier_product_id' => $line['supplier_product_id'],
                            'local_product_id' => $line['local_product_id'],
                            'quantity_packs' => (int) $line['quantity_packs'],
                        ];
                    }
                    try {
                        app(Backend::class)->request('POST', "stores/{$this->store}/orders", [
                            'operation_id' => (string) Str::uuid(),
                            'delivery_mode' => $data['delivery_mode'],
                            'note' => $data['note'] ?? '',
                            'lines' => $lines,
                        ]);
                        Notification::make()->title('Pengajuan stok berhasil dibuat')->success()->send();
                        $this->loadStore();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Gagal membuat pengajuan')->body($e->getMessage())->danger()->send();
                    }
                })
                ->visible(fn (): bool => (bool) (($this->context['can_order'] ?? false) && ($this->context['active'] ?? true)) && count($this->supplyCatalog) > 0),
            Action::make('intake')
                ->label('+ Terima Stok Gudang')
                ->icon(Heroicon::OutlinedArchiveBoxArrowDown)
                ->color('gray')
                ->modalHeading('Catat Penerimaan Stok Gudang')
                ->schema(function (): array {
                    $opts = [];
                    foreach ($this->localCatalog as $p) {
                        $opts[$p['id']] = ($p['name'] ?? '').' · '.($p['sku'] ?? '').' (isi '.($p['pack_size'] ?? 1).')';
                    }

                    return [
                        Select::make('product_id')->label('Produk')->options($opts)->searchable()->required(),
                        TextInput::make('batch_code')->label('Kode Batch')->required(),
                        DatePicker::make('expires_on')->label('Tanggal Kedaluwarsa')->native(true)->format('Y-m-d')->required(),
                        TextInput::make('quantity_packs')->label('Jumlah Kemasan')->numeric()->integer()->minValue(1)->required(),
                        TextInput::make('note')->label('Catatan')->required(),
                    ];
                })
                ->action(function (array $data): void {
                    if (! $this->store) {
                        return;
                    }
                    try {
                        app(Backend::class)->request('POST', "stores/{$this->store}/inventory/intakes", [
                            'operation_id' => (string) Str::uuid(),
                            'product_id' => $data['product_id'],
                            'batch_code' => $data['batch_code'],
                            'expires_on' => $data['expires_on'],
                            'quantity_packs' => (int) $data['quantity_packs'],
                            'note' => $data['note'],
                        ]);
                        Notification::make()->title('Penerimaan stok gudang tercatat')->success()->send();
                        $this->loadStore();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Gagal mencatat stok')->body($e->getMessage())->danger()->send();
                    }
                })
                ->visible(fn (): bool => (bool) ($this->context['can_intake'] ?? false) && count($this->localCatalog) > 0),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (): array {
                $out = [];
                foreach ($this->batches as $b) {
                    $id = (string) ($b['id'] ?? '');
                    if ($id === '') {
                        continue;
                    }
                    $out[$id] = [
                        ArrayRecord::getKeyName() => $id,
                        'id' => $id,
                        'product_name' => (string) ($b['product_name'] ?? $b['product']['name'] ?? '-'),
                        'batch_code' => (string) ($b['batch_code'] ?? '-'),
                        'expires_on' => (string) ($b['expires_on'] ?? '-'),
                        'usable' => (int) ($b['usable_pieces'] ?? 0),
                        'opened' => (int) ($b['opened_pieces'] ?? 0),
                        'ready' => (int) ($b['ready_pieces'] ?? 0),
                        'quarantined' => (int) ($b['quarantined_pieces'] ?? 0),
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('product_name')
                    ->label('Produk')
                    ->description(fn (array $record): string => 'Batch '.$record['batch_code'])
                    ->weight('bold')
                    ->searchable(),
                TextColumn::make('expires_on')
                    ->label('Kedaluwarsa')
                    ->badge()
                    ->color('gray'),
                TextColumn::make('usable')
                    ->label('Utuh (biji)')
                    ->badge()
                    ->color('info'),
                TextColumn::make('opened')
                    ->label('Terbuka (biji)')
                    ->badge()
                    ->color('warning'),
                TextColumn::make('ready')
                    ->label('Siap Jual (biji)')
                    ->badge()
                    ->color('success'),
                TextColumn::make('quarantined')
                    ->label('Karantina')
                    ->badge()
                    ->color(fn (int $state): string => $state > 0 ? 'danger' : 'gray'),
            ])
            ->emptyStateHeading('Belum ada stok batch di toko ini')
            ->emptyStateDescription('Ajukan stok ke pusat atau catat penerimaan gudang untuk mengisi stok.');
    }
}
