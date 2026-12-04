<?php

namespace App\Modules\Accounting\Application;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class CashFlowReadModel
{
    public function context(string $org, array $v): array
    {
        $toDay = isset($v['to']) && is_string($v['to']) && $v['to'] !== ''
            ? $v['to']
            : now('Asia/Jakarta')->format('Y-m-d');
        $fromDay = isset($v['from']) && is_string($v['from']) && $v['from'] !== ''
            ? $v['from']
            : CarbonImmutable::parse($toDay, 'Asia/Jakarta')->subDays(29)->format('Y-m-d');

        $fromUtc = CarbonImmutable::parse($fromDay.'T00:00:00+07:00')->utc()->toDateTimeString();
        $toUtc = CarbonImmutable::parse($toDay.'T00:00:00+07:00')->addDay()->utc()->toDateTimeString();

        // 1. Inflows: POS Sales (cash, noncash & split payment legs)
        $posCash = 0;
        $posNonCash = 0;
        $salesRows = DB::table('sales')
            ->where('organization_id', $org)
            ->whereIn('status', ['paid', 'completed'])
            ->where('sold_at', '>=', $fromUtc)
            ->where('sold_at', '<', $toUtc)
            ->get(['payment_method', 'total_amount', 'net_settlement_amount', 'payments']);
        foreach ($salesRows as $sr) {
            $net = $sr->net_settlement_amount !== null ? (int) $sr->net_settlement_amount : (int) $sr->total_amount;
            if ($sr->payment_method === 'split' && $sr->payments) {
                $legs = json_decode((string) $sr->payments, true) ?: [];
                $nonCashLeg = 0;
                foreach ($legs as $l) {
                    if (($l['method'] ?? '') !== 'cash') {
                        $nonCashLeg += (int) ($l['amount'] ?? 0);
                    }
                }
                $cashLeg = max(0, (int) $sr->total_amount - $nonCashLeg);
                $posCash += $cashLeg;
                $posNonCash += max(0, $net - $cashLeg);
            } elseif ($sr->payment_method === 'cash') {
                $posCash += $net;
            } else {
                $posNonCash += $net;
            }
        }

        // 1b. Inflows: Customer Pre-Order DP & Final Settlement Payments
        $preorderRows = DB::table('customer_preorders')->where('organization_id', $org)->get(['payments']);
        foreach ($preorderRows as $pr) {
            foreach (json_decode((string) $pr->payments, true) ?: [] as $p) {
                $paidOn = (string) ($p['paid_on'] ?? '');
                if ($paidOn >= $fromDay && $paidOn <= $toDay) {
                    $amt = (int) ($p['amount'] ?? 0);
                    if (($p['method'] ?? 'cash') === 'cash') {
                        $posCash += $amt;
                    } else {
                        $posNonCash += $amt;
                    }
                }
            }
        }

        // 1c. Outflows: Booth Utilities (LPG, Minyak Goreng)
        $boothUtilitiesOut = (int) DB::table('booth_utilities')
            ->where('organization_id', $org)
            ->whereBetween('recorded_on', [$fromDay, $toDay])
            ->sum('cost_amount');

        // 2. Inflows: Retail Frozen collections
        $retailFrozenCash = 0;
        $retailFrozenBank = 0;
        $txRows = DB::table('retail_frozen_transactions')->where('organization_id', $org)->get(['payments']);
        foreach ($txRows as $tx) {
            foreach (json_decode((string) $tx->payments, true) ?: [] as $p) {
                $paidOn = (string) ($p['paid_on'] ?? '');
                if ($paidOn >= $fromDay && $paidOn <= $toDay) {
                    $amt = (int) ($p['amount'] ?? 0);
                    if (($p['method'] ?? 'cash') === 'cash') {
                        $retailFrozenCash += $amt;
                    } else {
                        $retailFrozenBank += $amt;
                    }
                }
            }
        }

        // 3. Outflows: Supplier Purchases Payments split by wallet (kas_besar, kas_kecil, bank)
        $purchaseOut = ['kas_besar' => 0, 'kas_kecil' => 0, 'bank' => 0];
        $purchaseRefundIn = 0;
        $poRows = DB::table('erp_purchases')->where('organization_id', $org)->get(['payments', 'cash_account']);
        foreach ($poRows as $po) {
            foreach (json_decode((string) $po->payments, true) ?: [] as $p) {
                if (isset($p['reversed_at'])) {
                    continue;
                }
                $paidOn = (string) ($p['paid_on'] ?? '');
                if ($paidOn < $fromDay || $paidOn > $toDay) {
                    continue;
                }
                $amt = (int) ($p['amount'] ?? 0);
                if (($p['kind'] ?? 'payment') === 'supplier_refund') {
                    $purchaseRefundIn += $amt;
                } else {
                    $wallet = (string) ($p['cash_account'] ?? $po->cash_account ?? (($p['method'] ?? 'cash') === 'bank_transfer' ? 'bank' : 'kas_besar'));
                    if (! isset($purchaseOut[$wallet])) {
                        $wallet = 'kas_besar';
                    }
                    $purchaseOut[$wallet] += $amt;
                }
            }
        }

        // 4. Outflows: Posted Operating Expenses (posted journals debiting expense accounts)
        $postedExpenses = 0;
        $journals = DB::table('accounting_journals')
            ->where('organization_id', $org)
            ->where('status', 'posted')
            ->whereBetween('posted_on', [$fromDay, $toDay])
            ->get(['lines']);
        foreach ($journals as $j) {
            foreach (json_decode((string) $j->lines, true) ?: [] as $line) {
                if (($line['kind'] ?? null) === 'expense' && (int) ($line['debit'] ?? 0) > 0) {
                    $postedExpenses += (int) $line['debit'];
                }
            }
        }

        // 5. Outflows: POS Refunds
        $posRefunds = (int) DB::table('sale_refunds as r')
            ->join('sales as s', 's.id', '=', 'r.sale_id')
            ->where('s.organization_id', $org)
            ->where('r.refunded_at', '>=', $fromUtc)
            ->where('r.refunded_at', '<', $toUtc)
            ->sum('r.amount');

        $totalIn = $posCash + $posNonCash + $retailFrozenCash + $retailFrozenBank + $purchaseRefundIn;
        $totalPurchaseOut = array_sum($purchaseOut);
        $totalOut = $totalPurchaseOut + $postedExpenses + $posRefunds + $boothUtilitiesOut;
        $netCashFlow = $totalIn - $totalOut;

        $rows = [
            ['id' => 'CF_POS_CASH', 'organization_id' => $org, 'summary' => "Kas Masuk — Penjualan POS & DP Pre-Order (Tunai)\nPeriode: {$fromDay} s/d {$toDay}\nNominal: Rp".number_format($posCash, 0, ',', '.'), 'amount' => $posCash, 'direction' => 'in', 'forms' => []],
            ['id' => 'CF_POS_NONCASH', 'organization_id' => $org, 'summary' => "Kas Masuk — Penjualan POS / Ojol / Pre-Order (Non-Tunai)\nPeriode: {$fromDay} s/d {$toDay}\nNominal: Rp".number_format($posNonCash, 0, ',', '.'), 'amount' => $posNonCash, 'direction' => 'in', 'forms' => []],
            ['id' => 'CF_RETAIL_FROZEN', 'organization_id' => $org, 'summary' => "Kas Masuk — Penarikan & Pembayaran Retail Frozen Food\nTunai: Rp".number_format($retailFrozenCash, 0, ',', '.')." · Transfer: Rp".number_format($retailFrozenBank, 0, ',', '.')."\nTotal: Rp".number_format($retailFrozenCash + $retailFrozenBank, 0, ',', '.'), 'amount' => $retailFrozenCash + $retailFrozenBank, 'direction' => 'in', 'forms' => []],
            ['id' => 'CF_PURCHASES', 'organization_id' => $org, 'summary' => "Kas Keluar — Pembelian Bahan & Perlengkapan\nKas Besar: Rp".number_format($purchaseOut['kas_besar'], 0, ',', '.')." · Kas Kecil: Rp".number_format($purchaseOut['kas_kecil'], 0, ',', '.')." · Bank: Rp".number_format($purchaseOut['bank'], 0, ',', '.')."\nTotal: Rp".number_format($totalPurchaseOut, 0, ',', '.'), 'amount' => -$totalPurchaseOut, 'direction' => 'out', 'forms' => []],
            ['id' => 'CF_UTILITIES', 'organization_id' => $org, 'summary' => "Kas Keluar — Gas LPG & Minyak Goreng Booth\nPeriode: {$fromDay} s/d {$toDay}\nNominal: Rp".number_format($boothUtilitiesOut, 0, ',', '.'), 'amount' => -$boothUtilitiesOut, 'direction' => 'out', 'forms' => []],
            ['id' => 'CF_EXPENSES', 'organization_id' => $org, 'summary' => "Kas Keluar — Biaya Operasional & Beban (Jurnal Posted)\nPeriode: {$fromDay} s/d {$toDay}\nNominal: Rp".number_format($postedExpenses, 0, ',', '.'), 'amount' => -$postedExpenses, 'direction' => 'out', 'forms' => []],
            ['id' => 'CF_REFUNDS', 'organization_id' => $org, 'summary' => "Kas Keluar — Refund Penjualan POS\nPeriode: {$fromDay} s/d {$toDay}\nNominal: Rp".number_format($posRefunds, 0, ',', '.'), 'amount' => -$posRefunds, 'direction' => 'out', 'forms' => []],
            ['id' => 'CF_NET', 'organization_id' => $org, 'summary' => "Arus Kas Bersih Operasional ({$fromDay} s/d {$toDay})\nTotal Masuk: Rp".number_format($totalIn, 0, ',', '.')." · Total Keluar: Rp".number_format($totalOut, 0, ',', '.')."\nArus Kas Bersih: ".($netCashFlow < 0 ? '-Rp' : 'Rp').number_format(abs($netCashFlow), 0, ',', '.'), 'amount' => $netCashFlow, 'direction' => $netCashFlow >= 0 ? 'in' : 'out', 'forms' => []],
        ];

        return [
            'from' => $fromDay,
            'to' => $toDay,
            'totals' => ['inflow' => $totalIn, 'outflow' => $totalOut, 'net' => $netCashFlow, 'purchase_wallets' => $purchaseOut],
            'forms' => [],
            'filter_stores' => [],
            'filter_materials' => [],
            'filter_periods' => [],
            'current_page' => 1,
            'next_page_url' => null,
            'data' => $rows,
            'notice' => 'Laporan Arus Kas Operasional menggabungkan penerimaan POS, penarikan Retail Frozen Food, pembayaran pembelian bahan (Kas Besar/Kecil/Bank), refund POS, dan beban jurnal posted pada rentang tanggal WIB.',
        ];
    }
}
