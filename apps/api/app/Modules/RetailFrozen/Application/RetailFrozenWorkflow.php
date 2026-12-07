<?php

namespace App\Modules\RetailFrozen\Application;

use App\Models\User;
use App\Modules\Accounting\Application\AutomaticPosting;
use App\Modules\Catalog\Infrastructure\Product;
use App\Modules\Identity\Application\Access;
use App\Modules\Identity\Application\Audit;
use App\Modules\Identity\Infrastructure\Organization;
use App\Modules\Identity\Infrastructure\Store;
use App\Modules\Inventory\Application\StockLedger;
use App\Modules\Inventory\Infrastructure\InventoryBatch;
use App\Modules\RetailFrozen\Infrastructure\RetailCustomer;
use App\Modules\RetailFrozen\Infrastructure\RetailFrozenTransaction;
use App\Shared\Application\Operations;
use App\Shared\Domain\Proportion;
use App\Shared\Domain\Rupiah;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RetailFrozenWorkflow
{
    public function __construct(
        private Access $access,
        private StockLedger $stock,
        private Operations $ops,
    ) {}

    private function authorize(User $u, string $org): void
    {
        Organization::whereKey($org)->where('active', true)->firstOrFail();
        $role = $this->access->role($u, $org)?->value;
        abort_unless(
            in_array($role, ['owner', 'admin', 'partner_lead', 'store_manager', 'warehouse'], true),
            403,
            'Modul Retail Frozen & CRM memerlukan peran pengelola/sales/gudang pada organisasi ini.',
        );
    }

    public function context(User $u, string $org): array
    {
        $this->authorize($u, $org);
        $customers = RetailCustomer::where('organization_id', $org)->orderBy('name')->get()->toArray();
        $stores = Store::where('organization_id', $org)->where('active', true)->orderBy('name')->get(['id', 'name', 'region'])->toArray();
        $storeIds = array_column($stores, 'id');
        $prices = Product::where('organization_id', $org)->pluck('wholesale_price', 'id')->all();
        $batches = $storeIds
            ? InventoryBatch::where('organization_id', $org)
                ->whereIn('store_id', $storeIds)
                ->where('usable_pieces', '>', 0)
                ->orderBy('expires_on')
                ->orderBy('id')
                ->get()
                ->map(fn (InventoryBatch $b) => [
                    'id' => $b->id,
                    'store_id' => $b->store_id,
                    'product_id' => $b->product_id,
                    'sku' => $b->sku ?? '-',
                    'name' => $b->name ?? 'Produk',
                    'batch_code' => $b->batch_code,
                    'pack_size' => (int) $b->pack_size,
                    'usable_packs' => intdiv((int) $b->usable_pieces, max(1, (int) $b->pack_size)),
                    'usable_pieces' => (int) $b->usable_pieces,
                    'suggested_price' => (int) ($prices[$b->product_id] ?? 0),
                    'expires_on' => $b->expires_on?->format('Y-m-d'),
                ])->all()
            : [];

        $txs = RetailFrozenTransaction::where('organization_id', $org)->orderByDesc('id')->limit(200)->get()->toArray();
        $custNames = array_column($customers, 'name', 'id');
        $storeNames = array_column($stores, 'name', 'id');
        $activeConsignmentValue = 0;
        $totalOutstanding = 0;
        $totalCollected = 0;

        foreach ($txs as &$t) {
            $t['customer_name'] = $custNames[$t['customer_id']] ?? 'Pelanggan';
            $t['store_name'] = $storeNames[$t['store_id']] ?? 'Gudang';
            $totalOutstanding += (int) ($t['outstanding_amount'] ?? 0);
            $totalCollected += (int) ($t['total_paid_amount'] ?? 0);
            if ($t['scheme'] === 'consignment' && $t['status'] !== 'cancelled') {
                foreach ($t['lines'] ?? [] as $line) {
                    $rem = (int) ($line['remaining_packs'] ?? 0);
                    $activeConsignmentValue += $rem * (int) ($line['unit_price'] ?? 0);
                }
            }
        }
        unset($t);

        $tiers = DB::table('retail_volume_tiers')
            ->where('organization_id', $org)
            ->where('active', true)
            ->orderBy('product_id')
            ->orderBy('min_packs')
            ->get()
            ->map(fn ($r) => (array) $r)
            ->all();

        return [
            'organization_id' => $org,
            'customers' => $customers,
            'stores' => $stores,
            'batches' => $batches,
            'volume_tiers' => $tiers,
            'transactions' => $txs,
            'summary' => [
                'customer_count' => count($customers),
                'active_consignment_value' => $activeConsignmentValue,
                'total_outstanding' => $totalOutstanding,
                'total_collected' => $totalCollected,
            ],
        ];
    }

    public function saveVolumeTier(User $u, string $org, array $v): array
    {
        $this->authorize($u, $org);

        return $this->ops->run($org, $u->id, $v['operation_id'], 'retail_frozen.tier:'.$org, $v, function () use ($u, $org, $v) {
            Organization::whereKey($org)->lockForUpdate()->firstOrFail();
            Product::where('organization_id', $org)->where('active', true)->findOrFail($v['product_id']);
            $existing = DB::table('retail_volume_tiers')
                ->where('organization_id', $org)
                ->where('product_id', $v['product_id'])
                ->where('min_packs', (int) $v['min_packs'])
                ->lockForUpdate()
                ->first();
            $now = now();
            if ($existing) {
                $row = [
                    'id' => $existing->id,
                    'organization_id' => $org,
                    'product_id' => $v['product_id'],
                    'min_packs' => (int) $v['min_packs'],
                    'unit_price' => (int) $v['unit_price'],
                    'active' => (bool) ($v['active'] ?? true),
                    'version' => (int) $existing->version + 1,
                    'updated_at' => $now,
                ];
                DB::table('retail_volume_tiers')->where('id', $existing->id)->update($row);
            } else {
                $row = [
                    'id' => (string) Str::ulid(),
                    'organization_id' => $org,
                    'product_id' => $v['product_id'],
                    'min_packs' => (int) $v['min_packs'],
                    'unit_price' => (int) $v['unit_price'],
                    'active' => (bool) ($v['active'] ?? true),
                    'version' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                DB::table('retail_volume_tiers')->insert($row);
            }
            Audit::record($u->id, $org, 'retail_frozen.tier_saved', $row['id'], null, $row);

            return $row;
        });
    }

    public function resolveVolumePrice(string $org, string $productId, int $packs, ?int $manualPrice): int
    {
        if ($manualPrice !== null && $manualPrice >= 0) {
            return $manualPrice;
        }
        $tier = DB::table('retail_volume_tiers')
            ->where('organization_id', $org)
            ->where('product_id', $productId)
            ->where('active', true)
            ->where('min_packs', '<=', $packs)
            ->orderByDesc('min_packs')
            ->first();
        if ($tier) {
            return (int) $tier->unit_price;
        }

        return (int) (Product::where('organization_id', $org)->whereKey($productId)->value('wholesale_price') ?? 0);
    }

    public function saveCustomer(User $u, string $org, array $v): array
    {
        $this->authorize($u, $org);

        return $this->ops->run($org, $u->id, $v['operation_id'], 'retail_frozen.customer:'.$org, $v, function () use ($u, $org, $v) {
            Organization::whereKey($org)->lockForUpdate()->firstOrFail();
            if (! empty($v['id'])) {
                $c = RetailCustomer::where('organization_id', $org)->lockForUpdate()->findOrFail($v['id']);
                abort_unless($c->version === (int) ($v['version'] ?? 0), 409, 'Versi data pelanggan berubah.');
                $c->fill([
                    'name' => $v['name'],
                    'phone' => $v['phone'] ?? '',
                    'address' => $v['address'] ?? null,
                    'default_scheme' => $v['default_scheme'],
                    'credit_days' => (int) ($v['credit_days'] ?? 7),
                    'notes' => $v['notes'] ?? null,
                    'active' => (bool) ($v['active'] ?? true),
                    'version' => $c->version + 1,
                ]);
                $c->save();
            } else {
                $c = RetailCustomer::create([
                    'organization_id' => $org,
                    'name' => $v['name'],
                    'phone' => $v['phone'] ?? '',
                    'address' => $v['address'] ?? null,
                    'default_scheme' => $v['default_scheme'],
                    'credit_days' => (int) ($v['credit_days'] ?? 7),
                    'notes' => $v['notes'] ?? null,
                    'active' => true,
                    'version' => 1,
                ]);
            }
            Audit::record($u->id, $org, 'retail_customer.saved', $c->id, null, $c->toArray());

            return $c->toArray();
        });
    }

    public function createTransaction(User $u, string $org, array $v): array
    {
        $this->authorize($u, $org);

        return $this->ops->run($org, $u->id, $v['operation_id'], 'retail_frozen.dispatch:'.$org, $v, function () use ($u, $org, $v) {
            Organization::whereKey($org)->lockForUpdate()->firstOrFail();
            $store = Store::where('organization_id', $org)->where('active', true)->lockForUpdate()->findOrFail($v['store_id']);
            $customer = RetailCustomer::where('organization_id', $org)->where('active', true)->findOrFail($v['customer_id']);
            abort_if(RetailFrozenTransaction::where('organization_id', $org)->where('number', $v['number'])->exists(), 409, 'Nomor transaksi retail frozen sudah digunakan.');

            $txId = (string) Str::ulid();
            $lines = [];
            $totalSentValue = 0;

            $totalDispatchedCost = 0;
            $hasUnknownCost = false;
            foreach ($v['lines'] as $lineIdx => $row) {
                $packs = (int) $row['packs'];
                $batch = InventoryBatch::where('organization_id', $org)->where('store_id', $store->id)->lockForUpdate()->findOrFail($row['batch_id']);
                $manualPrice = array_key_exists('unit_price', $row) && $row['unit_price'] !== null ? (int) $row['unit_price'] : null;
                $unitPrice = $this->resolveVolumePrice($org, $batch->product_id, $packs, $manualPrice);
                $pieces = $packs * (int) $batch->pack_size;
                abort_unless($batch->usable_pieces >= $pieces, 409, 'Stok utuh batch '.$batch->batch_code.' tidak mencukupi.');

                $this->stock->apply($batch, $u->id, ['usable' => -$pieces], 'retail_frozen_dispatch', $txId.':'.$lineIdx, 'Kirim retail frozen ('.$v['scheme'].') ke '.$customer->name.' · '.$v['number']);
                $costEntry = DB::table('inventory_cost_entries')
                    ->where('inventory_batch_id', $batch->id)
                    ->where('source_type', 'retail_frozen_dispatch')
                    ->where('source_id', $txId.':'.$lineIdx)
                    ->first();
                $lineCost = ($costEntry && $costEntry->value_delta !== null) ? -(int) $costEntry->value_delta : null;
                if ($lineCost === null) {
                    $hasUnknownCost = true;
                } else {
                    $totalDispatchedCost = Rupiah::add($totalDispatchedCost, $lineCost);
                }
                $lineTotal = Rupiah::multiply($unitPrice, $packs);
                $totalSentValue = Rupiah::add($totalSentValue, $lineTotal);
                $lines[] = [
                    'batch_id' => $batch->id,
                    'product_id' => $batch->product_id,
                    'sku' => $batch->sku ?? '-',
                    'name' => $batch->name ?? 'Produk',
                    'batch_code' => $batch->batch_code,
                    'pack_size' => (int) $batch->pack_size,
                    'sent_packs' => $packs,
                    'remaining_packs' => $v['scheme'] === 'consignment' ? $packs : 0,
                    'sold_packs' => $v['scheme'] === 'consignment' ? 0 : $packs,
                    'returned_packs' => 0,
                    'unit_price' => $unitPrice,
                    'sent_value' => $lineTotal,
                    'dispatched_cost_idr' => $lineCost,
                ];
            }

            $scheme = (string) $v['scheme'];
            $totalSoldValue = $scheme === 'consignment' ? 0 : $totalSentValue;
            $initialPaid = (int) ($v['initial_paid_amount'] ?? 0);
            abort_if($scheme === 'consignment' && $initialPaid > 0, 422, 'Skema titip stok dibayar saat rekonsiliasi terjual.');
            abort_if($initialPaid > $totalSoldValue, 422, 'Pembayaran awal melebihi nilai transaksi.');

            $payments = [];
            if ($initialPaid > 0) {
                $payments[] = [
                    'id' => (string) Str::ulid(),
                    'actor_id' => $u->id,
                    'amount' => $initialPaid,
                    'method' => (string) ($v['payment_method'] ?? 'cash'),
                    'cash_account' => (string) ($v['cash_account'] ?? (($v['payment_method'] ?? 'cash') === 'bank_transfer' ? 'bank' : 'kas_besar')),
                    'reference' => (string) ($v['payment_reference'] ?? $v['number']),
                    'paid_on' => (string) $v['sent_on'],
                    'note' => 'Pembayaran awal transaksi',
                ];
            }

            $outstanding = max(0, $totalSoldValue - $initialPaid);
            $status = ($scheme !== 'consignment' && $outstanding === 0) ? 'paid' : 'open';

            $tx = new RetailFrozenTransaction([
                'organization_id' => $org,
                'store_id' => $store->id,
                'customer_id' => $customer->id,
                'number' => $v['number'],
                'scheme' => $scheme,
                'status' => $status,
                'sent_on' => $v['sent_on'],
                'due_on' => $v['due_on'] ?? null,
                'total_sent_value' => $totalSentValue,
                'total_sold_value' => $totalSoldValue,
                'total_paid_amount' => $initialPaid,
                'outstanding_amount' => $outstanding,
                'lines' => $lines,
                'reconciliations' => [],
                'payments' => $payments,
                'note' => $v['note'] ?? null,
                'created_by' => $u->id,
                'version' => 1,
            ]);
            $tx->id = $txId;
            $tx->save();

            // Automatic GL posting for Retail Frozen Food (buyout/credit COGS + initial cash/bank revenue)
            $glTerms = [];
            if ($scheme !== 'consignment' && ! $hasUnknownCost && $totalDispatchedCost > 0) {
                $glTerms[] = ['cogs', 'finished', $totalDispatchedCost];
            }
            if ($initialPaid > 0) {
                $cashRole = (($v['payment_method'] ?? 'cash') === 'bank_transfer' || ($v['cash_account'] ?? '') === 'bank') ? 'bank' : 'cash';
                $glTerms[] = [$cashRole, 'sales', $initialPaid];
            }
            if ($glTerms) {
                app(AutomaticPosting::class)->record($org, $u->id, 'retail_frozen_sale', $tx->id, (string) $v['sent_on'], $glTerms, $tx->number.' · '.$customer->name);
            }

            Audit::record($u->id, $org, 'retail_frozen.dispatched', $tx->id, null, $tx->toArray());

            return $tx->toArray();
        });
    }

    public function reconcile(User $u, string $org, string $txId, array $v): array
    {
        $this->authorize($u, $org);

        return $this->ops->run($org, $u->id, $v['operation_id'], 'retail_frozen.reconcile:'.$txId, $v, function () use ($u, $org, $txId, $v) {
            $tx = RetailFrozenTransaction::where('organization_id', $org)->lockForUpdate()->findOrFail($txId);
            abort_unless($tx->scheme === 'consignment' && $tx->status !== 'cancelled', 409, 'Rekonsiliasi sisa stok hanya untuk transaksi titip stok aktif.');
            abort_unless($tx->version === (int) $v['version'], 409, 'Versi transaksi berubah. Muat ulang.');

            $recId = (string) Str::ulid();
            $lines = $tx->lines;
            $inputByBatch = collect($v['lines'])->keyBy('batch_id');
            $soldNowTotal = 0;
            $soldNowPacksTotal = 0;
            $returnedNowPacksTotal = 0;
            $anyRemaining = false;

            $soldNowCostTotal = 0;
            $hasUnknownRecCost = false;
            foreach ($lines as $lineIdx => &$line) {
                $in = $inputByBatch->get($line['batch_id']);
                $currentOnHand = (int) $line['remaining_packs'];
                if (! $in || $currentOnHand === 0) {
                    if ($currentOnHand > 0) {
                        $anyRemaining = true;
                    }
                    continue;
                }
                $remaining = (int) $in['remaining_packs'];
                $returned = (int) ($in['returned_packs'] ?? 0);
                abort_unless($remaining >= 0 && $returned >= 0 && ($remaining + $returned) <= $currentOnHand, 422, 'Sisa + retur pada '.$line['name'].' melebihi stok titipan yang ada ('.$currentOnHand.' pack).');

                $soldNow = $currentOnHand - $remaining - $returned;
                $soldNowValue = $soldNow === 0 ? 0 : Rupiah::multiply((int) $line['unit_price'], $soldNow);
                $soldNowTotal = Rupiah::add($soldNowTotal, $soldNowValue);
                $soldNowPacksTotal += $soldNow;
                $returnedNowPacksTotal += $returned;

                $sentPacks = max(1, (int) ($line['sent_packs'] ?? 1));
                $dispatchedCost = $line['dispatched_cost_idr'] ?? null;
                if ($soldNow > 0) {
                    if ($dispatchedCost === null) {
                        $hasUnknownRecCost = true;
                    } else {
                        $soldNowCostTotal = Rupiah::add($soldNowCostTotal, Proportion::floor((int) $dispatchedCost, $soldNow, $sentPacks));
                    }
                }

                if ($returned > 0) {
                    $batch = InventoryBatch::where('organization_id', $org)->where('store_id', $tx->store_id)->lockForUpdate()->findOrFail($line['batch_id']);
                    $retPieces = $returned * (int) $line['pack_size'];
                    $retCost = $dispatchedCost !== null ? Proportion::floor((int) $dispatchedCost, $returned, $sentPacks) : null;
                    $this->stock->apply($batch, $u->id, ['quarantined' => $retPieces], 'retail_frozen_return', $recId.':'.$lineIdx, 'Retur titip stok '.$tx->number.' ('.$returned.' pack masuk karantina cek fisik)', inventoryValue: $retCost);
                }

                $line['remaining_packs'] = $remaining;
                $line['sold_packs'] = (int) $line['sold_packs'] + $soldNow;
                $line['returned_packs'] = (int) $line['returned_packs'] + $returned;
                if ($remaining > 0) {
                    $anyRemaining = true;
                }
            }
            unset($line);

            $newTotalSold = Rupiah::add((int) $tx->total_sold_value, $soldNowTotal);
            $payments = $tx->payments;
            $collected = (int) ($v['collected_amount'] ?? 0);
            $newPaid = Rupiah::add((int) $tx->total_paid_amount, $collected);
            abort_if($newPaid > $newTotalSold, 422, 'Uang yang ditarik melebihi total nilai barang terjual.');

            if ($collected > 0) {
                $payments[] = [
                    'id' => (string) Str::ulid(),
                    'actor_id' => $u->id,
                    'amount' => $collected,
                    'method' => (string) ($v['method'] ?? 'cash'),
                    'cash_account' => (string) ($v['cash_account'] ?? (($v['method'] ?? 'cash') === 'bank_transfer' ? 'bank' : 'kas_besar')),
                    'reference' => (string) ($v['reference'] ?? ('REC-'.$tx->number)),
                    'paid_on' => (string) $v['reconciled_on'],
                    'note' => (string) ($v['note'] ?? 'Penarikan hasil rekonsiliasi titip stok'),
                ];
            }

            $reconciliations = $tx->reconciliations;
            $reconciliations[] = [
                'id' => $recId,
                'actor_id' => $u->id,
                'reconciled_on' => (string) $v['reconciled_on'],
                'sold_packs' => $soldNowPacksTotal,
                'returned_packs' => $returnedNowPacksTotal,
                'sold_value' => $soldNowTotal,
                'collected_amount' => $collected,
                'note' => (string) ($v['note'] ?? ''),
            ];

            $outstanding = max(0, $newTotalSold - $newPaid);
            $status = (! $anyRemaining && $outstanding === 0) ? 'paid' : 'reconciled';

            $tx->fill([
                'lines' => $lines,
                'reconciliations' => $reconciliations,
                'payments' => $payments,
                'total_sold_value' => $newTotalSold,
                'total_paid_amount' => $newPaid,
                'outstanding_amount' => $outstanding,
                'status' => $status,
                'version' => $tx->version + 1,
            ]);
            $tx->save();

            // Automatic GL posting for Consignment Reconciliation (COGS of sold packs + collected revenue)
            $recTerms = [];
            if (! $hasUnknownRecCost && $soldNowCostTotal > 0) {
                $recTerms[] = ['cogs', 'finished', $soldNowCostTotal];
            }
            if ($collected > 0) {
                $cashRole = (($v['method'] ?? 'cash') === 'bank_transfer' || ($v['cash_account'] ?? '') === 'bank') ? 'bank' : 'cash';
                $recTerms[] = [$cashRole, 'sales', $collected];
            }
            if ($recTerms) {
                app(AutomaticPosting::class)->record($org, $u->id, 'retail_frozen_reconcile', $recId, (string) $v['reconciled_on'], $recTerms, 'Rekon '.$tx->number);
            }

            Audit::record($u->id, $org, 'retail_frozen.reconciled', $tx->id, null, $tx->toArray());

            return $tx->toArray();
        });
    }

    public function recordPayment(User $u, string $org, string $txId, array $v): array
    {
        $this->authorize($u, $org);

        return $this->ops->run($org, $u->id, $v['operation_id'], 'retail_frozen.payment:'.$txId, $v, function () use ($u, $org, $txId, $v) {
            $tx = RetailFrozenTransaction::where('organization_id', $org)->lockForUpdate()->findOrFail($txId);
            abort_unless($tx->status !== 'cancelled' && $tx->version === (int) $v['version'], 409, 'Versi/status transaksi berubah.');
            $amount = (int) $v['amount'];
            abort_unless($amount > 0 && $amount <= (int) $tx->outstanding_amount, 422, 'Nominal pembayaran melebihi sisa piutang (Rp'.number_format((int) $tx->outstanding_amount, 0, ',', '.').').');

            $payments = $tx->payments;
            $payments[] = [
                'id' => (string) Str::ulid(),
                'actor_id' => $u->id,
                'amount' => $amount,
                'method' => (string) $v['method'],
                'cash_account' => (string) ($v['cash_account'] ?? ($v['method'] === 'bank_transfer' ? 'bank' : 'kas_besar')),
                'reference' => (string) $v['reference'],
                'paid_on' => (string) $v['paid_on'],
                'note' => (string) ($v['note'] ?? ''),
            ];

            $newPaid = Rupiah::add((int) $tx->total_paid_amount, $amount);
            $outstanding = max(0, (int) $tx->total_sold_value - $newPaid);
            $anyRemaining = collect($tx->lines)->contains(fn ($l) => (int) ($l['remaining_packs'] ?? 0) > 0);
            $status = (! $anyRemaining && $outstanding === 0) ? 'paid' : $tx->status;

            $tx->fill([
                'payments' => $payments,
                'total_paid_amount' => $newPaid,
                'outstanding_amount' => $outstanding,
                'status' => $status,
                'version' => $tx->version + 1,
            ]);
            $tx->save();

            $cashRole = ($v['method'] === 'bank_transfer' || ($v['cash_account'] ?? '') === 'bank') ? 'bank' : 'cash';
            app(AutomaticPosting::class)->record($org, $u->id, 'retail_frozen_payment', $payments[count($payments) - 1]['id'], (string) $v['paid_on'], [[$cashRole, 'sales', $amount]], $tx->number.' · '.$v['reference']);

            Audit::record($u->id, $org, 'retail_frozen.payment', $tx->id, null, $tx->toArray());

            return $tx->toArray();
        });
    }
}
