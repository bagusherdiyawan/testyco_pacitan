<?php

namespace App\Modules\Sales\Presentation;

use App\Modules\Consumables\Application\ConsumableBook;
use App\Modules\Consumables\ConsumablesServiceProvider;
use App\Modules\Sales\Application\CashCheckout;
use App\Modules\Sales\Application\ReceiptHistory;
use App\Modules\Sales\Infrastructure\Sale;
use App\Modules\Sales\Infrastructure\SaleIntent;
use App\Modules\Shifts\Application\PosAccess;
use App\Modules\Shifts\Application\ShiftBook;
use App\Modules\Shifts\Infrastructure\CashMovementRequest;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class PosController
{
    public function __construct(private PosAccess $access, private ShiftBook $shifts, private CashCheckout $checkout) {}

    private function run(\Closure $work): mixed
    {
        try {
            return $work();
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['amount' => $e->getMessage()]);
        }
    }

    public function context(Request $r, string $store): mixed
    {
        $s = $this->access->store($r->user(), $store, false);
        $shift = $this->shifts->active($r->user(), $store);
        $canManage = $this->access->canManage($r->user(), $s->organization_id);

        $consumablesEnabled = app()->getProvider(ConsumablesServiceProvider::class)
            ? app(ConsumableBook::class)->hasActiveRules($s->organization_id)
            : false;

        $presentedShift = $shift ? $this->shifts->presentForViewer($shift->toArray(), $canManage) : null;
        $blockingOpenShift = $shift ? null : $this->shifts->blockingOpenShift($store, $r->user()->id);
        $handover = $shift ? null : $this->shifts->latestHandover($store);
        $pendingRequests = $shift
            ? CashMovementRequest::where('cash_shift_id', $shift->id)->where('status', 'pending')->orderByDesc('id')->get()->toArray()
            : [];

        return [
            'data' => [
                'store' => $s,
                'can_manage' => $canManage,
                'consumables_enabled' => $consumablesEnabled,
                'shift' => $presentedShift,
                'blocking_open_shift' => $blockingOpenShift,
                'handover' => $handover,
                'pending_cash_requests' => $pendingRequests,
                'movement_categories' => ShiftBook::MOVEMENT_CATEGORIES,
                'pending_intents' => $shift ? SaleIntent::where('cash_shift_id', $shift->id)->where('status', 'pending')->orderByDesc('id')->get(['id', 'status', 'total_amount', 'created_at']) : [],
                'recent_sales' => Sale::where('store_id', $store)->where('cashier_id', $r->user()->id)->orderByDesc('id')->limit(20)->get(['id', 'number', 'total_amount', 'sold_at']),
            ],
        ];
    }

    private function lineRules(): array
    {
        return ['lines' => 'required|array|min:1|max:100', 'lines.*.product_id' => 'required|ulid|distinct', 'lines.*.unit' => 'required|in:piece,portion,pack', 'lines.*.quantity' => 'required|integer|min:1|max:10000', 'lines.*.modifier_ids' => 'sometimes|array|max:20', 'lines.*.modifier_ids.*' => 'required|ulid', 'lines.*.item_note' => 'sometimes|nullable|string|max:255', 'lines.*.allocations' => 'required|array|min:1|max:100', 'lines.*.allocations.*.batch_id' => 'required|ulid', 'lines.*.allocations.*.bucket' => 'required|in:usable,opened,ready', 'lines.*.allocations.*.component_product_id' => 'nullable|ulid', 'lines.*.allocations.*.quantity' => 'required|integer|min:1|max:10000'];
    }

    public function create(Request $r, string $store): mixed
    {
        $v = $r->validate(['operation_id' => 'required|uuid', 'shift_id' => 'required|ulid', 'voucher_code' => 'nullable|string|max:60', 'service_type' => 'nullable|in:dine_in,takeaway', 'channel' => 'sometimes|in:direct,gofood,grabfood,shopeefood', 'platform_commission_bps' => 'sometimes|integer|min:0|max:5000', ...$this->lineRules()]);

        return $this->run(fn () => response()->json(['data' => $this->checkout->create($r->user(), $store, $v)], 201));
    }

    public function intent(Request $r, string $intent): mixed
    {
        $record = SaleIntent::findOrFail($intent);
        $s = $this->access->store($r->user(), $record->store_id, false);
        abort_unless((int) $record->cashier_id === $r->user()->id || $this->access->canManage($r->user(), $s->organization_id), 403);
        $sale = Sale::where('sale_intent_id', $intent)->first();

        return ['data' => ['intent' => $record, 'sale' => $sale ? $this->checkout->receipt($sale->id) : null, 'is_owner' => (int) $record->cashier_id === $r->user()->id]];
    }

    public function pay(Request $r, string $intent): mixed
    {
        $v = $r->validate([
            'operation_id' => 'required|uuid',
            'payment_method' => 'required|in:cash,bank_transfer,qris_manual,split',
            'cash_received' => 'required_if:payment_method,cash|nullable|integer|min:0|max:1000000000000',
            'payment_reference' => 'required_if:payment_method,bank_transfer,qris_manual|nullable|string|max:160',
            'verified' => 'required_if:payment_method,bank_transfer,qris_manual|boolean',
            'verified_amount' => 'required_if:payment_method,bank_transfer,qris_manual|nullable|integer|min:0|max:1000000000000',
            'payments' => 'required_if:payment_method,split|array|min:2|max:4',
            'payments.*.method' => 'required_with:payments|in:cash,bank_transfer,qris_manual',
            'payments.*.amount' => 'required_with:payments|integer|min:1|max:1000000000000',
            'payments.*.reference' => 'nullable|string|max:160',
            'payments.*.verified' => 'sometimes|boolean',
        ]);

        return $this->run(fn () => ['data' => $this->checkout->pay($r->user(), $intent, $v)]);
    }

    public function cancel(Request $r, string $intent): mixed
    {
        $v = $r->validate(['operation_id' => 'required|uuid', 'reason' => 'required|string|max:2000']);

        return ['data' => $this->checkout->cancel($r->user(), $intent, $v)];
    }

    public function sales(Request $r, string $store): mixed
    {
        $v = $r->validate([
            'page' => 'sometimes|integer|min:1',
            'q' => 'nullable|string|max:100',
            'from' => ['nullable', 'required_with:to', 'string', 'date', 'regex:/(Z|[+-][0-9]{2}:[0-9]{2})$/'],
            'to' => ['nullable', 'required_with:from', 'string', 'date', 'after:from', 'regex:/(Z|[+-][0-9]{2}:[0-9]{2})$/'],
        ]);

        return response()->json(app(ReceiptHistory::class)->read($r->user(), $store, $v))
            ->header('Cache-Control', 'private, no-store');
    }

    public function receipt(Request $r, string $sale): mixed
    {
        $record = Sale::findOrFail($sale);
        $s = $this->access->store($r->user(), $record->store_id, false);
        abort_unless((int) $record->cashier_id === $r->user()->id || $this->access->canManage($r->user(), $s->organization_id), 403);

        return ['data' => $this->checkout->receipt($sale)];
    }

    public function summary(Request $r, string $store): mixed
    {
        $this->access->manager($r->user(), $store, false);
        $v = $r->validate(['from' => ['required', 'string', 'date', 'regex:/(Z|[+-][0-9]{2}:[0-9]{2})$/'], 'to' => ['required', 'string', 'date', 'after:from', 'regex:/(Z|[+-][0-9]{2}:[0-9]{2})$/']]);
        $from = CarbonImmutable::parse($v['from'])->utc();
        $to = CarbonImmutable::parse($v['to'])->utc();
        abort_if($to->timestamp - $from->timestamp > 31 * 86400, 422, 'Rentang laporan maksimal 31 hari.');
        $q = Sale::where('store_id', $store)->where('payment_method', 'cash')->where('sold_at', '>=', $from)->where('sold_at', '<', $to);

        return ['data' => ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String(), 'transaction_count' => (clone $q)->count(), 'gross_sales' => (int) (clone $q)->sum('subtotal'), 'discount_amount' => (int) (clone $q)->sum('discount_amount'), 'net_sales' => (int) (clone $q)->sum('total_amount'), 'cash_sales' => (int) (clone $q)->sum('total_amount'), 'currency' => 'IDR']];
    }
}
