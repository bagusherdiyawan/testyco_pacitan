<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Infrastructure\Backend;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\ArrayRecord;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Str;
use UnitEnum;

/** Opening stock of partner stores: proposed by the partner lead, approved by the center. */
class PartnerOpeningsPage extends Page implements HasTable
{
    use InteractsWithTable;

    private const STATUSES = ['pending' => 'Menunggu pusat', 'approved' => 'Disetujui', 'rejected' => 'Ditolak', 'cancelled' => 'Dibatalkan'];

    protected static ?string $slug = 'partner-openings';

    protected static ?string $navigationLabel = 'Stok Awal Mitra';

    protected static ?string $title = 'Stok Awal Toko Mitra';

    protected static string | UnitEnum | null $navigationGroup = 'Operasional Toko & Kasir';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.pages.partner-openings';

    /** @var array<int, array<string, mixed>> */
    public array $openings = [];

    /** @var array<string, string> */
    public array $partnerStores = [];

    public bool $canPropose = false;

    public ?string $loadError = null;

    public function mount(): void
    {
        $this->loadOpenings();
    }

    protected function loadOpenings(): void
    {
        $this->loadError = null;
        $api = app(Backend::class);
        try {
            $result = $api->request('GET', 'partner-stock-openings')->json();
            $this->openings = $result['data'] ?? [];
            $this->canPropose = (bool) ($result['can_propose'] ?? false);
            $this->partnerStores = [];
            if ($this->canPropose) {
                foreach ($api->all('stores') as $store) {
                    if (($store['organization_type'] ?? null) === 'partner' && ($store['role'] ?? null) === 'partner_lead' && ($store['active'] ?? false)) {
                        $this->partnerStores[$store['id']] = (string) $store['name'];
                    }
                }
            }
        } catch (HttpResponseException $e) {
            throw $e;
        } catch (\Throwable) {
            $this->openings = [];
            $this->canPropose = false;
            $this->loadError = 'Stok awal mitra hanya untuk pimpinan mitra atau owner/admin pusat.';
        }
    }

    /** @return array<string, string> */
    public function storeProducts(?string $store): array
    {
        if (! isset($this->partnerStores[$store])) {
            return [];
        }
        $options = [];
        foreach (app(Backend::class)->all("stores/{$store}/catalog") as $product) {
            $options[$product['id']] = ($product['name'] ?? '').' · '.($product['sku'] ?? '').' (isi '.($product['pack_size'] ?? 1).' biji/pack)';
        }

        return $options;
    }

    /** @param array<string, mixed> $body */
    private function send(string $path, array $body, string $success): void
    {
        try {
            app(Backend::class)->request('POST', $path, ['operation_id' => (string) Str::uuid(), ...$body]);
            Notification::make()->title($success)->success()->send();
        } catch (HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Notification::make()->title('Permintaan ditolak')->body($e->getMessage())->danger()->send();
        }
        $this->loadOpenings();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('propose_opening')
                ->label('+ Ajukan Stok Awal')
                ->icon(Heroicon::OutlinedPlusCircle)
                ->modalHeading('Ajukan Stok Awal Toko Mitra')
                ->modalDescription('Isi sesuai barang fisik yang sudah ada di toko. Stok baru masuk setelah disetujui owner/admin pusat.')
                ->modalSubmitActionLabel('Kirim ke Pusat')
                ->schema([
                    Grid::make(['default' => 1, 'sm' => 2])->schema([
                        Select::make('store_id')->label('Toko')->options(fn (): array => $this->partnerStores)->live()->required(),
                        Select::make('product_id')->label('Produk')->options(fn (Get $get): array => $this->storeProducts($get('store_id')))->helperText('Produk dari Katalog mitra.')->required(),
                        TextInput::make('batch_code')->label('Kode Batch')->maxLength(80)->required(),
                        DatePicker::make('expires_on')->label('Tanggal Kedaluwarsa')->native(true)->format('Y-m-d')->required(),
                        TextInput::make('quantity_packs')->label('Jumlah Kemasan (pack)')->numeric()->integer()->minValue(1)->maxValue(10000)->required(),
                        Textarea::make('note')->label('Catatan Pemeriksaan')->rows(2)->maxLength(2000)->required()->columnSpanFull(),
                    ]),
                ])
                ->action(function (array $data): void {
                    $this->send("stores/{$data['store_id']}/partner-stock-openings", [
                        'product_id' => $data['product_id'],
                        'batch_code' => trim((string) $data['batch_code']),
                        'expires_on' => $data['expires_on'],
                        'quantity_packs' => (int) $data['quantity_packs'],
                        'note' => $data['note'],
                    ], 'Pengajuan dikirim ke pusat');
                })
                ->visible(fn (): bool => $this->canPropose && $this->partnerStores !== []),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (): array {
                $out = [];
                foreach ($this->openings as $row) {
                    $out[$row['id']] = [
                        ArrayRecord::getKeyName() => $row['id'],
                        'id' => $row['id'],
                        'store' => (string) $row['store_name'],
                        'organization' => (string) $row['organization_name'],
                        'product' => (string) $row['name'],
                        'batch' => 'Batch '.$row['batch_code'].' · '.$row['sku'],
                        'expires_on' => (string) $row['expires_on'],
                        'quantity' => $row['quantity_packs'].' pack ('.$row['quantity_pieces'].' biji)',
                        'proposer' => (string) $row['created_by_name'],
                        'note' => (string) $row['note'],
                        'status' => (string) $row['status'],
                        'status_label' => self::STATUSES[$row['status']] ?? $row['status'],
                        'decision_note' => (string) ($row['decision_note'] ?? ''),
                        'version' => (int) $row['version'],
                        'can_review' => (bool) ($row['can_review'] ?? false),
                        'can_cancel' => (bool) ($row['can_cancel'] ?? false),
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('store')->label('Toko Mitra')->description(fn (array $record): string => $record['organization'])->weight('bold'),
                TextColumn::make('product')->label('Produk')->description(fn (array $record): string => $record['batch'])->wrap(),
                TextColumn::make('expires_on')->label('Kedaluwarsa'),
                TextColumn::make('quantity')->label('Jumlah'),
                TextColumn::make('note')->label('Catatan')->description(fn (array $record): string => 'Oleh '.$record['proposer'])->wrap(),
                TextColumn::make('status_label')->label('Status')->badge()
                    ->color(fn (array $record): string => match ($record['status']) {
                        'approved' => 'success',
                        'rejected' => 'danger',
                        'pending' => 'warning',
                        default => 'gray',
                    })
                    ->description(fn (array $record): string => $record['decision_note']),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label('Setujui')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalDescription(fn (array $record): string => $record['quantity'].' '.$record['product'].' akan masuk ke stok '.$record['store'].'.')
                    ->action(fn (array $record) => $this->send("partner-stock-openings/{$record['id']}/approve", ['version' => $record['version']], 'Stok awal disetujui dan masuk ke toko mitra'))
                    ->visible(fn (array $record): bool => $record['can_review']),
                Action::make('reject')
                    ->label('Tolak')
                    ->color('danger')
                    ->schema([Textarea::make('note')->label('Alasan Penolakan')->maxLength(2000)->required()])
                    ->action(fn (array $record, array $data) => $this->send("partner-stock-openings/{$record['id']}/reject", ['version' => $record['version'], 'note' => $data['note']], 'Pengajuan ditolak'))
                    ->visible(fn (array $record): bool => $record['can_review']),
                Action::make('cancel')
                    ->label('Batalkan')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->action(fn (array $record) => $this->send("partner-stock-openings/{$record['id']}/cancel", ['version' => $record['version']], 'Pengajuan dibatalkan'))
                    ->visible(fn (array $record): bool => $record['can_cancel']),
            ])
            ->emptyStateHeading('Belum ada pengajuan stok awal')
            ->emptyStateDescription('Pimpinan mitra mengajukan stok yang sudah ada di toko, lalu pusat menyetujuinya.');
    }
}
