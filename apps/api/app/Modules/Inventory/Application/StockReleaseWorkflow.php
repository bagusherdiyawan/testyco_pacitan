<?php

namespace App\Modules\Inventory\Application;

use App\Models\User;
use App\Modules\Accounting\Application\AutomaticPosting;
use App\Modules\Commercial\Application\ConsignmentAutomation;
use App\Modules\Identity\Application\Audit;
use App\Modules\Inventory\Infrastructure\InventoryBatch;
use App\Shared\Application\Operations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Non-sale stock releases separated cleanly from spoilage/waste:
 * - sample_promo (Tester / Sample Gratis calon reseller)
 * - staff_meal (Konsumsi / Jatah Makan Karyawan)
 * - owner_draw (Prive / Pengambilan Pribadi Owner)
 */
final class StockReleaseWorkflow
{
    public const PURPOSES = ['sample_promo', 'staff_meal', 'owner_draw'];

    public function __construct(
        private StockAccess $access,
        private StockLedger $ledger,
        private Operations $ops,
    ) {}

    public function list(User $u, string $storeId): array
    {
        $store = $this->access->staff($u, $storeId);

        return DB::table('stock_releases as r')
            ->join('inventory_batches as b', 'b.id', '=', 'r.inventory_batch_id')
            ->where('r.store_id', $store->id)
            ->orderByDesc('r.id')
            ->limit(100)
            ->get(['r.*', 'b.sku', 'b.name as product_name', 'b.batch_code'])
            ->map(fn ($x) => (array) $x)
            ->all();
    }

    public function release(User $u, string $storeId, array $v): array
    {
        $store = $this->access->staff($u, $storeId, operating: true);

        return $this->ops->run($store->organization_id, $u->id, $v['operation_id'], 'inventory.release:'.$store->id, $v, function () use ($u, $store, $v) {
            $batch = InventoryBatch::where('store_id', $store->id)
                ->where('organization_id', $store->organization_id)
                ->lockForUpdate()
                ->findOrFail($v['batch_id']);

            abort_unless($batch->stock_revision === (int) $v['expected_revision'], 409, 'Revisi stok berubah. Muat ulang dahulu.');
            app(ConsignmentAutomation::class)->guardDispatch($batch->id);

            $bucket = (string) $v['bucket'];
            $purpose = (string) $v['purpose'];
            $qty = (int) $v['quantity_pieces'];
            if ($bucket === 'usable') {
                abort_unless($qty % $batch->pack_size === 0, 422, 'Pengeluaran dari stok segel wajib kelipatan isi kemasan ('.$batch->pack_size.' biji).');
            }

            $releaseId = (string) Str::ulid();
            $sourceType = 'stock_release_'.$purpose;
            $updated = $this->ledger->apply($batch, $u->id, [$bucket => -$qty], $sourceType, $releaseId, $v['note']);

            $costEntry = DB::table('inventory_cost_entries')
                ->where('inventory_batch_id', $batch->id)
                ->where('source_type', $sourceType)
                ->where('source_id', $releaseId)
                ->first();
            $cost = ($costEntry && $costEntry->value_delta !== null) ? -(int) $costEntry->value_delta : null;

            $row = [
                'id' => $releaseId,
                'organization_id' => $store->organization_id,
                'store_id' => $store->id,
                'inventory_batch_id' => $batch->id,
                'purpose' => $purpose,
                'bucket' => $bucket,
                'quantity_pieces' => $qty,
                'cost_idr' => $cost,
                'note' => (string) $v['note'],
                'actor_id' => $u->id,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            DB::table('stock_releases')->insert($row);

            if ($cost !== null && $cost > 0) {
                $debitRole = $purpose === 'owner_draw' ? 'opening' : 'adjustment';
                app(AutomaticPosting::class)->record(
                    $store->organization_id,
                    $u->id,
                    $sourceType,
                    $releaseId,
                    now('Asia/Jakarta')->format('Y-m-d'),
                    [[$debitRole, 'finished', $cost]],
                    strtoupper($purpose).' · '.$batch->batch_code.' · '.$v['note'],
                );
            }

            Audit::record($u->id, $store->organization_id, 'inventory.'.$sourceType, $releaseId, null, [
                ...$row,
                'stock_revision' => $updated->stock_revision,
            ]);

            return [...$row, 'operation_id' => $v['operation_id'], 'stock_revision' => $updated->stock_revision];
        });
    }
}
