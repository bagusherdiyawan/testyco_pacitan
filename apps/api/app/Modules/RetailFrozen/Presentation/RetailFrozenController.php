<?php

namespace App\Modules\RetailFrozen\Presentation;

use App\Modules\RetailFrozen\Application\RetailFrozenWorkflow;
use Illuminate\Http\Request;

final class RetailFrozenController
{
    public function __construct(private RetailFrozenWorkflow $workflow) {}

    public function context(Request $r, string $organization): mixed
    {
        return response()->json($this->workflow->context($r->user(), $organization))
            ->header('Cache-Control', 'private, no-store');
    }

    public function saveCustomer(Request $r, string $organization): mixed
    {
        $v = $r->validate([
            'operation_id' => 'required|uuid',
            'id' => 'nullable|ulid',
            'version' => 'nullable|integer|min:1',
            'name' => 'required|string|max:160',
            'phone' => 'nullable|string|max:60',
            'address' => 'nullable|string|max:1000',
            'default_scheme' => 'required|in:consignment,buyout,credit',
            'credit_days' => 'nullable|integer|min:0|max:365',
            'notes' => 'nullable|string|max:2000',
            'active' => 'sometimes|boolean',
        ]);

        return response()->json(['data' => $this->workflow->saveCustomer($r->user(), $organization, $v)], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function saveVolumeTier(Request $r, string $organization): mixed
    {
        $v = $r->validate([
            'operation_id' => 'required|uuid',
            'product_id' => 'required|ulid',
            'min_packs' => 'required|integer|min:1|max:100000',
            'unit_price' => 'required|integer|min:0|max:1000000000',
            'active' => 'sometimes|boolean',
        ]);

        return response()->json(['data' => $this->workflow->saveVolumeTier($r->user(), $organization, $v)], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function createTransaction(Request $r, string $organization): mixed
    {
        $v = $r->validate([
            'operation_id' => 'required|uuid',
            'store_id' => 'required|ulid',
            'customer_id' => 'required|ulid',
            'number' => 'required|string|max:80',
            'scheme' => 'required|in:consignment,buyout,credit',
            'sent_on' => 'required|date_format:Y-m-d',
            'due_on' => 'nullable|date_format:Y-m-d|after_or_equal:sent_on',
            'lines' => 'required|array|min:1|max:50',
            'lines.*.batch_id' => 'required|ulid|distinct',
            'lines.*.packs' => 'required|integer|min:1|max:100000',
            'lines.*.unit_price' => 'nullable|integer|min:0|max:1000000000',
            'initial_paid_amount' => 'nullable|integer|min:0|max:1000000000000',
            'payment_method' => 'nullable|in:cash,bank_transfer',
            'cash_account' => 'nullable|in:kas_besar,kas_kecil,bank',
            'payment_reference' => 'nullable|string|max:160',
            'note' => 'nullable|string|max:2000',
        ]);

        return response()->json(['data' => $this->workflow->createTransaction($r->user(), $organization, $v)], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function reconcile(Request $r, string $organization, string $transaction): mixed
    {
        $v = $r->validate([
            'operation_id' => 'required|uuid',
            'version' => 'required|integer|min:1',
            'reconciled_on' => 'required|date_format:Y-m-d',
            'lines' => 'required|array|min:1|max:50',
            'lines.*.batch_id' => 'required|ulid|distinct',
            'lines.*.remaining_packs' => 'required|integer|min:0|max:100000',
            'lines.*.returned_packs' => 'nullable|integer|min:0|max:100000',
            'collected_amount' => 'nullable|integer|min:0|max:1000000000000',
            'method' => 'nullable|in:cash,bank_transfer',
            'cash_account' => 'nullable|in:kas_besar,kas_kecil,bank',
            'reference' => 'nullable|string|max:160',
            'note' => 'nullable|string|max:2000',
        ]);

        return response()->json(['data' => $this->workflow->reconcile($r->user(), $organization, $transaction, $v)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function recordPayment(Request $r, string $organization, string $transaction): mixed
    {
        $v = $r->validate([
            'operation_id' => 'required|uuid',
            'version' => 'required|integer|min:1',
            'amount' => 'required|integer|min:1|max:1000000000000',
            'method' => 'required|in:cash,bank_transfer',
            'cash_account' => 'nullable|in:kas_besar,kas_kecil,bank',
            'reference' => 'required|string|max:160',
            'paid_on' => 'required|date_format:Y-m-d',
            'note' => 'nullable|string|max:2000',
        ]);

        return response()->json(['data' => $this->workflow->recordPayment($r->user(), $organization, $transaction, $v)])
            ->header('Cache-Control', 'private, no-store');
    }
}
