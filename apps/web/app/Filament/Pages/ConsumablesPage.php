<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Infrastructure\Backend;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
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

class ConsumablesPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'consumables';

    protected static ?string $navigationLabel = 'Kemasan & Alat Makan';

    protected static ?string $title = 'Stok Kemasan & Alat Makan Booth';

    protected static string | UnitEnum | null $navigationGroup = 'Operasional Toko & Kasir';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static ?int $navigationSort = 9;

    protected string $view = 'filament.pages.consumables';

    #[Url]
    public ?string $store = null;

    /** @var array<int, array<string, mixed>> */
    public array $stores = [];

    /** @var array<int, array<string, mixed>> */
    public array $items = [];

    /** @var array<int, array<string, mixed>> */
    public array $recent = [];

    /** @var array<string, mixed>|null */
    public ?array $openShift = null;

    public ?string $loadError = null;

    public function mount(): void
    {
        $this->loadConsumables();
    }

    public function selectStore(string $storeId): void
    {
        $this->store = $storeId;
        $this->resetPage();
        $this->loadConsumables();
    }

    protected function loadConsumables(): void
    {
        $this->loadError = null;
        $api = app(Backend::class);
        try {
            $this->stores = $api->all('stores');
        } catch (\Throwable) {
            $this->stores = [];
            $this->items = [];
            $this->recent = [];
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
            $d = $api->request('GET', "stores/{$this->store}/consumables")->json('data');
            $this->items = is_array($d['items'] ?? null) ? $d['items'] : [];
            $this->recent = is_array($d['recent'] ?? null) ? $d['recent'] : [];
            try {
                $this->openShift = $api->request('GET', "stores/{$this->store}/pos/context")->json('data.shift');
            } catch (\Throwable) {
                $this->openShift = null;
            }
        } catch (\Throwable) {
            $this->items = [];
            $this->recent = [];
            $this->loadError = 'Gagal memuat stok kemasan & alat makan toko ini.';
        }
    }

    protected function getHeaderActions(): array
    {
        $opts = [];
        foreach ($this->items as $i) {
            $opts[$i['id']] = ($i['name'] ?? '').' ('.($i['unit'] ?? 'pcs').' · saldo '.($i['balance'] ?? 0).')';
        }

        return [
            Action::make('purchase')
                ->label('+ Catat Belanja Kemasan')
                ->icon(Heroicon::OutlinedPlusCircle)
                ->modalHeading('Catat Belanja Kemasan / Alat Makan')
                ->modalDescription('Saldo kemasan toko akan langsung bertambah sesuai jumlah pembelian.')
                ->modalSubmitActionLabel('Simpan Belanja')
                ->schema([
                    Grid::make(['default' => 1, 'sm' => 2])->schema([
                        Select::make('consumable_item_id')->label('Barang')->options($opts)->searchable()->columnSpanFull()->required(),
                        TextInput::make('quantity')->label('Jumlah Dibeli')->numeric()->integer()->minValue(1)->required(),
                        TextInput::make('amount')->label('Total Belanja (Rp)')->numeric()->integer()->minValue(0)->prefix('Rp'),
                        TextInput::make('note')->label('Catatan (Toko / Nota)')->columnSpanFull()->maxLength(400),
                        ...(is_array($this->openShift) ? [Checkbox::make('record_cash')->label('Catat juga sebagai kas keluar dari shift aktif')->columnSpanFull()] : []),
                    ]),
                ])
                ->action(function (array $data): void {
                    try {
                        $payload = [
                            'operation_id' => (string) Str::uuid(),
                            'consumable_item_id' => $data['consumable_item_id'],
                            'quantity' => (int) $data['quantity'],
                            'amount' => ($data['amount'] === '' || $data['amount'] === null) ? null : (int) $data['amount'],
                            'note' => $data['note'] ?? null,
                        ];
                        if (($data['record_cash'] ?? false) && is_array($this->openShift)) {
                            $payload['shift_id'] = $this->openShift['id'];
                            $payload['shift_version'] = (int) $this->openShift['version'];
                        }
                        app(Backend::class)->request('POST', "stores/{$this->store}/consumables/purchases", $payload);
                        Notification::make()->title('Belanja kemasan berhasil dicatat')->success()->send();
                        $this->loadConsumables();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Gagal mencatat belanja')->body($e->getMessage())->danger()->send();
                    }
                })
                ->visible(fn (): bool => count($opts) > 0),
            Action::make('count')
                ->label('Hitung Fisik Harian')
                ->color('gray')
                ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                ->modalHeading('Hitung Fisik Kemasan / Alat Makan')
                ->schema([
                    Select::make('consumable_item_id')->label('Barang')->options($opts)->searchable()->required(),
                    TextInput::make('counted')->label('Jumlah Fisik Sebenarnya')->numeric()->integer()->minValue(0)->required(),
                    TextInput::make('reason')->label('Alasan / Catatan')->required(),
                ])
                ->action(function (array $data): void {
                    try {
                        app(Backend::class)->request('POST', "stores/{$this->store}/consumables/counts", [
                            'operation_id' => (string) Str::uuid(),
                            'consumable_item_id' => $data['consumable_item_id'],
                            'counted' => (int) $data['counted'],
                            'reason' => $data['reason'],
                        ]);
                        Notification::make()->title('Hitung fisik kemasan tersimpan')->success()->send();
                        $this->loadConsumables();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Gagal menyimpan hitung fisik')->body($e->getMessage())->danger()->send();
                    }
                })
                ->visible(fn (): bool => count($opts) > 0),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (): array {
                $out = [];
                foreach ($this->items as $i) {
                    $id = (string) ($i['id'] ?? '');
                    if ($id === '') {
                        continue;
                    }
                    $bal = (int) ($i['balance'] ?? 0);
                    $short = (bool) ($i['short'] ?? ($bal < 0));
                    $out[$id] = [
                        ArrayRecord::getKeyName() => $id,
                        'name' => (string) ($i['name'] ?? '-'),
                        'balance_label' => number_format($bal, 0, ',', '.').' '.($i['unit'] ?? 'pcs'),
                        'status_label' => $short ? 'Kurang' : ($bal === 0 ? 'Habis' : 'Cukup'),
                        'status_color' => $short ? 'danger' : ($bal === 0 ? 'warning' : 'success'),
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('name')->label('Nama Perlengkapan')->weight('bold')->searchable(),
                TextColumn::make('balance_label')->label('Saldo Tersedia'),
                TextColumn::make('status_label')->label('Status')->badge()->color(fn (array $record): string => $record['status_color']),
            ])
            ->emptyStateHeading('Belum ada barang kemasan / alat makan')
            ->emptyStateDescription('Pengelola organisasi dapat menambahkan master kemasan untuk booth ini.');
    }
}
