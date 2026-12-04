<?php

namespace App\Modules\Procurement\Application;

use App\Models\User;
use App\Modules\Accounting\Application\AutomaticPosting;
use App\Modules\Manufacturing\Application\ApprovalPolicyService;
use App\Modules\Manufacturing\Application\ErpAccess;
use App\Modules\Materials\Application\MaterialLedger;
use App\Modules\Materials\Domain\Quantity;
use App\Modules\Materials\Infrastructure\Material;
use App\Modules\Materials\Infrastructure\MaterialLot;
use App\Modules\Procurement\Infrastructure\Purchase;
use App\Modules\Procurement\Infrastructure\Supplier;
use App\Shared\Domain\Proportion;
use App\Shared\Domain\Rupiah;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Purchasing
{
    public function __construct(private ErpAccess $access, private MaterialLedger $ledger) {}

    private function buildLines(string $org, array $v): array
    {
        $lines = [];
        $subtotal = 0;
        foreach ($v['quantities'] as $id => $input) {
            if ($input === null || $input === '') {
                continue;
            }
            $m = Material::where('organization_id', $org)->where('active', true)->findOrFail($id);
            $quantity = Quantity::parse($input, $m->unit);
            $amount = $v['amounts'][$id] ?? null;
            abort_unless(is_int($amount) && $amount >= 0 && $amount <= Rupiah::LIMIT, 422, 'Isi total harga per baris secara eksplisit.');
            $subtotal = Rupiah::add($subtotal, $amount);
            $lines[$id] = ['material_id' => $id, 'name' => $m->name, 'unit' => $m->unit, 'quantity' => $quantity, 'received_quantity' => 0, 'base_amount' => $amount, 'allocated_additional_cost' => 0, 'amount' => $amount, 'received_amount' => 0];
        }
        $additional = (int) ($v['additional_cost'] ?? 0);
        abort_unless($additional >= 0 && $additional <= Rupiah::LIMIT, 422, 'Biaya tambahan tidak valid.');
        if ($additional > 0 && count($lines) > 0) {
            $keys = array_keys($lines);
            $lastKey = end($keys);
            $distributed = 0;
            foreach ($keys as $k) {
                if ($k === $lastKey) {
                    $share = $additional - $distributed;
                } elseif ($subtotal > 0) {
                    $share = Proportion::floor($additional, $lines[$k]['base_amount'], $subtotal);
                } else {
                    $share = intdiv($additional, count($keys));
                }
                $distributed = Rupiah::add($distributed, $share);
                $lines[$k]['allocated_additional_cost'] = $share;
                $lines[$k]['amount'] = Rupiah::add($lines[$k]['base_amount'], $share);
            }
        }
        $total = Rupiah::add($subtotal, $additional);

        return [$lines, $total, $additional];
    }

    public function create(User $u, string $org, array $v): array
    {
        $this->access->store($u, $org, $v['store_id']);
        $supplierId = ! empty($v['supplier_id']) ? (string) $v['supplier_id'] : null;
        if ($supplierId !== null) {
            Supplier::where('organization_id', $org)->findOrFail($supplierId);
        }
        abort_if(Purchase::where('organization_id', $org)->where('number', $v['number'])->exists(), 409, 'Nomor pembelian sudah digunakan.');
        [$lines, $total, $additional] = $this->buildLines($org, $v);
        abort_unless(count($lines) > 0 && $v['due_on'] >= $v['ordered_on'], 422, 'Pembelian kosong atau tanggal tidak valid.');

        return Purchase::create(['organization_id' => $org, 'store_id' => $v['store_id'], 'supplier_id' => $supplierId, 'number' => $v['number'], 'status' => 'draft', 'ordered_on' => $v['ordered_on'], 'due_on' => $v['due_on'], 'lines' => $lines, 'payments' => [], 'total_amount' => $total, 'additional_cost' => $additional, 'additional_cost_note' => $v['additional_cost_note'] ?? null, 'cash_account' => $v['cash_account'] ?? null, 'received_amount' => 0, 'paid_amount' => 0, 'refunded_amount' => 0, 'credited_amount' => 0, 'version' => 1, 'created_by' => $u->id, 'note' => $v['note']])->toArray();
    }

    public function edit(User $u, string $org, array $v): array
    {
        $p = Purchase::where('organization_id', $org)->lockForUpdate()->findOrFail($v['id']);
        abort_unless($p->version === $v['version'] && $p->status === 'draft' && $p->received_amount === 0, 409, 'Hanya draft pembelian yang belum diterima yang dapat diubah.');
        $this->access->store($u, $org, $p->store_id);
        [$lines, $total, $additional] = $this->buildLines($org, $v);
        abort_unless(count($lines) > 0 && $v['due_on'] >= $p->ordered_on->format('Y-m-d'), 422, 'Pembelian kosong atau jatuh tempo sebelum tanggal pembelian.');
        $p->fill(['due_on' => $v['due_on'], 'lines' => $lines, 'total_amount' => $total, 'additional_cost' => $additional, 'additional_cost_note' => $v['additional_cost_note'] ?? $p->additional_cost_note, 'cash_account' => $v['cash_account'] ?? $p->cash_account, 'note' => $v['note'], 'version' => $p->version + 1]);
        $p->save();

        return $p->toArray();
    }

    public function decide(User $u, string $org, array $v): array
    {
        $p = Purchase::where('organization_id', $org)->lockForUpdate()->findOrFail($v['id']);
        abort_unless($p->version === $v['version'] && ($v['decision'] === 'approve' ? $p->status === 'draft' : in_array($p->status, ['draft', 'approved'], true) && $p->received_amount === 0 && ! MaterialLot::where('purchase_id', $p->id)->exists()), 409, 'Versi/status pembelian berubah atau sudah diterima.');
        if ($v['decision'] === 'approve') {
            app(ApprovalPolicyService::class)->assertWithinLimit($u, $org, 'purchase', (int) $p->total_amount);
        }
        $p->status = $v['decision'] === 'approve' ? 'approved' : 'cancelled';
        $p->version++;
        $p->note = $v['note'];
        $p->save();

        return $p->toArray();
    }

    public function receive(User $u, string $org, array $v): array
    {
        $m = Material::where('organization_id', $org)->where('active', true)->findOrFail($v['material_id']);
        $this->access->store($u, $org, $v['store_id']);
        $quantity = Quantity::parse($v['quantity'], $m->unit);
        $purchase = null;
        $value = $v['opening_value'] ?? 0;
        if ($v['source'] === 'purchase') {
            $purchase = Purchase::where('organization_id', $org)->where('store_id', $v['store_id'])->lockForUpdate()->findOrFail($v['purchase_id']);
            abort_unless($purchase->version === $v['version'] && $purchase->status === 'approved', 409, 'Pembelian belum disetujui/versi berubah.');
            $lines = $purchase->lines;
            $line = $lines[$m->id] ?? null;
            abort_unless($line && $line['unit'] === $m->unit && $line['quantity'] >= $line['received_quantity'] + $quantity, 409, 'Penerimaan melebihi sisa pembelian.');
            $newReceived = $line['received_quantity'] + $quantity;
            if (isset($v['actual_amount']) && $v['actual_amount'] !== null) {
                $value = (int) $v['actual_amount'];
                $newValue = Rupiah::add($line['received_amount'], $value);
            } else {
                $newValue = Proportion::floor($line['amount'], $newReceived, $line['quantity']);
                $value = $newValue - $line['received_amount'];
            }
            $lines[$m->id]['received_quantity'] = $newReceived;
            $lines[$m->id]['received_amount'] = $newValue;
            $purchase->lines = $lines;
            $purchase->received_amount = Rupiah::add($purchase->received_amount, $value);
            $purchase->version++;
            $purchase->save();
        } else {
            abort_unless(array_key_exists('opening_value', $v) && $v['opening_value'] !== null, 422, 'Nilai saldo awal wajib eksplisit.');
        }
        abort_unless(! $m->expiry_required || isset($v['expires_on']), 422, 'Bahan ini wajib tanggal kedaluwarsa.');
        abort_if(isset($v['expires_on']) && $v['expires_on'] < $v['received_on'], 422, 'Kedaluwarsa sebelum penerimaan.');
        $lot = MaterialLot::create(['organization_id' => $org, 'store_id' => $v['store_id'], 'material_id' => $m->id, 'purchase_id' => $purchase?->id, 'material_name' => $m->name, 'unit' => $m->unit, 'batch_code' => $v['batch_code'], 'received_on' => $v['received_on'], 'expires_on' => $v['expires_on'] ?? null, 'provenance' => ['source' => $v['source'], 'reference' => $v['evidence']], 'evidence' => $v['evidence'], 'remaining_value' => 0, 'usable_quantity' => 0, 'quarantined_quantity' => 0, 'waste_quantity' => 0, 'stock_revision' => 0, 'blocked' => false]);
        $bucket = ($m->qc_required ?? true) ? 'quarantined' : 'usable';
        $lot = $this->ledger->apply($lot, $u->id, [$bucket => $quantity], $value, 'material_receipt', $lot->id, $v['note']);

        return [...$lot->toArray(), 'version' => $lot->stock_revision];
    }

    public function payment(User $u, string $org, array $v): array
    {
        $p = Purchase::where('organization_id', $org)->lockForUpdate()->findOrFail($v['id']);
        abort_unless($p->version === $v['version'] && $p->status === 'approved' && $v['verified'] === true && $v['amount'] <= (($v['kind'] ?? 'payment') === 'supplier_refund' ? max(0, -($p->received_amount - $p->credited_amount - $p->paid_amount + $p->refunded_amount)) : max(0, $p->received_amount - $p->credited_amount - $p->paid_amount + $p->refunded_amount)), 409, 'Versi/saldo atau verifikasi pembayaran tidak sesuai.');
        $payments = $p->payments;
        abort_if(collect($payments)->contains('reference', $v['reference']), 409, 'Referensi pembayaran sudah dipakai.');
        $paymentId = (string) Str::ulid();
        $payments[] = ['id' => $paymentId, 'actor_id' => $u->id, 'kind' => $v['kind'] ?? 'payment', 'amount' => $v['amount'], 'method' => $v['method'], 'cash_account' => $v['cash_account'] ?? $p->cash_account ?? ($v['method'] === 'bank_transfer' ? 'bank' : 'kas_besar'), 'reference' => $v['reference'], 'paid_on' => $v['paid_on'], 'note' => $v['note']];
        $p->payments = $payments;
        if (($v['kind'] ?? 'payment') === 'supplier_refund') {
            $p->refunded_amount = Rupiah::add($p->refunded_amount, $v['amount']);
        } else {
            $p->paid_amount = Rupiah::add($p->paid_amount, $v['amount']);
        }
        $p->version++;
        $p->save();
        $cash = $v['method'] === 'cash' ? 'cash' : 'bank';
        $terms = ($v['kind'] ?? 'payment') === 'supplier_refund' ? [[$cash, 'payable', $v['amount']]] : [['payable', $cash, $v['amount']]];
        app(AutomaticPosting::class)->record($org, $u->id, 'supplier_payment', $paymentId, $v['paid_on'], $terms, $v['reference']);

        return $p->toArray();
    }

    public function reversePayment(User $u, string $org, array $v): array
    {
        $p = Purchase::where('organization_id', $org)->lockForUpdate()->findOrFail($v['id']);
        abort_unless($p->version === $v['version'] && $p->status === 'approved' && $v['verified'] === true, 409);
        $payments = $p->payments;
        $index = array_search($v['payment_id'], array_column($payments, 'id'), true);
        abort_if($index === false, 404);
        $a = $payments[$index];
        abort_if(isset($a['reversed_at']), 409, 'Pembayaran sudah dibalik.');
        abort_unless(isset($a['actor_id']) && $a['actor_id'] !== $u->id, 403, 'Pembalikan wajib pengelola lain; data lama perlu rekonsiliasi manual.');
        $refund = ($a['kind'] ?? 'payment') === 'supplier_refund';
        abort_if(! $refund && $p->refunded_amount > 0, 409, 'Rekonsiliasi/pembalikan refund supplier dahulu.');
        $column = $refund ? 'refunded_amount' : 'paid_amount';
        abort_unless($a['amount'] <= $p->$column, 409);
        $p->$column -= $a['amount'];
        $payments[$index] = [...$a, 'reversed_at' => now()->toIso8601String(), 'reversed_by' => $u->id, 'reversal_note' => $v['note']];
        $p->payments = $payments;
        $p->version++;
        $p->save();
        $origin = DB::table('accounting_events')->where('organization_id', $org)->where('source_type', 'supplier_payment')->where('source_id', $a['id'])->first();
        $cash = $a['method'] === 'cash' ? 'cash' : 'bank';
        $terms = $refund ? [['payable', $cash, $a['amount']]] : [[$cash, 'payable', $a['amount']]];
        if ($origin) {
            $terms = array_map(fn ($t) => [$t[1], $t[0], $t[2]], json_decode($origin->terms, true));
        }
        app(AutomaticPosting::class)->record($org, $u->id, 'supplier_payment_reverse', $a['id'], now('Asia/Jakarta')->format('Y-m-d'), $terms, $v['note'], (! $origin || $origin->status === 'reconciled') ? 'Pembayaran asal tidak tertangkap atau direkonsiliasi manual; periksa jurnal koreksi.' : null, $origin?->policy_id);

        return $p->toArray();
    }
}
