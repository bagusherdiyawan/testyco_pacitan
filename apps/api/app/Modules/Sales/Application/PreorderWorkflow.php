<?php

namespace App\Modules\Sales\Application;

use App\Models\User;
use App\Modules\Accounting\Application\AutomaticPosting;
use App\Modules\Catalog\Infrastructure\Product;
use App\Modules\Identity\Application\Access;
use App\Modules\Identity\Application\Audit;
use App\Modules\Identity\Infrastructure\Organization;
use App\Modules\Identity\Infrastructure\Store;
use App\Shared\Application\Operations;
use App\Shared\Domain\Rupiah;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Customer Pre-Orders (PO Acara, Box Ultah, Catering) with Deposit (DP), pickup schedule, and final settlement.
 * Also handles POS Add-on Modifiers, Delivery Channel Pricing, and Mix-and-Match bundle config.
 */
final class PreorderWorkflow
{
    public function __construct(
        private Access $access,
        private Operations $ops,
    ) {}

    private function authorize(User $u, string $org): void
    {
        Organization::whereKey($org)->where('active', true)->firstOrFail();
        $role = $this->access->role($u, $org)?->value;
        abort_unless($role !== null, 403, 'Akses terbatas pada anggota organisasi ini.');
    }

    private function authorizeManager(User $u, string $org): void
    {
        Organization::whereKey($org)->where('active', true)->firstOrFail();
        $role = $this->access->role($u, $org)?->value;
        abort_unless(in_array($role, ['owner', 'admin', 'partner_lead', 'store_manager'], true), 403, 'Hanya pengelola yang dapat mengubah konfigurasi ini.');
    }

    public function listPreorders(User $u, string $org): array
    {
        $this->authorize($u, $org);
        $stores = Store::where('organization_id', $org)->pluck('name', 'id')->all();
        $rows = DB::table('customer_preorders')
            ->where('organization_id', $org)
            ->orderByDesc('pickup_on')
            ->orderByDesc('id')
            ->limit(150)
            ->get()
            ->map(function ($r) use ($stores) {
                $arr = (array) $r;
                $arr['lines'] = json_decode((string) $arr['lines'], true) ?: [];
                $arr['payments'] = json_decode((string) $arr['payments'], true) ?: [];
                $arr['store_name'] = $stores[$arr['store_id']] ?? '-';
                $arr['outstanding_amount'] = max(0, (int) $arr['total_amount'] - (int) $arr['paid_amount']);

                return $arr;
            })->all();

        return ['organization_id' => $org, 'data' => $rows];
    }

    public function createPreorder(User $u, string $org, array $v): array
    {
        $this->authorize($u, $org);

        return $this->ops->run($org, $u->id, $v['operation_id'], 'preorder.create:'.$org, $v, function () use ($u, $org, $v) {
            Organization::whereKey($org)->lockForUpdate()->firstOrFail();
            $store = Store::where('organization_id', $org)->where('active', true)->findOrFail($v['store_id']);
            $id = (string) Str::ulid();
            $number = ! empty($v['number']) ? (string) $v['number'] : 'PO-'.now('Asia/Jakarta')->format('Ymd').'-'.strtoupper(substr($id, -5));
            abort_if(DB::table('customer_preorders')->where('organization_id', $org)->where('number', $number)->exists(), 409, 'Nomor Pre-Order sudah digunakan.');

            $total = 0;
            $lines = [];
            foreach ($v['lines'] as $row) {
                $qty = (int) $row['quantity'];
                $price = (int) $row['unit_price'];
                $lineTotal = Rupiah::multiply($price, $qty);
                $total = Rupiah::add($total, $lineTotal);
                $lines[] = [
                    'product_id' => $row['product_id'] ?? null,
                    'name' => (string) $row['name'],
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'line_total' => $lineTotal,
                    'note' => $row['note'] ?? null,
                ];
            }
            $deposit = (int) ($v['deposit_amount'] ?? 0);
            abort_if($deposit > $total, 422, 'DP tidak boleh melebihi total pesanan.');
            $payments = [];
            $today = now('Asia/Jakarta')->format('Y-m-d');
            if ($deposit > 0) {
                $payId = (string) Str::ulid();
                $method = (string) ($v['payment_method'] ?? 'cash');
                $payments[] = [
                    'id' => $payId,
                    'kind' => 'deposit',
                    'amount' => $deposit,
                    'method' => $method,
                    'reference' => (string) ($v['payment_reference'] ?? 'DP-'.$number),
                    'paid_on' => $today,
                    'actor_id' => $u->id,
                ];
                app(AutomaticPosting::class)->record($org, $u->id, 'preorder_payment', $payId, $today, [[$method === 'cash' ? 'cash' : 'bank', 'sales', $deposit]], 'DP Pre-Order '.$number.' · '.$v['customer_name']);
            }
            $status = $deposit >= $total && $total > 0 ? 'paid' : ($deposit > 0 ? 'deposit_paid' : 'open');
            $record = [
                'id' => $id,
                'organization_id' => $org,
                'store_id' => $store->id,
                'number' => $number,
                'customer_name' => (string) $v['customer_name'],
                'customer_phone' => (string) ($v['customer_phone'] ?? ''),
                'pickup_on' => (string) $v['pickup_on'],
                'status' => $status,
                'lines' => json_encode($lines, JSON_THROW_ON_ERROR),
                'total_amount' => $total,
                'deposit_amount' => $deposit,
                'paid_amount' => $deposit,
                'payments' => json_encode($payments, JSON_THROW_ON_ERROR),
                'note' => $v['note'] ?? null,
                'version' => 1,
                'created_by' => $u->id,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            DB::table('customer_preorders')->insert($record);
            Audit::record($u->id, $org, 'preorder.created', $id, null, [...$record, 'lines' => $lines, 'payments' => $payments]);

            return [...$record, 'lines' => $lines, 'payments' => $payments, 'outstanding_amount' => max(0, $total - $deposit), 'operation_id' => $v['operation_id']];
        });
    }

    public function recordPreorderPayment(User $u, string $org, string $preorderId, array $v): array
    {
        $this->authorize($u, $org);

        return $this->ops->run($org, $u->id, $v['operation_id'], 'preorder.pay:'.$preorderId, $v, function () use ($u, $org, $preorderId, $v) {
            $po = DB::table('customer_preorders')->where('organization_id', $org)->where('id', $preorderId)->lockForUpdate()->firstOrFail();
            abort_unless((int) $po->version === (int) $v['version'] && ! in_array($po->status, ['cancelled', 'completed'], true), 409, 'Status atau versi Pre-Order berubah.');
            $outstanding = max(0, (int) $po->total_amount - (int) $po->paid_amount);
            $amount = (int) $v['amount'];
            abort_unless($amount > 0 && $amount <= $outstanding, 422, 'Nominal melebihi sisa tagihan Pre-Order.');

            $payments = json_decode((string) $po->payments, true) ?: [];
            $payId = (string) Str::ulid();
            $paidOn = (string) ($v['paid_on'] ?? now('Asia/Jakarta')->format('Y-m-d'));
            $method = (string) $v['method'];
            $payments[] = [
                'id' => $payId,
                'kind' => $amount === $outstanding ? 'settlement' : 'installment',
                'amount' => $amount,
                'method' => $method,
                'reference' => (string) ($v['reference'] ?? 'PAY-'.$po->number),
                'paid_on' => $paidOn,
                'actor_id' => $u->id,
            ];
            $newPaid = Rupiah::add((int) $po->paid_amount, $amount);
            $newStatus = $newPaid >= (int) $po->total_amount ? 'paid' : 'deposit_paid';
            $update = [
                'paid_amount' => $newPaid,
                'status' => $newStatus,
                'payments' => json_encode($payments, JSON_THROW_ON_ERROR),
                'version' => (int) $po->version + 1,
                'updated_at' => now(),
            ];
            DB::table('customer_preorders')->where('id', $po->id)->update($update);
            app(AutomaticPosting::class)->record($org, $u->id, 'preorder_payment', $payId, $paidOn, [[$method === 'cash' ? 'cash' : 'bank', 'sales', $amount]], 'Pelunasan Pre-Order '.$po->number);
            Audit::record($u->id, $org, 'preorder.payment', $po->id, null, $update);

            return [...(array) $po, ...$update, 'lines' => json_decode((string) $po->lines, true), 'payments' => $payments, 'outstanding_amount' => max(0, (int) $po->total_amount - $newPaid), 'operation_id' => $v['operation_id']];
        });
    }

    public function updatePreorderStatus(User $u, string $org, string $preorderId, array $v): array
    {
        $this->authorize($u, $org);

        return $this->ops->run($org, $u->id, $v['operation_id'], 'preorder.status:'.$preorderId, $v, function () use ($u, $org, $preorderId, $v) {
            $po = DB::table('customer_preorders')->where('organization_id', $org)->where('id', $preorderId)->lockForUpdate()->firstOrFail();
            abort_unless((int) $po->version === (int) $v['version'], 409, 'Versi Pre-Order berubah.');
            $next = (string) $v['status'];
            if ($next === 'completed') {
                abort_unless((int) $po->paid_amount >= (int) $po->total_amount, 422, 'Pre-Order wajib lunas sebelum ditandai selesai/diambil.');
            }
            $update = ['status' => $next, 'version' => (int) $po->version + 1, 'updated_at' => now()];
            DB::table('customer_preorders')->where('id', $po->id)->update($update);
            Audit::record($u->id, $org, 'preorder.status_changed', $po->id, ['status' => $po->status], $update);

            return [...(array) $po, ...$update, 'operation_id' => $v['operation_id']];
        });
    }

    public function listModifiers(User $u, string $org): array
    {
        $this->authorize($u, $org);

        return [
            'organization_id' => $org,
            'data' => DB::table('product_modifiers')->where('organization_id', $org)->orderBy('name')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    public function saveModifier(User $u, string $org, array $v): array
    {
        $this->authorizeManager($u, $org);

        return $this->ops->run($org, $u->id, $v['operation_id'], 'catalog.modifier:'.$org, $v, function () use ($u, $org, $v) {
            Organization::whereKey($org)->lockForUpdate()->firstOrFail();
            $existing = DB::table('product_modifiers')->where('organization_id', $org)->where('name', $v['name'])->lockForUpdate()->first();
            $now = now();
            if ($existing) {
                $row = ['id' => $existing->id, 'organization_id' => $org, 'name' => $v['name'], 'price' => (int) $v['price'], 'active' => (bool) ($v['active'] ?? true), 'version' => (int) $existing->version + 1, 'updated_at' => $now];
                DB::table('product_modifiers')->where('id', $existing->id)->update($row);
            } else {
                $row = ['id' => (string) Str::ulid(), 'organization_id' => $org, 'name' => $v['name'], 'price' => (int) $v['price'], 'active' => (bool) ($v['active'] ?? true), 'version' => 1, 'created_at' => $now, 'updated_at' => $now];
                DB::table('product_modifiers')->insert($row);
            }
            Audit::record($u->id, $org, 'catalog.modifier_saved', $row['id'], null, $row);

            return $row;
        });
    }

    public function setChannelPrices(User $u, string $org, string $productId, array $v): array
    {
        $this->authorizeManager($u, $org);

        return $this->ops->run($org, $u->id, $v['operation_id'], 'catalog.channel_prices:'.$productId, $v, function () use ($u, $org, $productId, $v) {
            $p = Product::where('organization_id', $org)->lockForUpdate()->findOrFail($productId);
            $prices = [];
            foreach (['gofood', 'grabfood', 'shopeefood'] as $ch) {
                if (isset($v['channel_prices'][$ch]) && $v['channel_prices'][$ch] !== null && $v['channel_prices'][$ch] !== '') {
                    $prices[$ch] = (int) $v['channel_prices'][$ch];
                }
            }
            $p->channel_prices = $prices ?: null;
            $p->save();
            Audit::record($u->id, $org, 'catalog.channel_prices_saved', $p->id, null, ['channel_prices' => $prices]);

            return $p->toArray();
        });
    }

    public function setMixMatchRecipe(User $u, string $org, string $productId, array $v): array
    {
        $this->authorizeManager($u, $org);

        return $this->ops->run($org, $u->id, $v['operation_id'], 'catalog.mix_match:'.$productId, $v, function () use ($u, $org, $productId, $v) {
            $p = Product::where('organization_id', $org)->where('active', true)->lockForUpdate()->findOrFail($productId);
            $allowed = array_values(array_unique(array_map('strval', $v['allowed_product_ids'])));
            $validCount = Product::where('organization_id', $org)->where('active', true)->whereIn('id', $allowed)->count();
            abort_unless($validCount === count($allowed) && $validCount >= 1, 422, 'Semua varian rasa yang diizinkan harus produk aktif di organisasi ini.');

            DB::table('product_recipes')->where('product_id', $p->id)->update(['active' => false, 'updated_at' => now()]);
            $nextVer = ((int) DB::table('product_recipes')->where('product_id', $p->id)->max('version')) + 1;
            $row = [
                'id' => (string) Str::ulid(),
                'organization_id' => $org,
                'product_id' => $p->id,
                'version' => $nextVer,
                'active' => true,
                'portion_equivalent' => (int) ($v['portion_equivalent'] ?? 1),
                'mix_match' => true,
                'mix_total_pieces' => (int) $v['mix_total_pieces'],
                'allowed_product_ids' => json_encode($allowed, JSON_THROW_ON_ERROR),
                'components' => json_encode([], JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ];
            DB::table('product_recipes')->insert($row);
            Audit::record($u->id, $org, 'catalog.mix_match_saved', $p->id, null, $row);

            return [...$row, 'allowed_product_ids' => $allowed];
        });
    }
}
