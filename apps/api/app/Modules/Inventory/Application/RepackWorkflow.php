<?php

namespace App\Modules\Inventory\Application;

use App\Models\User;
use App\Modules\Accounting\Application\AutomaticPosting;
use App\Modules\Catalog\Application\BundlePricing;
use App\Modules\Catalog\Infrastructure\Product;
use App\Modules\Commercial\Application\ConsignmentAutomation;
use App\Modules\Identity\Application\Audit;
use App\Modules\Inventory\Infrastructure\InventoryBatch;
use App\Shared\Application\Operations;
use App\Shared\Domain\Proportion;
use App\Shared\Domain\Rupiah;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Atomic inventory repacking across packaging sizes (e.g. Pack 25 -> Pack 10 or Birthday Box 16).
 * Preserves exact piece conservation, source expiry date, and proportional HPP value with zero drift.
 */
final class RepackWorkflow
{
    public function __construct(
        private StockAccess $access,
        private StockLedger $ledger,
        private Operations $ops,
        private FoodSafety $safety,
    ) {}

    public function repack(User $u, string $storeId, array $v): array
    {
        $store = $this->access->staff($u, $storeId, operating: true);

        return $this->ops->run($store->organization_id, $u->id, $v['operation_id'], 'inventory.repack:'.$store->id, $v, function () use ($u, $store, $v) {
            $source = InventoryBatch::where('store_id', $store->id)
                ->where('organization_id', $store->organization_id)
                ->lockForUpdate()
                ->findOrFail($v['source_batch_id']);

            abort_unless($source->stock_revision === (int) $v['expected_revision'], 409, 'Revisi stok batch asal berubah. Muat ulang dahulu.');

            $sourceBucket = (string) ($v['source_bucket'] ?? 'usable');
            $this->safety->assertEligible($source, $sourceBucket);
            app(ConsignmentAutomation::class)->guardDispatch($source->id);

            $targetProduct = Product::where('organization_id', $store->organization_id)
                ->where('active', true)
                ->lockForUpdate()
                ->findOrFail($v['target_product_id']);

            abort_if(BundlePricing::recipe($targetProduct->id), 422, 'Produk paket/bundle dirakit di kasir POS, bukan dikemas sebagai stok fisik gudang.');
            abort_if($targetProduct->id === $source->product_id, 422, 'Pilih produk kemasan tujuan yang berbeda dari produk asal.');
            abort_unless($targetProduct->condition === $source->condition, 422, 'Kondisi produk tujuan (beku/dingin) harus sama dengan batch asal.');

            $sourcePacks = (int) ($v['source_packs'] ?? 0);
            $sourcePieces = (int) ($v['source_pieces'] ?? 0);
            $inPieces = $sourceBucket === 'usable' ? ($sourcePacks * $source->pack_size) : $sourcePieces;
            abort_unless($inPieces > 0, 422, 'Jumlah yang dibongkar wajib lebih dari 0.');
            if ($sourceBucket === 'usable') {
                abort_unless($source->usable_pieces >= $inPieces, 409, 'Stok segel batch asal tidak mencukupi.');
            } else {
                abort_unless($source->opened_pieces >= $inPieces, 409, 'Stok terbuka batch asal tidak mencukupi.');
            }

            $targetPacks = (int) $v['target_packs'];
            $outPieces = $targetPacks * $targetProduct->pack_size;
            $wastePieces = (int) ($v['waste_pieces'] ?? 0);
            $leftoverPieces = $inPieces - $outPieces - $wastePieces;
            abort_if($leftoverPieces < 0, 422, 'Total hasil kemas ulang ('.$outPieces.' biji) + susut ('.$wastePieces.' biji) melebihi jumlah dibongkar ('.$inPieces.' biji).');

            $packagingCost = (int) ($v['packaging_cost'] ?? 0);
            $repackId = (string) Str::ulid();
            $note = (string) $v['note'];

            if ($sourceBucket === 'usable') {
                $sourceChanges = ['usable' => -$inPieces];
                if ($leftoverPieces > 0) {
                    $sourceChanges['opened'] = $leftoverPieces;
                }
            } else {
                $sourceChanges = ['opened' => -($outPieces + $wastePieces)];
            }
            if ($wastePieces > 0) {
                $sourceChanges['waste'] = $wastePieces;
            }

            $updatedSource = $this->ledger->apply($source, $u->id, $sourceChanges, 'repack_out', $repackId, $note);

            $outCostEntry = DB::table('inventory_cost_entries')
                ->where('inventory_batch_id', $source->id)
                ->where('source_type', 'repack_out')
                ->where('source_id', $repackId)
                ->first();

            $leavingCost = ($outCostEntry && $outCostEntry->value_delta !== null) ? -(int) $outCostEntry->value_delta : null;
            $wasteCost = 0;
            $goodTransferCost = null;
            $targetIncomingValue = null;

            if ($leavingCost !== null) {
                $wasteCost = $wastePieces > 0
                    ? Proportion::floor($leavingCost, $wastePieces, $outPieces + $wastePieces)
                    : 0;
                $goodTransferCost = $leavingCost - $wasteCost;
                $targetIncomingValue = Rupiah::add($goodTransferCost, $packagingCost);
            }

            $targetCode = trim((string) ($v['target_batch_code'] ?? '')) !== ''
                ? trim((string) $v['target_batch_code'])
                : substr($source->batch_code.'-RPK-'.$targetProduct->sku, 0, 80);

            $expiry = $source->expires_on->format('Y-m-d');
            $targetBatch = $this->ledger->credit(
                $store->organization_id,
                $store->id,
                $targetProduct->only(['id', 'sku', 'name', 'condition', 'pack_size']),
                $targetCode,
                $expiry,
                $targetPacks,
                $u->id,
                'repack_in',
                $repackId,
                'usable',
                $note,
                $targetIncomingValue,
            );

            $today = now('Asia/Jakarta')->format('Y-m-d');
            if ($wasteCost > 0) {
                app(AutomaticPosting::class)->record(
                    $store->organization_id,
                    $u->id,
                    'stock_loss',
                    $repackId,
                    $today,
                    [['loss', 'finished', $wasteCost]],
                    'Susut kemas ulang · '.$source->batch_code.' -> '.$targetCode,
                );
            }
            if ($packagingCost > 0) {
                app(AutomaticPosting::class)->record(
                    $store->organization_id,
                    $u->id,
                    'repack_packaging',
                    $repackId,
                    $today,
                    [['finished', 'overhead', $packagingCost]],
                    'Biaya kemasan ulang · '.$targetCode,
                );
            }

            $result = [
                'id' => $repackId,
                'operation_id' => $v['operation_id'],
                'store_id' => $store->id,
                'organization_id' => $store->organization_id,
                'source_batch_id' => $updatedSource->id,
                'source_batch_code' => $updatedSource->batch_code,
                'source_revision' => $updatedSource->stock_revision,
                'target_batch_id' => $targetBatch['id'],
                'target_batch_code' => $targetBatch['batch_code'],
                'target_product_name' => $targetProduct->name,
                'target_pack_size' => (int) $targetProduct->pack_size,
                'expires_on' => $expiry,
                'in_pieces' => $inPieces,
                'out_pieces' => $outPieces,
                'leftover_opened_pieces' => $leftoverPieces,
                'waste_pieces' => $wastePieces,
                'transferred_cost_idr' => $goodTransferCost,
                'packaging_cost_idr' => $packagingCost,
                'target_total_cost_idr' => $targetIncomingValue,
                'waste_cost_idr' => $wasteCost,
                'target_unit_cost_floor_idr' => ($targetIncomingValue !== null && $outPieces > 0) ? intdiv($targetIncomingValue, $outPieces) : null,
            ];

            Audit::record($u->id, $store->organization_id, 'inventory.repack', $repackId, null, [
                'request' => $v,
                'result' => $result,
            ]);

            return $result;
        });
    }
}
