<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Infrastructure\Backend;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\ArrayRecord;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Livewire\Attributes\Url;
use UnitEnum;

class BatchExpiryPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'batch-expiry';

    protected static ?string $navigationLabel = 'Kedaluwarsa Batch';

    protected static ?string $title = 'Pengawasan Kedaluwarsa Batch';

    protected static string | UnitEnum | null $navigationGroup = 'Operasional Toko & Kasir';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?int $navigationSort = 7;

    protected string $view = 'filament.pages.batch-expiry';

    #[Url]
    public ?string $store = null;

    #[Url]
    public ?string $expires_from = null;

    #[Url]
    public ?string $expires_to = null;

    #[Url]
    public bool $with_balance = true;

    /** @var array<int, array<string, mixed>> */
    public array $stores = [];

    /** @var array<int, array<string, mixed>> */
    public array $batches = [];

    public ?string $loadError = null;

    public function mount(): void
    {
        $this->loadBatches();
    }

    public function selectStore(string $storeId): void
    {
        $this->store = $storeId;
        $this->resetPage();
        $this->loadBatches();
    }

    public function applyFilters(): void
    {
        $this->resetPage();
        $this->loadBatches();
    }

    protected function loadBatches(): void
    {
        $this->loadError = null;
        $api = app(Backend::class);
        try {
            $this->stores = $api->all('stores');
        } catch (\Throwable) {
            $this->stores = [];
            $this->batches = [];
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
            $q = array_filter([
                'expires_from' => $this->expires_from ?: null,
                'expires_to' => $this->expires_to ?: null,
                'with_balance' => $this->with_balance ? '1' : null,
                'page' => 1,
            ]);
            $res = $api->request('GET', "stores/{$this->store}/inventory/batches", $q)->json();
            abort_unless(($res['store']['id'] ?? null) === $this->store && is_array($res['data'] ?? null), 503);
            $this->batches = $res['data'];
        } catch (\Throwable) {
            $this->batches = [];
            $this->loadError = 'Gagal memuat data kedaluwarsa batch toko ini.';
        }
    }

    public function table(Table $table): Table
    {
        $today = now('Asia/Jakarta')->format('Y-m-d');
        $soon = now('Asia/Jakarta')->addDays(30)->format('Y-m-d');

        return $table
            ->records(function () use ($today, $soon): array {
                $out = [];
                foreach ($this->batches as $b) {
                    $id = (string) ($b['id'] ?? '');
                    if ($id === '') {
                        continue;
                    }
                    $exp = (string) ($b['expires_on'] ?? '');
                    $tone = $exp !== '' && $exp < $today ? 'danger' : ($exp !== '' && $exp <= $soon ? 'warning' : 'success');
                    $out[$id] = [
                        ArrayRecord::getKeyName() => $id,
                        'id' => $id,
                        'name' => (string) ($b['name'] ?? '-'),
                        'sub' => ($b['sku'] ?? '').' · Batch '.($b['batch_code'] ?? '-').' · isi '.($b['pack_size'] ?? 1).' biji',
                        'expires_on' => $exp !== '' ? $exp : '-',
                        'exp_tone' => $tone,
                        'usable' => (int) ($b['usable_pieces'] ?? 0),
                        'opened' => (int) ($b['opened_pieces'] ?? 0),
                        'ready' => (int) ($b['ready_pieces'] ?? 0),
                        'quarantined' => (int) ($b['quarantined_pieces'] ?? 0),
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('name')
                    ->label('Produk & Batch')
                    ->description(fn (array $record): string => $record['sub'])
                    ->weight('bold')
                    ->searchable(),
                TextColumn::make('expires_on')
                    ->label('Kedaluwarsa')
                    ->badge()
                    ->color(fn (array $record): string => $record['exp_tone']),
                TextColumn::make('usable')->label('Utuh')->badge()->color('info'),
                TextColumn::make('opened')->label('Terbuka')->badge()->color('warning'),
                TextColumn::make('ready')->label('Siap Jual')->badge()->color('success'),
                TextColumn::make('quarantined')->label('Karantina')->badge()->color(fn (int $state): string => $state > 0 ? 'danger' : 'gray'),
            ])
            ->recordActions([
                Action::make('ledger')
                    ->label('Lihat Riwayat')
                    ->icon(Heroicon::OutlinedArrowsRightLeft)
                    ->url(fn (array $record): string => StockLedgerPage::getUrl(['store' => $this->store, 'batch_id' => $record['id']])),
            ])
            ->emptyStateHeading('Tidak ada batch pada filter ini')
            ->emptyStateDescription('Ubah batas tanggal kedaluwarsa atau tampilkan semua batch.');
    }
}
