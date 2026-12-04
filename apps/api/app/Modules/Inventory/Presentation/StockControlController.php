<?php

namespace App\Modules\Inventory\Presentation;

use App\Modules\Catalog\Application\BundlePricing;
use App\Modules\Catalog\Infrastructure\Product;
use App\Modules\Identity\Application\Access;
use App\Modules\Inventory\Application\BoothUtilityWorkflow;
use App\Modules\Inventory\Application\RepackWorkflow;
use App\Modules\Inventory\Application\StockAccess;
use App\Modules\Inventory\Application\StockControl;
use App\Modules\Inventory\Application\StockReleaseWorkflow;
use App\Modules\Inventory\Application\StoreTransferWorkflow;
use App\Modules\Inventory\Infrastructure\InventoryBatch;
use App\Modules\Inventory\Infrastructure\InventoryCount;
use App\Modules\Inventory\Infrastructure\InventoryProcess;
use App\Modules\Inventory\Infrastructure\QuarantineRelease;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class StockControlController
{
    public function __construct(
        private StockAccess $access,
        private StockControl $control,
        private RepackWorkflow $repackWorkflow,
        private StockReleaseWorkflow $releases,
        private StoreTransferWorkflow $transfers,
        private BoothUtilityWorkflow $utilities,
    ) {}

    public function context(Request $r, string $store): mixed
    {
        $s = $this->access->processStaff($r->user(), $store);
        $isStaff = $this->access->isStaff($r->user(), $s);

        return ['data' => ['store_id' => $s->id, 'store_name' => $s->name, 'active' => $s->active, 'can_process' => $s->active, 'can_repack' => $s->active && $isStaff, 'can_propose' => $s->active && $isStaff, 'can_review' => $s->active && $this->access->canReview($r->user(), $s)]];
    }

    public function repackProducts(Request $r, string $store): mixed
    {
        $s = $this->access->staff($r->user(), $store);
        $products = Product::where('organization_id', $s->organization_id)
            ->where('active', true)
            ->orderBy('name')
            ->get()
            ->filter(fn (Product $p) => ! BundlePricing::recipe($p->id))
            ->map(fn (Product $p) => $p->only(['id', 'sku', 'name', 'condition', 'pack_size']))
            ->values();

        return ['data' => $products];
    }

    public function repack(Request $r, string $store): mixed
    {
        $v = $r->validate([
            'operation_id' => 'required|uuid',
            'source_batch_id' => 'required|ulid',
            'expected_revision' => 'required|integer|min:0',
            'source_bucket' => 'sometimes|in:usable,opened',
            'source_packs' => 'required_if:source_bucket,usable|nullable|integer|min:1|max:1000000',
            'source_pieces' => 'required_if:source_bucket,opened|nullable|integer|min:1|max:10000000',
            'target_product_id' => 'required|ulid',
            'target_packs' => 'required|integer|min:1|max:1000000',
            'waste_pieces' => 'sometimes|integer|min:0|max:10000000',
            'packaging_cost' => 'sometimes|integer|min:0|max:1000000000000',
            'target_batch_code' => 'sometimes|nullable|string|max:80',
            'note' => 'required|string|max:2000',
        ]);
        if (! isset($v['source_bucket'])) {
            $v['source_bucket'] = 'usable';
            if (empty($v['source_packs'])) {
                throw ValidationException::withMessages(['source_packs' => 'Jumlah kemasan yang dibongkar wajib diisi.']);
            }
        }
        try {
            $result = $this->repackWorkflow->repack($r->user(), $store, $v);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['repack' => $e->getMessage()]);
        }

        return response()->json(['data' => $result], 201);
    }

    public function processes(Request $r, string $store): mixed
    {
        $this->access->processStaff($r->user(), $store);

        return InventoryProcess::where('store_id', $store)->with('batch')->orderByDesc('id')->paginate(50);
    }

    public function counts(Request $r, string $store): mixed
    {
        $s = $this->access->staff($r->user(), $store);
        $reviewer = $this->access->canReview($r->user(), $s);

        return InventoryCount::where('store_id', $store)->with('batch')->orderByDesc('id')->paginate(50)->through(function ($count) use ($r, $s, $reviewer) {
            $stale = $count->status === 'pending' && $count->snapshot_revision !== $count->batch->stock_revision;

            return [...$count->toArray(), 'is_stale' => $stale, 'can_review' => $s->active && $reviewer && (int) $count->created_by !== $r->user()->id && $count->status === 'pending', 'can_cancel' => $s->active && (int) $count->created_by === $r->user()->id && $count->status === 'pending'];
        });
    }

    public function process(Request $r, string $store): mixed
    {
        $v = $r->validate([
            'operation_id' => 'required|uuid',
            'batch_id' => 'required|ulid',
            'expected_revision' => 'required|integer|min:0',
            'kind' => 'required|in:open,cook,return_cooked',
            'quantity_packs' => 'required_if:kind,open|prohibited_unless:kind,open|integer|min:1|max:10000',
            'input_pieces' => 'required_if:kind,cook|prohibited_unless:kind,cook|integer|min:1|max:100000000',
            'output_pieces' => 'required_if:kind,cook|prohibited_unless:kind,cook|integer|min:0|max:100000000',
            'return_pieces' => 'required_if:kind,return_cooked|prohibited_unless:kind,return_cooked|integer|min:0|max:100000000',
            'waste_pieces' => 'required_if:kind,return_cooked|prohibited_unless:kind,return_cooked|integer|min:0|max:100000000',
            'condition_status' => 'sometimes|nullable|in:chiller_ok,damaged_waste,mixed',
            'reason' => 'required|string|max:2000',
        ]);
        try {
            $result = $this->control->process($r->user(), $store, $v);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['quantity' => $e->getMessage()]);
        }

        return response()->json(['data' => $result], 201);
    }

    public function releasesList(Request $r, string $store): mixed
    {
        return response()->json(['data' => $this->releases->list($r->user(), $store)])->header('Cache-Control', 'private, no-store');
    }

    public function releaseStock(Request $r, string $store): mixed
    {
        $v = $r->validate([
            'operation_id' => 'required|uuid',
            'batch_id' => 'required|ulid',
            'expected_revision' => 'required|integer|min:0',
            'purpose' => 'required|in:sample_promo,staff_meal,owner_draw',
            'bucket' => 'required|in:usable,opened,ready',
            'quantity_pieces' => 'required|integer|min:1|max:10000000',
            'note' => 'required|string|max:2000',
        ]);

        return response()->json(['data' => $this->releases->release($r->user(), $store, $v)], 201)->header('Cache-Control', 'private, no-store');
    }

    public function utilitiesList(Request $r, string $store): mixed
    {
        return response()->json($this->utilities->list($r->user(), $store))->header('Cache-Control', 'private, no-store');
    }

    public function recordUtility(Request $r, string $store): mixed
    {
        $v = $r->validate([
            'operation_id' => 'required|uuid',
            'shift_id' => 'nullable|ulid',
            'utility_type' => 'required|in:lpg,cooking_oil,other',
            'quantity_label' => 'required|string|max:80',
            'cost_amount' => 'required|integer|min:1|max:1000000000000',
            'cash_account' => 'sometimes|in:kas_besar,kas_kecil,bank',
            'recorded_on' => 'sometimes|date_format:Y-m-d',
            'note' => 'nullable|string|max:2000',
        ]);

        return response()->json(['data' => $this->utilities->record($r->user(), $store, $v)], 201)->header('Cache-Control', 'private, no-store');
    }

    public function transfersList(Request $r, string $organization): mixed
    {
        return response()->json(['data' => $this->transfers->list($r->user(), $organization)])->header('Cache-Control', 'private, no-store');
    }

    public function sendTransfer(Request $r, string $organization): mixed
    {
        $v = $r->validate([
            'operation_id' => 'required|uuid',
            'number' => 'nullable|string|max:80',
            'from_store_id' => 'required|ulid',
            'to_store_id' => 'required|ulid|different:from_store_id',
            'instant_receive' => 'sometimes|boolean',
            'lines' => 'required|array|min:1|max:50',
            'lines.*.batch_id' => 'required|ulid|distinct',
            'lines.*.packs' => 'required|integer|min:1|max:100000',
            'note' => 'nullable|string|max:2000',
        ]);

        return response()->json(['data' => $this->transfers->send($r->user(), $organization, $v)], 201)->header('Cache-Control', 'private, no-store');
    }

    public function receiveTransfer(Request $r, string $organization, string $transfer): mixed
    {
        $v = $r->validate([
            'operation_id' => 'required|uuid',
            'version' => 'required|integer|min:1',
            'note' => 'nullable|string|max:2000',
        ]);

        return response()->json(['data' => $this->transfers->receive($r->user(), $organization, $transfer, $v)])->header('Cache-Control', 'private, no-store');
    }

    public function expiringSoon(Request $r, string $organization): mixed
    {
        $role = app(Access::class)->role($r->user(), $organization)?->value;
        abort_unless($role !== null, 403);
        $days = min(30, max(1, (int) $r->query('days', 7)));
        $today = now('Asia/Jakarta')->format('Y-m-d');
        $cutoff = now('Asia/Jakarta')->addDays($days)->format('Y-m-d');
        $rows = DB::table('inventory_batches as b')
            ->join('stores as s', 's.id', '=', 'b.store_id')
            ->where('b.organization_id', $organization)
            ->whereDate('b.expires_on', '<=', $cutoff)
            ->whereRaw('(b.usable_pieces + b.opened_pieces + b.ready_pieces) > 0')
            ->orderBy('b.expires_on')
            ->orderBy('b.id')
            ->limit(100)
            ->get([
                'b.id', 'b.store_id', 's.name as store_name', 'b.sku', 'b.name as product_name',
                'b.batch_code', 'b.expires_on', 'b.usable_pieces', 'b.opened_pieces', 'b.ready_pieces',
            ])
            ->map(function ($x) use ($today) {
                $arr = (array) $x;
                $arr['expired'] = $arr['expires_on'] < $today;
                $arr['total_pieces'] = (int) $arr['usable_pieces'] + (int) $arr['opened_pieces'] + (int) $arr['ready_pieces'];

                return $arr;
            })->all();

        return response()->json(['days' => $days, 'cutoff' => $cutoff, 'count' => count($rows), 'data' => $rows])->header('Cache-Control', 'private, no-store');
    }

    public function propose(Request $r, string $store): mixed
    {
        $v = $r->validate(['operation_id' => 'required|uuid', 'batch_id' => 'required|ulid', 'expected_revision' => 'required|integer|min:0', 'purpose' => 'required|in:stocktake,waste', 'bucket' => 'required|in:usable,opened,ready,quarantined', 'counted_pieces' => 'required|integer|min:0|max:1000000000', 'reason' => 'required|string|max:2000']);

        return response()->json(['data' => $this->control->propose($r->user(), $store, $v)], 201);
    }

    public function review(Request $r, string $count, string $action): mixed
    {
        abort_unless(in_array($action, ['approve', 'reject', 'cancel'], true), 404);
        $v = $r->validate(['operation_id' => 'required|uuid', 'version' => 'required|integer|min:1', 'review_note' => 'required|string|max:2000']);

        return ['data' => $this->control->review($r->user(), $count, $action, $v)];
    }

    public function releases(Request $r, string $store): mixed
    {
        $s = $this->access->staff($r->user(), $store);
        $reviewer = $this->access->canReview($r->user(), $s);

        return QuarantineRelease::where('store_id', $store)->with('batch')->orderByDesc('id')->paginate(50)->through(function ($release) use ($r, $s, $reviewer) {
            $stale = $release->status === 'pending' && $release->snapshot_revision !== $release->batch->stock_revision;

            return [...$release->toArray(), 'is_stale' => $stale, 'can_review' => $s->active && $reviewer && (int) $release->created_by !== $r->user()->id && $release->status === 'pending', 'can_cancel' => $s->active && (int) $release->created_by === $r->user()->id && $release->status === 'pending'];
        });
    }

    public function proposeRelease(Request $r, string $store): mixed
    {
        $v = $r->validate(['operation_id' => 'required|uuid', 'batch_id' => 'required|ulid', 'expected_revision' => 'required|integer|min:0', 'target_bucket' => 'required|in:usable,opened', 'quantity_pieces' => 'required|integer|min:1|max:1000000000', 'reason' => 'required|string|max:2000']);

        return response()->json(['data' => $this->control->proposeRelease($r->user(), $store, $v)], 201);
    }

    public function reviewRelease(Request $r, string $release, string $action): mixed
    {
        abort_unless(in_array($action, ['approve', 'reject', 'cancel'], true), 404);
        $v = $r->validate(['operation_id' => 'required|uuid', 'version' => 'required|integer|min:1', 'review_note' => 'required|string|max:2000']);

        return ['data' => $this->control->reviewRelease($r->user(), $release, $action, $v)];
    }
}
