<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Infrastructure\Backend;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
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

    public string $splitNoncashMethod = 'qris_manual';

    public string $splitNoncashAmount = '';

    /** @var array<string, mixed>|null */
    public ?array $lastSale = null;

    /** Payment whose result is unknown; it is retried with the same operation id. @var array<string, mixed>|null */
    public ?array $pendingPayment = null;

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
        $this->pendingPayment = session('filament_pos_pending.'.$this->store);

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
        if ($this->pendingPayment) {
            Notification::make()->title('Selesaikan pembayaran yang belum pasti terlebih dahulu')->warning()->send();

            return;
        }

        $reference = trim($this->paymentReference);
        $cashPart = (int) preg_replace('/\D+/', '', $this->splitCashAmount);
        $noncashPart = (int) preg_replace('/\D+/', '', $this->splitNoncashAmount);
        if ($this->paymentMethod === 'split' && ($cashPart <= 0 || $noncashPart <= 0)) {
            Notification::make()->title('Isi bagian tunai dan non-tunai untuk pembayaran split')->danger()->send();

            return;
        }
        if ($this->paymentMethod !== 'cash' && $reference === '') {
            Notification::make()->title('Masukkan nomor referensi QRIS / transfer terverifikasi')->danger()->send();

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
            'platform_commission_bps' => $this->channel === 'direct' ? 0 : max(0, min(5000, (int) round(((float) $this->commissionPercent) * 100))),
        ];
        if (trim($this->voucherCode) !== '') {
            $intentPayload['voucher_code'] = trim($this->voucherCode);
        }

        try {
            $intent = app(Backend::class)->request('POST', "stores/{$this->store}/sales/intents", $intentPayload)->json('data');
        } catch (HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Notification::make()->title('Pembayaran gagal diproses')->body($e->getMessage())->danger()->send();
            $this->loadPos();

            return;
        }
        $total = (int) ($intent['total_amount'] ?? $this->cartTotal);

        $payPayload = [
            'operation_id' => (string) Str::uuid(),
            'payment_method' => $this->paymentMethod,
        ];
        $problem = null;
        if ($this->paymentMethod === 'cash') {
            $cash = (int) preg_replace('/\D+/', '', $this->cashReceived);
            if ($cash < $total) {
                $problem = 'Uang tunai diterima kurang dari total tagihan (Rp '.number_format($total, 0, ',', '.').')';
            }
            $payPayload['cash_received'] = $cash;
        } elseif ($this->paymentMethod === 'split') {
            if (($cashPart + $noncashPart) !== $total) {
                $problem = 'Total split tunai + non-tunai harus sama persis dengan tagihan (Rp '.number_format($total, 0, ',', '.').')';
            }
            $payPayload['payments'] = [
                ['method' => 'cash', 'amount' => $cashPart],
                ['method' => $this->splitNoncashMethod, 'amount' => $noncashPart, 'reference' => $reference, 'verified' => true],
            ];
        } else {
            $payPayload['payment_reference'] = $reference;
            $payPayload['verified'] = true;
            $payPayload['verified_amount'] = $total;
        }

        // An unpaid draft blocks closing the shift, so never leave one behind.
        if ($problem !== null) {
            $this->cancelIntent($intent['id']);
            Notification::make()->title($problem)->danger()->send();
            $this->loadPos();

            return;
        }

        $this->submitPayment(['intent_id' => $intent['id'], 'total' => $total, 'payload' => $payPayload]);
    }

    public function retryPayment(): void
    {
        $pending = session('filament_pos_pending.'.$this->store);
        if (is_array($pending)) {
            $this->submitPayment($pending);
        }
    }

    public function cancelDraft(string $intentId): void
    {
        if (! $this->cancelIntent($intentId)) {
            Notification::make()->title('Draft tidak dapat dibatalkan')->body('Mungkin sudah dibayar atau milik kasir lain. Periksa Riwayat Struk.')->danger()->send();
            $this->loadPos();

            return;
        }
        if (($this->pendingPayment['intent_id'] ?? null) === $intentId) {
            session()->forget('filament_pos_pending.'.$this->store);
        }
        Notification::make()->title('Draft pembayaran dibatalkan')->success()->send();
        $this->loadPos();
    }

    /** @param array{intent_id: string, total: int, payload: array<string, mixed>} $pending */
    private function submitPayment(array $pending): void
    {
        $slot = 'filament_pos_pending.'.$this->store;
        session()->put($slot, $pending);

        try {
            $sale = app(Backend::class)->request('POST', "sales/intents/{$pending['intent_id']}/pay", $pending['payload'])->json('data');
            if (! is_array($sale) || ! isset($sale['id'])) {
                throw new \UnexpectedValueException('Respons pembayaran tidak valid.');
            }
        } catch (HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $rejected = $e instanceof ValidationException
                || ($e instanceof HttpExceptionInterface && $e->getStatusCode() < 500 && ! in_array($e->getStatusCode(), [408, 429], true));
            if ($rejected && $this->cancelIntent($pending['intent_id'])) {
                session()->forget($slot);
                Notification::make()->title('Pembayaran ditolak')->body($e->getMessage())->danger()->send();
            } else {
                Notification::make()->title('Hasil pembayaran belum pasti')->body('Gunakan "Ulangi Pembayaran" agar penjualan tidak tercatat dua kali.')->warning()->send();
            }
            $this->loadPos();

            return;
        }

        session()->forget($slot);
        $this->lastSale = $sale;
        $this->cart = [];
        $this->cashReceived = '';
        $this->splitCashAmount = '';
        $this->splitNoncashAmount = '';
        $this->paymentReference = '';
        $this->voucherCode = '';
        Notification::make()->title('Transaksi berhasil! Struk #'.($sale['number'] ?? ''))->success()->send();
        $this->loadPos();
    }

    private function cancelIntent(string $intentId): bool
    {
        try {
            app(Backend::class)->request('POST', "sales/intents/{$intentId}/cancel", [
                'operation_id' => (string) Str::uuid(),
                'reason' => 'Pembayaran tidak diselesaikan di kasir web.',
            ]);

            return true;
        } catch (HttpResponseException $e) {
            throw $e;
        } catch (\Throwable) {
            return false;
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
                            'counted_cash' => (int) $data['actual_cash'],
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
