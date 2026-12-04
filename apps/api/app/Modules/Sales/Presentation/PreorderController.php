<?php

namespace App\Modules\Sales\Presentation;

use App\Modules\Sales\Application\PreorderWorkflow;
use Illuminate\Http\Request;

final class PreorderController
{
    public function __construct(private PreorderWorkflow $workflow) {}

    public function index(Request $r, string $organization): mixed
    {
        return response()->json($this->workflow->listPreorders($r->user(), $organization))->header('Cache-Control', 'private, no-store');
    }

    public function create(Request $r, string $organization): mixed
    {
        $v = $r->validate([
            'operation_id' => 'required|uuid',
            'store_id' => 'required|ulid',
            'number' => 'nullable|string|max:80',
            'customer_name' => 'required|string|max:120',
            'customer_phone' => 'nullable|string|max:40',
            'pickup_on' => 'required|date_format:Y-m-d',
            'lines' => 'required|array|min:1|max:50',
            'lines.*.product_id' => 'nullable|ulid',
            'lines.*.name' => 'required|string|max:160',
            'lines.*.quantity' => 'required|integer|min:1|max:10000',
            'lines.*.unit_price' => 'required|integer|min:0|max:1000000000',
            'lines.*.note' => 'nullable|string|max:255',
            'deposit_amount' => 'sometimes|integer|min:0|max:1000000000000',
            'payment_method' => 'sometimes|in:cash,bank_transfer,qris_manual',
            'payment_reference' => 'nullable|string|max:160',
            'note' => 'nullable|string|max:2000',
        ]);

        return response()->json(['data' => $this->workflow->createPreorder($r->user(), $organization, $v)], 201)->header('Cache-Control', 'private, no-store');
    }

    public function pay(Request $r, string $organization, string $preorder): mixed
    {
        $v = $r->validate([
            'operation_id' => 'required|uuid',
            'version' => 'required|integer|min:1',
            'amount' => 'required|integer|min:1|max:1000000000000',
            'method' => 'required|in:cash,bank_transfer,qris_manual',
            'reference' => 'nullable|string|max:160',
            'paid_on' => 'sometimes|date_format:Y-m-d',
        ]);

        return response()->json(['data' => $this->workflow->recordPreorderPayment($r->user(), $organization, $preorder, $v)])->header('Cache-Control', 'private, no-store');
    }

    public function status(Request $r, string $organization, string $preorder): mixed
    {
        $v = $r->validate([
            'operation_id' => 'required|uuid',
            'version' => 'required|integer|min:1',
            'status' => 'required|in:ready,completed,cancelled',
        ]);

        return response()->json(['data' => $this->workflow->updatePreorderStatus($r->user(), $organization, $preorder, $v)])->header('Cache-Control', 'private, no-store');
    }

    public function modifiers(Request $r, string $organization): mixed
    {
        return response()->json($this->workflow->listModifiers($r->user(), $organization))->header('Cache-Control', 'private, no-store');
    }

    public function saveModifier(Request $r, string $organization): mixed
    {
        $v = $r->validate([
            'operation_id' => 'required|uuid',
            'name' => 'required|string|max:120',
            'price' => 'required|integer|min:0|max:1000000000',
            'active' => 'sometimes|boolean',
        ]);

        return response()->json(['data' => $this->workflow->saveModifier($r->user(), $organization, $v)], 201)->header('Cache-Control', 'private, no-store');
    }

    public function setChannelPrices(Request $r, string $organization, string $product): mixed
    {
        $v = $r->validate([
            'operation_id' => 'required|uuid',
            'channel_prices' => 'required|array',
            'channel_prices.gofood' => 'nullable|integer|min:0|max:1000000000',
            'channel_prices.grabfood' => 'nullable|integer|min:0|max:1000000000',
            'channel_prices.shopeefood' => 'nullable|integer|min:0|max:1000000000',
        ]);

        return response()->json(['data' => $this->workflow->setChannelPrices($r->user(), $organization, $product, $v)])->header('Cache-Control', 'private, no-store');
    }

    public function setMixMatch(Request $r, string $organization, string $product): mixed
    {
        $v = $r->validate([
            'operation_id' => 'required|uuid',
            'mix_total_pieces' => 'required|integer|min:1|max:500',
            'portion_equivalent' => 'sometimes|integer|min:0|max:100',
            'allowed_product_ids' => 'required|array|min:1|max:50',
            'allowed_product_ids.*' => 'required|ulid',
        ]);

        return response()->json(['data' => $this->workflow->setMixMatchRecipe($r->user(), $organization, $product, $v)], 201)->header('Cache-Control', 'private, no-store');
    }
}
