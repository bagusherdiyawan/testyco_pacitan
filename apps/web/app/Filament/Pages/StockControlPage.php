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
use Filament\Support\ArrayRecord;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use UnitEnum;

class StockControlPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'stock-control';

    protected static ?string $navigationLabel = 'Masak & Stok Booth';

    protected static ?string $title = 'Masak / Kukus / Goreng, Buka Kemasan & Stok Booth';

    protected static string | UnitEnum | null $navigationGroup = 'Operasional Toko & Kasir';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedFire;

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.pages.stock-control';

    #[Url]
    public ?string $store = null;

    /** @var array<int, array<string, mixed>> */
    public array $stores = [];

    /** @var array<string, mixed>|null */
    public ?array $context = null;

    /** @var array<int, array<string, mixed>> */
    public array $batches = [];

    /** @var array<int, array<string, mixed>> */
    public array $counts = [];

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

    public function reviewCount(string $countId, int $version, string $decision): void
    {
        if (! in_array($decision, ['approve', 'reject', 'cancel'], true)) {
            return;
        }
        try {
            app(Backend::class)->request('POST', "inventory/counts/{$countId}/{$decision}", [
                'operation_id' => (string) Str::uuid(),
                'version' => $version,
                'review_note' => 'Ditinjau lewat Panel Filament',
            ]);
            Notification::make()->title('Keputusan opname berhasil disimpan')->success()->send();
            $this->loadStore();
        } catch (\Throwable $e) {
            Notification::make()->title('Gagal memproses tinjauan opname')->body($e->getMessage())->danger()->send();
        }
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
            $this->loadError = 'Gagal memuat daftar toko.';

            return;
        }

        $ids = array_column($this->stores, 'id');
        if (! $this->store || ! in_array($this->store, $ids, true)) {
            $active = collect($this->stores)->first(fn ($s) => (bool) ($s['active'] ?? false));
            $this->store = (string) ($active['id'] ?? $this->stores[0]['id'] ?? '');
        }
        if ($this->store === '') {
            return;
        }

        try {
            $c = $api->request('GET', "stores/{$this->store}/operations-context")->json('data');
            if (! (($c['can_manage_stock'] ?? false) || ($c['can_process_stock'] ?? false))) {
                $this->context = null;
                $this->batches = [];
                $this->counts = [];
                $this->loadError = 'Akun Anda tidak memiliki izin pengolahan stok pada toko ini.';

                return;
            }
            $this->context = $c;
            $this->batches = $api->all("stores/{$this->store}/inventory/batches");
            $this->counts = ($c['can_manage_stock'] ?? false) ? $api->all("stores/{$this->store}/inventory/counts") : [];
        } catch (\Throwable) {
            $this->context = null;
            $this->batches = [];
            $this->counts = [];
            $this->loadError = 'Gagal memuat data stok toko ini.';
        }
    }

    /**
     * Resolve earliest-expiring FEFO batch for a given product key and predicate.
     *
     * @param  callable(array<string, mixed>): bool  $eligible
     * @return array<string, mixed>|null
     */
    protected function resolveFefoBatch(string $productKey, callable $eligible): ?array
    {
        $candidates = array_values(array_filter($this->batches, function (array $b) use ($productKey, $eligible): bool {
            $key = (string) ($b['product_id'] ?? $b['sku'] ?? $b['product_name'] ?? '');

            return $key === $productKey && $eligible($b);
        }));

        usort($candidates, fn (array $a, array $b): int => strcmp(
            ((string) ($a['expires_on'] ?? '9999-12-31')).'|'.((string) ($a['id'] ?? '')),
            ((string) ($b['expires_on'] ?? '9999-12-31')).'|'.((string) ($b['id'] ?? '')),
        ));

        return $candidates[0] ?? null;
    }

    /**
     * Build product dropdown options for Auto-FEFO quick modals.
     *
     * @param  callable(array<string, mixed>): bool  $eligible
     * @return array<string, string>
     */
    protected function quickProductOptions(callable $eligible, string $bucketKey, string $unit): array
    {
        $totals = [];
        $names = [];
        foreach ($this->batches as $b) {
            if (! $eligible($b)) {
                continue;
            }
            $key = (string) ($b['product_id'] ?? $b['sku'] ?? $b['product_name'] ?? '');
            if ($key === '') {
                continue;
            }
            $names[$key] = (string) ($b['product_name'] ?? $b['name'] ?? $b['sku'] ?? 'Produk');
            $totals[$key] = ($totals[$key] ?? 0) + (int) ($b[$bucketKey] ?? 0);
        }
        $opts = [];
        foreach ($names as $key => $name) {
            $opts[$key] = $name.' (Tersedia '.number_format($totals[$key], 0, ',', '.').' '.$unit.')';
        }

        return $opts;
    }

    protected function getHeaderActions(): array
    {
        $canProcess = (bool) ($this->context['can_process_stock'] ?? false) || (bool) ($this->context['can_manage_stock'] ?? false);

        return [
            Action::make('quick_open')
                ->label('Buka Kemasan Cepat')
                ->icon(Heroicon::OutlinedArchiveBox)
                ->color('info')
                ->modalHeading('Buka Kemasan Cepat (Otomatis FEFO)')
                ->modalDescription('Pilih produk dan jumlah kemasan. Sistem otomatis mengambil batch dengan kedaluwarsa paling dekat.')
                ->modalSubmitActionLabel('Buka Kemasan Sekarang')
                ->schema(fn (): array => [
                    Grid::make(['default' => 1, 'sm' => 2])->schema([
                        Select::make('product_key')
                            ->label('Pilih Produk')
                            ->options($this->quickProductOptions(
                                fn (array $b): bool => (int) ($b['usable_pieces'] ?? 0) >= max(1, (int) ($b['pack_size'] ?? 1)),
                                'usable_pieces',
                                'biji segel',
                            ))
                            ->searchable()
                            ->columnSpanFull()
                            ->required(),
                        TextInput::make('quantity_packs')
                            ->label('Jumlah Kemasan Dibuka (Pack)')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->default(1)
                            ->required(),
                        TextInput::make('reason')
                            ->label('Catatan')
                            ->default('Buka kemasan harian')
                            ->required(),
                    ]),
                ])
                ->action(function (array $data): void {
                    $batch = $this->resolveFefoBatch(
                        (string) $data['product_key'],
                        fn (array $b): bool => (int) ($b['usable_pieces'] ?? 0) >= ((int) $data['quantity_packs'] * max(1, (int) ($b['pack_size'] ?? 1))),
                    );
                    if (! $batch) {
                        Notification::make()->title('Stok kemasan segel tidak cukup pada satu batch')->body('Kurangi jumlah kemasan atau gunakan tombol manual di tabel bawah.')->warning()->send();

                        return;
                    }
                    try {
                        app(Backend::class)->request('POST', "stores/{$this->store}/inventory/processes", [
                            'operation_id' => (string) Str::uuid(),
                            'batch_id' => $batch['id'],
                            'expected_revision' => (int) ($batch['stock_revision'] ?? 0),
                            'kind' => 'open',
                            'quantity_packs' => (int) $data['quantity_packs'],
                            'reason' => (string) $data['reason'],
                        ]);
                        Notification::make()->title('Kemasan dibuka (FEFO: '.($batch['batch_code'] ?? '-').')')->success()->send();
                        $this->loadStore();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Gagal membuka kemasan')->body($e->getMessage())->danger()->send();
                    }
                })
                ->visible(fn (): bool => $canProcess && count($this->quickProductOptions(
                    fn (array $b): bool => (int) ($b['usable_pieces'] ?? 0) >= max(1, (int) ($b['pack_size'] ?? 1)),
                    'usable_pieces',
                    'biji',
                )) > 0),

            Action::make('quick_cook')
                ->label('Masak / Kukus / Goreng')
                ->icon(Heroicon::OutlinedFire)
                ->color('success')
                ->modalHeading('Masak / Kukus / Goreng Siap Jual (Otomatis FEFO)')
                ->modalDescription('Pilih produk (dimsum kukus, sosis bakar/goreng, tahu tuna, dll.) dan jumlah biji. Batch kedaluwarsa terdekat dipilih otomatis.')
                ->modalSubmitActionLabel('Simpan Hasil Masak')
                ->schema(fn (): array => [
                    Grid::make(['default' => 1, 'sm' => 2])->schema([
                        Select::make('product_key')
                            ->label('Pilih Produk')
                            ->options($this->quickProductOptions(
                                fn (array $b): bool => (int) ($b['opened_pieces'] ?? 0) > 0,
                                'opened_pieces',
                                'biji terbuka',
                            ))
                            ->searchable()
                            ->columnSpanFull()
                            ->required(),
                        TextInput::make('input_pieces')
                            ->label('Jumlah Biji Dikukus')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->required(),
                        TextInput::make('output_pieces')
                            ->label('Hasil Layak Jual (kosongkan jika semua bagus)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->placeholder('Otomatis sama dengan input'),
                        TextInput::make('reason')
                            ->label('Catatan')
                            ->default('Kukus harian booth')
                            ->columnSpanFull()
                            ->required(),
                    ]),
                ])
                ->action(function (array $data): void {
                    $input = (int) $data['input_pieces'];
                    $output = ($data['output_pieces'] !== null && $data['output_pieces'] !== '') ? (int) $data['output_pieces'] : $input;
                    $batch = $this->resolveFefoBatch(
                        (string) $data['product_key'],
                        fn (array $b): bool => (int) ($b['opened_pieces'] ?? 0) >= $input,
                    );
                    if (! $batch) {
                        Notification::make()->title('Stok terbuka tidak mencukupi dalam satu batch')->body('Buka kemasan terlebih dahulu atau pilih batch secara manual di tabel bawah.')->warning()->send();

                        return;
                    }
                    try {
                        app(Backend::class)->request('POST', "stores/{$this->store}/inventory/processes", [
                            'operation_id' => (string) Str::uuid(),
                            'batch_id' => $batch['id'],
                            'expected_revision' => (int) ($batch['stock_revision'] ?? 0),
                            'kind' => 'cook',
                            'input_pieces' => $input,
                            'output_pieces' => $output,
                            'reason' => (string) $data['reason'],
                        ]);
                        Notification::make()->title('Hasil kukus siap jual tercatat (FEFO: '.($batch['batch_code'] ?? '-').')')->success()->send();
                        $this->loadStore();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Gagal mencatat kukus')->body($e->getMessage())->danger()->send();
                    }
                })
                ->visible(fn (): bool => $canProcess && count($this->quickProductOptions(
                    fn (array $b): bool => (int) ($b['opened_pieces'] ?? 0) > 0,
                    'opened_pieces',
                    'biji',
                )) > 0),

            Action::make('quick_return_cooked')
                ->label('Tutup Hari (Sisa Kukus)')
                ->icon(Heroicon::OutlinedArrowUturnLeft)
                ->color('warning')
                ->modalHeading('Tutup Hari — Kembalikan Sisa Kukus (FEFO)')
                ->modalDescription('Catat sisa dimsum kukus akhir hari: layak simpan masuk chiller (prioritas besok), rusak/basi masuk susut.')
                ->modalSubmitActionLabel('Simpan Tutup Hari')
                ->schema(fn (): array => [
                    Grid::make(['default' => 1, 'sm' => 2])->schema([
                        Select::make('product_key')
                            ->label('Pilih Produk')
                            ->options($this->quickProductOptions(
                                fn (array $b): bool => (int) ($b['ready_pieces'] ?? 0) > 0,
                                'ready_pieces',
                                'biji siap jual',
                            ))
                            ->searchable()
                            ->columnSpanFull()
                            ->required(),
                        Select::make('condition_status')
                            ->label('Kondisi Sisa Kukus')
                            ->options([
                                'chiller_ok' => 'Layak Simpan Chiller (Prioritas Besok)',
                                'damaged_waste' => 'Tidak Layak / Rusak / Basi (Susut)',
                                'mixed' => 'Sebagian Layak Chiller & Sebagian Susut',
                            ])
                            ->default('chiller_ok')
                            ->columnSpanFull()
                            ->required(),
                        TextInput::make('return_pieces')
                            ->label('Kembali ke Chiller Booth (biji)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(0)
                            ->required(),
                        TextInput::make('waste_pieces')
                            ->label('Rusak / Susut (biji)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(0)
                            ->required(),
                        TextInput::make('reason')
                            ->label('Catatan Tutup Hari')
                            ->default('Sisa kukus tutup hari booth')
                            ->columnSpanFull()
                            ->required(),
                    ]),
                ])
                ->action(function (array $data): void {
                    $ret = (int) $data['return_pieces'];
                    $waste = (int) $data['waste_pieces'];
                    $total = $ret + $waste;
                    if ($total <= 0) {
                        Notification::make()->title('Isi minimal 1 biji untuk dikembalikan atau disusutkan')->warning()->send();

                        return;
                    }
                    $batch = $this->resolveFefoBatch(
                        (string) $data['product_key'],
                        fn (array $b): bool => (int) ($b['ready_pieces'] ?? 0) >= $total,
                    );
                    if (! $batch) {
                        Notification::make()->title('Jumlah melebihi stok siap jual pada batch')->body('Periksa sisa stok siap jual pada tabel di bawah.')->warning()->send();

                        return;
                    }
                    try {
                        app(Backend::class)->request('POST', "stores/{$this->store}/inventory/processes", [
                            'operation_id' => (string) Str::uuid(),
                            'batch_id' => $batch['id'],
                            'expected_revision' => (int) ($batch['stock_revision'] ?? 0),
                            'kind' => 'return_cooked',
                            'return_pieces' => $ret,
                            'waste_pieces' => $waste,
                            'condition_status' => (string) $data['condition_status'],
                            'reason' => (string) $data['reason'],
                        ]);
                        Notification::make()->title('Sisa kukus tutup hari berhasil dicatat (FEFO: '.($batch['batch_code'] ?? '-').')')->success()->send();
                        $this->loadStore();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Gagal mencatat sisa kukus')->body($e->getMessage())->danger()->send();
                    }
                })
                ->visible(fn (): bool => $canProcess && count($this->quickProductOptions(
                    fn (array $b): bool => (int) ($b['ready_pieces'] ?? 0) > 0,
                    'ready_pieces',
                    'biji',
                )) > 0),

            Action::make('transfer_booth')
                ->label('Transfer Antar Booth')
                ->icon(Heroicon::OutlinedArrowsRightLeft)
                ->color('gray')
                ->modalHeading('Transfer Stok Langsung Antar Booth / Cabang')
                ->modalDescription('Pindahkan stok antar cabang tanpa lewat gudang pusat. Tanggal kedaluwarsa & HPP otomatis terbawa utuh (0 selisih).')
                ->modalSubmitActionLabel('Kirim Transfer')
                ->schema(function (): array {
                    $curStore = collect($this->stores)->firstWhere('id', $this->store);
                    $orgId = (string) ($curStore['organization_id'] ?? '');
                    $destStores = collect($this->stores)
                        ->filter(fn ($s) => ($s['id'] ?? '') !== $this->store && ($s['active'] ?? true) && ($orgId === '' || ($s['organization_id'] ?? '') === $orgId))
                        ->pluck('name', 'id')
                        ->all();
                    $batchOpts = collect($this->batches)
                        ->filter(fn ($b) => ((int) ($b['usable_pieces'] ?? 0) + (int) ($b['opened_pieces'] ?? 0)) > 0)
                        ->mapWithKeys(fn ($b) => [
                            $b['id'] => ($b['product_name'] ?? $b['name'] ?? 'Produk').' · '.($b['batch_code'] ?? '').' (ED '.($b['expires_on'] ?? '-').' · Segel '.((int) ($b['usable_pieces'] ?? 0)).' / Terbuka '.((int) ($b['opened_pieces'] ?? 0)).' biji)',
                        ])->all();

                    return [
                        Grid::make(['default' => 1, 'sm' => 2])->schema([
                            Select::make('to_store_id')->label('Cabang / Booth Tujuan')->options($destStores)->searchable()->required(),
                            Select::make('source_batch_id')->label('Batch Asal')->options($batchOpts)->searchable()->required(),
                            Select::make('source_bucket')->label('Ambil dari')->options(['usable' => 'Kemasan Segel / Utuh', 'opened' => 'Stok Terbuka'])->default('usable')->required(),
                            TextInput::make('quantity_pieces')->label('Jumlah Dipindah (biji)')->numeric()->integer()->minValue(1)->required(),
                            Toggle::make('instant_receive')->label('Langsung Diterima di Booth Tujuan (1 Klik)')->default(true)->columnSpanFull(),
                            TextInput::make('note')->label('Catatan Transfer')->default('Transfer stok antar booth')->columnSpanFull(),
                        ]),
                    ];
                })
                ->action(function (array $data): void {
                    $curStore = collect($this->stores)->firstWhere('id', $this->store);
                    $orgId = (string) ($curStore['organization_id'] ?? '');
                    $batch = collect($this->batches)->firstWhere('id', $data['source_batch_id'] ?? '');
                    if ($orgId === '' || ! $batch) {
                        Notification::make()->title('Organisasi atau batch asal tidak ditemukan')->danger()->send();

                        return;
                    }
                    try {
                        app(Backend::class)->request('POST', "organizations/{$orgId}/inventory/transfers", [
                            'operation_id' => (string) Str::uuid(),
                            'from_store_id' => $this->store,
                            'to_store_id' => (string) $data['to_store_id'],
                            'source_batch_id' => (string) $data['source_batch_id'],
                            'expected_revision' => (int) ($batch['stock_revision'] ?? 0),
                            'source_bucket' => (string) ($data['source_bucket'] ?? 'usable'),
                            'quantity_pieces' => (int) $data['quantity_pieces'],
                            'instant_receive' => (bool) ($data['instant_receive'] ?? true),
                            'note' => trim((string) ($data['note'] ?? '')) ?: 'Transfer antar booth',
                        ]);
                        Notification::make()->title('Transfer stok antar booth berhasil dicatat')->success()->send();
                        $this->loadStore();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Gagal mencatat transfer stok')->body($e->getMessage())->danger()->send();
                    }
                })
                ->visible(fn (): bool => (bool) ($this->context['can_manage_stock'] ?? false) && count($this->stores) > 1 && count($this->batches) > 0),

            Action::make('record_utility')
                ->label('Catat Gas LPG / Minyak')
                ->icon(Heroicon::OutlinedBolt)
                ->color('gray')
                ->modalHeading('Catat Pengeluaran Gas LPG / Minyak Goreng Booth')
                ->modalDescription('Catat pembelian/penggantian tabung LPG, minyak goreng, atau utilitas harian booth agar langsung masuk Arus Kas & Jurnal Akuntansi.')
                ->modalSubmitActionLabel('Simpan Pengeluaran')
                ->schema([
                    Grid::make(['default' => 1, 'sm' => 2])->schema([
                        Select::make('kind')->label('Jenis Utilitas')->options(['lpg' => 'Gas LPG (Tabung)', 'cooking_oil' => 'Minyak Goreng', 'other' => 'Utilitas Booth Lainnya'])->default('lpg')->required(),
                        TextInput::make('quantity')->label('Jumlah')->numeric()->minValue(0.01)->default(1)->required(),
                        TextInput::make('unit')->label('Satuan')->default('tabung')->required(),
                        TextInput::make('amount')->label('Total Biaya (Rp)')->prefix('Rp')->numeric()->integer()->minValue(1)->required(),
                        Select::make('cash_account')->label('Sumber Kas')->options(['kas_kecil' => 'Kas Kecil', 'kas_besar' => 'Kas Besar', 'bank' => 'Bank'])->default('kas_kecil')->required(),
                        TextInput::make('note')->label('Catatan')->default('Ganti gas LPG / minyak harian')->maxLength(255),
                    ]),
                ])
                ->action(function (array $data): void {
                    try {
                        app(Backend::class)->request('POST', "stores/{$this->store}/utilities", [
                            'operation_id' => (string) Str::uuid(),
                            'kind' => (string) $data['kind'],
                            'quantity' => (float) $data['quantity'],
                            'unit' => (string) $data['unit'],
                            'amount' => (int) $data['amount'],
                            'cash_account' => (string) ($data['cash_account'] ?? 'kas_kecil'),
                            'note' => trim((string) ($data['note'] ?? '')) ?: null,
                        ]);
                        Notification::make()->title('Pengeluaran utilitas booth tercatat di Kas & Jurnal')->success()->send();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Gagal mencatat utilitas booth')->body($e->getMessage())->danger()->send();
                    }
                })
                ->visible(fn (): bool => $canProcess),
        ];
    }

    /** @return array<string, string> */
    protected function repackProductOptions(?string $excludeProductId = null, ?string $matchCondition = null): array
    {
        if (! $this->store) {
            return [];
        }
        try {
            $rows = app(Backend::class)->request('GET', "stores/{$this->store}/inventory/repack-products")->json('data') ?? [];
            $opts = [];
            foreach ($rows as $row) {
                if (! is_array($row) || empty($row['id'])) {
                    continue;
                }
                if ($excludeProductId !== null && (string) $row['id'] === $excludeProductId) {
                    continue;
                }
                if ($matchCondition !== null && ($row['condition'] ?? null) !== $matchCondition) {
                    continue;
                }
                $opts[(string) $row['id']] = ($row['name'] ?? 'Produk').' (isi '.((int) ($row['pack_size'] ?? 1)).' biji/pack · '.($row['sku'] ?? '-').')';
            }

            return $opts;
        } catch (\Throwable) {
            return [];
        }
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
                        'product_id' => (string) ($b['product_id'] ?? ''),
                        'condition' => (string) ($b['condition'] ?? 'frozen'),
                        'expires_on' => (string) ($b['expires_on'] ?? '-'),
                        'product_name' => (string) ($b['product_name'] ?? $b['name'] ?? $b['product']['name'] ?? '-'),
                        'batch_code' => (string) ($b['batch_code'] ?? '-'),
                        'pack_size' => (int) ($b['pack_size'] ?? 1),
                        'stock_revision' => (int) ($b['stock_revision'] ?? 0),
                        'usable' => (int) ($b['usable_pieces'] ?? 0),
                        'opened' => (int) ($b['opened_pieces'] ?? 0),
                        'ready' => (int) ($b['ready_pieces'] ?? 0),
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('product_name')
                    ->label('Produk & Batch')
                    ->description(fn (array $record): string => 'Batch '.$record['batch_code'].' · isi '.$record['pack_size'].' biji/pack')
                    ->weight('bold')
                    ->searchable(),
                TextColumn::make('usable')->label('Segel / Utuh (biji)')->badge()->color('info'),
                TextColumn::make('opened')->label('Dibuka (biji)')->badge()->color('warning'),
                TextColumn::make('ready')->label('Siap Jual / Kukus (biji)')->badge()->color('success'),
            ])
            ->recordActions([
                Action::make('open_pack')
                    ->label('Buka Kemasan')
                    ->icon(Heroicon::OutlinedArchiveBox)
                    ->modalHeading(fn (array $record): string => 'Buka Kemasan · '.$record['product_name'])
                    ->schema([
                        TextInput::make('quantity_packs')->label('Jumlah Kemasan Dibuka (Pack)')->numeric()->integer()->minValue(1)->required(),
                        TextInput::make('reason')->label('Catatan / Alasan')->default('Persiapan jualan harian')->required(),
                    ])
                    ->action(function (array $record, array $data): void {
                        try {
                            app(Backend::class)->request('POST', "stores/{$this->store}/inventory/processes", [
                                'operation_id' => (string) Str::uuid(),
                                'batch_id' => $record['id'],
                                'expected_revision' => $record['stock_revision'],
                                'kind' => 'open',
                                'quantity_packs' => (int) $data['quantity_packs'],
                                'reason' => $data['reason'],
                            ]);
                            Notification::make()->title('Kemasan dibuka ke stok terbuka')->success()->send();
                            $this->loadStore();
                        } catch (\Throwable $e) {
                            Notification::make()->title('Gagal membuka kemasan')->body($e->getMessage())->danger()->send();
                        }
                    })
                    ->visible(fn (array $record): bool => $record['usable'] >= $record['pack_size']),
                Action::make('cook')
                    ->label('Masak / Kukus / Goreng')
                    ->color('success')
                    ->icon(Heroicon::OutlinedFire)
                    ->modalHeading(fn (array $record): string => 'Masak / Kukus / Goreng Siap Jual · '.$record['product_name'])
                    ->modalDescription('Pindahkan stok terbuka menjadi produk siap jual di etalase (kukus, goreng, atau bakar).')
                    ->modalSubmitActionLabel('Simpan Hasil Masak')
                    ->schema([
                        Grid::make(['default' => 1, 'sm' => 2])->schema([
                            TextInput::make('input_pieces')->label('Jumlah Biji Dikukus')->numeric()->integer()->minValue(1)->required(),
                            TextInput::make('output_pieces')->label('Hasil Layak Jual (biji)')->numeric()->integer()->minValue(0)->required(),
                            TextInput::make('reason')->label('Catatan Kukus')->default('Kukus siap saji booth')->columnSpanFull()->required(),
                        ]),
                    ])
                    ->action(function (array $record, array $data): void {
                        try {
                            app(Backend::class)->request('POST', "stores/{$this->store}/inventory/processes", [
                                'operation_id' => (string) Str::uuid(),
                                'batch_id' => $record['id'],
                                'expected_revision' => $record['stock_revision'],
                                'kind' => 'cook',
                                'input_pieces' => (int) $data['input_pieces'],
                                'output_pieces' => (int) $data['output_pieces'],
                                'reason' => $data['reason'],
                            ]);
                            Notification::make()->title('Hasil kukus masuk stok siap jual')->success()->send();
                            $this->loadStore();
                        } catch (\Throwable $e) {
                            Notification::make()->title('Gagal mencatat kukus')->body($e->getMessage())->danger()->send();
                        }
                    })
                    ->visible(fn (array $record): bool => $record['opened'] > 0),
                Action::make('return_cooked')
                    ->label('Kembalikan Sisa Kukus')
                    ->color('warning')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->modalHeading(fn (array $record): string => 'Tutup Hari — Kembalikan Sisa Kukus · '.$record['product_name'])
                    ->modalDescription('Catat sisa dimsum kukus akhir hari: yang layak simpan masuk kembali ke Stock Booth (chiller, prioritas jual besok), yang rusak/basi masuk susut.')
                    ->modalSubmitActionLabel('Simpan Pengembalian')
                    ->schema(fn (array $record): array => [
                        Grid::make(['default' => 1, 'sm' => 2])->schema([
                            Select::make('condition_status')
                                ->label('Kondisi Barang')
                                ->options([
                                    'chiller_ok' => 'Layak Simpan (Masuk Chiller / Prioritas Besok)',
                                    'damaged_waste' => 'Tidak Layak / Rusak / Basi (Susut)',
                                    'mixed' => 'Sebagian Layak Chiller & Sebagian Susut',
                                ])
                                ->default('chiller_ok')
                                ->columnSpanFull()
                                ->required(),
                            TextInput::make('return_pieces')
                                ->label('Kembalikan ke Stock Booth (biji, maks '.$record['ready'].')')
                                ->numeric()
                                ->integer()
                                ->minValue(0)
                                ->maxValue($record['ready'])
                                ->default($record['ready'])
                                ->required(),
                            TextInput::make('waste_pieces')
                                ->label('Catat Rusak / Susut (biji)')
                                ->numeric()
                                ->integer()
                                ->minValue(0)
                                ->maxValue($record['ready'])
                                ->default(0)
                                ->required(),
                            TextInput::make('reason')
                                ->label('Catatan Kondisi & Tutup Hari')
                                ->default('Sisa kukus tutup hari booth')
                                ->columnSpanFull()
                                ->required(),
                        ]),
                    ])
                    ->action(function (array $record, array $data): void {
                        try {
                            app(Backend::class)->request('POST', "stores/{$this->store}/inventory/processes", [
                                'operation_id' => (string) Str::uuid(),
                                'batch_id' => $record['id'],
                                'expected_revision' => $record['stock_revision'],
                                'kind' => 'return_cooked',
                                'return_pieces' => (int) $data['return_pieces'],
                                'waste_pieces' => (int) $data['waste_pieces'],
                                'condition_status' => (string) $data['condition_status'],
                                'reason' => (string) $data['reason'],
                            ]);
                            Notification::make()->title('Sisa stok kukus berhasil dikembalikan & dicatat.')->success()->send();
                            $this->loadStore();
                        } catch (\Throwable $e) {
                            Notification::make()->title('Gagal mengembalikan sisa kukus')->body($e->getMessage())->danger()->send();
                        }
                    })
                    ->visible(fn (array $record): bool => $record['ready'] > 0),
                Action::make('repack')
                    ->label('Kemas Ulang')
                    ->color('info')
                    ->icon(Heroicon::OutlinedArrowsRightLeft)
                    ->modalHeading(fn (array $record): string => 'Kemas Ulang (Repack) · '.$record['product_name'])
                    ->modalDescription(fn (array $record): string => 'Pindahkan isi batch '.$record['batch_code'].' (ED '.$record['expires_on'].') ke ukuran kemasan lain. Tanggal kedaluwarsa & HPP otomatis terbawa; sisa biji yang tidak terpakai tetap tersimpan di stok terbuka.')
                    ->modalSubmitActionLabel('Simpan Kemas Ulang')
                    ->schema(fn (array $record): array => [
                        Grid::make(['default' => 1, 'sm' => 2])->schema([
                            Select::make('source_bucket')
                                ->label('Ambil dari Stok')
                                ->options([
                                    'usable' => 'Kemasan Segel (isi '.$record['pack_size'].' biji/pack)',
                                    'opened' => 'Stok Terbuka (satuan biji)',
                                ])
                                ->default($record['usable'] >= $record['pack_size'] ? 'usable' : 'opened')
                                ->live()
                                ->required(),
                            TextInput::make('source_amount')
                                ->label(fn ($get): string => $get('source_bucket') === 'opened' ? 'Jumlah Biji Dibongkar' : 'Jumlah Kemasan Dibongkar (Pack)')
                                ->numeric()
                                ->integer()
                                ->minValue(1)
                                ->default(1)
                                ->required(),
                            Select::make('target_product_id')
                                ->label('Kemasan Tujuan')
                                ->options($this->repackProductOptions($record['product_id'], $record['condition']))
                                ->searchable()
                                ->columnSpanFull()
                                ->required(),
                            TextInput::make('target_packs')
                                ->label('Jumlah Kemasan Hasil (Pack)')
                                ->numeric()
                                ->integer()
                                ->minValue(1)
                                ->default(1)
                                ->required(),
                            TextInput::make('waste_pieces')
                                ->label('Rusak / Susut Saat Bongkar (biji)')
                                ->numeric()
                                ->integer()
                                ->minValue(0)
                                ->default(0)
                                ->required(),
                            TextInput::make('packaging_cost')
                                ->label('Biaya Kemasan Baru (Rp, opsional misal box ultah)')
                                ->numeric()
                                ->integer()
                                ->minValue(0)
                                ->default(0),
                            TextInput::make('note')
                                ->label('Catatan Kemas Ulang')
                                ->default('Kemas ulang antar ukuran kemasan')
                                ->required(),
                        ]),
                    ])
                    ->action(function (array $record, array $data): void {
                        $bucket = (string) ($data['source_bucket'] ?? 'usable');
                        $payload = [
                            'operation_id' => (string) Str::uuid(),
                            'source_batch_id' => $record['id'],
                            'expected_revision' => $record['stock_revision'],
                            'source_bucket' => $bucket,
                            'target_product_id' => (string) $data['target_product_id'],
                            'target_packs' => (int) $data['target_packs'],
                            'waste_pieces' => (int) ($data['waste_pieces'] ?? 0),
                            'packaging_cost' => (int) ($data['packaging_cost'] ?? 0),
                            'note' => (string) $data['note'],
                        ];
                        if ($bucket === 'usable') {
                            $payload['source_packs'] = (int) $data['source_amount'];
                        } else {
                            $payload['source_pieces'] = (int) $data['source_amount'];
                        }
                        try {
                            $res = app(Backend::class)->request('POST', "stores/{$this->store}/inventory/repack", $payload)->json('data');
                            $hpp = isset($res['target_total_cost_idr']) && $res['target_total_cost_idr'] !== null
                                ? ' · HPP tujuan Rp'.number_format((int) $res['target_total_cost_idr'], 0, ',', '.')
                                : '';
                            $left = (int) ($res['leftover_opened_pieces'] ?? 0);
                            $leftMsg = $left > 0 ? " · Sisa {$left} biji masuk stok terbuka" : '';
                            Notification::make()
                                ->title('Kemas ulang berhasil ('.($res['target_batch_code'] ?? '-').')')
                                ->body('Hasil '.($res['out_pieces'] ?? 0).' biji (ED '.($res['expires_on'] ?? '-').')'.$hpp.$leftMsg)
                                ->success()
                                ->send();
                            $this->loadStore();
                        } catch (\Throwable $e) {
                            Notification::make()->title('Gagal mencatat kemas ulang')->body($e->getMessage())->danger()->send();
                        }
                    })
                    ->visible(fn (array $record): bool => (bool) ($this->context['can_manage_stock'] ?? false) && ($record['usable'] >= $record['pack_size'] || $record['opened'] > 0)),
                Action::make('release_non_sale')
                    ->label('Sample / Staf / Prive')
                    ->color('gray')
                    ->icon(Heroicon::OutlinedGift)
                    ->modalHeading(fn (array $record): string => 'Keluar Stok Non-Penjualan · '.$record['product_name'])
                    ->modalDescription('Pisahkan tester/sample promo, makan karyawan, dan pengambilan owner (prive) dari barang rusak/basi. HPP otomatis dijurnal.')
                    ->modalSubmitActionLabel('Simpan Pengeluaran Stok')
                    ->schema([
                        Grid::make(['default' => 1, 'sm' => 2])->schema([
                            Select::make('kind')->label('Kategori')->options(['sample_promo' => 'Sample / Tester Promo', 'staff_meal' => 'Makan Staf / Karyawan', 'owner_draw' => 'Prive / Pengambilan Owner'])->default('sample_promo')->required(),
                            Select::make('bucket')->label('Ambil dari Stok')->options(['ready' => 'Siap Jual', 'opened' => 'Terbuka', 'usable' => 'Utuh / Segel'])->default('ready')->required(),
                            TextInput::make('quantity_pieces')->label('Jumlah (biji)')->numeric()->integer()->minValue(1)->default(1)->required(),
                            TextInput::make('recipient')->label('Penerima / Keterangan')->maxLength(160),
                            TextInput::make('note')->label('Catatan')->default('Pengeluaran non-penjualan')->columnSpanFull(),
                        ]),
                    ])
                    ->action(function (array $record, array $data): void {
                        try {
                            app(Backend::class)->request('POST', "stores/{$this->store}/inventory/releases", [
                                'operation_id' => (string) Str::uuid(),
                                'batch_id' => $record['id'],
                                'expected_revision' => $record['stock_revision'],
                                'kind' => (string) $data['kind'],
                                'bucket' => (string) $data['bucket'],
                                'quantity_pieces' => (int) $data['quantity_pieces'],
                                'recipient' => trim((string) ($data['recipient'] ?? '')) ?: null,
                                'note' => trim((string) ($data['note'] ?? '')) ?: null,
                            ]);
                            Notification::make()->title('Pengeluaran non-penjualan berhasil dicatat & HPP dijurnal')->success()->send();
                            $this->loadStore();
                        } catch (\Throwable $e) {
                            Notification::make()->title('Gagal mencatat pengeluaran non-penjualan')->body($e->getMessage())->danger()->send();
                        }
                    })
                    ->visible(fn (array $record): bool => (bool) ($this->context['can_manage_stock'] ?? false) && ($record['usable'] + $record['opened'] + $record['ready']) > 0),
                Action::make('count')
                    ->label('Ajukan Opname')
                    ->color('gray')
                    ->modalHeading(fn (array $record): string => 'Ajukan Opname Fisik · '.$record['product_name'])
                    ->modalDescription('Pengajuan opname/susut akan ditinjau oleh pengelola lain sebelum saldo berubah.')
                    ->modalSubmitActionLabel('Kirim Pengajuan')
                    ->schema([
                        Grid::make(['default' => 1, 'sm' => 2])->schema([
                            Select::make('purpose')->label('Tujuan')->options(['stock_count' => 'Opname Fisik', 'waste' => 'Catat Rusak / Basi'])->required(),
                            Select::make('bucket')->label('Bagian Stok')->options(['usable' => 'Utuh', 'opened' => 'Terbuka', 'ready' => 'Siap Jual'])->required(),
                            TextInput::make('counted_pieces')->label('Jumlah Hitungan Fisik (biji)')->numeric()->integer()->minValue(0)->required(),
                            TextInput::make('reason')->label('Alasan & Bukti')->required(),
                        ]),
                    ])
                    ->action(function (array $record, array $data): void {
                        try {
                            app(Backend::class)->request('POST', "stores/{$this->store}/inventory/counts", [
                                'operation_id' => (string) Str::uuid(),
                                'batch_id' => $record['id'],
                                'expected_revision' => $record['stock_revision'],
                                'purpose' => $data['purpose'],
                                'bucket' => $data['bucket'],
                                'counted_pieces' => (int) $data['counted_pieces'],
                                'reason' => $data['reason'],
                            ]);
                            Notification::make()->title('Pengajuan opname dikirim (menunggu reviewer lain)')->success()->send();
                            $this->loadStore();
                        } catch (\Throwable $e) {
                            Notification::make()->title('Gagal mengajukan opname')->body($e->getMessage())->danger()->send();
                        }
                    })
                    ->visible(fn (): bool => (bool) ($this->context['can_manage_stock'] ?? false)),
            ])
            ->emptyStateHeading('Tidak ada batch stok untuk diolah')
            ->emptyStateDescription('Terima stok dari pusat terlebih dahulu agar dapat dibuka dan dikukus.');
    }
}
