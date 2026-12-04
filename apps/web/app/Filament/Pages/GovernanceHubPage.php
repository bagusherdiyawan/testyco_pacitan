<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Infrastructure\Backend;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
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

class GovernanceHubPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'governance';

    protected static ?string $navigationLabel = 'Kontrak, Aset & SOP';

    protected static ?string $title = 'Tata Kelola — Kontrak, Konsinyasi, Aset & Food Safety';

    protected static string | UnitEnum | null $navigationGroup = 'Organisasi & Pengaturan';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedScale;

    protected static ?int $navigationSort = 4;

    protected string $view = 'filament.pages.governance-hub';

    public const TABS = [
        'contracts' => 'Kontrak Kemitraan',
        'commercial' => 'Konsinyasi & Sponsor',
        'assets' => 'Aset & Freezer',
        'food_safety' => 'SOP & Food Safety',
        'recalls' => 'Recall Terkoordinasi',
    ];

    #[Url]
    public ?string $organization = null;

    #[Url]
    public string $tab = 'contracts';

    /** @var array<int, array<string, mixed>> */
    public array $organizations = [];

    /** @var array<int, array<string, mixed>> */
    public array $rows = [];

    /** @var array<string, mixed>|null */
    public ?array $foodPolicy = null;

    /** @var array<int, array<string, mixed>> */
    public array $foodProducts = [];

    /** @var array<int, array<string, mixed>> */
    public array $foodRecalls = [];

    public bool $canCreateContract = false;

    public ?string $loadError = null;

    public function mount(): void
    {
        if (! array_key_exists($this->tab, self::TABS)) {
            $this->tab = 'contracts';
        }
        $this->loadTab();
    }

    public function selectOrganization(string $orgId): void
    {
        $this->organization = $orgId;
        $this->resetPage();
        $this->loadTab();
    }

    public function selectTab(string $next): void
    {
        if (array_key_exists($next, self::TABS)) {
            $this->tab = $next;
            $this->resetPage();
            $this->loadTab();
        }
    }

    protected function loadTab(): void
    {
        $this->loadError = null;
        $this->rows = [];
        $this->foodPolicy = null;
        $this->canCreateContract = false;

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
            if ($this->tab === 'contracts') {
                $c = $api->request('GET', "organizations/{$this->organization}/contracts", ['page' => 1])->json();
                abort_unless(($c['organization_id'] ?? null) === $this->organization && is_array($c['data'] ?? null), 503);
                $this->rows = $c['data'];
                $this->canCreateContract = (bool) ($c['can_create'] ?? false);
            } elseif ($this->tab === 'commercial') {
                $c = $api->request('GET', "organizations/{$this->organization}/commercial-agreements", ['page' => 1])->json();
                abort_unless(($c['organization_id'] ?? null) === $this->organization && is_array($c['data'] ?? null), 503);
                $this->rows = $c['data'];
            } elseif ($this->tab === 'assets') {
                $c = $api->request('GET', "organizations/{$this->organization}/assets", ['page' => 1])->json();
                abort_unless(($c['organization_id'] ?? null) === $this->organization && is_array($c['data'] ?? null), 503);
                $this->rows = $c['data'];
            } elseif ($this->tab === 'food_safety') {
                $c = $api->request('GET', "organizations/{$this->organization}/food-safety", ['page' => 1])->json();
                abort_unless(($c['organization_id'] ?? null) === $this->organization, 503);
                $this->foodPolicy = is_array($c['policy'] ?? null) ? $c['policy'] : null;
                $this->foodProducts = is_array($c['products'] ?? null) ? $c['products'] : [];
                $this->rows = is_array(data_get($c, 'recalls.data')) ? $c['recalls']['data'] : [];
            } elseif ($this->tab === 'recalls') {
                $c = $api->request('GET', "organizations/{$this->organization}/recalls", ['page' => 1])->json();
                abort_unless(($c['organization_id'] ?? null) === $this->organization && is_array($c['data'] ?? null), 503);
                $this->rows = $c['data'];
                try {
                    $f = $api->request('GET', "organizations/{$this->organization}/food-safety")->json();
                    $this->foodRecalls = is_array(data_get($f, 'recalls.data')) ? $f['recalls']['data'] : [];
                } catch (\Throwable) {
                    $this->foodRecalls = [];
                }
            }
        } catch (\Throwable) {
            $this->rows = [];
            $this->loadError = 'Tab ini memerlukan hak akses pimpinan/admin pada organisasi yang dipilih.';
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create_contract')
                ->label('+ Buat Draft Kontrak')
                ->icon(Heroicon::OutlinedDocumentPlus)
                ->color('primary')
                ->visible(fn (): bool => $this->tab === 'contracts' && $this->canCreateContract && $this->loadError === null)
                ->modalHeading('Buat Draft Kontrak Kemitraan')
                ->modalDescription('Draft kontrak hanya terlihat oleh pusat hingga diterbitkan ke mitra.')
                ->modalSubmitActionLabel('Simpan Draft Kontrak')
                ->schema(fn (): array => [
                    Section::make('Para Pihak & Periode')
                        ->columns(['default' => 1, 'sm' => 2])
                        ->schema([
                            Select::make('partner_id')
                                ->label('Organisasi Mitra')
                                ->options(collect($this->organizations)->where('type', '!=', 'center')->pluck('name', 'id')->all())
                                ->searchable()
                                ->required(),
                            Select::make('mode')
                                ->label('Skema Kerjasama')
                                ->options(['buyout' => 'Putus (Buyout)', 'consignment' => 'Konsinyasi'])
                                ->default('buyout')
                                ->required(),
                            TextInput::make('title')->label('Judul Kontrak')->columnSpanFull()->required()->maxLength(160),
                            TextInput::make('starts_on')->label('Berlaku Mulai')->type('date')->default(now('Asia/Jakarta')->toDateString())->required(),
                            TextInput::make('ends_on')->label('Berakhir Pada')->type('date')->default(now('Asia/Jakarta')->addYear()->toDateString())->required(),
                        ]),
                    Section::make('Isi Ketentuan & Fasilitas')
                        ->columns(['default' => 1, 'sm' => 2])
                        ->schema([
                            Textarea::make('terms')->label('Ketentuan Utama')->required()->rows(3)->columnSpanFull(),
                            Textarea::make('brand_terms')->label('Ketentuan Merek')->required()->rows(2),
                            Textarea::make('data_scope')->label('Cakupan Data')->required()->rows(2),
                            Textarea::make('facilities')->label('Fasilitas & Peralatan')->required()->rows(2)->columnSpanFull(),
                        ]),
                ])
                ->action(function (array $data): void {
                    try {
                        app(Backend::class)->request('POST', "organizations/{$this->organization}/contracts", [
                            'operation_id' => (string) Str::uuid(),
                            ...$data,
                        ]);
                        Notification::make()->title('Draft kontrak berhasil dibuat.')->success()->send();
                        $this->loadTab();
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage() ?: 'Gagal membuat draft kontrak.')->danger()->send();
                    }
                }),
            Action::make('register_asset')
                ->label('+ Daftarkan Aset')
                ->icon(Heroicon::OutlinedCube)
                ->color('primary')
                ->visible(fn (): bool => $this->tab === 'assets' && $this->loadError === null)
                ->modalHeading('Daftarkan Aset Bisnis (Freezer / Perangkat POS)')
                ->modalDescription('Catat nomor inventaris, nomor seri, dan bukti kepemilikan aset.')
                ->modalSubmitActionLabel('Daftarkan Aset')
                ->schema([
                    Grid::make(['default' => 1, 'sm' => 2])->schema([
                        TextInput::make('number')->label('Nomor Inventaris Aset')->placeholder('cth: FRZ-001')->required()->maxLength(80),
                        Select::make('kind')
                            ->label('Kategori Aset')
                            ->options(['freezer' => 'Freezer / Chest Freezer', 'pos_device' => 'Perangkat POS / Printer', 'other' => 'Lainnya'])
                            ->default('freezer')
                            ->required(),
                        TextInput::make('brand')->label('Merek / Model')->placeholder('cth: RSA CF-210')->required()->maxLength(120),
                        TextInput::make('serial_number')->label('Nomor Seri (S/N)')->required()->maxLength(160),
                        TextInput::make('ownership_reference')->label('Referensi Bukti Kepemilikan / Faktur')->columnSpanFull()->required()->maxLength(2000),
                        Textarea::make('condition_note')->label('Kondisi Awal')->columnSpanFull()->required()->rows(2),
                    ]),
                ])
                ->action(function (array $data): void {
                    try {
                        app(Backend::class)->request('POST', "organizations/{$this->organization}/assets", [
                            'operation_id' => (string) Str::uuid(),
                            ...$data,
                        ]);
                        Notification::make()->title('Aset bisnis berhasil didaftarkan.')->success()->send();
                        $this->loadTab();
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage() ?: 'Gagal mendaftarkan aset.')->danger()->send();
                    }
                }),
            Action::make('update_food_policy')
                ->label('Atur Kebijakan SOP Food Safety')
                ->icon(Heroicon::OutlinedShieldCheck)
                ->color('primary')
                ->visible(fn (): bool => $this->tab === 'food_safety' && $this->loadError === null)
                ->modalHeading('Perbarui Kebijakan Food Safety & FEFO')
                ->schema(fn (): array => [
                    Checkbox::make('enabled')->label('Aktifkan kebijakan Food Safety')->default((bool) ($this->foodPolicy['enabled'] ?? false)),
                    Checkbox::make('block_expired')->label('Blokir penjualan batch kedaluwarsa di POS')->default((bool) ($this->foodPolicy['block_expired'] ?? false)),
                    Select::make('fefo')
                        ->label('Mode FEFO (First Expired First Out)')
                        ->options(['off' => 'Mati', 'suggest' => 'Saran FEFO', 'enforce' => 'Wajib FEFO'])
                        ->default((string) ($this->foodPolicy['fefo'] ?? 'off'))
                        ->required(),
                    TextInput::make('ready_life_minutes')
                        ->label('Masa Simpan Dimsum Siap Jual (menit, opsional)')
                        ->numeric()
                        ->minValue(1)
                        ->default($this->foodPolicy['ready_life_minutes'] ?? null),
                    TextInput::make('reference')->label('Referensi Dokumen SOP')->required()->maxLength(2000),
                ])
                ->action(function (array $data): void {
                    try {
                        app(Backend::class)->request('POST', "organizations/{$this->organization}/food-safety", [
                            'operation_id' => (string) Str::uuid(),
                            'version' => (int) ($this->foodPolicy['version'] ?? 0),
                            'enabled' => (bool) ($data['enabled'] ?? false),
                            'block_expired' => (bool) ($data['block_expired'] ?? false),
                            'fefo' => (string) $data['fefo'],
                            'ready_life_minutes' => $data['ready_life_minutes'] !== null && $data['ready_life_minutes'] !== '' ? (int) $data['ready_life_minutes'] : null,
                            'reference' => (string) $data['reference'],
                        ]);
                        Notification::make()->title('Kebijakan Food Safety diperbarui.')->success()->send();
                        $this->loadTab();
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage() ?: 'Gagal menyimpan SOP Food Safety.')->danger()->send();
                    }
                }),
            Action::make('create_batch_recall')
                ->label('+ Catat Recall Batch')
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->color('danger')
                ->visible(fn (): bool => $this->tab === 'food_safety' && $this->loadError === null)
                ->modalHeading('Catat Penarikan (Recall) Batch Produk')
                ->schema(fn (): array => [
                    Select::make('product_id')
                        ->label('Produk')
                        ->options(collect($this->foodProducts)->pluck('name', 'id')->all())
                        ->required(),
                    TextInput::make('batch_code')->label('Kode Batch')->required()->maxLength(80),
                    Textarea::make('reason')->label('Alasan Penarikan')->required()->rows(2),
                    TextInput::make('reference')->label('Referensi Laporan / Temuan')->required()->maxLength(2000),
                ])
                ->action(function (array $data): void {
                    try {
                        app(Backend::class)->request('POST', "organizations/{$this->organization}/food-safety/recalls", [
                            'operation_id' => (string) Str::uuid(),
                            ...$data,
                        ]);
                        Notification::make()->title('Recall batch berhasil dicatat.')->success()->send();
                        $this->loadTab();
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage() ?: 'Gagal mencatat recall batch.')->danger()->send();
                    }
                }),
            Action::make('start_recall_campaign')
                ->label('+ Mulai Kampanye Recall')
                ->icon(Heroicon::OutlinedMegaphone)
                ->color('danger')
                ->visible(fn (): bool => $this->tab === 'recalls' && count($this->foodRecalls) > 0 && $this->loadError === null)
                ->modalHeading('Mulai Kampanye Recall Terkoordinasi')
                ->schema(fn (): array => [
                    Select::make('recall_id')
                        ->label('Pilih Recall Batch Aktif')
                        ->options(collect($this->foodRecalls)->where('status', 'active')->mapWithKeys(fn ($r) => [$r['id'] => ($r['batch_code'] ?? $r['id']).' — '.($r['reason'] ?? '')])->all())
                        ->required(),
                    Textarea::make('instructions')->label('Instruksi Penanganan untuk Mitra / Toko')->required()->rows(3),
                ])
                ->action(function (array $data): void {
                    try {
                        app(Backend::class)->request('POST', "organizations/{$this->organization}/recalls", [
                            'operation_id' => (string) Str::uuid(),
                            'recall_id' => $data['recall_id'],
                            'instructions' => $data['instructions'],
                        ]);
                        Notification::make()->title('Kampanye recall terkoordinasi dimulai.')->success()->send();
                        $this->loadTab();
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage() ?: 'Gagal memulai kampanye recall.')->danger()->send();
                    }
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (): array {
                $out = [];
                foreach ($this->rows as $row) {
                    $id = (string) ($row['id'] ?? '');
                    if ($id === '') {
                        continue;
                    }
                    if ($this->tab === 'contracts') {
                        $out[$id] = [
                            ArrayRecord::getKeyName() => $id,
                            'id' => $id,
                            'title' => (string) ($row['title'] ?? '-'),
                            'sub' => strtoupper((string) ($row['mode'] ?? '')).' · '.substr((string) ($row['starts_on'] ?? ''), 0, 10).' s/d '.substr((string) ($row['ends_on'] ?? ''), 0, 10),
                            'detail' => (string) ($row['partner_name'] ?? $row['organization_name'] ?? 'Mitra'),
                            'status' => (string) ($row['status'] ?? '-'),
                            'version' => (int) ($row['version'] ?? 1),
                            'has_attachment' => ! empty($row['has_attachment']) || ! empty($row['attachment_sha256']),
                        ];
                    } elseif ($this->tab === 'commercial') {
                        $out[$id] = [
                            ArrayRecord::getKeyName() => $id,
                            'id' => $id,
                            'title' => ($row['kind'] ?? '') === 'sponsored_promo' ? 'Adendum Promo Sponsor' : 'Adendum Konsinyasi',
                            'sub' => substr((string) ($row['starts_on'] ?? ''), 0, 10).' s/d '.substr((string) ($row['ends_on'] ?? ''), 0, 10),
                            'detail' => (string) ($row['reference'] ?? '—'),
                            'status' => (string) ($row['status'] ?? '-'),
                            'version' => (int) ($row['version'] ?? 1),
                        ];
                    } elseif ($this->tab === 'assets') {
                        $out[$id] = [
                            ArrayRecord::getKeyName() => $id,
                            'id' => $id,
                            'title' => (string) ($row['number'] ?? $id).' · '.($row['brand'] ?? ''),
                            'sub' => strtoupper((string) ($row['kind'] ?? 'asset')).' · S/N '.($row['serial_number'] ?? '-'),
                            'detail' => (string) ($row['condition_note'] ?? '—'),
                            'status' => (string) ($row['status'] ?? 'available'),
                            'version' => (int) ($row['version'] ?? 1),
                        ];
                    } elseif ($this->tab === 'food_safety') {
                        $out[$id] = [
                            ArrayRecord::getKeyName() => $id,
                            'id' => $id,
                            'title' => 'Batch '.($row['batch_code'] ?? '-'),
                            'sub' => (string) ($row['reference'] ?? ''),
                            'detail' => (string) ($row['reason'] ?? '—'),
                            'status' => (string) ($row['status'] ?? 'active'),
                            'version' => (int) ($row['version'] ?? 1),
                        ];
                    } else {
                        $out[$id] = [
                            ArrayRecord::getKeyName() => $id,
                            'id' => $id,
                            'title' => 'Kampanye #'.substr($id, -6),
                            'sub' => (string) ($row['batch_code'] ?? ''),
                            'detail' => (string) ($row['instructions'] ?? '—'),
                            'status' => (string) ($row['status'] ?? 'active'),
                            'version' => (int) ($row['version'] ?? 1),
                        ];
                    }
                }

                return $out;
            })
            ->columns([
                TextColumn::make('title')
                    ->label('Dokumen / Item')
                    ->description(fn (array $record): string => $record['sub'])
                    ->weight('bold')
                    ->searchable(),
                TextColumn::make('detail')->label('Keterangan')->wrap()->searchable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (array $record): string => match ($record['status']) {
                        'accepted', 'active', 'available' => 'success',
                        'draft', 'published', 'pending' => 'warning',
                        'rejected', 'withdrawn', 'suspended', 'closed' => 'danger',
                        default => 'gray',
                    }),
            ])
            ->recordActions([
                Action::make('contract_pdf')
                    ->label('Unduh PDF')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->color('gray')
                    ->visible(fn (array $record): bool => $this->tab === 'contracts' && ($record['has_attachment'] ?? false))
                    ->url(fn (array $record): string => "/app/organizations/{$this->organization}/contracts/{$record['id']}/attachment"),
                Action::make('contract_publish')
                    ->label('Terbitkan')
                    ->color('primary')
                    ->visible(fn (array $record): bool => $this->tab === 'contracts' && $record['status'] === 'draft')
                    ->requiresConfirmation()
                    ->action(function (array $record): void {
                        try {
                            app(Backend::class)->request('POST', "organizations/{$this->organization}/contracts/{$record['id']}/publish", [
                                'operation_id' => (string) Str::uuid(),
                                'version' => $record['version'],
                            ]);
                            Notification::make()->title('Kontrak diterbitkan ke mitra.')->success()->send();
                            $this->loadTab();
                        } catch (\Throwable $e) {
                            Notification::make()->title($e->getMessage() ?: 'Gagal menerbitkan kontrak.')->danger()->send();
                        }
                    }),
                Action::make('contract_accept')
                    ->label('Setujui Kontrak')
                    ->color('success')
                    ->visible(fn (array $record): bool => $this->tab === 'contracts' && $record['status'] === 'published')
                    ->schema([
                        TextInput::make('consent_name')->label('Nama Penandatangan (Pimpinan Mitra)')->required()->maxLength(160),
                        Checkbox::make('consent')->label('Saya menyetujui isi kontrak ini secara sadar')->accepted()->required(),
                    ])
                    ->action(function (array $record, array $data): void {
                        try {
                            app(Backend::class)->request('POST', "organizations/{$this->organization}/contracts/{$record['id']}/accept", [
                                'operation_id' => (string) Str::uuid(),
                                'version' => $record['version'],
                                'consent' => true,
                                'consent_name' => (string) $data['consent_name'],
                            ]);
                            Notification::make()->title('Kontrak berhasil disetujui.')->success()->send();
                            $this->loadTab();
                        } catch (\Throwable $e) {
                            Notification::make()->title($e->getMessage() ?: 'Hanya pimpinan mitra yang dapat menyetujui kontrak.')->danger()->send();
                        }
                    }),
                Action::make('withdraw_recall')
                    ->label('Tarik Recall')
                    ->color('gray')
                    ->visible(fn (array $record): bool => $this->tab === 'food_safety' && $record['status'] === 'active')
                    ->schema([
                        Textarea::make('reason')->label('Alasan Penarikan Status Recall')->required()->rows(2),
                    ])
                    ->action(function (array $record, array $data): void {
                        try {
                            app(Backend::class)->request('POST', "organizations/{$this->organization}/food-safety/recalls/{$record['id']}/withdraw", [
                                'operation_id' => (string) Str::uuid(),
                                'version' => $record['version'],
                                'reason' => (string) $data['reason'],
                            ]);
                            Notification::make()->title('Status recall ditarik.')->success()->send();
                            $this->loadTab();
                        } catch (\Throwable $e) {
                            Notification::make()->title($e->getMessage() ?: 'Gagal menarik recall.')->danger()->send();
                        }
                    }),
            ])
            ->emptyStateHeading('Belum ada data pada tab ini');
    }
}
