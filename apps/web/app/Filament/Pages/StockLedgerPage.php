<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Infrastructure\Backend;
use App\Shared\Application\WibPeriod;
use BackedEnum;
use Carbon\CarbonImmutable;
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

class StockLedgerPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'stock-ledger';

    protected static ?string $navigationLabel = 'Riwayat Stok';

    protected static ?string $title = 'Riwayat Pergerakan Stok';

    protected static string | UnitEnum | null $navigationGroup = 'Operasional Toko & Kasir';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?int $navigationSort = 6;

    protected string $view = 'filament.pages.stock-ledger';

    #[Url]
    public ?string $store = null;

    #[Url]
    public ?string $from_day = null;

    #[Url]
    public ?string $to_day = null;

    #[Url]
    public ?string $batch_id = null;

    #[Url]
    public string $bucket = '';

    #[Url]
    public string $source_type = '';

    /** @var array<int, array<string, mixed>> */
    public array $stores = [];

    /** @var array<int, array<string, mixed>> */
    public array $entries = [];

    public ?string $observedAt = null;

    public ?string $loadError = null;

    public const BUCKETS = [
        'usable' => 'Utuh (Segel)',
        'opened' => 'Beku Terbuka',
        'ready' => 'Siap Jual',
        'quarantined' => 'Karantina',
        'waste' => 'Susut',
    ];

    public const SOURCES = [
        'warehouse_intake' => 'Penerimaan Gudang',
        'partner_opening' => 'Stok Awal Mitra',
        'shipment_dispatch' => 'Pengiriman Pesanan',
        'shipment_receipt' => 'Penerimaan Pesanan',
        'stock_open' => 'Buka Kemasan',
        'stock_cook' => 'Kukus Siap Jual',
        'stock_count' => 'Opname Fisik',
        'stock_waste' => 'Catat Susut',
        'pos_sale' => 'Penjualan POS',
        'sale_refund' => 'Refund POS',
        'production_output' => 'Hasil Produksi',
        'production_quality' => 'QC Produksi',
    ];

    public function mount(): void
    {
        $cal = WibPeriod::fromDays($this->from_day, $this->to_day)->calendar();
        $this->from_day = $cal['from_day'];
        $this->to_day = $cal['to_day'];
        $this->loadLedger();
    }

    public function selectStore(string $storeId): void
    {
        $this->store = $storeId;
        $this->batch_id = null;
        $this->resetPage();
        $this->loadLedger();
    }

    public function applyFilters(): void
    {
        $this->resetPage();
        $this->loadLedger();
    }

    public function clearBatchFilter(): void
    {
        $this->batch_id = null;
        $this->loadLedger();
    }

    protected function loadLedger(): void
    {
        $this->loadError = null;
        $api = app(Backend::class);
        try {
            $this->stores = $api->all('stores');
        } catch (\Throwable) {
            $this->stores = [];
            $this->entries = [];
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
            $period = WibPeriod::fromDays($this->from_day, $this->to_day);
            $q = array_filter([
                ...$period->api(),
                'batch_id' => $this->batch_id ?: null,
                'bucket' => $this->bucket ?: null,
                'source_type' => $this->source_type ?: null,
                'page' => 1,
            ]);
            $res = $api->request('GET', "stores/{$this->store}/inventory/ledger", $q)->json();
            abort_unless(($res['store']['id'] ?? null) === $this->store && is_array($res['data'] ?? null), 503);
            $this->observedAt = isset($res['observed_at'])
                ? CarbonImmutable::parse($res['observed_at'])->timezone('Asia/Jakarta')->format('d M Y H:i').' WIB'
                : null;
            $this->entries = $res['data'];
        } catch (\Throwable) {
            $this->entries = [];
            $this->loadError = 'Riwayat stok memerlukan akses pengelola stok atau rentang tanggal maksimal 31 hari.';
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export_csv')
                ->label('Unduh CSV Pergerakan')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->url(fn (): string => $this->store
                    ? "/app/stores/{$this->store}/inventory/ledger/export?".http_build_query(array_filter([
                        'from_day' => $this->from_day,
                        'to_day' => $this->to_day,
                        'batch_id' => $this->batch_id,
                        'bucket' => $this->bucket,
                        'source_type' => $this->source_type,
                    ]))
                    : '#')
                ->visible(fn (): bool => $this->store !== null && $this->loadError === null),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (): array {
                $out = [];
                foreach ($this->entries as $e) {
                    $id = (string) ($e['id'] ?? '');
                    if ($id === '') {
                        continue;
                    }
                    $qty = (int) ($e['quantity_pieces'] ?? 0);
                    $bucket = (string) ($e['bucket'] ?? '');
                    $src = (string) ($e['source_type'] ?? '');
                    $out[$id] = [
                        ArrayRecord::getKeyName() => $id,
                        'id' => $id,
                        'time' => isset($e['occurred_at'])
                            ? CarbonImmutable::parse($e['occurred_at'])->timezone('Asia/Jakarta')->format('d M Y H:i').' WIB'
                            : '-',
                        'product' => (string) ($e['name'] ?? '-'),
                        'sub' => ($e['sku'] ?? '').' · Batch '.($e['batch_code'] ?? '-').' · isi '.($e['pack_size'] ?? 1).' biji',
                        'bucket_label' => self::BUCKETS[$bucket] ?? $bucket,
                        'bucket' => $bucket,
                        'delta_label' => ($qty > 0 ? '+' : '').number_format($qty, 0, ',', '.').' biji',
                        'is_in' => $qty > 0,
                        'source_label' => self::SOURCES[$src] ?? $src,
                        'note' => (string) ($e['note'] ?? '—'),
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('time')->label('Waktu (WIB)'),
                TextColumn::make('product')
                    ->label('Produk & Batch')
                    ->description(fn (array $record): string => $record['sub'])
                    ->weight('bold')
                    ->searchable(),
                TextColumn::make('bucket_label')
                    ->label('Jenis Stok')
                    ->badge()
                    ->color(fn (array $record): string => match ($record['bucket']) {
                        'ready' => 'success',
                        'usable' => 'info',
                        'opened' => 'warning',
                        'quarantined', 'waste' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('delta_label')
                    ->label('Perubahan')
                    ->badge()
                    ->color(fn (array $record): string => $record['is_in'] ? 'success' : 'danger'),
                TextColumn::make('source_label')->label('Aktivitas')->searchable(),
                TextColumn::make('note')->label('Catatan')->wrap(),
            ])
            ->emptyStateHeading('Tidak ada pergerakan stok pada filter ini')
            ->emptyStateDescription('Coba perluas rentang tanggal atau ubah filter aktivitas di atas.');
    }
}
