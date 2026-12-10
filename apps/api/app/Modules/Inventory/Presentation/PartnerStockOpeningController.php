<?php

namespace App\Modules\Inventory\Presentation;

use App\Modules\Inventory\Application\PartnerStockOpening;
use Illuminate\Http\Request;

final class PartnerStockOpeningController
{
    public function __construct(private PartnerStockOpening $openings) {}

    public function index(Request $r): mixed
    {
        $r->validate(['page' => 'sometimes|integer|min:1']);

        return response()->json($this->openings->list($r->user()))->header('Cache-Control', 'private, no-store');
    }

    public function propose(Request $r, string $store): mixed
    {
        $v = $r->validate([
            'operation_id' => 'required|uuid',
            'product_id' => 'required|ulid',
            'batch_code' => 'required|string|max:80',
            'expires_on' => 'required|date_format:Y-m-d',
            'quantity_packs' => 'required|integer|min:1|max:10000',
            'note' => 'required|string|max:2000',
        ]);

        return response()->json(['data' => $this->openings->propose($r->user(), $store, $v)], 201)->header('Cache-Control', 'private, no-store');
    }

    public function decide(Request $r, string $opening, string $action): mixed
    {
        $v = $r->validate([
            'operation_id' => 'required|uuid',
            'version' => 'required|integer|min:1',
            'note' => $action === 'reject' ? 'required|string|max:2000' : 'nullable|string|max:2000',
        ]);

        return response()->json(['data' => $this->openings->decide($r->user(), $opening, $action, $v)])->header('Cache-Control', 'private, no-store');
    }
}
