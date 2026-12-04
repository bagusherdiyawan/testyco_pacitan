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
use Filament\Schemas\Components\Section;
use Filament\Support\ArrayRecord;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use UnitEnum;

class VouchersPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'vouchers';

    protected static ?string $navigationLabel = 'Voucher & Promo';

    protected static ?string $title = 'Voucher & Promosi Retail';

    protected static string | UnitEnum | null $navigationGroup = 'Dapur Pusat & ERP';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedTicket;

    protected static ?int $navigationSort = 5;

    protected string $view = 'filament.pages.vouchers';

    #[Url]
    public ?string $organization = null;

    /** @var array<int, array<string, mixed>> */
    public array $organizations = [];

    /** @var array<int, array<string, mixed>> */
    public array $vouchers = [];

    /** @var array<int, array<string, mixed>> */
    public array $stores = [];

    /** @var array<int, array<string, mixed>> */
    public array $products = [];

    /** @var array<string, mixed>|null */
    public ?array $pendingMutation = null;

    public ?string $loadError = null;

    public function mount(): void
    {
        $this->loadVouchers();
    }

    public function selectOrganization(string $orgId): void
    {
        $this->organization = $orgId;
        $this->resetPage();
        $this->loadVouchers();
    }

    protected function loadVouchers(): void
    {
        $this->loadError = null;
        $api = app(Backend::class);
        try {
            $this->organizations = $api->all('organizations');
        } catch (\Throwable) {
            $this->organizations = [];
            $this->vouchers = [];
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

        $this->pendingMutation = session('filament_voucher_pending.'.$this->organization);

        try {
            $res = $api->request('GET', "organizations/{$this->organization}/vouchers", ['page' => 1])->json();
            abort_unless(($res['organization_id'] ?? null) === $this->organization && is_array($res['data'] ?? null), 503);
            foreach ($res['data'] as $row) {
                abort_unless(($row['organization_id'] ?? null) === $this->organization, 503);
            }
            $this->vouchers = $res['data'];
            $this->stores = $api->all("organizations/{$this->organization}/stores");
            $this->products = $api->all("organizations/{$this->organization}/products");
        } catch (\Throwable) {
            $this->vouchers = [];
            $this->loadError = 'Halaman voucher hanya dapat dikelola oleh owner/admin organisasi ini.';
        }
    }

    public function retryPending(): void
    {
        if (! $this->organization) {
            return;
        }
        $p = session('filament_voucher_pending.'.$this->organization);
        if (! is_array($p)) {
            return;
        }
        $this->dispatchVoucherMutation($p);
    }

    protected function dispatchVoucherMutation(array $p): void
    {
        $slot = 'filament_voucher_pending.'.$this->organization;
        session()->put($slot, $p);
        $this->pendingMutation = $p;

        try {
            $res = app(Backend::class)->request('POST', $p['path'], $p['body'])->json('data');
            if (! is_array($res) || ($res['organization_id'] ?? null) !== $this->organization || ! is_string($res['id'] ?? null)) {
                throw new \UnexpectedValueException('Respons voucher tidak valid.');
            }
            session()->forget($slot);
            $this->pendingMutation = null;
            Notification::make()->title($p['success_label'] ?? 'Voucher diperbarui.')->success()->send();
            $this->loadVouchers();
        } catch (ValidationException $e) {
            if (! ($p['uncertain'] ?? false)) {
                session()->forget($slot);
                $this->pendingMutation = null;
            }
            Notification::make()->title(collect($e->errors())->flatten()->first() ?: 'Data voucher tidak valid.')->danger()->send();
        } catch (HttpExceptionInterface $e) {
            if ($e->getStatusCode() < 500 && ! in_array($e->getStatusCode(), [408, 429], true) && ! ($p['uncertain'] ?? false)) {
                session()->forget($slot);
                $this->pendingMutation = null;
                Notification::make()->title($e->getMessage() ?: 'Permintaan voucher ditolak.')->danger()->send();

                return;
            }
            $p['uncertain'] = true;
            session()->put($slot, $p);
            $this->pendingMutation = $p;
            Notification::make()->title('Hasil belum pasti. Ulangi dengan UUID yang sama.')->warning()->send();
        } catch (ConnectionException|\Throwable) {
            $p['uncertain'] = true;
            session()->put($slot, $p);
            $this->pendingMutation = $p;
            Notification::make()->title('Koneksi terputus — gunakan tombol Ulangi Request di atas.')->warning()->send();
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create_voucher')
                ->label('+ Buat Voucher')
                ->icon(Heroicon::OutlinedPlusCircle)
                ->color('primary')
                ->visible(fn (): bool => $this->organization !== null && $this->loadError === null && $this->pendingMutation === null)
                ->modalHeading('Buat Voucher Retail Baru')
                ->modalDescription('Voucher didanai langsung oleh organisasi ini dan berlaku pada toko yang dipilih.')
                ->modalSubmitActionLabel('Simpan Voucher')
                ->schema(fn (): array => [
                    Section::make('Kode & Nilai Potongan')
                        ->columns(['default' => 1, 'sm' => 2])
                        ->schema([
                            TextInput::make('code')
                                ->label('Kode Voucher')
                                ->placeholder('PROMO10')
                                ->helperText('Huruf besar, angka, _ atau -')
                                ->required()
                                ->maxLength(60),
                            Select::make('kind')
                                ->label('Jenis Potongan')
                                ->options(['fixed' => 'Nominal Tetap (Rp)', 'percent' => 'Persentase (%)'])
                                ->default('fixed')
                                ->required(),
                            TextInput::make('value')
                                ->label('Nilai Potongan (Rp / %)')
                                ->numeric()
                                ->minValue(1)
                                ->required(),
                            TextInput::make('maximum_discount')
                                ->label('Maksimal Diskon (Rp)')
                                ->prefix('Rp')
                                ->numeric()
                                ->minValue(1)
                                ->required(),
                            TextInput::make('minimum_subtotal')
                                ->label('Minimal Belanja (Rp)')
                                ->prefix('Rp')
                                ->numeric()
                                ->minValue(0)
                                ->default(0)
                                ->required(),
                            TextInput::make('usage_limit')
                                ->label('Kuota Pemakaian Total')
                                ->numeric()
                                ->minValue(1)
                                ->default(100)
                                ->required(),
                        ]),
                    Section::make('Masa Berlaku & Cakupan Toko')
                        ->columns(['default' => 1, 'sm' => 2])
                        ->schema([
                            TextInput::make('starts_on')
                                ->label('Berlaku Mulai')
                                ->type('date')
                                ->default(now('Asia/Jakarta')->toDateString())
                                ->required(),
                            TextInput::make('ends_on')
                                ->label('Berakhir Pada')
                                ->type('date')
                                ->default(now('Asia/Jakarta')->addDays(30)->toDateString())
                                ->required(),
                            Select::make('store_ids')
                                ->label('Berlaku di Toko')
                                ->multiple()
                                ->options(collect($this->stores)->pluck('name', 'id')->all())
                                ->required(),
                            Select::make('product_ids')
                                ->label('Khusus Produk (kosong = semua)')
                                ->multiple()
                                ->options(collect($this->products)->pluck('name', 'id')->all()),
                            Select::make('restore_policy')
                                ->label('Kebijakan Kuota Saat Refund Penuh')
                                ->options([
                                    'never' => 'Tidak dikembalikan',
                                    'on_full_refund' => 'Kembalikan 1x saat refund penuh',
                                ])
                                ->default('never')
                                ->columnSpanFull()
                                ->required(),
                            Textarea::make('terms')
                                ->label('Syarat & Ketentuan Singkat')
                                ->required()
                                ->rows(2)
                                ->columnSpanFull()
                                ->maxLength(2000),
                        ]),
                ])
                ->action(function (array $data): void {
                    $code = strtoupper(trim((string) $data['code']));
                    $body = [
                        'operation_id' => (string) Str::uuid(),
                        'code' => $code,
                        'funding_organization_id' => $this->organization,
                        'kind' => (string) $data['kind'],
                        'value' => (int) $data['value'],
                        'maximum_discount' => (int) $data['maximum_discount'],
                        'minimum_subtotal' => (int) $data['minimum_subtotal'],
                        'usage_limit' => (int) $data['usage_limit'],
                        'starts_on' => (string) $data['starts_on'],
                        'ends_on' => (string) $data['ends_on'],
                        'store_ids' => array_values($data['store_ids'] ?? []),
                        'product_ids' => array_values($data['product_ids'] ?? []),
                        'restore_policy' => (string) $data['restore_policy'],
                        'terms' => (string) $data['terms'],
                    ];
                    $this->dispatchVoucherMutation([
                        'path' => "organizations/{$this->organization}/vouchers",
                        'body' => $body,
                        'label' => "Buat voucher {$code}",
                        'success_label' => "Voucher {$code} berhasil dibuat.",
                        'uncertain' => false,
                    ]);
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (): array {
                $out = [];
                foreach ($this->vouchers as $v) {
                    $id = (string) ($v['id'] ?? '');
                    if ($id === '') {
                        continue;
                    }
                    $kind = (string) ($v['kind'] ?? 'fixed');
                    $val = (int) ($v['value'] ?? 0);
                    $benefit = $kind === 'percent'
                        ? $val.'% (maks Rp '.number_format((int) ($v['maximum_discount'] ?? 0), 0, ',', '.').')'
                        : 'Rp '.number_format($val, 0, ',', '.');
                    $used = (int) ($v['used_count'] ?? 0);
                    $limit = (int) ($v['usage_limit'] ?? 0);
                    $out[$id] = [
                        ArrayRecord::getKeyName() => $id,
                        'id' => $id,
                        'code' => (string) ($v['code'] ?? '-'),
                        'benefit' => $benefit,
                        'min_subtotal' => 'Min Rp '.number_format((int) ($v['minimum_subtotal'] ?? 0), 0, ',', '.'),
                        'period' => substr((string) ($v['starts_on'] ?? ''), 0, 10).' s/d '.substr((string) ($v['ends_on'] ?? ''), 0, 10),
                        'quota' => "{$used} / {$limit}",
                        'active' => (bool) ($v['active'] ?? false),
                        'status_label' => ($v['active'] ?? false) ? 'Aktif' : 'Nonaktif',
                        'version' => (int) ($v['version'] ?? 1),
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('code')->label('Kode')->weight('bold')->searchable(),
                TextColumn::make('benefit')
                    ->label('Potongan')
                    ->description(fn (array $record): string => $record['min_subtotal']),
                TextColumn::make('period')->label('Periode (WIB)'),
                TextColumn::make('quota')->label('Terpakai')->badge()->color('gray'),
                TextColumn::make('status_label')
                    ->label('Status')
                    ->badge()
                    ->color(fn (array $record): string => $record['active'] ? 'success' : 'danger'),
            ])
            ->recordActions([
                Action::make('toggle')
                    ->label(fn (array $record): string => $record['active'] ? 'Nonaktifkan' : 'Aktifkan')
                    ->color(fn (array $record): string => $record['active'] ? 'danger' : 'success')
                    ->visible(fn (): bool => $this->pendingMutation === null)
                    ->modalHeading(fn (array $record): string => ($record['active'] ? 'Nonaktifkan ' : 'Aktifkan ').$record['code'])
                    ->schema([
                        Textarea::make('reason')
                            ->label('Alasan Perubahan Status')
                            ->required()
                            ->rows(2)
                            ->maxLength(2000),
                    ])
                    ->action(function (array $record, array $data): void {
                        $nextActive = ! $record['active'];
                        $this->dispatchVoucherMutation([
                            'path' => "organizations/{$this->organization}/vouchers/{$record['id']}/status",
                            'body' => [
                                'operation_id' => (string) Str::uuid(),
                                'version' => (int) $record['version'],
                                'active' => $nextActive,
                                'reason' => (string) $data['reason'],
                            ],
                            'label' => ($nextActive ? 'Aktifkan' : 'Nonaktifkan')." voucher {$record['code']}",
                            'success_label' => "Status voucher {$record['code']} diperbarui.",
                            'uncertain' => false,
                        ]);
                    }),
            ])
            ->emptyStateHeading('Belum ada voucher')
            ->emptyStateDescription('Klik "+ Buat Voucher" untuk meluncurkan promo retail.');
    }
}
