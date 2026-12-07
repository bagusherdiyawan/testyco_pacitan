<?php

namespace Tests\Feature;

use App\Filament\Pages\PosCashierPage;
use App\Filament\Pages\ReceiptHistoryPage;
use App\Filament\Pages\StockControlPage;
use App\Filament\Pages\StoreOperationsPage;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/** Pins the exact field names and values the API validates for the write forms. */
class FilamentWritePayloadTest extends TestCase
{
    /** @var array<int, array{0: string, 1: array<string, mixed>}> */
    private array $posts = [];

    private int $payStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withSession(['api_token' => 'T']);
        Http::fake(fn (Request $r) => $this->api($r));
    }

    private function api(Request $r): mixed
    {
        $path = explode('?', explode('/api/v1/', $r->url())[1])[0];
        if ($r->method() === 'POST') {
            $this->posts[] = [$path, $r->data()];
            if ($path === 'sales/intents/I1/pay' && $this->payStatus !== 200) {
                return Http::response(['message' => 'gagal'], $this->payStatus);
            }

            return Http::response(['data' => ['id' => $path === 'stores/S1/sales/intents' ? 'I1' : 'OK', 'number' => 'POS-9', 'total_amount' => 5000]]);
        }
        $page = fn (array $rows) => Http::response(['data' => $rows, 'last_page' => 1]);

        return match ($path) {
            'stores' => $page([
                ['id' => 'S1', 'name' => 'Booth A', 'active' => true, 'organization_id' => 'O1'],
                ['id' => 'S2', 'name' => 'Booth B', 'active' => true, 'organization_id' => 'O1'],
            ]),
            'stores/S1/pos/context' => Http::response(['data' => ['shift' => ['id' => 'SH', 'version' => 3, 'device_name' => 'Meja'], 'pending_intents' => []]]),
            'stores/S1/operations-context' => Http::response(['data' => ['active' => true, 'order_kind' => 'wholesale', 'can_order' => true, 'can_manage_stock' => true, 'can_process_stock' => true]]),
            'stores/S1/catalog' => $page([
                ['id' => 'L1', 'sku' => 'AYAM', 'name' => 'Ayam', 'pack_size' => 10, 'condition' => 'frozen', 'retail_price' => 5000, 'active' => true],
                ['id' => 'L2', 'sku' => 'AYAM-5', 'name' => 'Ayam kecil', 'pack_size' => 5, 'condition' => 'frozen'],
            ]),
            'stores/S1/supply-catalog' => $page([['id' => 'C1', 'sku' => 'AYAM', 'name' => 'Ayam pusat', 'pack_size' => 10, 'condition' => 'frozen', 'wholesale_price' => 1]]),
            'stores/S1/inventory/batches' => $page([['id' => 'B1', 'product_id' => 'L1', 'product_name' => 'Ayam', 'batch_code' => 'X', 'pack_size' => 10, 'stock_revision' => 2, 'usable_pieces' => 30, 'ready_pieces' => 8]]),
            'stores/S1/sales' => Http::response(['store' => ['id' => 'S1'], 'scope' => 'store', 'total' => 1, 'data' => [
                ['id' => 'SALE1', 'store_id' => 'S1', 'number' => 'POS-0001', 'total_amount' => 19000, 'discount_amount' => 0, 'payment_method' => 'qris_manual', 'sold_at' => '2026-12-05T01:00:00Z'],
            ]]),
            default => $page([]),
        };
    }

    private function body(string $path): array
    {
        foreach ($this->posts as [$p, $body]) {
            if ($p === $path) {
                return $body;
            }
        }
        $this->fail("Tidak ada POST ke {$path}");
    }

    private function paths(): array
    {
        return array_column($this->posts, 0);
    }

    /** @param array<string, mixed> $data */
    private function submit(Testable $page, string|TestAction $action, array $data): void
    {
        $page->mountAction($action);
        foreach ($data as $key => $value) {
            $page->set("mountedActions.0.data.{$key}", $value);
        }
        $page->callMountedAction()->assertHasNoActionErrors();
    }

    private function cashier(): Testable
    {
        return Livewire::test(PosCashierPage::class, ['store' => 'S1'])->call('addToCart', 'L1');
    }

    public function test_qris_checkout_uses_the_api_payment_method(): void
    {
        $this->cashier()->assertSeeHtml('value="qris_manual"')->assertDontSeeHtml('value="qris"')
            ->set('paymentMethod', 'qris_manual')->set('paymentReference', 'QR1')->call('checkout');

        $body = $this->body('sales/intents/I1/pay');
        $this->assertSame('qris_manual', $body['payment_method']);
        $this->assertSame(5000, $body['verified_amount']);
    }

    public function test_short_cash_cancels_the_draft_instead_of_leaving_it_open(): void
    {
        $this->cashier()->set('cashReceived', '1')->call('checkout')->assertSet('pendingPayment', null);

        $this->assertSame(['stores/S1/sales/intents', 'sales/intents/I1/cancel'], $this->paths());
    }

    public function test_rejected_payment_cancels_the_draft(): void
    {
        $this->payStatus = 409;

        $this->cashier()->set('cashReceived', '5000')->call('checkout')->assertSet('pendingPayment', null);

        $this->assertSame(['stores/S1/sales/intents', 'sales/intents/I1/pay', 'sales/intents/I1/cancel'], $this->paths());
    }

    public function test_unknown_payment_result_is_retried_with_the_same_operation(): void
    {
        $this->payStatus = 503;
        $page = $this->cashier()->set('cashReceived', '5000')->call('checkout')->assertNotSet('pendingPayment', null);
        $page->call('checkout');
        $this->payStatus = 200;
        $page->call('retryPayment')->assertSet('pendingPayment', null)->assertSet('cart', []);

        $this->assertSame(['stores/S1/sales/intents', 'sales/intents/I1/pay', 'sales/intents/I1/pay'], $this->paths());
        $this->assertSame($this->posts[1][1]['operation_id'], $this->posts[2][1]['operation_id']);
    }

    public function test_close_shift_sends_the_counted_cash(): void
    {
        $this->submit(Livewire::test(PosCashierPage::class, ['store' => 'S1']), 'close_shift', ['actual_cash' => 125000, 'closing_note' => 'ok']);

        $this->assertSame(125000, $this->body('shifts/SH/close')['counted_cash']);
    }

    public function test_receipt_history_shows_number_total_and_method(): void
    {
        Livewire::test(ReceiptHistoryPage::class, ['store' => 'S1'])->assertSee('POS-0001')->assertSee('Rp 19.000')->assertSee('QRIS');
    }

    public function test_supply_order_sends_supplier_and_local_products(): void
    {
        $page = Livewire::test(StoreOperationsPage::class, ['store' => 'S1']);
        $this->assertSame(['L1'], array_keys($page->instance()->localCandidates('C1')));
        $this->assertSame('L1', $page->instance()->defaultLocalProduct('C1'));

        $this->submit($page, 'new_order', ['delivery_mode' => 'delivery', 'lines' => [['supplier_product_id' => 'C1', 'local_product_id' => 'L1', 'quantity_packs' => 2]]]);

        $this->assertSame([['supplier_product_id' => 'C1', 'local_product_id' => 'L1', 'quantity_packs' => 2]], $this->body('stores/S1/orders')['lines']);
    }

    public function test_booth_transfer_sends_batch_lines_in_packs(): void
    {
        $this->submit(Livewire::test(StockControlPage::class, ['store' => 'S1']), 'transfer_booth', ['to_store_id' => 'S2', 'batch_id' => 'B1', 'packs' => 2, 'note' => 'x']);

        $body = $this->body('organizations/O1/inventory/transfers');
        $this->assertSame([['batch_id' => 'B1', 'packs' => 2]], $body['lines']);
        $this->assertSame('S1', $body['from_store_id']);
        $this->assertTrue($body['instant_receive']);
    }

    public function test_booth_utility_uses_the_api_field_names(): void
    {
        $this->submit(Livewire::test(StockControlPage::class, ['store' => 'S1']), 'record_utility', ['kind' => 'lpg', 'quantity' => 1, 'unit' => 'tabung', 'amount' => 22000, 'cash_account' => 'kas_kecil']);

        $body = $this->body('stores/S1/utilities');
        $this->assertSame('lpg', $body['utility_type']);
        $this->assertSame('1 tabung', $body['quantity_label']);
        $this->assertSame(22000, $body['cost_amount']);
    }

    public function test_non_sale_release_sends_purpose_and_keeps_the_recipient(): void
    {
        $this->submit(Livewire::test(StockControlPage::class, ['store' => 'S1']), TestAction::make('release_non_sale')->table('B1'), ['purpose' => 'staff_meal', 'bucket' => 'ready', 'quantity_pieces' => 1, 'recipient' => 'Budi', 'note' => 'makan']);

        $body = $this->body('stores/S1/inventory/releases');
        $this->assertSame('staff_meal', $body['purpose']);
        $this->assertSame('Penerima: Budi · makan', $body['note']);
    }
}
