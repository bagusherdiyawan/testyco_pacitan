<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Infrastructure\Backend;
use App\Shared\Application\WibPeriod;
use BackedEnum;
use Filament\Actions\Action;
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

class SalesReportsPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'reports';

    protected static ?string $navigationLabel = 'Omzet & Laporan Laba';

    protected static ?string $title = 'Laporan Omzet, Produk & Laba';

    protected static string | UnitEnum | null $navigationGroup = 'Keuangan & Laporan';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.sales-reports';

    #[Url]
    public ?string $organization = null;

    #[Url]
    public string $tab = 'cash';

    #[Url]
    public ?string $from_day = null;

    #[Url]
    public ?string $to_day = null;

    /** @var array<int, array<string, mixed>> */
    public array $organizations = [];

    /** @var array<string, mixed>|null */
    public ?array $summary = null;

    /** @var array<int, array<string, mixed>> */
    public array $productRows = [];

    /** @var array<string, mixed>|null */
    public ?array $commercial = null;

    public ?string $loadError = null;

    public function mount(): void
    {
        if (! in_array($this->tab, ['cash', 'commercial'], true)) {
            $this->tab = 'cash';
        }
        $cal = WibPeriod::fromDays($this->from_day, $this->to_day)->calendar();
        $this->from_day = $cal['from_day'];
        $this->to_day = $cal['to_day'];
        $this->loadReport();
    }

    public function selectOrganization(string $orgId): void
    {
        $this->organization = $orgId;
        $this->resetPage();
        $this->loadReport();
    }

    public function selectTab(string $next): void
    {
        $this->tab = in_array($next, ['cash', 'commercial'], true) ? $next : 'cash';
        $this->resetPage();
        $this->loadReport();
    }

    public function applyPeriod(): void
    {
        $this->resetPage();
        $this->loadReport();
    }

    protected function loadReport(): void
    {
        $this->loadError = null;
        $this->summary = null;
        $this->productRows = [];
        $this->commercial = null;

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
            $period = WibPeriod::fromDays($this->from_day, $this->to_day);
            $q = $period->api();
            if ($this->tab === 'commercial') {
                $c = $api->request('GET', "organizations/{$this->organization}/reports/commercial", $q)->json();
                abort_unless(($c['organization_id'] ?? null) === $this->organization && is_array($c['data'] ?? null), 503);
                $this->commercial = $c;
            } else {
                $this->summary = $api->request('GET', "organizations/{$this->organization}/reports/cash-sales", $q)->json('data');
                $this->productRows = $api->request('GET', "organizations/{$this->organization}/reports/cash-sales/products", [...$q, 'page' => 1])->json('data') ?? [];
            }
        } catch (\Throwable) {
            $this->loadError = 'Laporan tidak tersedia untuk organisasi/peran ini atau rentang tanggal melebihi 31 hari.';
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export_csv')
                ->label(fn (): string => $this->tab === 'commercial' ? 'Unduh CSV Komersial' : 'Unduh CSV Penjualan Tunai')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->url(fn (): string => $this->organization
                    ? ($this->tab === 'commercial'
                        ? "/app/organizations/{$this->organization}/reports/commercial/export?"
                        : "/app/organizations/{$this->organization}/reports/cash-sales/export?").http_build_query(['from_day' => $this->from_day, 'to_day' => $this->to_day])
                    : '#')
                ->visible(fn (): bool => $this->organization !== null && ($this->summary !== null || $this->commercial !== null)),
        ];
    }

    public function table(Table $table): Table
    {
        if ($this->tab === 'commercial') {
            return $table
                ->records(function (): array {
                    $out = [];
                    foreach ($this->commercial['data'] ?? [] as $row) {
                        $id = (string) ($row['id'] ?? '');
                        if ($id === '') {
                            continue;
                        }
                        $out[$id] = [
                            ArrayRecord::getKeyName() => $id,
                            'id' => $id,
                            'source_type' => (string) ($row['source_type'] ?? ''),
                            'number' => (string) ($row['number'] ?? $id),
                            'method' => strtoupper((string) ($row['method'] ?? '-')),
                            'net_label' => 'Rp '.number_format((int) ($row['net_goods_amount'] ?? 0), 0, ',', '.'),
                            'hpp_label' => $row['goods_cost'] === null ? 'Belum ada bukti' : 'Rp '.number_format((int) $row['goods_cost'], 0, ',', '.'),
                            'opex_label' => $row['operating_cost'] === null ? '—' : 'Rp '.number_format((int) $row['operating_cost'], 0, ',', '.'),
                            'profit_label' => $row['profit_amount'] === null ? 'Belum dihitung' : 'Rp '.number_format((int) $row['profit_amount'], 0, ',', '.'),
                            'cost_version' => (int) ($row['cost_version'] ?? 0),
                            'can_edit_cost' => in_array($row['source_type'] ?? '', ['pos_sale', 'wholesale_invoice'], true),
                        ];
                    }

                    return $out;
                })
                ->columns([
                    TextColumn::make('number')
                        ->label('Dokumen')
                        ->description(fn (array $record): string => $record['source_type'].' · '.$record['method'])
                        ->weight('bold')
                        ->searchable(),
                    TextColumn::make('net_label')->label('Nilai Bersih')->weight('bold'),
                    TextColumn::make('hpp_label')->label('HPP Tercatat'),
                    TextColumn::make('opex_label')->label('Biaya Operasional'),
                    TextColumn::make('profit_label')->label('Laba Dengan Bukti')->badge()->color('success'),
                ])
                ->recordActions([
                    Action::make('record_cost')
                        ->label('Catat HPP & Biaya')
                        ->color('gray')
                        ->visible(fn (array $record): bool => $record['can_edit_cost'])
                        ->modalHeading(fn (array $record): string => 'Catat HPP & Biaya — '.$record['number'])
                        ->modalDescription('Isi HPP dan biaya operasional berdasarkan bukti nota agar laba terhitung akurat.')
                        ->modalSubmitActionLabel('Simpan Biaya')
                        ->schema([
                            Grid::make(['default' => 1, 'sm' => 2])->schema([
                                TextInput::make('goods_cost')->label('HPP / Biaya Barang (Rp)')->prefix('Rp')->numeric()->minValue(0)->required(),
                                TextInput::make('operating_cost')->label('Biaya Operasional Terkait (Rp)')->prefix('Rp')->numeric()->minValue(0)->default(0)->required(),
                                TextInput::make('evidence_reference')->label('Referensi Bukti / Nota')->columnSpanFull()->required()->maxLength(2000),
                                Textarea::make('reason')->label('Catatan Perhitungan')->columnSpanFull()->required()->rows(2),
                            ]),
                        ])
                        ->action(function (array $record, array $data): void {
                            try {
                                app(Backend::class)->request('POST', "organizations/{$this->organization}/reports/commercial/costs", [
                                    'operation_id' => (string) Str::uuid(),
                                    'source_type' => $record['source_type'],
                                    'source_id' => $record['id'],
                                    'version' => $record['cost_version'],
                                    'goods_cost' => (int) $data['goods_cost'],
                                    'operating_cost' => (int) $data['operating_cost'],
                                    'evidence_reference' => (string) $data['evidence_reference'],
                                    'reason' => (string) $data['reason'],
                                ]);
                                Notification::make()->title('HPP dan biaya dokumen diperbarui.')->success()->send();
                                $this->loadReport();
                            } catch (\Throwable $e) {
                                Notification::make()->title($e->getMessage() ?: 'Gagal menyimpan biaya dokumen.')->danger()->send();
                            }
                        }),
                ])
                ->emptyStateHeading('Belum ada dokumen komersial pada rentang tanggal ini');
        }

        return $table
            ->records(function (): array {
                $out = [];
                foreach ($this->productRows as $idx => $r) {
                    $key = (string) ($r['sku'] ?? $r['product_id'] ?? $idx);
                    $out[$key] = [
                        ArrayRecord::getKeyName() => $key,
                        'sku' => (string) ($r['sku'] ?? '-'),
                        'name' => (string) ($r['name'] ?? $r['product_name'] ?? '-'),
                        'sold_pieces' => (int) ($r['sold_pieces'] ?? $r['quantity_pieces'] ?? 0),
                        'gross_label' => 'Rp '.number_format((int) ($r['gross_sales'] ?? $r['total_amount'] ?? 0), 0, ',', '.'),
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('name')
                    ->label('Nama Produk')
                    ->description(fn (array $record): string => $record['sku'])
                    ->weight('bold')
                    ->searchable(),
                TextColumn::make('sold_pieces')->label('Terjual (biji)')->badge()->color('info'),
                TextColumn::make('gross_label')->label('Omzet Tunai')->weight('bold'),
            ])
            ->emptyStateHeading('Belum ada penjualan tunai pada rentang tanggal ini')
            ->emptyStateDescription('Ubah rentang tanggal WIB di atas untuk memeriksa periode lainnya.');
    }
}
