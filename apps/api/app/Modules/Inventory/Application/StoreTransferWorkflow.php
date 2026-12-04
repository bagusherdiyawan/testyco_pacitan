<?php

namespace App\Modules\Inventory\Application;

use App\Models\User;
use App\Modules\Catalog\Infrastructure\Product;
use App\Modules\Commercial\Application\ConsignmentAutomation;
use App\Modules\Identity\Application\Access;
use App\Modules\Identity\Application\Audit;
use App\Modules\Identity\Infrastructure\Organization;
use App\Modules\Identity\Infrastructure\Store;
use App\Modules\Inventory\Infrastructure\InventoryBatch;
use App\Shared\Application\Operations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Direct Inter-Booth / Inter-Store Finished Goods Transfer within the same organization.
 * Preserves exact batch expiry date and exact proportional HPP value with zero Rupiah drift.
 */
final class StoreTransferWorkflow
{
    public function __construct(
        private Access $access,
        private StockLedger $ledger,
        private FoodSafety $safety,
        private Operations $ops,
    ) {}

    private function authorizeOrg(User $u, string $org): void
    {
        Organization::whereKey($org)->where('active', true)->firstOrFail();
        $role = $this->access->role($u, $org)?->value;
        abort_unless(in_array($role, ['owner', 'admin', 'partner_lead', 'store_manager', 'warehouse'], true), 403, 'Mutasi antar cabang memerlukan peran pengelola/gudang.');
    }

    public function list(User $u, string $org): array
    {
        $this->authorizeOrg($u, $org);
        $stores = Store::where('organization_id', $org)->pluck('name', 'id')->all();

        return DB::table('store_transfers')
            ->where('organization_id', $org)
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(function ($r) use ($stores) {
                $arr = (array) $r;
                $arr['lines'] = json_decode($arr['lines'], true);
                $arr['from_store_name'] = $stores[$arr['from_store_id']] ?? '-';
                $arr['to_store_name'] = $stores[$arr['to_store_id']] ?? '-';

                return $arr;
            })->all();
    }

    public function send(User $u, string $org, array $v): array
    {
        $this->authorizeOrg($u, $org);

        return $this->ops->run($org, $u->id, $v['operation_id'], 'store_transfer.send:'.$org, $v, function () use ($u, $org, $v) {
            Organization::whereKey($org)->lockForUpdate()->firstOrFail();
            abort_if($v['from_store_id'] === $v['to_store_id'], 422, 'Toko asal dan toko tujuan harus berbeda.');
            $from = Store::where('organization_id', $org)->where('active', true)->lockForUpdate()->findOrFail($v['from_store_id']);
            $to = Store::where('organization_id', $org)->where('active', true)->lockForUpdate()->findOrFail($v['to_store_id']);

            $transferId = (string) Str::ulid();
            $number = ! empty($v['number']) ? (string) $v['number'] : 'TRF-'.now('Asia/Jakarta')->format('Ymd').'-'.strtoupper(substr($transferId, -5));
            abort_if(DB::table('store_transfers')->where('organization_id', $org)->where('number', $number)->exists(), 409, 'Nomor mutasi sudah digunakan.');

            $lines = [];
            foreach ($v['lines'] as $idx => $row) {
                $batch = InventoryBatch::where('organization_id', $org)->where('store_id', $from->id)->lockForUpdate()->findOrFail($row['batch_id']);
                $this->safety->assertEligible($batch, 'usable');
                app(ConsignmentAutomation::class)->guardDispatch($batch->id);
                $packs = (int) $row['packs'];
                $pieces = $packs * (int) $batch->pack_size;
                abort_unless($batch->usable_pieces >= $pieces, 409, 'Stok segel batch '.$batch->batch_code.' tidak mencukupi.');

                $sourceKey = $transferId.':'.$idx;
                $this->ledger->apply($batch, $u->id, ['usable' => -$pieces], 'transfer_out', $sourceKey, 'Mutasi keluar ke '.$to->name.' · '.$number);
                $costEntry = DB::table('inventory_cost_entries')->where('inventory_batch_id', $batch->id)->where('source_type', 'transfer_out')->where('source_id', $sourceKey)->first();
                $cost = ($costEntry && $costEntry->value_delta !== null) ? -(int) $costEntry->value_delta : null;

                $lines[] = [
                    'index' => $idx,
                    'source_batch_id' => $batch->id,
                    'product_id' => $batch->product_id,
                    'sku' => $batch->sku,
                    'name' => $batch->name,
                    'condition' => $batch->condition,
                    'batch_code' => $batch->batch_code,
                    'pack_size' => (int) $batch->pack_size,
                    'expires_on' => $batch->expires_on->format('Y-m-d'),
                    'packs' => $packs,
                    'pieces' => $pieces,
                    'cost_idr' => $cost,
                ];
            }

            $instant = (bool) ($v['instant_receive'] ?? false);
            $status = $instant ? 'received' : 'in_transit';
            if ($instant) {
                $this->creditDestination($u, $org, $to, $transferId, $number, $lines, $v['note'] ?? 'Mutasi langsung antar cabang');
            }

            $record = [
                'id' => $transferId,
                'organization_id' => $org,
                'number' => $number,
                'from_store_id' => $from->id,
                'to_store_id' => $to->id,
                'status' => $status,
                'lines' => json_encode($lines, JSON_THROW_ON_ERROR),
                'note' => $v['note'] ?? null,
                'version' => 1,
                'sent_by' => $u->id,
                'received_by' => $instant ? $u->id : null,
                'sent_at' => now(),
                'received_at' => $instant ? now() : null,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            DB::table('store_transfers')->insert($record);
            Audit::record($u->id, $org, 'store_transfer.sent', $transferId, null, [...$record, 'lines' => $lines]);

            return [...$record, 'lines' => $lines, 'operation_id' => $v['operation_id']];
        });
    }

    public function receive(User $u, string $org, string $transferId, array $v): array
    {
        $this->authorizeOrg($u, $org);

        return $this->ops->run($org, $u->id, $v['operation_id'], 'store_transfer.receive:'.$transferId, $v, function () use ($u, $org, $transferId, $v) {
            $t = DB::table('store_transfers')->where('organization_id', $org)->where('id', $transferId)->lockForUpdate()->firstOrFail();
            abort_unless($t->status === 'in_transit' && (int) $t->version === (int) $v['version'], 409, 'Status atau versi mutasi berubah.');
            $to = Store::where('organization_id', $org)->where('active', true)->lockForUpdate()->findOrFail($t->to_store_id);
            $lines = json_decode($t->lines, true);

            $this->creditDestination($u, $org, $to, $t->id, $t->number, $lines, $v['note'] ?? 'Terima mutasi antar cabang');

            $new = ['status' => 'received', 'version' => (int) $t->version + 1, 'received_by' => $u->id, 'received_at' => now(), 'updated_at' => now()];
            DB::table('store_transfers')->where('id', $t->id)->update($new);
            Audit::record($u->id, $org, 'store_transfer.received', $t->id, null, [...(array) $t, ...$new, 'lines' => $lines]);

            return [...(array) $t, ...$new, 'lines' => $lines, 'operation_id' => $v['operation_id']];
        });
    }

    private function creditDestination(User $u, string $org, Store $to, string $transferId, string $number, array $lines, string $note): void
    {
        foreach ($lines as $idx => $line) {
            $prod = Product::where('organization_id', $org)->findOrFail($line['product_id']);
            $this->ledger->credit(
                $org,
                $to->id,
                [...$prod->only(['id', 'sku', 'name', 'condition']), 'pack_size' => (int) $line['pack_size']],
                (string) $line['batch_code'],
                (string) $line['expires_on'],
                (int) $line['packs'],
                $u->id,
                'transfer_in',
                $transferId.':'.$idx,
                'usable',
                'Terima mutasi '.$number.' · '.$note,
                $line['cost_idr'],
            );
        }
    }
}
