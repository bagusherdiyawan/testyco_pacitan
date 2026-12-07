<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Infrastructure\Backend;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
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
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use UnitEnum;

class TeamAndStoresPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'team';

    protected static ?string $navigationLabel = 'Tim, Peran & Toko';

    protected static ?string $title = 'Pengelolaan Tim, Peran & Toko';

    protected static string | UnitEnum | null $navigationGroup = 'Organisasi & Pengaturan';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.team-and-stores';

    #[Url]
    public ?string $organization = null;

    #[Url]
    public string $tab = 'users';

    /** @var array<int, array<string, mixed>> */
    public array $organizations = [];

    /** @var array<string, mixed>|null */
    public ?array $orgInfo = null;

    /** @var array<int, array<string, mixed>> */
    public array $stores = [];

    /** @var array<int, array<string, mixed>> */
    public array $users = [];

    public ?string $loadError = null;

    public const ROLES = [
        'owner' => 'Owner (Pemilik)',
        'admin' => 'Admin Organisasi',
        'partner_lead' => 'Pimpinan Mitra',
        'warehouse' => 'Staf Gudang / Dapur',
        'store_manager' => 'Manajer Toko',
        'cashier' => 'Kasir',
    ];

    /** @return array<string, string> Roles the API accepts for this organization type. */
    public function assignableRoles(): array
    {
        $allowed = ($this->orgInfo['type'] ?? null) === 'center'
            ? ['admin', 'warehouse', 'store_manager', 'cashier']
            : ['partner_lead', 'store_manager', 'cashier'];

        return array_intersect_key(self::ROLES, array_flip($allowed));
    }

    public function mount(): void
    {
        $this->loadData();
    }

    public function selectOrganization(string $orgId): void
    {
        $this->organization = $orgId;
        $this->resetPage();
        $this->loadData();
    }

    public function switchTab(string $next): void
    {
        $this->tab = in_array($next, ['users', 'stores'], true) ? $next : 'users';
        $this->resetPage();
    }

    protected function loadData(): void
    {
        $this->loadError = null;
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
            $this->orgInfo = $api->request('GET', "organizations/{$this->organization}")->json('data');
            $this->stores = $api->all("organizations/{$this->organization}/stores");
            $this->users = $api->all("organizations/{$this->organization}/users");
        } catch (\Throwable) {
            $this->orgInfo = null;
            $this->stores = [];
            $this->users = [];
            $this->loadError = 'Pengelolaan tim & toko memerlukan hak akses pengelola organisasi.';
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('add_store')
                ->label('+ Tambah Toko / Booth')
                ->icon(Heroicon::OutlinedBuildingStorefront)
                ->color('gray')
                ->visible(fn (): bool => $this->organization !== null && $this->loadError === null)
                ->modalHeading('Tambah Toko / Booth Baru')
                ->modalDescription('Tambahkan lokasi toko atau booth baru di bawah organisasi ini.')
                ->modalSubmitActionLabel('Simpan Toko')
                ->schema([
                    Grid::make(['default' => 1, 'sm' => 2])->schema([
                        TextInput::make('name')->label('Nama Toko / Booth')->placeholder('cth: Booth Alun-Alun')->required()->maxLength(160),
                        TextInput::make('region')->label('Wilayah / Kota')->placeholder('cth: Pacitan')->required()->maxLength(120),
                        Textarea::make('address')->label('Alamat Lengkap')->rows(2)->columnSpanFull()->maxLength(500),
                    ]),
                ])
                ->action(function (array $data): void {
                    try {
                        app(Backend::class)->request('POST', "organizations/{$this->organization}/stores", [
                            'name' => $data['name'],
                            'region' => $data['region'],
                            'address' => $data['address'] ?? '',
                        ]);
                        Notification::make()->title('Toko berhasil ditambahkan.')->success()->send();
                        $this->loadData();
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage() ?: 'Gagal menambah toko.')->danger()->send();
                    }
                }),
            Action::make('add_user')
                ->label('+ Tambah Anggota Tim')
                ->icon(Heroicon::OutlinedUserPlus)
                ->color('primary')
                ->visible(fn (): bool => $this->organization !== null && $this->loadError === null)
                ->modalHeading('Tambah Akun Anggota Tim')
                ->modalDescription('Buat akun baru dan tugaskan peran serta akses toko yang sesuai.')
                ->modalSubmitActionLabel('Buat Akun')
                ->schema(fn (): array => [
                    Grid::make(['default' => 1, 'sm' => 2])->schema([
                        TextInput::make('name')->label('Nama Lengkap')->required()->maxLength(160),
                        TextInput::make('email')->label('Email Login')->email()->required()->maxLength(255),
                        TextInput::make('password')
                            ->label('Kata Sandi Awal')
                            ->helperText('Minimal 12 karakter, huruf besar/kecil & angka')
                            ->password()
                            ->revealable()
                            ->required()
                            ->minLength(12),
                        Select::make('role')
                            ->label('Peran')
                            ->options($this->assignableRoles())
                            ->required(),
                        Select::make('store_ids')
                            ->label('Penugasan Toko (wajib untuk manajer/kasir/gudang)')
                            ->multiple()
                            ->options(collect($this->stores)->pluck('name', 'id')->all())
                            ->columnSpanFull(),
                    ]),
                ])
                ->action(function (array $data): void {
                    try {
                        app(Backend::class)->request('POST', "organizations/{$this->organization}/users", [
                            'name' => $data['name'],
                            'email' => $data['email'],
                            'password' => $data['password'],
                            'role' => $data['role'],
                            'store_ids' => array_values($data['store_ids'] ?? []),
                        ]);
                        Notification::make()->title('Anggota tim ditambahkan.')->success()->send();
                        $this->loadData();
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage() ?: 'Gagal menambahkan pengguna.')->danger()->send();
                    }
                }),
        ];
    }

    public function table(Table $table): Table
    {
        if ($this->tab === 'stores') {
            return $table
                ->records(function (): array {
                    $out = [];
                    foreach ($this->stores as $s) {
                        $id = (string) ($s['id'] ?? '');
                        if ($id === '') {
                            continue;
                        }
                        $out[$id] = [
                            ArrayRecord::getKeyName() => $id,
                            'id' => $id,
                            'name' => (string) ($s['name'] ?? '-'),
                            'region' => (string) ($s['region'] ?? '-'),
                            'address' => (string) ($s['address'] ?? '—'),
                            'active' => (bool) ($s['active'] ?? false),
                            'status_label' => ($s['active'] ?? false) ? 'Aktif' : 'Nonaktif',
                        ];
                    }

                    return $out;
                })
                ->columns([
                    TextColumn::make('name')->label('Nama Toko / Booth')->weight('bold')->searchable(),
                    TextColumn::make('region')->label('Wilayah')->searchable(),
                    TextColumn::make('address')->label('Alamat')->wrap(),
                    TextColumn::make('status_label')
                        ->label('Status')
                        ->badge()
                        ->color(fn (array $record): string => $record['active'] ? 'success' : 'danger'),
                ])
                ->recordActions([
                    Action::make('toggle_store')
                        ->label(fn (array $record): string => $record['active'] ? 'Nonaktifkan' : 'Aktifkan')
                        ->color(fn (array $record): string => $record['active'] ? 'danger' : 'success')
                        ->requiresConfirmation()
                        ->action(function (array $record): void {
                            try {
                                app(Backend::class)->request('PATCH', "stores/{$record['id']}", ['active' => ! $record['active']]);
                                Notification::make()->title('Status toko diperbarui.')->success()->send();
                                $this->loadData();
                            } catch (\Throwable $e) {
                                Notification::make()->title($e->getMessage() ?: 'Gagal mengubah status toko.')->danger()->send();
                            }
                        }),
                ])
                ->emptyStateHeading('Belum ada toko di organisasi ini');
        }

        return $table
            ->records(function (): array {
                $storeNames = array_column($this->stores, 'name', 'id');
                $out = [];
                foreach ($this->users as $u) {
                    $id = (string) ($u['id'] ?? '');
                    if ($id === '') {
                        continue;
                    }
                    $assigned = collect($u['store_ids'] ?? [])
                        ->map(fn ($sid) => $storeNames[$sid] ?? $sid)
                        ->implode(', ');
                    $role = (string) ($u['role'] ?? '-');
                    $out[$id] = [
                        ArrayRecord::getKeyName() => $id,
                        'id' => $id,
                        'name' => (string) ($u['name'] ?? '-'),
                        'email' => (string) ($u['email'] ?? '-'),
                        'role' => $role,
                        'role_label' => self::ROLES[$role] ?? $role,
                        'store_ids' => $u['store_ids'] ?? [],
                        'stores_label' => $assigned !== '' ? $assigned : 'Lintas organisasi',
                        'active' => (bool) ($u['active'] ?? false),
                        'status_label' => ($u['active'] ?? false) ? 'Aktif' : 'Nonaktif',
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('name')
                    ->label('Nama')
                    ->description(fn (array $record): string => $record['email'])
                    ->weight('bold')
                    ->searchable(),
                TextColumn::make('role_label')->label('Peran')->badge()->color('info'),
                TextColumn::make('stores_label')->label('Penugasan Toko')->wrap(),
                TextColumn::make('status_label')
                    ->label('Status')
                    ->badge()
                    ->color(fn (array $record): string => $record['active'] ? 'success' : 'danger'),
            ])
            ->recordActions([
                Action::make('membership')
                    ->label('Ubah Peran')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->color('gray')
                    ->modalHeading(fn (array $record): string => 'Ubah Peran & Penugasan — '.$record['name'])
                    ->schema(fn (array $record): array => [
                        Select::make('role')
                            ->label('Peran Baru')
                            ->options($this->assignableRoles())
                            ->default($record['role'])
                            ->required(),
                        Select::make('store_ids')
                            ->label('Toko Ditugaskan')
                            ->multiple()
                            ->options(collect($this->stores)->pluck('name', 'id')->all())
                            ->default($record['store_ids']),
                    ])
                    ->action(function (array $record, array $data): void {
                        try {
                            app(Backend::class)->request('PATCH', "organizations/{$this->organization}/users/{$record['id']}/membership", [
                                'role' => $data['role'],
                                'store_ids' => array_values($data['store_ids'] ?? []),
                            ]);
                            Notification::make()->title('Penugasan diperbarui; pengguna perlu login kembali.')->success()->send();
                            $this->loadData();
                        } catch (\Throwable $e) {
                            Notification::make()->title($e->getMessage() ?: 'Gagal memperbarui peran.')->danger()->send();
                        }
                    }),
                Action::make('deactivate')
                    ->label('Nonaktifkan')
                    ->color('danger')
                    ->visible(fn (array $record): bool => $record['active'])
                    ->requiresConfirmation()
                    ->modalDescription('Semua sesi aktif akun ini akan langsung dicabut.')
                    ->action(function (array $record): void {
                        try {
                            app(Backend::class)->request('POST', "organizations/{$this->organization}/users/{$record['id']}/deactivate");
                            Notification::make()->title('Akun berhasil dinonaktifkan.')->success()->send();
                            $this->loadData();
                        } catch (\Throwable $e) {
                            Notification::make()->title($e->getMessage() ?: 'Gagal menonaktifkan akun.')->danger()->send();
                        }
                    }),
                Action::make('reactivate')
                    ->label('Aktifkan Kembali')
                    ->color('success')
                    ->visible(fn (array $record): bool => ! $record['active'])
                    ->modalHeading(fn (array $record): string => 'Reaktivasi Akun — '.$record['name'])
                    ->schema([
                        Textarea::make('reason')
                            ->label('Alasan Pengaktifan Kembali')
                            ->required()
                            ->rows(2)
                            ->maxLength(2000),
                    ])
                    ->action(function (array $record, array $data): void {
                        try {
                            $api = app(Backend::class);
                            $review = $api->request('GET', "organizations/{$this->organization}/users/{$record['id']}/reactivation")->json('data');
                            abort_unless(is_array($review) && ($review['can_reactivate'] ?? false) === true, 403, 'Akun tidak memenuhi syarat reaktivasi dari organisasi ini.');
                            $api->request('POST', "organizations/{$this->organization}/users/{$record['id']}/reactivate", [
                                'operation_id' => (string) Str::uuid(),
                                'version' => (int) data_get($review, 'user.access_version'),
                                'reason' => (string) $data['reason'],
                            ]);
                            Notification::make()->title('Akun berhasil diaktifkan kembali.')->success()->send();
                            $this->loadData();
                        } catch (\Throwable $e) {
                            Notification::make()->title($e->getMessage() ?: 'Gagal mengaktifkan kembali akun.')->danger()->send();
                        }
                    }),
            ])
            ->emptyStateHeading('Belum ada anggota tim');
    }
}
