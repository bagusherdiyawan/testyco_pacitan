<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Infrastructure\Backend;
use App\Shared\Application\WibPeriod;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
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

class ReceiptHistoryPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'receipts';

    protected static ?string $navigationLabel = 'Riwayat Struk & Refund';

    protected static ?string $title = 'Riwayat Struk Penjualan & Refund';

    protected static string | UnitEnum | null $navigationGroup = 'Operasional Toko & Kasir';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static ?int $navigationSort = 7;

    protected string $view = 'filament.pages.receipt-history';

    #[Url]
    public ?string $store = null;

    #[Url]
    public ?string $from_day = null;

    #[Url]
    public ?string $to_day = null;

    #[Url]
    public string $q = '';

    /** @var array<int, array<string, mixed>> */
    public array $stores = [];

    /** @var array<int, array<string, mixed>> */
    public array $sales = [];

    public string $scopeLabel = '';

    public int $totalSales = 0;

    public ?string $loadError = null;

    /** @var array<string, mixed>|null */
    public ?array $refundReview = null;

    /** @var array<string, mixed>|null */
    public ?array $refundPending = null;

    public bool $refundVerified = false;

    public function mount(): void
    {
        $this->loadReceipts();
    }

    public function selectStore(string $storeId): void
    {
        $this->store = $storeId;
        $this->resetPage();
        $this->loadReceipts();
    }

    public function applyFilters(): void
    {
        $this->resetPage();
        $this->loadReceipts();
    }

    public function clearDates(): void
    {
        $this->from_day = null;
        $this->to_day = null;
        $this->q = '';
        $this->resetPage();
        $this->loadReceipts();
    }

    protected function loadReceipts(): void
    {
        $this->loadError = null;
        $api = app(Backend::class);
        try {
            $this->stores = $api->all('stores');
        } catch (\Throwable) {
            $this->stores = [];
            $this->sales = [];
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

        $this->refundReview = session('filament_refund_review.'.$this->store);
        $this->refundPending = session('filament_refund_pending.'.$this->store);

        if (($this->from_day && ! $this->to_day) || (! $this->from_day && $this->to_day)) {
            $this->loadError = 'Isi kedua tanggal (Dari dan Sampai) secara berpasangan, atau kosongkan keduanya untuk melihat semua riwayat.';
            $this->sales = [];

            return;
        }

        try {
            $query = ['page' => 1];
            if ($this->from_day && $this->to_day) {
                $period = WibPeriod::fromDays($this->from_day, $this->to_day);
                $query = [...$query, ...$period->api()];
            }
            if (trim($this->q) !== '') {
                $query['q'] = trim($this->q);
            }

            $payload = $api->request('GET', "stores/{$this->store}/sales", $query)->json();
            abort_unless(
                is_array($payload)
                && data_get($payload, 'store.id') === $this->store
                && in_array($payload['scope'] ?? null, ['own', 'store'], true)
                && is_array($payload['data'] ?? null),
                503,
            );
            foreach ($payload['data'] as $sale) {
                abort_unless(is_array($sale) && ($sale['store_id'] ?? null) === $this->store, 503);
            }
            $this->sales = $payload['data'];
            $this->totalSales = (int) ($payload['total'] ?? count($this->sales));
            $this->scopeLabel = ($payload['scope'] ?? '') === 'store'
                ? 'Seluruh struk toko ini'
                : 'Struk transaksi Anda sendiri';
        } catch (\Throwable) {
            $this->sales = [];
            $this->loadError = 'Riwayat struk tidak dapat dimuat (pastikan rentang tanggal valid maksimal 31 hari).';
        }
    }

    public function discardRefundReview(): void
    {
        if (! $this->store) {
            return;
        }
        session()->forget('filament_refund_review.'.$this->store);
        $this->refundReview = null;
        $this->refundVerified = false;
    }

    public function confirmRefund(): void
    {
        if (! $this->store) {
            return;
        }
        if (! $this->refundVerified) {
            Notification::make()->title('Centang konfirmasi pemeriksaan refund terlebih dahulu.')->warning()->send();

            return;
        }
        $p = session('filament_refund_review.'.$this->store);
        if (! is_array($p)) {
            return;
        }
        $p['body']['verified'] = true;
        session()->forget('filament_refund_review.'.$this->store);
        $this->refundReview = null;
        $this->refundVerified = false;
        $this->dispatchRefund($p);
    }

    public function retryRefund(): void
    {
        if (! $this->store) {
            return;
        }
        $p = session('filament_refund_pending.'.$this->store);
        if (! is_array($p)) {
            return;
        }
        $this->dispatchRefund($p);
    }

    protected function dispatchRefund(array $p): void
    {
        $slot = 'filament_refund_pending.'.$this->store;
        session()->put($slot, $p);
        $this->refundPending = $p;

        try {
            $res = app(Backend::class)->request('POST', $p['path'], $p['body'])->json('data');
            if (
                ! is_array($res)
                || ($res['sale_id'] ?? null) !== $p['sale_id']
                || ($res['sale_version'] ?? null) !== ($p['body']['version'] + 1)
                || ! is_string(data_get($res, 'refund.id'))
            ) {
                throw new \UnexpectedValueException('Respons refund tidak cocok.');
            }
            session()->forget($slot);
            $this->refundPending = null;
            Notification::make()->title('Refund berhasil dicatat.')->success()->send();
            $this->loadReceipts();
        } catch (ValidationException $e) {
            if (! ($p['uncertain'] ?? false)) {
                session()->forget($slot);
                $this->refundPending = null;
            }
            Notification::make()->title(collect($e->errors())->flatten()->first() ?: 'Data refund tidak valid.')->danger()->send();
        } catch (HttpExceptionInterface $e) {
            if ($e->getStatusCode() < 500 && ! in_array($e->getStatusCode(), [408, 429], true) && ! ($p['uncertain'] ?? false)) {
                session()->forget($slot);
                $this->refundPending = null;
                Notification::make()->title($e->getMessage() ?: 'Refund ditolak server.')->danger()->send();

                return;
            }
            $p['uncertain'] = true;
            session()->put($slot, $p);
            $this->refundPending = $p;
            Notification::make()->title('Hasil refund belum pasti. Ulangi dengan UUID yang sama.')->warning()->send();
        } catch (ConnectionException|\Throwable) {
            $p['uncertain'] = true;
            session()->put($slot, $p);
            $this->refundPending = $p;
            Notification::make()->title('Koneksi terputus — gunakan tombol Ulangi Request agar tidak ganda.')->warning()->send();
        }
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (): array {
                $out = [];
                foreach ($this->sales as $s) {
                    $id = (string) ($s['id'] ?? '');
                    if ($id === '') {
                        continue;
                    }
                    $method = (string) ($s['payment_method'] ?? 'cash');
                    $out[$id] = [
                        ArrayRecord::getKeyName() => $id,
                        'id' => $id,
                        'receipt_number' => (string) ($s['number'] ?? $id),
                        'sold_at' => isset($s['sold_at'])
                            ? CarbonImmutable::parse($s['sold_at'])->timezone('Asia/Jakarta')->format('d M Y H:i').' WIB'
                            : '-',
                        'cashier' => (string) ($s['cashier_name'] ?? 'Kasir'),
                        'method' => $method,
                        'method_label' => match ($method) {
                            'qris_manual' => 'QRIS',
                            'bank_transfer' => 'Transfer',
                            'split' => 'Split',
                            default => 'Tunai',
                        },
                        'total_label' => 'Rp '.number_format((int) ($s['total_amount'] ?? 0), 0, ',', '.'),
                        'discount_label' => (int) ($s['discount_amount'] ?? 0) > 0
                            ? 'Diskon Rp '.number_format((int) $s['discount_amount'], 0, ',', '.')
                            : 'Normal',
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('receipt_number')->label('No. Struk')->weight('bold')->searchable(),
                TextColumn::make('sold_at')->label('Waktu (WIB)'),
                TextColumn::make('cashier')->label('Kasir')->searchable(),
                TextColumn::make('method_label')
                    ->label('Pembayaran')
                    ->badge()
                    ->color(fn (array $record): string => match ($record['method']) {
                        'qris_manual' => 'info',
                        'bank_transfer', 'split' => 'warning',
                        default => 'success',
                    }),
                TextColumn::make('total_label')
                    ->label('Total')
                    ->weight('bold')
                    ->description(fn (array $record): string => $record['discount_label']),
            ])
            ->recordActions([
                Action::make('print')
                    ->label('Cetak Struk')
                    ->icon(Heroicon::OutlinedPrinter)
                    ->color('gray')
                    ->url(fn (array $record): string => "/app/pos/sales/{$record['id']}")
                    ->openUrlInNewTab(),
                Action::make('refund')
                    ->label('Ajukan Refund')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('warning')
                    ->modalHeading(fn (array $record): string => 'Preview Refund — '.$record['receipt_number'])
                    ->modalDescription('Refund hanya untuk manajer dengan shift terbuka dan stok retur masuk karantina.')
                    ->schema(function (array $record): array {
                        try {
                            $ctx = app(Backend::class)->request('GET', "sales/{$record['id']}/refunds")->json();
                        } catch (\Throwable) {
                            return [];
                        }
                        $shifts = [];
                        foreach ($ctx['open_shifts'] ?? [] as $sh) {
                            $key = $sh['id'].':'.$sh['version'];
                            $shifts[$key] = ($sh['cashier_name'] ?? 'Kasir').' (Shift #'.substr((string) $sh['id'], -6).')';
                        }
                        $fields = [
                            Select::make('shift')
                                ->label('Shift Aktif Penanggung Jawab')
                                ->options($shifts)
                                ->required(),
                            Select::make('stock_disposition')
                                ->label('Perlakuan Stok Barang')
                                ->options([
                                    'no_stock' => 'Tidak ada barang kembali (tanpa ubah stok)',
                                    'quarantine' => 'Barang dikembalikan ke Karantina',
                                ])
                                ->default('no_stock')
                                ->required(),
                            TextInput::make('reference')
                                ->label('Nomor Referensi / Bukti Refund')
                                ->required()
                                ->maxLength(160),
                            Textarea::make('reason')
                                ->label('Alasan Refund')
                                ->required()
                                ->rows(2)
                                ->maxLength(1800),
                        ];
                        foreach ($ctx['sale']['lines'] ?? [] as $line) {
                            $rem = max(0, (int) ($line['quantity'] ?? 0) - (int) ($line['refunded_quantity'] ?? 0));
                            if ($rem <= 0) {
                                continue;
                            }
                            $fields[] = TextInput::make('qty_'.$line['id'])
                                ->label(($line['name'] ?? 'Item')." (maks {$rem} porsi)")
                                ->numeric()
                                ->minValue(0)
                                ->maxValue($rem)
                                ->default(0);
                        }

                        return $fields;
                    })
                    ->action(function (array $record, array $data): void {
                        if ($this->refundPending || $this->refundReview) {
                            Notification::make()->title('Selesaikan atau batalkan review refund yang sedang aktif terlebih dahulu.')->warning()->send();

                            return;
                        }
                        try {
                            $api = app(Backend::class);
                            $ctx = $api->request('GET', "sales/{$record['id']}/refunds")->json();
                            $pair = explode(':', (string) ($data['shift'] ?? ''), 2);
                            $lines = [];
                            foreach ($ctx['sale']['lines'] ?? [] as $line) {
                                $qty = (int) ($data['qty_'.$line['id']] ?? 0);
                                if ($qty > 0) {
                                    $lines[] = ['sale_line_id' => $line['id'], 'quantity' => $qty];
                                }
                            }
                            if ($lines === []) {
                                Notification::make()->title('Pilih minimal 1 jumlah item yang akan di-refund.')->warning()->send();

                                return;
                            }
                            $payload = [
                                'version' => (int) ($ctx['sale']['version'] ?? 1),
                                'shift_id' => $pair[0] ?? '',
                                'shift_version' => (int) ($pair[1] ?? 1),
                                'stock_disposition' => (string) $data['stock_disposition'],
                                'reference' => (string) $data['reference'],
                                'reason' => (string) $data['reason'],
                                'lines' => $lines,
                            ];
                            $preview = $api->request('POST', "sales/{$record['id']}/refunds/preview", $payload)->json('data');
                            abort_unless(is_array($preview) && is_string($preview['review_hash'] ?? null), 503);
                            $reviewState = [
                                'sale_id' => $record['id'],
                                'receipt_number' => $record['receipt_number'],
                                'path' => "sales/{$record['id']}/refunds",
                                'body' => [...$payload, 'operation_id' => (string) Str::uuid(), 'review_hash' => $preview['review_hash']],
                                'review' => $preview,
                                'uncertain' => false,
                            ];
                            session()->put('filament_refund_review.'.$this->store, $reviewState);
                            $this->refundReview = $reviewState;
                            $this->refundVerified = false;
                            Notification::make()->title('Preview refund siap — periksa angka di panel atas lalu klik Konfirmasi Refund.')->info()->send();
                        } catch (\Throwable $e) {
                            Notification::make()->title($e->getMessage() ?: 'Gagal membuat preview refund (hanya manajer dengan shift aktif).')->danger()->send();
                        }
                    }),
            ])
            ->emptyStateHeading('Belum ada riwayat struk')
            ->emptyStateDescription('Struk penjualan POS akan tampil di sini secara otomatis.');
    }
}
