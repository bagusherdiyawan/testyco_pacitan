<?php

namespace App\Filament\Pages;

use App\Filament\Support\ErpFilamentForm;
use App\Modules\Identity\Infrastructure\Backend;
use App\Modules\Manufacturing\Application\ErpSummaryPresenter;
use App\Modules\Manufacturing\Presentation\ErpController;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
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

class ErpProductionBoard extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'erp';

    protected static ?string $navigationLabel = 'Belanja & Masak';

    protected static ?string $title = 'Belanja Bahan & Masak Produksi';

    protected static string | UnitEnum | null $navigationGroup = 'Dapur Pusat & ERP';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.erp-production-board';

    #[Url]
    public ?string $organization = null;

    #[Url]
    public string $section = 'materials';

    #[Url]
    public ?string $store_id = null;

    #[Url]
    public ?string $lot_id = null;

    /** @var array<int, array<string, mixed>> */
    public array $organizations = [];

    /** @var array<string, mixed>|null */
    public ?array $erpContext = null;

    public ?string $loadError = null;

    public function mount(): void
    {
        if (! array_key_exists($this->section, ErpController::SECTIONS)) {
            $this->section = 'materials';
        }
        $this->loadContext();
    }

    public function selectOrganization(string $orgId): void
    {
        $this->organization = $orgId;
        $this->store_id = null;
        $this->resetPage();
        $this->loadContext();
    }

    public function selectSection(string $section): void
    {
        if (array_key_exists($section, ErpController::SECTIONS)) {
            $this->section = $section;
            $this->resetPage();
            $this->loadContext();
        }
    }

    public function selectStore(?string $storeId): void
    {
        $this->store_id = $storeId ?: null;
        $this->resetPage();
        $this->loadContext();
    }

    public function retryPending(): void
    {
        if (! $this->organization) {
            return;
        }
        if (ErpFilamentForm::retryPending($this->organization)) {
            $this->loadContext();
        }
    }

    public function getPendingState(): ?array
    {
        if (! $this->organization) {
            return null;
        }
        $p = session('erp_pending.'.$this->organization);

        return is_array($p) ? $p : null;
    }

    protected function loadContext(): void
    {
        $this->loadError = null;
        $api = app(Backend::class);
        try {
            $this->organizations = $api->all('organizations');
        } catch (\Throwable) {
            $this->organizations = [];
            $this->erpContext = null;
            $this->loadError = 'Gagal memuat daftar organisasi dari API.';

            return;
        }

        $orgIds = array_column($this->organizations, 'id');
        if (! $this->organization || ! in_array($this->organization, $orgIds, true)) {
            $center = collect($this->organizations)->first(fn ($o) => ($o['type'] ?? null) === 'center' && ($o['active'] ?? false));
            $this->organization = (string) ($center['id'] ?? $this->organizations[0]['id'] ?? '');
        }

        if ($this->organization === '') {
            $this->erpContext = null;

            return;
        }

        try {
            $query = array_filter([
                'section' => $this->section,
                'store_id' => $this->store_id,
                'lot_id' => $this->lot_id,
            ]);
            $c = $api->request('GET', 'organizations/'.$this->organization.'/erp/context', $query)->json();
            abort_unless(
                is_array($c)
                && ($c['organization_id'] ?? null) === $this->organization
                && ($c['section'] ?? null) === $this->section
                && (($c['can_manage'] ?? false) === true || ($c['can_operate'] ?? false) === true)
                && is_array($c['data'] ?? null),
                503,
                'Lingkup ERP tidak cocok.',
            );
            foreach ($c['data'] as $row) {
                abort_unless(
                    ($row['organization_id'] ?? null) === $this->organization
                    && is_string($row['id'] ?? null)
                    && is_string($row['summary'] ?? null),
                    503,
                    'Data baris ERP tidak valid.',
                );
            }
            $this->erpContext = $c;
        } catch (\Throwable) {
            $this->erpContext = null;
            $this->loadError = 'Akses ERP pada bagian ini membutuhkan peran Pusat / Operator Gudang atau bagian ini belum tersedia.';
        }
    }

    /** @return array<string, string> */
    protected function fetchErpOptions(string $section, callable $labelFn): array
    {
        if (! $this->organization) {
            return [];
        }
        try {
            $rows = app(Backend::class)->request('GET', 'organizations/'.$this->organization.'/erp/context', ['section' => $section])->json('data') ?? [];
            $opts = [];
            foreach ($rows as $row) {
                if (! is_array($row) || empty($row['id'])) {
                    continue;
                }
                if (array_key_exists('active', $row) && ! $row['active']) {
                    continue;
                }
                $opts[(string) $row['id']] = (string) $labelFn($row);
            }

            return $opts;
        } catch (\Throwable) {
            return [];
        }
    }

    protected function getHeaderActions(): array
    {
        $actions = [];
        $canManage = (bool) ($this->erpContext['can_manage'] ?? false);
        $canOperate = (bool) ($this->erpContext['can_operate'] ?? false);
        $storeOptions = is_array($this->erpContext['filter_stores'] ?? null) ? $this->erpContext['filter_stores'] : [];
        $defaultStore = $this->store_id ?: (string) (array_key_first($storeOptions) ?? '');

        if ($canManage && $this->organization) {
            $actions[] = Action::make('quick_purchase')
                ->label('+ Belanja Cepat (1 Klik)')
                ->icon(Heroicon::OutlinedShoppingBag)
                ->color('success')
                ->modalHeading('Belanja Bahan & Bumbu Cepat (Multi-Bahan · 1 Klik)')
                ->modalDescription('Input banyak bahan sekaligus dalam 1 struk (mis. ayam, tuna, bawang putih, bawang merah, kecap asin, tahu, kemasan). Ongkir dibagi proporsional ke seluruh bahan.')
                ->modalSubmitActionLabel('Simpan Belanja')
                ->disabled(fn (): bool => $this->getPendingState() !== null)
                ->schema(function () use ($storeOptions, $defaultStore): array {
                    $materials = $this->fetchErpOptions('materials', function (array $r): string {
                        $label = ($r['name'] ?? $r['summary'] ?? 'Bahan').' ('.($r['unit'] ?? '').')';
                        if (! empty($r['purchase_unit'])) {
                            $label .= ' · Beli: '.$r['purchase_unit'];
                        }

                        return $label;
                    });

                    return [
                        Grid::make(['default' => 1, 'sm' => 2])->schema([
                            Select::make('store_id')
                                ->label('Gudang Tujuan')
                                ->options($storeOptions)
                                ->default($defaultStore)
                                ->required(),
                            Select::make('supplier_id')
                                ->label('Pemasok (Opsional — kosongkan jika beli pasar)')
                                ->options($this->fetchErpOptions('suppliers', fn (array $r): string => (string) ($r['name'] ?? $r['summary'] ?? 'Pemasok')))
                                ->searchable(),
                            Repeater::make('items')
                                ->label('Daftar Bahan, Bumbu & Kemasan yang Dibeli')
                                ->schema([
                                    Select::make('material_id')
                                        ->label('Bahan / Bumbu / Kemasan')
                                        ->options($materials)
                                        ->searchable()
                                        ->required(),
                                    TextInput::make('quantity')
                                        ->label('Jumlah')
                                        ->placeholder('Mis. 5 atau 2 botol')
                                        ->required(),
                                    Toggle::make('use_purchase_unit')
                                        ->label('Satuan Beli')
                                        ->default(false),
                                    TextInput::make('amount')
                                        ->label('Total Harga (Rp)')
                                        ->numeric()
                                        ->integer()
                                        ->minValue(0)
                                        ->prefix('Rp')
                                        ->required(),
                                    DatePicker::make('expires_on')
                                        ->label('Kedaluwarsa (opsional)')
                                        ->native(false)
                                        ->displayFormat('d/m/Y')
                                        ->format('Y-m-d'),
                                ])
                                ->columns(5)
                                ->minItems(1)
                                ->defaultItems(1)
                                ->addActionLabel('+ Tambah Bahan / Bumbu Lain')
                                ->columnSpanFull(),
                            TextInput::make('additional_cost')
                                ->label('Ongkir / Biaya Tambahan Total (Rp)')
                                ->numeric()
                                ->integer()
                                ->minValue(0)
                                ->default(0),
                            Select::make('cash_account')
                                ->label('Sumber Dana / Kas')
                                ->options([
                                    'kas_besar' => 'Kas Besar',
                                    'kas_kecil' => 'Kas Kecil (Belanja Harian)',
                                    'bank' => 'Rekening Bank / Transfer',
                                ])
                                ->default('kas_kecil')
                                ->required(),
                            Toggle::make('paid_now')
                                ->label('Langsung Bayar Lunas Sekarang')
                                ->default(true)
                                ->columnSpanFull(),
                            TextInput::make('note')
                                ->label('Catatan Belanja')
                                ->default('Belanja harian bahan & bumbu dapur pusat')
                                ->columnSpanFull(),
                        ]),
                    ];
                })
                ->action(function (array $data): void {
                    $quantities = [];
                    $purchaseQuantities = [];
                    $amounts = [];
                    $expires = [];
                    foreach ($data['items'] ?? [] as $item) {
                        $matId = (string) ($item['material_id'] ?? '');
                        if ($matId === '') {
                            continue;
                        }
                        if (! empty($item['use_purchase_unit'])) {
                            $purchaseQuantities[$matId] = trim((string) ($item['quantity'] ?? ''));
                        } else {
                            $quantities[$matId] = trim((string) ($item['quantity'] ?? ''));
                        }
                        $amounts[$matId] = (int) ($item['amount'] ?? 0);
                        if (! empty($item['expires_on'])) {
                            $expires[$matId] = (string) $item['expires_on'];
                        }
                    }
                    if (! count($quantities) && ! count($purchaseQuantities)) {
                        Notification::make()->title('Tambahkan minimal 1 bahan yang dibeli')->warning()->send();

                        return;
                    }
                    $payload = [
                        'operation_id' => (string) Str::uuid(),
                        'store_id' => (string) $data['store_id'],
                        'supplier_id' => ! empty($data['supplier_id']) ? (string) $data['supplier_id'] : null,
                        'quantities' => $quantities,
                        'purchase_quantities' => $purchaseQuantities,
                        'amounts' => $amounts,
                        'expires_on' => $expires,
                        'additional_cost' => (int) ($data['additional_cost'] ?? 0),
                        'cash_account' => (string) ($data['cash_account'] ?? 'kas_kecil'),
                        'paid_now' => (bool) ($data['paid_now'] ?? true),
                        'note' => trim((string) ($data['note'] ?? '')) ?: 'Belanja cepat bahan & bumbu',
                    ];
                    try {
                        $res = app(Backend::class)->request('POST', 'organizations/'.$this->organization.'/erp/quick_purchase', $payload)->json('data');
                        Notification::make()
                            ->title(($res['quick_status'] ?? '') === 'awaiting_owner_approval' ? 'Menunggu Persetujuan Owner' : 'Belanja Bahan Selesai')
                            ->body((string) ($res['quick_message'] ?? 'Belanja cepat berhasil dicatat.'))
                            ->color(($res['quick_status'] ?? '') === 'awaiting_owner_approval' ? 'warning' : 'success')
                            ->send();
                        $this->loadContext();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Gagal mencatat belanja cepat')->body($e->getMessage())->danger()->send();
                    }
                });
        }

        if (($canManage || $canOperate) && $this->organization) {
            $actions[] = Action::make('quick_production')
                ->label('+ Masak Cepat (1 Klik)')
                ->icon(Heroicon::OutlinedFire)
                ->color('warning')
                ->modalHeading('Masak / Produksi Cepat (1 Klik · Auto-FEFO)')
                ->modalDescription('Pilih resep & jumlah masak. Bahan baku dipotong otomatis dari lot terdekat kedaluwarsa (FEFO) dan HPP langsung dihitung.')
                ->modalSubmitActionLabel('Catat Hasil Masak')
                ->disabled(fn (): bool => $this->getPendingState() !== null)
                ->schema(fn (): array => [
                    Grid::make(['default' => 1, 'sm' => 2])->schema([
                        Select::make('store_id')
                            ->label('Dapur / Gudang Produksi')
                            ->options($storeOptions)
                            ->default($defaultStore)
                            ->required(),
                        Select::make('recipe_id')
                            ->label('Pilih Resep Masakan')
                            ->options($this->fetchErpOptions('recipes', fn (array $r): string => (string) ($r['title'] ?? $r['summary'] ?? 'Resep')))
                            ->searchable()
                            ->required(),
                        TextInput::make('runs')
                            ->label('Jumlah Kali Masak (Batch Resep)')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->default(1)
                            ->required(),
                        TextInput::make('good_packs')
                            ->label('Hasil Jadi Utama (Pack — kosongkan = sesuai resep)')
                            ->numeric()
                            ->integer()
                            ->minValue(0),
                        TextInput::make('good_quantity')
                            ->label('Hasil Bahan Setengah Jadi (Opsional, mis. 2.5 L Chili Oil)')
                            ->placeholder('Khusus resep setengah jadi'),
                        Repeater::make('override_items')
                            ->label('Penyesuaian Pemakaian Bahan Aktual (Opsional — mis. bumbu/tepung aktual lebih/kurang)')
                            ->schema([
                                Select::make('material_id')
                                    ->label('Bahan Baku')
                                    ->options($this->fetchErpOptions('materials', fn (array $r): string => ($r['name'] ?? $r['summary'] ?? 'Bahan').' ('.($r['unit'] ?? '').')'))
                                    ->searchable()
                                    ->required(),
                                TextInput::make('quantity')
                                    ->label('Jumlah Aktual Terpakai')
                                    ->placeholder('Mis. 0.45')
                                    ->required(),
                            ])
                            ->columns(2)
                            ->defaultItems(0)
                            ->addActionLabel('+ Sesuaikan Bahan Aktual')
                            ->columnSpanFull(),
                        Repeater::make('extra_items')
                            ->label('Hasil Kemasan Tambahan / Multi-Output (Opsional — mis. isi 10, box ultah 16, dll.)')
                            ->schema([
                                Select::make('product_id')
                                    ->label('Produk / Ukuran Kemasan')
                                    ->options(function (): array {
                                        if (! $this->organization) {
                                            return [];
                                        }
                                        try {
                                            $rows = app(Backend::class)->all('organizations/'.$this->organization.'/products');
                                            $opts = [];
                                            foreach ($rows as $p) {
                                                if (! empty($p['id']) && ($p['active'] ?? true)) {
                                                    $opts[(string) $p['id']] = ($p['name'] ?? 'Produk').' (isi '.((int) ($p['pack_size'] ?? 1)).' biji/pack)';
                                                }
                                            }

                                            return $opts;
                                        } catch (\Throwable) {
                                            return [];
                                        }
                                    })
                                    ->searchable()
                                    ->required(),
                                TextInput::make('packs')
                                    ->label('Jumlah (Pack)')
                                    ->numeric()
                                    ->integer()
                                    ->minValue(1)
                                    ->required(),
                            ])
                            ->columns(2)
                            ->defaultItems(0)
                            ->addActionLabel('+ Tambah Ukuran Kemasan Lain')
                            ->columnSpanFull(),
                        DatePicker::make('expires_on')
                            ->label('Tanggal Kedaluwarsa Hasil')
                            ->native(false)
                            ->displayFormat('d/m/Y')
                            ->format('Y-m-d')
                            ->default(now('Asia/Jakarta')->addDays(30)->format('Y-m-d'))
                            ->required(),
                        TextInput::make('failed_pieces')
                            ->label('Gagal / Rusak Saat Masak (biji)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(0),
                        TextInput::make('labor_cost')
                            ->label('Biaya Tenaga Kerja (Rp)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(0),
                        TextInput::make('overhead_cost')
                            ->label('Biaya Gas / Listrik / Overhead (Rp)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(0),
                        Toggle::make('auto_release')
                            ->label('Langsung Lulus QC & Masuk Stok Siap Kirim')
                            ->default(true)
                            ->visible($canManage)
                            ->columnSpanFull(),
                        TextInput::make('note')
                            ->label('Catatan Masak')
                            ->default('Produksi harian dapur pusat')
                            ->columnSpanFull(),
                    ]),
                ])
                ->action(function (array $data) use ($canManage): void {
                    $payload = [
                        'operation_id' => (string) Str::uuid(),
                        'store_id' => (string) $data['store_id'],
                        'recipe_id' => (string) $data['recipe_id'],
                        'runs' => (int) ($data['runs'] ?? 1),
                        'expires_on' => (string) $data['expires_on'],
                        'failed_pieces' => (int) ($data['failed_pieces'] ?? 0),
                        'labor_cost' => (int) ($data['labor_cost'] ?? 0),
                        'overhead_cost' => (int) ($data['overhead_cost'] ?? 0),
                        'auto_release' => $canManage ? (bool) ($data['auto_release'] ?? true) : false,
                        'note' => trim((string) ($data['note'] ?? '')) ?: 'Produksi cepat harian',
                    ];
                    if ($data['good_packs'] !== null && $data['good_packs'] !== '') {
                        $payload['good_packs'] = (int) $data['good_packs'];
                    }
                    if (! empty($data['good_quantity'])) {
                        $payload['good_quantity'] = trim((string) $data['good_quantity']);
                    }
                    $overrides = [];
                    foreach ($data['override_items'] ?? [] as $ov) {
                        $mid = (string) ($ov['material_id'] ?? '');
                        $qty = trim((string) ($ov['quantity'] ?? ''));
                        if ($mid !== '' && $qty !== '') {
                            $overrides[$mid] = $qty;
                        }
                    }
                    if (count($overrides) > 0) {
                        $payload['ingredient_overrides'] = $overrides;
                    }
                    $extraOutputs = [];
                    foreach ($data['extra_items'] ?? [] as $item) {
                        $pid = (string) ($item['product_id'] ?? '');
                        $packs = (int) ($item['packs'] ?? 0);
                        if ($pid !== '' && $packs > 0) {
                            $extraOutputs[$pid] = ($extraOutputs[$pid] ?? 0) + $packs;
                        }
                    }
                    if (count($extraOutputs) > 0) {
                        $payload['extra_outputs'] = $extraOutputs;
                    }
                    try {
                        $res = app(Backend::class)->request('POST', 'organizations/'.$this->organization.'/erp/quick_production', $payload)->json('data');
                        Notification::make()
                            ->title(($res['quick_status'] ?? '') === 'released' ? 'Masak Selesai & Masuk Stok' : 'Masak Tercatat (Menunggu QC)')
                            ->body((string) ($res['quick_message'] ?? 'Produksi cepat berhasil dicatat.'))
                            ->color(($res['quick_status'] ?? '') === 'released' ? 'success' : 'warning')
                            ->send();
                        $this->loadContext();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Gagal mencatat produksi cepat')->body($e->getMessage())->danger()->send();
                    }
                });
        }

        $forms = is_array($this->erpContext['forms'] ?? null) ? $this->erpContext['forms'] : [];
        foreach ($forms as $idx => $form) {
            if (! in_array($form['operation'] ?? null, ErpController::ACTIONS, true)) {
                continue;
            }
            $actions[] = Action::make('erp_create_'.$idx)
                ->label('+ '.$form['label'])
                ->icon(Heroicon::OutlinedPlusCircle)
                ->color('gray')
                ->modalHeading($form['label'])
                ->modalSubmitActionLabel('Konfirmasi & Kirim')
                ->schema(fn (): array => ErpFilamentForm::schema($form))
                ->disabled(fn (): bool => $this->getPendingState() !== null)
                ->action(function (array $data) use ($form): void {
                    if ($this->organization && ErpFilamentForm::submit($this->organization, $form, $data)) {
                        $this->loadContext();
                    }
                });
        }

        return $actions;
    }

    protected function rowFormsById(string $rowId): array
    {
        foreach ($this->erpContext['data'] ?? [] as $row) {
            if (($row['id'] ?? null) === $rowId && is_array($row['forms'] ?? null)) {
                return $row['forms'];
            }
        }

        return [];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (): array {
                if (! is_array($this->erpContext['data'] ?? null)) {
                    return [];
                }
                $out = [];
                foreach ($this->erpContext['data'] as $row) {
                    $info = ErpSummaryPresenter::present($row, $this->section);
                    $id = (string) $row['id'];
                    $details = collect($info['pairs'])
                        ->map(fn ($p) => $p['label'].': '.$p['value'])
                        ->implode(' | ');
                    $out[$id] = [
                        ArrayRecord::getKeyName() => $id,
                        'id' => $id,
                        'title' => $info['title'],
                        'subtitle' => $info['subtitle'],
                        'details' => $details !== '' ? $details : '-',
                        'status_label' => $info['status']['label'],
                        'status_tone' => $info['status']['tone'],
                        'dual_control' => $info['dual_control'] ? 'Wajib Dual-Control' : 'Standar',
                        'needs_dual' => $info['dual_control'],
                        'forms_count' => count($row['forms'] ?? []),
                        'primary_action_label' => (string) ($row['forms'][0]['label'] ?? 'Tindakan'),
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('title')
                    ->label('Item / Identitas')
                    ->description(fn (array $record): ?string => $record['subtitle'] !== '' ? $record['subtitle'] : null)
                    ->weight('bold')
                    ->searchable(),
                TextColumn::make('details')
                    ->label('Rincian Stok, Jumlah & Nilai')
                    ->wrap()
                    ->searchable(),
                TextColumn::make('status_label')
                    ->label('Status')
                    ->badge()
                    ->color(fn (array $record): string => match ($record['status_tone']) {
                        'success' => 'success',
                        'warning' => 'warning',
                        'danger' => 'danger',
                        'info' => 'info',
                        default => 'gray',
                    }),
                TextColumn::make('dual_control')
                    ->label('Kontrol')
                    ->badge()
                    ->color(fn (array $record): string => $record['needs_dual'] ? 'warning' : 'gray'),
            ])
            ->recordActions([
                Action::make('row_modal_primary')
                    ->label(fn (array $record): string => $record['primary_action_label'])
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->modalHeading(fn (array $record): string => $record['primary_action_label'].' · '.$record['title'])
                    ->modalSubmitActionLabel('Konfirmasi & Kirim')
                    ->schema(function (array $record): array {
                        $forms = $this->rowFormsById($record['id']);
                        $form = $forms[0] ?? null;

                        return $form ? ErpFilamentForm::schema($form) : [];
                    })
                    ->disabled(fn (): bool => $this->getPendingState() !== null)
                    ->action(function (array $record, array $data): void {
                        $form = $this->rowFormsById($record['id'])[0] ?? null;
                        if ($form && $this->organization && ErpFilamentForm::submit($this->organization, $form, $data)) {
                            $this->loadContext();
                        }
                    })
                    ->visible(fn (array $record): bool => $record['forms_count'] > 0),
                Action::make('row_modal_more')
                    ->label('Aksi Lain')
                    ->color('gray')
                    ->icon(Heroicon::OutlinedEllipsisHorizontalCircle)
                    ->modalHeading(fn (array $record): string => 'Tindakan Lain · '.$record['title'])
                    ->modalSubmitActionLabel('Konfirmasi & Kirim')
                    ->schema(function (array $record): array {
                        $forms = array_slice($this->rowFormsById($record['id']), 1);
                        if (count($forms) === 1) {
                            return ErpFilamentForm::schema($forms[0]);
                        }
                        $opts = [];
                        foreach ($forms as $f) {
                            $opts[$f['key']] = $f['label'];
                        }

                        return [
                            Select::make('__selected_form_key')
                                ->label('Pilih Tindakan')
                                ->options($opts)
                                ->required()
                                ->live(),
                            ...collect($forms)->flatMap(function ($f) {
                                return collect(ErpFilamentForm::schema($f))
                                    ->map(fn ($c) => $c->visible(fn ($get): bool => $get('__selected_form_key') === $f['key']));
                            })->all(),
                        ];
                    })
                    ->disabled(fn (): bool => $this->getPendingState() !== null)
                    ->action(function (array $record, array $data): void {
                        $forms = array_slice($this->rowFormsById($record['id']), 1);
                        $form = count($forms) === 1
                            ? $forms[0]
                            : collect($forms)->firstWhere('key', $data['__selected_form_key'] ?? '');
                        if ($form && $this->organization && ErpFilamentForm::submit($this->organization, $form, $data)) {
                            $this->loadContext();
                        }
                    })
                    ->visible(fn (array $record): bool => $record['forms_count'] > 1),
                Action::make('trace_lot')
                    ->label('Telusur Lot')
                    ->color('gray')
                    ->url(fn (array $record): string => self::getUrl([
                        'organization' => $this->organization,
                        'section' => 'trace',
                        'lot_id' => $record['id'],
                    ]))
                    ->visible(fn (): bool => $this->section === 'lots' && ($this->erpContext['can_manage'] ?? false)),
            ])
            ->emptyStateHeading('Belum ada data pada langkah ini')
            ->emptyStateDescription('Gunakan tombol aksi di kanan atas untuk mencatat data baru langsung di Filament.');
    }
}
