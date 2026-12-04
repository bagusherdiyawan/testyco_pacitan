<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Infrastructure\Backend;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use UnitEnum;

class PosCashierPage extends Page
{
    protected static ?string $slug = 'pos';

    protected static ?string $navigationLabel = 'POS Kasir & Shift';

    protected static ?string $title = 'POS Kasir & Laci Shift';

    protected static string | UnitEnum | null $navigationGroup = 'Operasional Toko & Kasir';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected static ?int $navigationSort = 4;

    protected string $view = 'filament.pages.pos-cashier';

    #[Url]
    public ?string $store = null;

    /** @var array<int, array<string, mixed>> */
    public array $stores = [];

    /** @var array<string, mixed>|null */
    public ?array $posContext = null;

    /** @var array<int, array<string, mixed>> */
    public array $products = [];

    /** @var array<int, array<string, mixed>> */
    public array $batches = [];

    public string $search = '';

    /** @var array<string, array<string, mixed>> */
    public array $cart = [];

    public string $paymentMethod = 'cash';

    public string $cashReceived = '';

    public string $paymentReference = '';

    public string $voucherCode = '';

    public string $serviceType = 'takeaway';

    public string $channel = 'direct';

    public string $commissionPercent = '0';

    public string $splitCashAmount = '';

    public string $splitNoncashMethod = 'qris';

    public string $splitNoncashAmount = '';

    /** @var array<string, mixed>|null */
    public ?array $lastSale = null;

    public ?string $loadError = null;

    public function mount(): void
    {
        $this->loadPos();
    }

    public function selectStore(string $storeId): void
    {
        $this->store = $storeId;
        $this->cart = [];
        $this->lastSale = null;
        $this->loadPos();
    }

    protected function loadPos(): void
    {
        $this->loadError = null;
        $api = app(Backend::class);
        try {
            $this->stores = $api->all('stores');
        } catch (\Throwable) {
            $this->stores = [];
            $this->posContext = null;
            $this->loadError = 'Gagal memuat daftar toko.';

            return;
        }

        $ids = array_column($this->stores, 'id');
        if (! $this->store || ! in_array($this->store, $ids, true)) {
            $active = collect($this->stores)->first(fn ($s) => (bool) ($s['active'] ?? false));
            $this->store = (string) ($active['id'] ?? $this->stores[0]['id'] ?? '');
        }
        if ($this->store === '') {
            return;
        }

        try {
            $this->posContext = $api->request('GET', "stores/{$this->store}/pos/context")->json('data');
            if ($this->posContext['shift'] ?? null) {
                $this->products = $api->all("stores/{$this->store}/catalog");
                $this->batches = $api->all("stores/{$this->store}/inventory/batches");
            } else {
                $this->products = [];
                $this->batches = [];
            }
        } catch (\Throwable) {
            $this->posContext = null;
            $this->products = [];
            $this->batches = [];
            $this->loadError = 'Akun Anda belum memiliki akses POS di toko ini atau toko nonaktif.';
        }
    }

    public function availableStockForProduct(string $productId): ?array
    {
        foreach ($this->batches as $b) {
            if (($b['product_id'] ?? null) !== $productId) {
                continue;
            }
            if ((int) ($b['ready_pieces'] ?? 0) > 0) {
                return ['batch_id' => $b['id'], 'bucket' => 'ready', 'available' => (int) $b['ready_pieces'], 'batch_code' => $b['batch_code'] ?? ''];
            }
            if ((int) ($b['opened_pieces'] ?? 0) > 0) {
                return ['batch_id' => $b['id'], 'bucket' => 'opened', 'available' => (int) $b['opened_pieces'], 'batch_code' => $b['batch_code'] ?? ''];
            }
            if ((int) ($b['usable_pieces'] ?? 0) > 0) {
                return ['batch_id' => $b['id'], 'bucket' => 'usable', 'available' => (int) $b['usable_pieces'], 'batch_code' => $b['batch_code'] ?? ''];
            }
        }

        return null;
    }

    public function updatedChannel(): void
    {
        foreach ($this->cart as $pid => &$item) {
            $product = collect($this->products)->firstWhere('id', $pid);
            if ($product) {
                $item['price'] = $this->effectivePriceForProduct($product);
            }
        }
        unset($item);
    }

    public function effectivePriceForProduct(array $product): int
    {
        $ch = $this->channel;
        if ($ch !== 'direct' && is_array($product['channel_prices'] ?? null) && isset($product['channel_prices'][$ch])) {
            return (int) $product['channel_prices'][$ch];
        }

        return (int) ($product['retail_price'] ?? 0);
    }

    public function addToCart(string $productId): void
    {
        $product = collect($this->products)->firstWhere('id', $productId);
        if (! $product) {
            return;
        }
        $stock = $this->availableStockForProduct($productId);
        if (! $stock) {
            Notification::make()->title('Stok produk belum tersedia')->body('Silakan buka/masak stok di menu Masak & Stok Booth terlebih dahulu.')->warning()->send();

            return;
        }

        if (isset($this->cart[$productId])) {
            $this->cart[$productId]['qty']++;
        } else {
            $this->cart[$productId] = [
                'product_id' => $productId,
                'name' => (string) ($product['name'] ?? '-'),
                'price' => $this->effectivePriceForProduct($product),
                'unit' => 'piece',
                'qty' => 1,
                'batch_id' => $stock['batch_id'],
                'bucket' => $stock['bucket'],
                'item_note' => '',
            ];
        }
    }

    public function incrementCart(string $productId): void
    {
        if (isset($this->cart[$productId])) {
            $this->cart[$productId]['qty']++;
        }
    }

    public function decrementCart(string $productId): void
    {
        if (! isset($this->cart[$productId])) {
            return;
        }
        $this->cart[$productId]['qty']--;
        if ($this->cart[$productId]['qty'] <= 0) {
            unset($this->cart[$productId]);
        }
    }

    public function clearCart(): void
    {
        $this->cart = [];
    }

    public function getCartTotalProperty(): int
    {
        $sum = 0;
        foreach ($this->cart as $item) {
            $sum += ((int) $item['price']) * ((int) $item['qty']);
        }

        return $sum;
    }

    public function setExactCash(): void
    {
        $this->cashReceived = (string) $this->cartTotal;
    }

    public function checkout(): void
    {
        $shiftId = $this->posContext['shift']['id'] ?? null;
        if (! $this->store || ! $shiftId || empty($this->cart)) {
            Notification::make()->title('Keranjang masih kosong atau shift belum terbuka')->warning()->send();

            return;
        }

        $lines = [];
        foreach ($this->cart as $item) {
            $line = [
                'product_id' => $item['product_id'],
                'unit' => $item['unit'],
                'quantity' => (int) $item['qty'],
                'allocations' => [[
                    'batch_id' => $item['batch_id'],
                    'bucket' => $item['bucket'],
                    'quantity' => (int) $item['qty'],
                ]],
            ];
            if (trim((string) ($item['item_note'] ?? '')) !== '') {
                $line['item_note'] = trim((string) $item['item_note']);
            }
            $lines[] = $line;
        }

        $intentPayload = [
            'operation_id' => (string) Str::uuid(),
            'shift_id' => $shiftId,
            'lines' => $lines,
            'service_type' => $this->serviceType,
            'channel' => $this->channel,
            'platform_commission_bps' => $this->channel === 'direct' ? 0 : max(0, min(9000, (int) round(((float) $this->commissionPercent) * 100))),
        ];
        if (trim($this->voucherCode) !== '') {
            $intentPayload['voucher_code'] = trim($this->voucherCode);
        }

        try {
            $api = app(Backend::class);
            $intent = $api->request('POST', "stores/{$this->store}/sales/intents", $intentPayload)->json('data');
            $total = (int) ($intent['total_amount'] ?? $this->cartTotal);

            $payPayload = [
                'operation_id' => (string) Str::uuid(),
                'payment_method' => $this->paymentMethod,
            ];
            if ($this->paymentMethod === 'cash') {
                $cash = (int) preg_replace('/\D+/', '', $this->cashReceived);
                if ($cash < $total) {
                    Notification::make()->title('Uang tunai diterima kurang dari total tagihan (Rp '.number_format($total, 0, ',', '.').')')->danger()->send();

                    return;
                }
                $payPayload['cash_received'] = $cash;
            } elseif ($this->paymentMethod === 'split') {
                $cashPart = (int) preg_replace('/\D+/', '', $this->splitCashAmount);
                $noncashPart = (int) preg_replace('/\D+/', '', $this->splitNoncashAmount);
                if ($cashPart <= 0 || $noncashPart <= 0 || ($cashPart + $noncashPart) !== $total) {
                    Notification::make()->title('Total split tunai + non-tunai harus sama persis dengan tagihan (Rp '.number_format($total, 0, ',', '.').')')->danger()->send();

                    return;
                }
                if (trim($this->paymentReference) === '') {
                    Notification::make()->title('Masukkan referensi QRIS / transfer untuk bagian non-tunai')->danger()->send();

                    return;
                }
                $payPayload['payments'] = [
                    ['method' => 'cash', 'amount' => $cashPart, 'cash_received' => $cashPart],
                    ['method' => $this->splitNoncashMethod, 'amount' => $noncashPart, 'reference' => trim($this->paymentReference), 'verified' => true],
                ];
            } else {
                if (trim($this->paymentReference) === '') {
                    Notification::make()->title('Masukkan nomor referensi QRIS / transfer terverifikasi')->danger()->send();

                    return;
                }
                $payPayload['payment_reference'] = trim($this->paymentReference);
                $payPayload['verified'] = true;
                $payPayload['verified_amount'] = $total;
            }

            $sale = $api->request('POST', "sales/intents/{$intent['id']}/pay", $payPayload)->json('data');
            $this->lastSale = $sale;
            $this->cart = [];
            $this->cashReceived = '';
            $this->splitCashAmount = '';
            $this->splitNoncashAmount = '';
            $this->paymentReference = '';
            $this->voucherCode = '';
            Notification::make()->title('Transaksi berhasil! Struk #'.($sale['number'] ?? ''))->success()->send();
            $this->loadPos();
        } catch (\Throwable $e) {
            Notification::make()->title('Pembayaran gagal diproses')->body($e->getMessage())->danger()->send();
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('open_shift')
                ->label('Buka Shift Kasir')
                ->icon(Heroicon::OutlinedPlayCircle)
                ->modalHeading('Buka Shift Laci Kasir')
                ->schema([
                    TextInput::make('opening_cash')->label('Modal Awal Laci (Rp)')->numeric()->integer()->minValue(0)->prefix('Rp')->default(100000)->required(),
                    TextInput::make('device_name')->label('Nama Perangkat / Meja Kasir')->default('Web Filament POS')->required(),
                    TextInput::make('opening_note')->label('Catatan Pembukaan')->maxLength(255),
                ])
                ->action(function (array $data): void {
                    try {
                        app(Backend::class)->request('POST', "stores/{$this->store}/shifts", [
                            'operation_id' => (string) Str::uuid(),
                            'device_name' => $data['device_name'],
                            'opening_cash' => (int) $data['opening_cash'],
                            'opening_note' => $data['opening_note'] ?? '',
                        ]);
                        Notification::make()->title('Shift kasir dibuka')->success()->send();
                        $this->loadPos();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Gagal membuka shift')->body($e->getMessage())->danger()->send();
                    }
                })
                ->visible(fn (): bool => $this->posContext !== null && empty($this->posContext['shift'])),
            Action::make('close_shift')
                ->label('Tutup Shift (Blind Close)')
                ->color('warning')
                ->icon(Heroicon::OutlinedLockClosed)
                ->modalHeading('Tutup Shift Kasir (Hitung Fisik Laci)')
                ->schema([
                    TextInput::make('actual_cash')->label('Total Uang Tunai Fisik di Laci (Rp)')->numeric()->integer()->minValue(0)->prefix('Rp')->required(),
                    TextInput::make('closing_note')->label('Catatan Penutupan Shift')->required(),
                ])
                ->action(function (array $data): void {
                    $shiftId = $this->posContext['shift']['id'] ?? null;
                    $version = (int) ($this->posContext['shift']['version'] ?? 1);
                    if (! $shiftId) {
                        return;
                    }
                    try {
                        app(Backend::class)->request('POST', "shifts/{$shiftId}/close", [
                            'operation_id' => (string) Str::uuid(),
                            'version' => $version,
                            'actual_cash' => (int) $data['actual_cash'],
                            'closing_note' => $data['closing_note'],
                        ]);
                        Notification::make()->title('Shift kasir berhasil ditutup')->success()->send();
                        $this->loadPos();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Gagal menutup shift')->body($e->getMessage())->danger()->send();
                    }
                })
                ->visible(fn (): bool => ! empty($this->posContext['shift'])),
        ];
    }
}
