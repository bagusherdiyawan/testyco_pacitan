<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Infrastructure\Backend;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Support\ArrayRecord;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Livewire\Attributes\Url;
use UnitEnum;

class CatalogManagementPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'catalog';

    protected static ?string $navigationLabel = 'Produk & Harga';

    protected static ?string $title = 'Daftar Produk & Harga Jual';

    protected static string | UnitEnum | null $navigationGroup = 'Dapur Pusat & ERP';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedTag;

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.pages.catalog-management';

    #[Url]
    public ?string $organization = null;

    /** @var array<int, array<string, mixed>> */
    public array $organizations = [];

    /** @var array<int, array<string, mixed>> */
    public array $products = [];

    public ?string $loadError = null;

    public function mount(): void
    {
        $this->loadCatalog();
    }

    public function selectOrganization(string $orgId): void
    {
        $this->organization = $orgId;
        $this->resetPage();
        $this->loadCatalog();
    }

    protected function loadCatalog(): void
    {
        $this->loadError = null;
        $api = app(Backend::class);
        try {
            $this->organizations = $api->all('organizations');
        } catch (\Throwable) {
            $this->organizations = [];
            $this->products = [];
            $this->loadError = 'Gagal memuat daftar organisasi.';

            return;
        }

        $ids = array_column($this->organizations, 'id');
        if (! $this->organization || ! in_array($this->organization, $ids, true)) {
            $center = collect($this->organizations)->first(fn ($o) => ($o['type'] ?? null) === 'center' && ($o['active'] ?? false));
            $this->organization = (string) ($center['id'] ?? $this->organizations[0]['id'] ?? '');
        }
        if ($this->organization === '') {
            return;
        }

        try {
            $this->products = $api->all("organizations/{$this->organization}/products");
        } catch (\Throwable) {
            $this->products = [];
            $this->loadError = 'Tidak memiliki izin melihat katalog organisasi ini.';
        }
    }

    private function productSchema(array $defaults = []): array
    {
        return [
            Section::make('Identitas Produk')
                ->columns(['default' => 1, 'sm' => 2])
                ->schema([
                    TextInput::make('sku')->label('Kode SKU')->placeholder('cth: DMS-AYAM-8')->default($defaults['sku'] ?? '')->required(),
                    TextInput::make('name')->label('Nama Produk')->placeholder('cth: Dimsum Ayam Original')->default($defaults['name'] ?? '')->required(),
                    TextInput::make('variant')->label('Varian (Opsional)')->placeholder('cth: Original / Mentai')->default($defaults['variant'] ?? ''),
                    Select::make('condition')
                        ->label('Kondisi Penyimpanan')
                        ->options(['frozen' => 'Beku (Frozen)', 'ready' => 'Siap Saji (Ready)'])
                        ->default($defaults['condition'] ?? 'frozen')
                        ->required(),
                ]),
            Section::make('Satuan Kemasan & Harga')
                ->columns(['default' => 1, 'sm' => 2])
                ->schema([
                    TextInput::make('pack_size')->label('Isi per Kemasan (biji)')->numeric()->integer()->minValue(1)->default($defaults['pack_size'] ?? 8)->required(),
                    TextInput::make('portion_size')->label('Isi per Porsi (biji)')->numeric()->integer()->minValue(1)->default($defaults['portion_size'] ?? 4)->required(),
                    TextInput::make('wholesale_price')->label('Harga Grosir / Mitra (Rp)')->numeric()->integer()->minValue(0)->prefix('Rp')->default($defaults['wholesale_price'] ?? 0)->required(),
                    TextInput::make('retail_price')->label('Harga Ecer / POS per Biji (Rp)')->numeric()->integer()->minValue(0)->prefix('Rp')->default($defaults['retail_price'] ?? 0)->required(),
                    Toggle::make('active')->label('Aktif Dijual')->default($defaults['active'] ?? true)->columnSpanFull(),
                ]),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create_product')
                ->label('+ Tambah Produk Baru')
                ->icon(Heroicon::OutlinedPlusCircle)
                ->modalHeading('Tambah Produk ke Katalog')
                ->schema($this->productSchema())
                ->action(function (array $data): void {
                    if (! $this->organization) {
                        return;
                    }
                    try {
                        app(Backend::class)->request('POST', "organizations/{$this->organization}/products", [
                            'sku' => $data['sku'],
                            'name' => $data['name'],
                            'variant' => $data['variant'] ?? null,
                            'condition' => $data['condition'],
                            'pack_size' => (int) $data['pack_size'],
                            'portion_size' => (int) $data['portion_size'],
                            'wholesale_price' => (int) $data['wholesale_price'],
                            'retail_price' => (int) $data['retail_price'],
                            'active' => (bool) ($data['active'] ?? true),
                        ]);
                        Notification::make()->title('Produk berhasil ditambahkan')->success()->send();
                        $this->loadCatalog();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Gagal menyimpan produk')->body($e->getMessage())->danger()->send();
                    }
                })
                ->visible(fn (): bool => $this->organization !== null && $this->organization !== ''),
            Action::make('create_modifier')
                ->label('+ Topping / Add-on POS')
                ->icon(Heroicon::OutlinedSparkles)
                ->color('warning')
                ->modalHeading('Tambah / Ubah Topping atau Add-on POS')
                ->modalDescription('Contoh: Topping Saus Mentai (+Rp3.000), Ekstra Chili Oil (+Rp2.000), Lilin & Kartu Ultah (+Rp5.000).')
                ->schema([
                    Grid::make(['default' => 1, 'sm' => 2])->schema([
                        TextInput::make('name')->label('Nama Topping / Add-on')->required(),
                        TextInput::make('price')->label('Harga Tambahan (Rp)')->numeric()->integer()->minValue(0)->prefix('Rp')->required(),
                    ]),
                ])
                ->action(function (array $data): void {
                    try {
                        app(Backend::class)->request('POST', "organizations/{$this->organization}/modifiers", [
                            'operation_id' => (string) \Illuminate\Support\Str::uuid(),
                            'name' => (string) $data['name'],
                            'price' => (int) $data['price'],
                        ]);
                        Notification::make()->title('Topping / add-on POS berhasil disimpan')->success()->send();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Gagal menyimpan topping')->body($e->getMessage())->danger()->send();
                    }
                })
                ->visible(fn (): bool => $this->organization !== null && $this->organization !== ''),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (): array {
                $out = [];
                foreach ($this->products as $p) {
                    $id = (string) ($p['id'] ?? '');
                    if ($id === '') {
                        continue;
                    }
                    $out[$id] = [
                        ArrayRecord::getKeyName() => $id,
                        'id' => $id,
                        'sku' => (string) ($p['sku'] ?? '-'),
                        'name' => (string) ($p['name'] ?? '-'),
                        'variant' => (string) ($p['variant'] ?? ''),
                        'condition' => (string) ($p['condition'] ?? 'frozen'),
                        'pack_size' => (int) ($p['pack_size'] ?? 1),
                        'portion_size' => (int) ($p['portion_size'] ?? 1),
                        'wholesale_price' => (int) ($p['wholesale_price'] ?? 0),
                        'retail_price' => (int) ($p['retail_price'] ?? 0),
                        'wholesale_label' => 'Rp '.number_format((int) ($p['wholesale_price'] ?? 0), 0, ',', '.'),
                        'retail_label' => 'Rp '.number_format((int) ($p['retail_price'] ?? 0), 0, ',', '.'),
                        'active' => (bool) ($p['active'] ?? true),
                        'status_label' => ($p['active'] ?? true) ? 'Aktif' : 'Nonaktif',
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('name')
                    ->label('Produk')
                    ->description(fn (array $record): string => $record['sku'].($record['variant'] !== '' ? ' · '.$record['variant'] : ''))
                    ->weight('bold')
                    ->searchable(),
                TextColumn::make('condition')->label('Kondisi')->badge()->color('info'),
                TextColumn::make('pack_size')->label('Pack / Porsi')->formatStateUsing(fn (array $record): string => $record['pack_size'].' / '.$record['portion_size'].' biji'),
                TextColumn::make('wholesale_label')->label('Grosir'),
                TextColumn::make('retail_label')->label('Ecer (POS)')->weight('bold'),
                TextColumn::make('status_label')->label('Status')->badge()->color(fn (array $record): string => $record['active'] ? 'success' : 'danger'),
            ])
            ->recordActions([
                Action::make('channel_prices')
                    ->label('Harga Ojol')
                    ->color('info')
                    ->icon(Heroicon::OutlinedTruck)
                    ->modalHeading(fn (array $record): string => 'Harga Channel Ojol · '.$record['name'])
                    ->modalDescription('Atur harga khusus GoFood, GrabFood, dan ShopeeFood (kosongkan jika sama dengan harga ecer booth).')
                    ->schema([
                        Grid::make(['default' => 1, 'sm' => 3])->schema([
                            TextInput::make('gofood')->label('Harga GoFood (Rp)')->numeric()->integer()->minValue(0)->prefix('Rp'),
                            TextInput::make('grabfood')->label('Harga GrabFood (Rp)')->numeric()->integer()->minValue(0)->prefix('Rp'),
                            TextInput::make('shopeefood')->label('Harga ShopeeFood (Rp)')->numeric()->integer()->minValue(0)->prefix('Rp'),
                        ]),
                    ])
                    ->action(function (array $record, array $data): void {
                        try {
                            app(Backend::class)->request('POST', "organizations/{$this->organization}/products/{$record['id']}/channel-prices", [
                                'operation_id' => (string) \Illuminate\Support\Str::uuid(),
                                'channel_prices' => [
                                    'gofood' => $data['gofood'] !== '' && $data['gofood'] !== null ? (int) $data['gofood'] : null,
                                    'grabfood' => $data['grabfood'] !== '' && $data['grabfood'] !== null ? (int) $data['grabfood'] : null,
                                    'shopeefood' => $data['shopeefood'] !== '' && $data['shopeefood'] !== null ? (int) $data['shopeefood'] : null,
                                ],
                            ]);
                            Notification::make()->title('Harga channel Ojol disimpan')->success()->send();
                            $this->loadProducts();
                        } catch (\Throwable $e) {
                            Notification::make()->title('Gagal menyimpan harga Ojol')->body($e->getMessage())->danger()->send();
                        }
                    }),
                Action::make('mix_match')
                    ->label('Mix & Match')
                    ->color('warning')
                    ->modalHeading(fn (array $record): string => 'Jadikan Paket Mix & Match · '.$record['name'])
                    ->modalDescription('Memungkinkan kasir merakit paket ini secara bebas dari varian rasa yang dipilih (mis. Porsi Mix 4 atau Box Ultah Mix 16).')
                    ->schema(fn (array $record): array => [
                        Grid::make(['default' => 1, 'sm' => 2])->schema([
                            TextInput::make('mix_total_pieces')->label('Total Biji per Paket (mis. 4 atau 16)')->numeric()->integer()->minValue(1)->default(4)->required(),
                            TextInput::make('portion_equivalent')->label('Setara Berapa Porsi (untuk potong mika/sumpit)')->numeric()->integer()->minValue(0)->default(1)->required(),
                            Select::make('allowed_product_ids')
                                ->label('Varian Rasa yang Boleh Dipilih')
                                ->multiple()
                                ->options(collect($this->products)->where('id', '!=', $record['id'])->pluck('name', 'id')->all())
                                ->searchable()
                                ->columnSpanFull()
                                ->required(),
                        ]),
                    ])
                    ->action(function (array $record, array $data): void {
                        try {
                            app(Backend::class)->request('POST', "organizations/{$this->organization}/products/{$record['id']}/mix-match", [
                                'operation_id' => (string) \Illuminate\Support\Str::uuid(),
                                'mix_total_pieces' => (int) $data['mix_total_pieces'],
                                'portion_equivalent' => (int) ($data['portion_equivalent'] ?? 1),
                                'allowed_product_ids' => array_values($data['allowed_product_ids'] ?? []),
                            ]);
                            Notification::make()->title('Aturan paket Mix & Match diaktifkan')->success()->send();
                        } catch (\Throwable $e) {
                            Notification::make()->title('Gagal mengatur Mix & Match')->body($e->getMessage())->danger()->send();
                        }
                    }),
                Action::make('edit')
                    ->label('Ubah')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->modalHeading(fn (array $record): string => 'Ubah Produk · '.$record['name'])
                    ->schema(fn (array $record): array => $this->productSchema($record))
                    ->action(function (array $record, array $data): void {
                        try {
                            app(Backend::class)->request('PUT', "organizations/{$this->organization}/products/{$record['id']}", [
                                'sku' => $data['sku'],
                                'name' => $data['name'],
                                'variant' => $data['variant'] ?? null,
                                'condition' => $data['condition'],
                                'pack_size' => (int) $data['pack_size'],
                                'portion_size' => (int) $data['portion_size'],
                                'wholesale_price' => (int) $data['wholesale_price'],
                                'retail_price' => (int) $data['retail_price'],
                                'active' => (bool) ($data['active'] ?? true),
                            ]);
                            Notification::make()->title('Perubahan produk disimpan')->success()->send();
                            $this->loadCatalog();
                        } catch (\Throwable $e) {
                            Notification::make()->title('Gagal mengubah produk')->body($e->getMessage())->danger()->send();
                        }
                    }),
            ]);
    }
}
