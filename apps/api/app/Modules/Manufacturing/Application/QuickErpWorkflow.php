<?php

namespace App\Modules\Manufacturing\Application;

use App\Models\User;
use App\Modules\Inventory\Infrastructure\InventoryBatch;
use App\Modules\Manufacturing\Infrastructure\Recipe;
use App\Modules\Materials\Domain\Quantity;
use App\Modules\Materials\Infrastructure\Material;
use App\Modules\Materials\Infrastructure\MaterialLot;
use App\Modules\Procurement\Application\Purchasing;
use App\Modules\Procurement\Infrastructure\Purchase;
use App\Modules\Quality\Application\Inspections;
use Illuminate\Support\Str;

final class QuickErpWorkflow
{
    public function __construct(
        private ErpAccess $access,
        private Purchasing $purchases,
        private ProductionWorkflow $production,
        private Inspections $quality,
    ) {}

    public function quickPurchase(User $u, string $org, array $v): array
    {
        $today = now('Asia/Jakarta')->format('Y-m-d');
        $orderedOn = ! empty($v['ordered_on']) ? (string) $v['ordered_on'] : $today;
        $dueOn = ! empty($v['due_on']) ? (string) $v['due_on'] : $orderedOn;
        $note = trim((string) ($v['note'] ?? '')) !== '' ? (string) $v['note'] : 'Belanja cepat bahan baku';
        $number = trim((string) ($v['number'] ?? '')) !== ''
            ? (string) $v['number']
            : 'BLJ-'.now('Asia/Jakarta')->format('Ymd').'-'.strtoupper(substr((string) Str::ulid(), -5));
        $cashAccount = $v['cash_account'] ?? 'kas_besar';

        $quantities = $v['quantities'] ?? [];
        // Support purchase-unit conversion (e.g. buy "2 botol" kecap asin -> 2 * 600ml = 1200 ml automatically!)
        foreach ($v['purchase_quantities'] ?? [] as $matId => $packCount) {
            if ($packCount === null || $packCount === '' || (float) $packCount <= 0) {
                continue;
            }
            $m = Material::where('organization_id', $org)->where('active', true)->findOrFail($matId);
            abort_unless($m->purchase_unit && $m->purchase_conversion > 0, 422, 'Bahan '.$m->name.' belum memiliki konfigurasi konversi satuan beli.');
            $packs = Quantity::parse((string) $packCount, 'pcs');
            $baseQty = $packs * (int) $m->purchase_conversion;
            $quantities[$matId] = Quantity::display($baseQty, $m->unit);
        }

        $purchase = $this->purchases->create($u, $org, [
            'store_id' => $v['store_id'],
            'supplier_id' => $v['supplier_id'] ?? null,
            'number' => $number,
            'ordered_on' => $orderedOn,
            'due_on' => $dueOn,
            'quantities' => $quantities,
            'amounts' => $v['amounts'],
            'additional_cost' => $v['additional_cost'] ?? 0,
            'additional_cost_note' => $v['additional_cost_note'] ?? null,
            'cash_account' => $cashAccount,
            'note' => $note,
        ]);

        $canAutoApprove = app(ApprovalPolicyService::class)->withinLimit($u, $org, 'purchase', (int) $purchase['total_amount']);
        if (! $canAutoApprove) {
            return [
                ...$purchase,
                'quick_status' => 'awaiting_owner_approval',
                'quick_message' => 'Belanja disimpan sebagai draft karena nominal melebihi batas Manager — menunggu persetujuan Owner.',
            ];
        }

        $purchase = $this->purchases->decide($u, $org, [
            'id' => $purchase['id'],
            'version' => (int) $purchase['version'],
            'decision' => 'approve',
            'note' => 'Auto-ACC Belanja Cepat: '.$note,
        ]);

        $expiresMap = $v['expires_on'] ?? [];
        $defaultExp = ! empty($v['default_expires_on']) ? (string) $v['default_expires_on'] : null;
        $idx = 0;
        foreach ($purchase['lines'] as $materialId => $line) {
            $idx++;
            $qtyStr = (string) ($quantities[$materialId] ?? '');
            $batchCode = $number.'-'.$idx;
            $exp = ! empty($expiresMap[$materialId]) ? (string) $expiresMap[$materialId] : $defaultExp;
            $lot = $this->purchases->receive($u, $org, [
                'source' => 'purchase',
                'store_id' => $v['store_id'],
                'material_id' => $materialId,
                'purchase_id' => $purchase['id'],
                'version' => (int) $purchase['version'],
                'quantity' => $qtyStr,
                'batch_code' => $batchCode,
                'received_on' => $orderedOn,
                'expires_on' => $exp,
                'evidence' => $number,
                'note' => $note,
            ]);
            $purchase['version'] = (int) $purchase['version'] + 1;

            if ((int) ($lot['quarantined_quantity'] ?? 0) > 0 && $this->access->manager($u, $org)) {
                $this->quality->material($u, $org, [
                    'id' => $lot['id'],
                    'version' => (int) $lot['version'],
                    'decision' => 'release',
                    'quantity' => $qtyStr,
                    'note' => 'Auto-QC Belanja Cepat: '.$note,
                ]);
            }
        }

        $latest = Purchase::where('organization_id', $org)->findOrFail($purchase['id'])->toArray();
        $paidNow = array_key_exists('paid_now', $v) ? (bool) $v['paid_now'] : true;
        if ($paidNow && (int) $latest['received_amount'] > 0) {
            $method = $v['payment_method'] ?? ($cashAccount === 'bank' ? 'bank_transfer' : 'cash');
            $latest = $this->purchases->payment($u, $org, [
                'id' => $latest['id'],
                'version' => (int) $latest['version'],
                'kind' => 'payment',
                'verified' => true,
                'amount' => (int) $latest['received_amount'],
                'method' => $method,
                'cash_account' => $cashAccount,
                'reference' => 'PAY-'.$number,
                'paid_on' => $orderedOn,
                'note' => $note,
            ]);
        }

        return [
            ...$latest,
            'quick_status' => 'completed',
            'quick_message' => 'Belanja bahan selesai dicatat & langsung masuk stok siap pakai.',
        ];
    }

    public function quickProduction(User $u, string $org, array $v): array
    {
        $today = now('Asia/Jakarta')->format('Y-m-d');
        $producedOn = ! empty($v['produced_on']) ? (string) $v['produced_on'] : $today;
        $note = trim((string) ($v['note'] ?? '')) !== '' ? (string) $v['note'] : 'Produksi cepat harian';
        $runs = (int) ($v['runs'] ?? 1);
        $number = trim((string) ($v['number'] ?? '')) !== ''
            ? (string) $v['number']
            : 'PRD-'.now('Asia/Jakarta')->format('Ymd').'-'.strtoupper(substr((string) Str::ulid(), -5));
        $batchCode = trim((string) ($v['batch_code'] ?? '')) !== '' ? (string) $v['batch_code'] : $number;

        $this->access->store($u, $org, $v['store_id']);
        $recipe = Recipe::where('organization_id', $org)->where('active', true)->lockForUpdate()->findOrFail($v['recipe_id']);

        // Auto-FEFO lot allocation for every ingredient in the recipe (supports actual ingredient_overrides!)
        $overrides = $v['ingredient_overrides'] ?? [];
        $allocations = [];
        $revisions = [];
        foreach ($recipe->ingredients as $materialId => $ing) {
            $material = Material::where('organization_id', $org)->where('active', true)->findOrFail($materialId);
            $needed = isset($overrides[$materialId]) && trim((string) $overrides[$materialId]) !== ''
                ? Quantity::parse(trim((string) $overrides[$materialId]), $material->unit)
                : ((int) $ing['quantity'] * $runs);
            $lots = MaterialLot::where('organization_id', $org)
                ->where('store_id', $v['store_id'])
                ->where('material_id', $materialId)
                ->where('usable_quantity', '>', 0)
                ->where('blocked', false)
                ->whereDate('received_on', '<=', $producedOn)
                ->where(fn ($q) => $q->whereNull('expires_on')->orWhereDate('expires_on', '>=', $today))
                ->orderByRaw('CASE WHEN expires_on IS NULL THEN 1 ELSE 0 END ASC, expires_on ASC, id ASC')
                ->lockForUpdate()
                ->get();

            $remaining = $needed;
            $available = 0;
            foreach ($lots as $lot) {
                $available += (int) $lot->usable_quantity;
                if ($remaining <= 0) {
                    continue;
                }
                $take = min($remaining, (int) $lot->usable_quantity);
                $allocations[$lot->id] = Quantity::display($take, $material->unit);
                $revisions[$lot->id] = (int) $lot->stock_revision;
                $remaining -= $take;
            }
            abort_if(
                $remaining > 0,
                409,
                'Stok bahan '.$ing['name'].' di gudang ini tidak cukup (butuh '.Quantity::display($needed, $material->unit).' '.$material->unit.', tersedia '.Quantity::display($available, $material->unit).' '.$material->unit.').',
            );
        }

        $prod = $this->production->create($u, $org, [
            'store_id' => $v['store_id'],
            'recipe_id' => $recipe->id,
            'recipe_versions' => [$recipe->id => (int) $recipe->version],
            'number' => $number,
            'runs' => $runs,
            'note' => $note,
        ]);

        $semi = $recipe->output_kind === 'material';
        $completePayload = [
            'id' => $prod['id'],
            'version' => (int) $prod['version'],
            'allocations' => $allocations,
            'allocation_revisions' => $revisions,
            'batch_code' => $batchCode,
            'produced_on' => $producedOn,
            'expires_on' => $v['expires_on'],
            'labor_cost' => (int) ($v['labor_cost'] ?? 0),
            'overhead_cost' => (int) ($v['overhead_cost'] ?? 0),
            'cost_allocation' => 'all_to_good_output',
            'cost_evidence' => $number,
            'note' => $note,
        ];

        if ($semi) {
            $completePayload['good_quantity'] = isset($v['good_quantity']) && $v['good_quantity'] !== ''
                ? (string) $v['good_quantity']
                : Quantity::display((int) $recipe->yield_quantity * $runs, (string) $recipe->yield_unit);
            $completePayload['failed_quantity'] = isset($v['failed_quantity']) && $v['failed_quantity'] !== ''
                ? (string) $v['failed_quantity']
                : '0';
        } else {
            $completePayload['good_packs'] = array_key_exists('good_packs', $v) && $v['good_packs'] !== null
                ? (int) $v['good_packs']
                : ((int) $recipe->output_packs * $runs);
            $completePayload['extra_outputs'] = $v['extra_outputs'] ?? [];
            $completePayload['failed_pieces'] = (int) ($v['failed_pieces'] ?? 0);
        }

        $prod = $this->production->complete($u, $org, $completePayload);

        $wantAutoRelease = array_key_exists('auto_release', $v) ? (bool) $v['auto_release'] : true;
        if ($prod['status'] === 'awaiting_quality' && $wantAutoRelease && $this->access->manager($u, $org)) {
            $rev = null;
            if (! empty($prod['output_material_lot_id'])) {
                $rev = (int) MaterialLot::findOrFail($prod['output_material_lot_id'])->stock_revision;
            } elseif (! empty($prod['output_batch_id'])) {
                $rev = (int) InventoryBatch::findOrFail($prod['output_batch_id'])->stock_revision;
            }
            if ($rev !== null) {
                $prod = $this->quality->production($u, $org, [
                    'id' => $prod['id'],
                    'version' => (int) $prod['version'],
                    'stock_revision' => $rev,
                    'decision' => 'release',
                    'note' => 'Auto-QC Produksi Cepat: '.$note,
                ]);

                return [
                    ...$prod,
                    'quick_status' => 'released',
                    'quick_message' => 'Produksi selesai, bahan dipotong otomatis (FEFO) & stok jadi langsung siap kirim.',
                ];
            }
        }

        return [
            ...$prod,
            'quick_status' => $prod['status'],
            'quick_message' => $prod['status'] === 'awaiting_quality'
                ? 'Produksi selesai dicatat (bahan terpotong FEFO) — menunggu QC Owner/Admin.'
                : 'Produksi tercatat.',
        ];
    }
}
