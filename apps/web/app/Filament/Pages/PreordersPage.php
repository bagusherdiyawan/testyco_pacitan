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

class PreordersPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'preorders';

    protected static ?string $navigationLabel = 'Pre-Order (PO) & DP';

    protected static ?string $title = 'Pre-Order Acara, Box Ultah & Pembayaran DP';

    protected static string | UnitEnum | null $navigationGroup = 'Operasional Toko & Kasir';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedCalendarDateRange;

    protected static ?int $navigationSort = 4;

    protected string $view = 'filament.pages.preorders';

    #[Url]
    public ?string $organization = null;

    /** @var array<int, array<string, mixed>> */
    public array $organizations = [];

    /** @var array<int, array<string, mixed>> */
    public array $stores = [];

    /** @var array<int, array<string, mixed>> */
    public array $preorders = [];

    public ?string $loadError = null;

    public function mount(): void
    {
        $this->loadData();
    }

    public function selectOrganization(string $orgId): void
    {
        $this->organization = $orgId;
        $this->loadData();
    }

    protected function loadData(): void
    {
        $this->loadError = null;
        $api = app(Backend::class);
        try {
            $this->organizations = $api->all('organizations');
            $this->stores = $api->all('stores');
        } catch (\Throwable) {
            $this->organizations = [];
            $this->stores = [];
            $this->preorders = [];
            $this->loadError = 'Gagal memuat data organisasi.';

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
            $this->preorders = $api->request('GET', "organizations/{$this->organization}/preorders")->json('data') ?? [];
        } catch (\Throwable) {
            $this->preorders = [];
            $this->loadError = 'Gagal memuat daftar Pre-Order.';
        }
    }

    protected function getHeaderActions(): array
    {
        $storeOpts = [];
        foreach ($this->stores as $s) {
            if (($s['organization_id'] ?? null) === $this->organization && ($s['active'] ?? true)) {
                $storeOpts[(string) $s['id']] = (string) ($s['name'] ?? 'Toko');
            }
        }

        return [
            Action::make('create_preorder')
                ->label('+ Catat Pre-Order & DP')
                ->icon(Heroicon::OutlinedPlusCircle)
                ->modalHeading('Catat Pesanan Pre-Order (PO Acara / Box Ultah)')
                ->modalSubmitActionLabel('Simpan Pre-Order')
                ->schema([
                    Grid::make(['default' => 1, 'sm' => 2])->schema([
                        Select::make('store_id')->label('Toko / Booth Pengambilan')->options($storeOpts)->required(),
                        DatePicker::make('pickup_on')->label('Tanggal Ambil / Kirim')->native(false)->format('Y-m-d')->displayFormat('d/m/Y')->default(now('Asia/Jakarta')->addDays(2)->format('Y-m-d'))->required(),
                        TextInput::make('customer_name')->label('Nama Pemesan')->required(),
                        TextInput::make('customer_phone')->label('No. HP / WhatsApp')->placeholder('08...'),
                        Repeater::make('lines')
                            ->label('Daftar Pesanan (mis. Box Ultah Isi 16, Tahu Tuna Pack)')
                            ->schema([
                                TextInput::make('name')->label('Nama Item / Paket')->required(),
                                TextInput::make('quantity')->label('Qty')->numeric()->integer()->minValue(1)->default(1)->required(),
                                TextInput::make('unit_price')->label('Harga Satuan (Rp)')->numeric()->integer()->minValue(0)->prefix('Rp')->required(),
                                TextInput::make('note')->label('Catatan Rasa / Ucapan'),
                            ])
                            ->columns(4)
                            ->minItems(1)
                            ->defaultItems(1)
                            ->addActionLabel('+ Tambah Item Pesanan')
                            ->columnSpanFull(),
                        TextInput::make('deposit_amount')->label('Uang Muka / DP Sekarang (Rp, boleh 0)')->numeric()->integer()->minValue(0)->default(0),
                        Select::make('payment_method')->label('Metode Bayar DP')->options(['cash' => 'Tunai', 'qris_manual' => 'QRIS', 'bank_transfer' => 'Transfer Bank'])->default('cash'),
                        TextInput::make('payment_reference')->label('Referensi Bukti DP (opsional)'),
                        TextInput::make('note')->label('Catatan Tambahan')->columnSpanFull(),
                    ]),
                ])
                ->action(function (array $data): void {
                    try {
                        app(Backend::class)->request('POST', "organizations/{$this->organization}/preorders", [
                            'operation_id' => (string) Str::uuid(),
                            'store_id' => (string) $data['store_id'],
                            'customer_name' => (string) $data['customer_name'],
                            'customer_phone' => (string) ($data['customer_phone'] ?? ''),
                            'pickup_on' => (string) $data['pickup_on'],
                            'lines' => array_values($data['lines'] ?? []),
                            'deposit_amount' => (int) ($data['deposit_amount'] ?? 0),
                            'payment_method' => (string) ($data['payment_method'] ?? 'cash'),
                            'payment_reference' => $data['payment_reference'] ?? null,
                            'note' => $data['note'] ?? null,
                        ]);
                        Notification::make()->title('Pre-Order berhasil dicatat')->success()->send();
                        $this->loadData();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Gagal mencatat Pre-Order')->body($e->getMessage())->danger()->send();
                    }
                })
                ->visible(fn (): bool => $this->organization !== '' && count($storeOpts) > 0),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (): array {
                $out = [];
                foreach ($this->preorders as $po) {
                    $id = (string) ($po['id'] ?? '');
                    if ($id === '') {
                        continue;
                    }
                    $itemsText = collect($po['lines'] ?? [])->map(fn ($l) => ($l['name'] ?? '').' ×'.($l['quantity'] ?? 0))->implode(', ');
                    $out[$id] = [
                        ArrayRecord::getKeyName() => $id,
                        'id' => $id,
                        'number' => (string) ($po['number'] ?? '-'),
                        'customer_name' => (string) ($po['customer_name'] ?? '-'),
                        'customer_phone' => (string) ($po['customer_phone'] ?? ''),
                        'pickup_on' => (string) ($po['pickup_on'] ?? '-'),
                        'store_name' => (string) ($po['store_name'] ?? '-'),
                        'items' => $itemsText !== '' ? $itemsText : '-',
                        'total_amount' => (int) ($po['total_amount'] ?? 0),
                        'paid_amount' => (int) ($po['paid_amount'] ?? 0),
                        'outstanding_amount' => (int) ($po['outstanding_amount'] ?? 0),
                        'status' => (string) ($po['status'] ?? 'open'),
                        'version' => (int) ($po['version'] ?? 1),
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('number')
                    ->label('No. PO & Pemesan')
                    ->description(fn (array $record): string => $record['customer_name'].($record['customer_phone'] ? ' · '.$record['customer_phone'] : ''))
                    ->weight('bold')
                    ->searchable(),
                TextColumn::make('pickup_on')
                    ->label('Jadwal Ambil')
                    ->description(fn (array $record): string => $record['store_name']),
                TextColumn::make('items')->label('Pesanan')->wrap(),
                TextColumn::make('total_amount')
                    ->label('Total / Sudah Bayar')
                    ->formatStateUsing(fn (array $record): string => 'Rp'.number_format($record['total_amount'], 0, ',', '.'))
                    ->description(fn (array $record): string => 'Masuk Rp'.number_format($record['paid_amount'], 0, ',', '.').' · Sisa Rp'.number_format($record['outstanding_amount'], 0, ',', '.')),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'completed', 'paid' => 'success',
                        'deposit_paid', 'ready' => 'warning',
                        'cancelled' => 'danger',
                        default => 'gray',
                    }),
            ])
            ->recordActions([
                Action::make('pay_po')
                    ->label('Terima DP / Pelunasan')
                    ->color('success')
                    ->modalHeading(fn (array $record): string => 'Pembayaran PO · '.$record['number'])
                    ->schema(fn (array $record): array => [
                        Grid::make(['default' => 1, 'sm' => 2])->schema([
                            TextInput::make('amount')->label('Nominal Masuk (Rp, sisa Rp'.number_format($record['outstanding_amount'], 0, ',', '.').')')->numeric()->integer()->minValue(1)->maxValue($record['outstanding_amount'])->default($record['outstanding_amount'])->required(),
                            Select::make('method')->label('Metode')->options(['cash' => 'Tunai', 'qris_manual' => 'QRIS', 'bank_transfer' => 'Transfer Bank'])->default('cash')->required(),
                            TextInput::make('reference')->label('Referensi / Bukti')->columnSpanFull(),
                        ]),
                    ])
                    ->action(function (array $record, array $data): void {
                        try {
                            app(Backend::class)->request('POST', "organizations/{$this->organization}/preorders/{$record['id']}/payments", [
                                'operation_id' => (string) Str::uuid(),
                                'version' => $record['version'],
                                'amount' => (int) $data['amount'],
                                'method' => (string) $data['method'],
                                'reference' => $data['reference'] ?? null,
                            ]);
                            Notification::make()->title('Pembayaran Pre-Order dicatat')->success()->send();
                            $this->loadData();
                        } catch (\Throwable $e) {
                            Notification::make()->title('Gagal mencatat pembayaran')->body($e->getMessage())->danger()->send();
                        }
                    })
                    ->visible(fn (array $record): bool => $record['outstanding_amount'] > 0 && ! in_array($record['status'], ['cancelled', 'completed'], true)),
                Action::make('complete_po')
                    ->label('Tandai Diambil / Selesai')
                    ->color('primary')
                    ->requiresConfirmation()
                    ->action(function (array $record): void {
                        try {
                            app(Backend::class)->request('POST', "organizations/{$this->organization}/preorders/{$record['id']}/status", [
                                'operation_id' => (string) Str::uuid(),
                                'version' => $record['version'],
                                'status' => 'completed',
                            ]);
                            Notification::make()->title('Pre-Order ditandai selesai & diambil')->success()->send();
                            $this->loadData();
                        } catch (\Throwable $e) {
                            Notification::make()->title('Gagal menyelesaikan Pre-Order')->body($e->getMessage())->danger()->send();
                        }
                    })
                    ->visible(fn (array $record): bool => $record['outstanding_amount'] === 0 && ! in_array($record['status'], ['cancelled', 'completed'], true)),
            ])
            ->emptyStateHeading('Belum ada pesanan Pre-Order')
            ->emptyStateDescription('Catat pesanan acara, box ultah, atau katering beserta uang muka (DP) di kanan atas.');
    }
}
