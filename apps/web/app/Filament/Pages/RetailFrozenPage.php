<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Infrastructure\Backend;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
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
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use UnitEnum;

class RetailFrozenPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'retail-frozen';

    protected static ?string $navigationLabel = 'Retail Frozen & CRM';

    protected static ?string $title = 'Retail Frozen Food (Titip Stok, Jual Lepas, Cash Tempo) & Pelanggan';

    protected static string | UnitEnum | null $navigationGroup = 'Dapur Pusat & ERP';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?int $navigationSort = 4;

    protected string $view = 'filament.pages.retail-frozen';

    public const SCHEMES = [
        'consignment' => 'Titip Stok (Konsinyasi)',
        'buyout' => 'Jual Lepas',
        'credit' => 'Cash Tempo',
    ];

    public const WALLETS = [
        'kas_besar' => 'Kas Besar Pusat',
        'kas_kecil' => 'Kas Kecil Pusat',
        'bank' => 'Rekening Bank',
    ];

    #[Url]
    public ?string $organization = null;

    #[Url]
    public string $tab = 'transactions';

    /** @var array<int, array<string, mixed>> */
    public array $organizations = [];

    /** @var array<string, mixed>|null */
    public ?array $ctx = null;

    public ?string $loadError = null;

    public function mount(): void
    {
        if (! in_array($this->tab, ['transactions', 'customers'], true)) {
            $this->tab = 'transactions';
        }
        $this->loadContext();
    }

    public function selectOrganization(string $orgId): void
    {
        $this->organization = $orgId;
        $this->resetPage();
        $this->loadContext();
    }

    public function selectTab(string $next): void
    {
        $this->tab = in_array($next, ['transactions', 'customers'], true) ? $next : 'transactions';
        $this->resetPage();
    }

    protected function loadContext(): void
    {
        $this->loadError = null;
        $this->ctx = null;
        $api = app(Backend::class);
        try {
            $this->organizations = $api->all('organizations');
        } catch (\Throwable) {
            $this->organizations = [];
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
            $res = $api->request('GET', "organizations/{$this->organization}/retail-frozen/context")->json();
            abort_unless(is_array($res) && ($res['organization_id'] ?? null) === $this->organization, 503);
            $this->ctx = $res;
        } catch (\Throwable) {
            $this->ctx = null;
            $this->loadError = 'Modul Retail Frozen & CRM memerlukan akses pengelola/sales/gudang pada organisasi ini.';
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create_customer')
                ->label('+ Tambah Pelanggan / Reseller')
                ->icon(Heroicon::OutlinedUserPlus)
                ->color('gray')
                ->visible(fn (): bool => $this->ctx !== null)
                ->modalHeading('Daftarkan Pelanggan / Toko Retail Frozen')
                ->modalDescription('Pelanggan retail/reseller dikelola langsung oleh admin atau sales pusat tanpa perlu akun login sendiri.')
                ->modalSubmitActionLabel('Simpan Pelanggan')
                ->schema([
                    Grid::make(['default' => 1, 'sm' => 2])->schema([
                        TextInput::make('name')->label('Nama Toko / Warung / Reseller')->placeholder('cth: Toko Frozen Bu Siti')->required()->maxLength(160),
                        TextInput::make('phone')->label('No. WhatsApp / Telepon')->placeholder('cth: 0812-3456-7890')->maxLength(60),
                        Select::make('default_scheme')->label('Skema Transaksi Utama')->options(self::SCHEMES)->default('consignment')->required(),
                        TextInput::make('credit_days')->label('Tempo Default (hari)')->numeric()->integer()->minValue(0)->maxValue(365)->default(7)->required(),
                        Textarea::make('address')->label('Alamat Pengiriman')->rows(2)->columnSpanFull()->maxLength(1000),
                        Textarea::make('notes')->label('Catatan Khusus (jadwal kunjungan, dll.)')->rows(2)->columnSpanFull()->maxLength(2000),
                    ]),
                ])
                ->action(function (array $data): void {
                    try {
                        app(Backend::class)->request('POST', "organizations/{$this->organization}/retail-frozen/customers", [
                            'operation_id' => (string) Str::uuid(),
                            'name' => $data['name'],
                            'phone' => $data['phone'] ?? '',
                            'address' => $data['address'] ?? null,
                            'default_scheme' => $data['default_scheme'],
                            'credit_days' => (int) ($data['credit_days'] ?? 7),
                            'notes' => $data['notes'] ?? null,
                        ]);
                        Notification::make()->title('Pelanggan retail frozen berhasil ditambahkan.')->success()->send();
                        $this->loadContext();
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage() ?: 'Gagal menyimpan pelanggan.')->danger()->send();
                    }
                }),
            Action::make('volume_tier')
                ->label('+ Harga Grosir (Volume)')
                ->icon(Heroicon::OutlinedTag)
                ->color('warning')
                ->visible(fn (): bool => $this->ctx !== null)
                ->modalHeading('Atur Harga Grosir Bertingkat (Volume Tier)')
                ->modalDescription('Contoh: beli ≥10 pack Rp20.000/pack, beli ≥50 pack Rp18.500/pack. Otomatis diterapkan bila harga/pack dikosongkan saat kirim.')
                ->schema(function (): array {
                    $prods = collect($this->ctx['batches'] ?? [])->pluck('name', 'product_id')->unique()->all();

                    return [
                        Grid::make(['default' => 1, 'sm' => 3])->schema([
                            Select::make('product_id')->label('Produk Frozen')->options($prods)->searchable()->required(),
                            TextInput::make('min_packs')->label('Minimal Beli (Pack)')->numeric()->integer()->minValue(1)->default(10)->required(),
                            TextInput::make('unit_price')->label('Harga / Pack (Rp)')->numeric()->integer()->minValue(0)->prefix('Rp')->required(),
                        ]),
                    ];
                })
                ->action(function (array $data): void {
                    try {
                        app(Backend::class)->request('POST', "organizations/{$this->organization}/retail-frozen/volume-tiers", [
                            'operation_id' => (string) Str::uuid(),
                            'product_id' => (string) $data['product_id'],
                            'min_packs' => (int) $data['min_packs'],
                            'unit_price' => (int) $data['unit_price'],
                        ]);
                        Notification::make()->title('Harga grosir bertingkat berhasil disimpan')->success()->send();
                        $this->loadContext();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Gagal menyimpan harga grosir')->body($e->getMessage())->danger()->send();
                    }
                }),
            Action::make('create_transaction')
                ->label('+ Kirim / Jual Retail Frozen')
                ->icon(Heroicon::OutlinedTruck)
                ->color('primary')
                ->visible(fn (): bool => $this->ctx !== null && count($this->ctx['customers'] ?? []) > 0 && count($this->ctx['batches'] ?? []) > 0)
                ->modalHeading('Catat Pengiriman / Penjualan Retail Frozen Food')
                ->modalDescription('Pilih skema Titip Stok, Jual Lepas, atau Cash Tempo. Stok utuh gudang langsung terpotong dengan jejak batch.')
                ->modalSubmitActionLabel('Simpan Transaksi')
                ->schema(function (): array {
                    $stores = collect($this->ctx['stores'] ?? [])->pluck('name', 'id')->all();
                    $customers = collect($this->ctx['customers'] ?? [])->where('active', true)->pluck('name', 'id')->all();
                    $batches = collect($this->ctx['batches'] ?? [])->mapWithKeys(fn ($b) => [
                        $b['id'] => ($b['name'] ?? '').' · Batch '.($b['batch_code'] ?? '').' (tersedia '.($b['usable_packs'] ?? 0).' pack · Rp'.number_format((int) ($b['suggested_price'] ?? 0), 0, ',', '.').')',
                    ])->all();

                    return [
                        Section::make('Tujuan & Skema Transaksi')
                            ->columns(['default' => 1, 'sm' => 2])
                            ->schema([
                                TextInput::make('number')->label('Nomor Surat Jalan / Nota')->default('RF-'.now('Asia/Jakarta')->format('Ymd-His'))->required()->maxLength(80),
                                Select::make('scheme')->label('Skema Transaksi')->options(self::SCHEMES)->default('consignment')->required(),
                                Select::make('store_id')->label('Gudang Asal Pengiriman')->options($stores)->searchable()->required(),
                                Select::make('customer_id')->label('Pelanggan / Toko Retail')->options($customers)->searchable()->required(),
                                TextInput::make('sent_on')->label('Tanggal Kirim')->type('date')->default(now('Asia/Jakarta')->toDateString())->required(),
                                TextInput::make('due_on')->label('Jatuh Tempo (untuk Cash Tempo / jadwal cek)')->type('date')->default(now('Asia/Jakarta')->addDays(7)->toDateString()),
                            ]),
                        Section::make('Daftar Barang Dikirim')
                            ->schema([
                                Repeater::make('lines')
                                    ->label('Produk & Batch')
                                    ->schema([
                                        Select::make('batch_id')->label('Batch Produk (Stok Utuh)')->options($batches)->searchable()->required(),
                                        TextInput::make('packs')->label('Jumlah (Pack)')->numeric()->integer()->minValue(1)->default(1)->required(),
                                        TextInput::make('unit_price')->label('Harga / Pack (Rp — kosong = ikut tier volume)')->prefix('Rp')->numeric()->integer()->minValue(0),
                                    ])
                                    ->columns(3)
                                    ->minItems(1)
                                    ->defaultItems(1)
                                    ->addActionLabel('+ Tambah Baris Produk'),
                            ]),
                        Section::make('Pembayaran Awal (Khusus Jual Lepas / DP Cash Tempo)')
                            ->columns(['default' => 1, 'sm' => 2])
                            ->schema([
                                TextInput::make('initial_paid_amount')->label('Nominal Diterima Sekarang (Rp, isi 0 untuk Titip Stok / Tempo)')->prefix('Rp')->numeric()->integer()->minValue(0)->default(0),
                                Select::make('payment_method')->label('Metode')->options(['cash' => 'Tunai', 'bank_transfer' => 'Transfer Bank'])->default('cash'),
                                Select::make('cash_account')->label('Masuk ke Dompet Kas / Bank')->options(self::WALLETS)->default('kas_besar'),
                                TextInput::make('payment_reference')->label('Referensi Bukti / Nota')->maxLength(160),
                                Textarea::make('note')->label('Catatan Pengiriman')->rows(2)->columnSpanFull()->maxLength(2000),
                            ]),
                    ];
                })
                ->action(function (array $data): void {
                    try {
                        $lines = array_values(array_map(function ($l): array {
                            $line = [
                                'batch_id' => (string) $l['batch_id'],
                                'packs' => (int) $l['packs'],
                            ];
                            if (isset($l['unit_price']) && $l['unit_price'] !== '' && $l['unit_price'] !== null) {
                                $line['unit_price'] = (int) $l['unit_price'];
                            }

                            return $line;
                        }, $data['lines'] ?? []));
                        app(Backend::class)->request('POST', "organizations/{$this->organization}/retail-frozen/transactions", [
                            'operation_id' => (string) Str::uuid(),
                            'store_id' => $data['store_id'],
                            'customer_id' => $data['customer_id'],
                            'number' => $data['number'],
                            'scheme' => $data['scheme'],
                            'sent_on' => $data['sent_on'],
                            'due_on' => $data['due_on'] ?: null,
                            'lines' => $lines,
                            'initial_paid_amount' => (int) ($data['initial_paid_amount'] ?? 0),
                            'payment_method' => $data['payment_method'] ?? 'cash',
                            'cash_account' => $data['cash_account'] ?? 'kas_besar',
                            'payment_reference' => $data['payment_reference'] ?: null,
                            'note' => $data['note'] ?: null,
                        ]);
                        Notification::make()->title('Transaksi retail frozen berhasil dicatat & stok gudang terpotong.')->success()->send();
                        $this->loadContext();
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage() ?: 'Gagal menyimpan transaksi retail frozen.')->danger()->send();
                    }
                }),
        ];
    }

    protected function transactionById(string $id): ?array
    {
        foreach ($this->ctx['transactions'] ?? [] as $t) {
            if (($t['id'] ?? null) === $id) {
                return $t;
            }
        }

        return null;
    }

    public function table(Table $table): Table
    {
        if ($this->tab === 'customers') {
            return $table
                ->records(function (): array {
                    $out = [];
                    foreach ($this->ctx['customers'] ?? [] as $c) {
                        $id = (string) ($c['id'] ?? '');
                        if ($id === '') {
                            continue;
                        }
                        $out[$id] = [
                            ArrayRecord::getKeyName() => $id,
                            'id' => $id,
                            'name' => (string) ($c['name'] ?? '-'),
                            'phone' => (string) (($c['phone'] ?? '') !== '' ? $c['phone'] : '—'),
                            'address' => (string) (($c['address'] ?? '') !== '' ? $c['address'] : '—'),
                            'phone_raw' => (string) ($c['phone'] ?? ''),
                            'address_raw' => (string) ($c['address'] ?? ''),
                            'default_scheme' => (string) ($c['default_scheme'] ?? 'consignment'),
                            'scheme_label' => self::SCHEMES[$c['default_scheme'] ?? 'consignment'] ?? '-',
                            'credit_days' => (int) ($c['credit_days'] ?? 7),
                            'notes' => (string) ($c['notes'] ?? ''),
                            'active' => (bool) ($c['active'] ?? true),
                            'status_label' => ($c['active'] ?? true) ? 'Aktif' : 'Nonaktif',
                            'version' => (int) ($c['version'] ?? 1),
                        ];
                    }

                    return $out;
                })
                ->columns([
                    TextColumn::make('name')->label('Nama Pelanggan / Toko')->description(fn (array $record): string => $record['phone'])->weight('bold')->searchable(),
                    TextColumn::make('scheme_label')->label('Skema Utama')->badge()->color('info'),
                    TextColumn::make('address')->label('Alamat')->wrap(),
                    TextColumn::make('status_label')->label('Status')->badge()->color(fn (array $record): string => $record['active'] ? 'success' : 'danger'),
                ])
                ->recordActions([
                    Action::make('edit_customer')
                        ->label('Ubah')
                        ->icon(Heroicon::OutlinedPencilSquare)
                        ->color('gray')
                        ->modalHeading(fn (array $record): string => 'Ubah Pelanggan · '.$record['name'])
                        ->modalSubmitActionLabel('Simpan Perubahan')
                        ->schema(fn (array $record): array => [
                            Grid::make(['default' => 1, 'sm' => 2])->schema([
                                TextInput::make('name')->label('Nama Toko / Reseller')->default($record['name'])->required()->maxLength(160),
                                TextInput::make('phone')->label('No. WA / Telepon')->default($record['phone_raw'])->maxLength(60),
                                Select::make('default_scheme')->label('Skema Utama')->options(self::SCHEMES)->default($record['default_scheme'])->required(),
                                TextInput::make('credit_days')->label('Tempo Default (hari)')->numeric()->integer()->minValue(0)->default($record['credit_days'])->required(),
                                Textarea::make('address')->label('Alamat')->default($record['address_raw'])->rows(2)->columnSpanFull(),
                                Textarea::make('notes')->label('Catatan')->default($record['notes'])->rows(2)->columnSpanFull(),
                                Toggle::make('active')->label('Pelanggan Aktif')->default($record['active'])->columnSpanFull(),
                            ]),
                        ])
                        ->action(function (array $record, array $data): void {
                            try {
                                app(Backend::class)->request('POST', "organizations/{$this->organization}/retail-frozen/customers", [
                                    'operation_id' => (string) Str::uuid(),
                                    'id' => $record['id'],
                                    'version' => $record['version'],
                                    'name' => $data['name'],
                                    'phone' => $data['phone'] ?? '',
                                    'address' => $data['address'] ?? null,
                                    'default_scheme' => $data['default_scheme'],
                                    'credit_days' => (int) ($data['credit_days'] ?? 7),
                                    'notes' => $data['notes'] ?? null,
                                    'active' => (bool) ($data['active'] ?? true),
                                ]);
                                Notification::make()->title('Data pelanggan diperbarui.')->success()->send();
                                $this->loadContext();
                            } catch (\Throwable $e) {
                                Notification::make()->title($e->getMessage() ?: 'Gagal mengubah pelanggan.')->danger()->send();
                            }
                        }),
                ])
                ->emptyStateHeading('Belum ada pelanggan retail frozen')
                ->emptyStateDescription('Klik "+ Tambah Pelanggan / Reseller" untuk mendaftarkan toko frozen food atau reseller.');
        }

        return $table
            ->records(function (): array {
                $out = [];
                foreach ($this->ctx['transactions'] ?? [] as $t) {
                    $id = (string) ($t['id'] ?? '');
                    if ($id === '') {
                        continue;
                    }
                    $remPacks = collect($t['lines'] ?? [])->sum('remaining_packs');
                    $soldPacks = collect($t['lines'] ?? [])->sum('sold_packs');
                    $sentPacks = collect($t['lines'] ?? [])->sum('sent_packs');
                    $out[$id] = [
                        ArrayRecord::getKeyName() => $id,
                        'id' => $id,
                        'number' => (string) ($t['number'] ?? $id),
                        'customer_name' => (string) ($t['customer_name'] ?? 'Pelanggan'),
                        'sent_on' => substr((string) ($t['sent_on'] ?? ''), 0, 10),
                        'due_on' => $t['due_on'] ? substr((string) $t['due_on'], 0, 10) : '—',
                        'scheme' => (string) ($t['scheme'] ?? 'consignment'),
                        'scheme_label' => self::SCHEMES[$t['scheme'] ?? 'consignment'] ?? '-',
                        'packs_summary' => "Kirim {$sentPacks} · Laku {$soldPacks} · Sisa {$remPacks} pack",
                        'remaining_packs' => (int) $remPacks,
                        'sent_label' => 'Rp '.number_format((int) ($t['total_sent_value'] ?? 0), 0, ',', '.'),
                        'sold_label' => 'Rp '.number_format((int) ($t['total_sold_value'] ?? 0), 0, ',', '.'),
                        'paid_label' => 'Rp '.number_format((int) ($t['total_paid_amount'] ?? 0), 0, ',', '.'),
                        'outstanding' => (int) ($t['outstanding_amount'] ?? 0),
                        'outstanding_label' => 'Rp '.number_format((int) ($t['outstanding_amount'] ?? 0), 0, ',', '.'),
                        'status' => (string) ($t['status'] ?? 'open'),
                        'version' => (int) ($t['version'] ?? 1),
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('number')
                    ->label('No. Nota & Pelanggan')
                    ->description(fn (array $record): string => $record['customer_name'].' · Kirim '.$record['sent_on'])
                    ->weight('bold')
                    ->searchable(),
                TextColumn::make('scheme_label')->label('Skema')->badge()->color(fn (array $record): string => match ($record['scheme']) {
                    'consignment' => 'warning',
                    'credit' => 'info',
                    default => 'success',
                }),
                TextColumn::make('packs_summary')->label('Posisi Barang')->wrap(),
                TextColumn::make('sold_label')
                    ->label('Terjual / Dibayar')
                    ->description(fn (array $record): string => 'Masuk: '.$record['paid_label']),
                TextColumn::make('outstanding_label')
                    ->label('Sisa Piutang')
                    ->weight('bold')
                    ->badge()
                    ->color(fn (array $record): string => $record['outstanding'] > 0 ? 'danger' : 'success'),
            ])
            ->recordActions([
                Action::make('reconcile')
                    ->label('Rekonsiliasi Sisa')
                    ->icon(Heroicon::OutlinedCalculator)
                    ->color('primary')
                    ->visible(fn (array $record): bool => $record['scheme'] === 'consignment' && $record['remaining_packs'] > 0)
                    ->modalHeading(fn (array $record): string => 'Rekonsiliasi Titip Stok · '.$record['customer_name'])
                    ->modalDescription('Masukkan jumlah pack yang masih tersisa di toko (dan retur fisik bila ada). Sistem otomatis menghitung barang terjual & nilai tagihan.')
                    ->modalSubmitActionLabel('Simpan Rekonsiliasi')
                    ->schema(function (array $record): array {
                        $tx = $this->transactionById($record['id']);
                        $lineFields = [];
                        foreach ($tx['lines'] ?? [] as $line) {
                            if ((int) ($line['remaining_packs'] ?? 0) <= 0) {
                                continue;
                            }
                            $bid = $line['batch_id'];
                            $onHand = (int) $line['remaining_packs'];
                            $lineFields[] = TextInput::make('rem_'.$bid)
                                ->label($line['name'].' ('.$line['batch_code'].') — Sisa di Toko (maks '.$onHand.' pack)')
                                ->numeric()
                                ->integer()
                                ->minValue(0)
                                ->maxValue($onHand)
                                ->default($onHand)
                                ->required();
                            $lineFields[] = TextInput::make('ret_'.$bid)
                                ->label('Retur Fisik Ditarik Kembali (pack)')
                                ->numeric()
                                ->integer()
                                ->minValue(0)
                                ->maxValue($onHand)
                                ->default(0)
                                ->required();
                        }

                        return [
                            Section::make('Hitung Sisa Stok di Toko')
                                ->columns(['default' => 1, 'sm' => 2])
                                ->schema([
                                    TextInput::make('reconciled_on')->label('Tanggal Rekonsiliasi')->type('date')->default(now('Asia/Jakarta')->toDateString())->columnSpanFull()->required(),
                                    ...$lineFields,
                                ]),
                            Section::make('Penarikan Uang Penjualan (Opsional — bisa dicicil nanti)')
                                ->columns(['default' => 1, 'sm' => 2])
                                ->schema([
                                    TextInput::make('collected_amount')->label('Uang Ditarik Sekarang (Rp)')->prefix('Rp')->numeric()->integer()->minValue(0)->default(0),
                                    Select::make('method')->label('Metode')->options(['cash' => 'Tunai', 'bank_transfer' => 'Transfer Bank'])->default('cash'),
                                    Select::make('cash_account')->label('Masuk ke Dompet Kas / Bank')->options(self::WALLETS)->default('kas_besar'),
                                    TextInput::make('reference')->label('Referensi Bukti / Kwitansi')->default('REC-'.$record['number'])->maxLength(160),
                                    Textarea::make('note')->label('Catatan Kunjungan')->rows(2)->columnSpanFull(),
                                ]),
                        ];
                    })
                    ->action(function (array $record, array $data): void {
                        $tx = $this->transactionById($record['id']);
                        if (! $tx) {
                            return;
                        }
                        $lines = [];
                        foreach ($tx['lines'] ?? [] as $line) {
                            if ((int) ($line['remaining_packs'] ?? 0) <= 0) {
                                continue;
                            }
                            $bid = $line['batch_id'];
                            $lines[] = [
                                'batch_id' => $bid,
                                'remaining_packs' => (int) ($data['rem_'.$bid] ?? 0),
                                'returned_packs' => (int) ($data['ret_'.$bid] ?? 0),
                            ];
                        }
                        try {
                            app(Backend::class)->request('POST', "organizations/{$this->organization}/retail-frozen/transactions/{$record['id']}/reconcile", [
                                'operation_id' => (string) Str::uuid(),
                                'version' => $record['version'],
                                'reconciled_on' => $data['reconciled_on'],
                                'lines' => $lines,
                                'collected_amount' => (int) ($data['collected_amount'] ?? 0),
                                'method' => $data['method'] ?? 'cash',
                                'cash_account' => $data['cash_account'] ?? 'kas_besar',
                                'reference' => $data['reference'] ?: null,
                                'note' => $data['note'] ?: null,
                            ]);
                            Notification::make()->title('Rekonsiliasi titip stok berhasil dicatat.')->success()->send();
                            $this->loadContext();
                        } catch (\Throwable $e) {
                            Notification::make()->title($e->getMessage() ?: 'Gagal menyimpan rekonsiliasi.')->danger()->send();
                        }
                    }),
                Action::make('pay')
                    ->label('Tarik / Bayar')
                    ->icon(Heroicon::OutlinedBanknotes)
                    ->color('success')
                    ->visible(fn (array $record): bool => $record['outstanding'] > 0)
                    ->modalHeading(fn (array $record): string => 'Catat Pembayaran Piutang · '.$record['customer_name'])
                    ->modalDescription(fn (array $record): string => 'Sisa piutang saat ini: '.$record['outstanding_label'])
                    ->modalSubmitActionLabel('Simpan Pembayaran')
                    ->schema(fn (array $record): array => [
                        Grid::make(['default' => 1, 'sm' => 2])->schema([
                            TextInput::make('amount')->label('Nominal Diterima (Rp)')->prefix('Rp')->numeric()->integer()->minValue(1)->maxValue($record['outstanding'])->default($record['outstanding'])->required(),
                            TextInput::make('paid_on')->label('Tanggal Bayar')->type('date')->default(now('Asia/Jakarta')->toDateString())->required(),
                            Select::make('method')->label('Metode')->options(['cash' => 'Tunai', 'bank_transfer' => 'Transfer Bank'])->default('cash')->required(),
                            Select::make('cash_account')->label('Masuk ke Dompet Kas / Bank')->options(self::WALLETS)->default('kas_besar')->required(),
                            TextInput::make('reference')->label('Referensi Bukti / Transfer')->columnSpanFull()->required()->maxLength(160),
                            Textarea::make('note')->label('Catatan')->rows(2)->columnSpanFull(),
                        ]),
                    ])
                    ->action(function (array $record, array $data): void {
                        try {
                            app(Backend::class)->request('POST', "organizations/{$this->organization}/retail-frozen/transactions/{$record['id']}/payments", [
                                'operation_id' => (string) Str::uuid(),
                                'version' => $record['version'],
                                'amount' => (int) $data['amount'],
                                'method' => $data['method'],
                                'cash_account' => $data['cash_account'],
                                'reference' => $data['reference'],
                                'paid_on' => $data['paid_on'],
                                'note' => $data['note'] ?: null,
                            ]);
                            Notification::make()->title('Pembayaran piutang berhasil dicatat.')->success()->send();
                            $this->loadContext();
                        } catch (\Throwable $e) {
                            Notification::make()->title($e->getMessage() ?: 'Gagal mencatat pembayaran.')->danger()->send();
                        }
                    }),
            ])
            ->emptyStateHeading('Belum ada transaksi retail frozen')
            ->emptyStateDescription('Daftarkan pelanggan retail/reseller terlebih dahulu, lalu klik "+ Kirim / Jual Retail Frozen".');
    }
}
