<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Accounting\Application\AutomaticPosting;
use App\Modules\Catalog\Infrastructure\Product;
use App\Modules\Identity\Infrastructure\Organization;
use App\Modules\Identity\Infrastructure\Store;
use App\Modules\Inventory\Infrastructure\InventoryBatch;
use App\Modules\Materials\Infrastructure\MaterialLot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Full end-to-end business & HPP integrity verification:
 * Purchase (landed cost) -> Multi-Output Production (auto-FEFO) -> Repack (Pack 25 -> Box Ultah 16 + leftover opened + packaging cost, and Pack 25 -> Frozen 10 + waste)
 * -> Booth Open/Cook -> POS Checkout (single pieces + Birthday Bundle 16 pcs) -> End-of-Day Return -> Shift Close
 * -> Retail Frozen Consignment & Payment -> Operating Expense -> Reports (Sales, Cash Flow, Trial Balance, Income Statement, Balance Sheet) -> Formal Period Closing.
 */
class EndToEndBusinessAndHppFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_lifecycle_from_raw_purchase_to_repack_pos_reports_and_period_closing_preserves_exact_hpp(): void
    {
        $today = now('Asia/Jakarta')->format('Y-m-d');
        $expMat = now('Asia/Jakarta')->addDays(14)->format('Y-m-d');
        $expProd = now('Asia/Jakarta')->addDays(30)->format('Y-m-d');
        $periodStart = now('Asia/Jakarta')->startOfMonth()->format('Y-m-d');
        $periodEnd = $today;

        // 0. Setup organization, store, and actors
        $org = Organization::create(['name' => 'TestyCo Pusat', 'type' => 'center', 'contact' => '0812', 'address' => 'Pacitan', 'active' => true]);
        $otherOrg = Organization::create(['name' => 'Mitra Asing', 'type' => 'partner', 'contact' => '0899', 'address' => 'Solo', 'active' => true]);
        $store = Store::create(['organization_id' => $org->id, 'name' => 'Pusat & Booth Utama', 'region' => 'Pacitan', 'address' => 'Alun-Alun Pacitan', 'active' => true]);

        $owner = User::factory()->create(['email' => 'owner@e2e.test', 'active' => true]);
        $admin = User::factory()->create(['email' => 'admin@e2e.test', 'active' => true]);
        $cashier = User::factory()->create(['email' => 'cashier@e2e.test', 'active' => true]);
        $outsider = User::factory()->create(['email' => 'outsider@e2e.test', 'active' => true]);

        DB::table('organization_user')->insert([
            ['organization_id' => $org->id, 'user_id' => $owner->id, 'role' => 'owner'],
            ['organization_id' => $org->id, 'user_id' => $admin->id, 'role' => 'admin'],
            ['organization_id' => $org->id, 'user_id' => $cashier->id, 'role' => 'cashier'],
            ['organization_id' => $otherOrg->id, 'user_id' => $outsider->id, 'role' => 'owner'],
        ]);
        DB::table('store_user')->insert([
            ['store_id' => $store->id, 'user_id' => $owner->id],
            ['store_id' => $store->id, 'user_id' => $admin->id],
            ['store_id' => $store->id, 'user_id' => $cashier->id],
        ]);

        // 1. Setup COA, open accounting period, and activate automatic posting policy (dual control)
        $roleAccounts = [];
        $codeNum = 1000;
        foreach (AutomaticPosting::ROLES as $role => [$label, $kind, $normal]) {
            $codeNum += 10;
            $acc = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/account", [
                'operation_id' => (string) Str::uuid(),
                'code' => (string) $codeNum,
                'name' => $label,
                'kind' => $kind,
                'normal_balance' => $normal,
            ])->assertCreated()->json('data');
            $roleAccounts[$role.'_account'] = $acc['id'];
        }
        $retainedAcc = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/account", [
            'operation_id' => (string) Str::uuid(),
            'code' => '3900',
            'name' => 'Laba Ditahan',
            'kind' => 'equity',
            'normal_balance' => 'credit',
        ])->assertCreated()->json('data');
        $expenseAcc = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/account", [
            'operation_id' => (string) Str::uuid(),
            'code' => '5900',
            'name' => 'Beban Listrik & Operasional',
            'kind' => 'expense',
            'normal_balance' => 'debit',
        ])->assertCreated()->json('data');

        $period = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/accounting_period", [
            'operation_id' => (string) Str::uuid(),
            'name' => 'Periode Berjalan',
            'starts_on' => $periodStart,
            'ends_on' => $periodEnd,
            'note' => 'Buka periode akuntansi',
        ])->assertCreated()->json('data');

        $policy = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/posting_policy", [
            'operation_id' => (string) Str::uuid(),
            ...$roleAccounts,
            'note' => 'Aktifkan pemetaan jurnal otomatis',
        ])->assertCreated()->json('data');
        $this->actingAs($admin)->postJson("/api/v1/organizations/{$org->id}/erp/posting_decide", [
            'operation_id' => (string) Str::uuid(),
            'id' => $policy['id'],
            'version' => 1,
            'decision' => 'approve',
            'note' => 'Setuju pemetaan jurnal',
        ])->assertCreated();

        // 2. Register raw material + buy 10 kg Rp500.000 + Rp100.000 ongkir = Rp600.000 (Rp60.000/kg) via quick_purchase
        $mat = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/material", [
            'operation_id' => (string) Str::uuid(),
            'code' => 'AYAM-E2E',
            'name' => 'Daging Ayam Fillet',
            'category' => 'raw_material',
            'unit' => 'kg',
            'minimum' => '2',
            'expiry_required' => true,
            'fefo_required' => true,
            'qc_required' => true,
        ])->assertCreated()->json('data');

        $buy = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/quick_purchase", [
            'operation_id' => (string) Str::uuid(),
            'store_id' => $store->id,
            'ordered_on' => $today,
            'quantities' => [$mat['id'] => '10'],
            'amounts' => [$mat['id'] => 500000],
            'expires_on' => [$mat['id'] => $expMat],
            'additional_cost' => 100000,
            'additional_cost_note' => 'Ongkir & es balok',
            'cash_account' => 'kas_kecil',
            'paid_now' => true,
            'note' => 'Belanja bahan awal',
        ])->assertCreated()->json('data');
        $this->assertSame('completed', $buy['quick_status']);
        $this->assertSame(600000, $buy['total_amount']);

        $lot = MaterialLot::where('material_id', $mat['id'])->firstOrFail();
        $this->assertSame(10000000, $lot->usable_quantity);
        $this->assertSame(600000, $lot->remaining_value);

        // 3. Create multi-packaging products + Birthday Bundle (16 pcs) + Production Recipe
        $prod25 = Product::create(['organization_id' => $org->id, 'sku' => 'DMS-OUT-25', 'name' => 'Dimsum Outlet Isi 25', 'condition' => 'frozen', 'pack_size' => 25, 'portion_size' => 1, 'wholesale_price' => 50000, 'retail_price' => 3000, 'active' => true]);
        $prod10 = Product::create(['organization_id' => $org->id, 'sku' => 'DMS-FRZ-10', 'name' => 'Dimsum Frozen Isi 10', 'condition' => 'frozen', 'pack_size' => 10, 'portion_size' => 1, 'wholesale_price' => 22000, 'retail_price' => 3000, 'active' => true]);
        $prod16 = Product::create(['organization_id' => $org->id, 'sku' => 'DMS-ULTAH-16', 'name' => 'Dimsum Box Ultah Isi 16', 'condition' => 'frozen', 'pack_size' => 16, 'portion_size' => 1, 'wholesale_price' => 45000, 'retail_price' => 55000, 'active' => true]);
        $bundleUltah = Product::create(['organization_id' => $org->id, 'sku' => 'PKT-ULTAH-16', 'name' => 'Paket Ultah Mix 16 (POS)', 'condition' => 'frozen', 'pack_size' => 1, 'portion_size' => 1, 'wholesale_price' => 0, 'retail_price' => 52000, 'active' => true]);

        // Attach POS bundle recipe: 1 Paket Ultah = 16 pieces of DMS-OUT-25
        DB::table('product_recipes')->insert([
            'id' => (string) Str::ulid(),
            'organization_id' => $org->id,
            'product_id' => $bundleUltah->id,
            'version' => 1,
            'active' => true,
            'portion_equivalent' => 16,
            'components' => json_encode([
                ['product_id' => $prod25->id, 'sku' => $prod25->sku, 'name' => $prod25->name, 'condition' => 'frozen', 'pieces' => 16],
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $recipe = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/recipe", [
            'operation_id' => (string) Str::uuid(),
            'product_id' => $prod25->id,
            'title' => 'Resep Dimsum Ayam Utama',
            'output_packs' => 8,
            'ingredients' => [$mat['id'] => '5'],
            'instructions' => 'Aduk, cetak, kukus setengah matang, bekukan.',
        ])->assertCreated()->json('data');

        // 4. Multi-Output Quick Production: 5kg Ayam (Rp300k) + Labor Rp60k + Overhead Rp40k = Rp400.000
        // Outputs: 6 pack x 25 (150 pcs) + 5 pack x 10 (50 pcs) = 200 pcs => EXACT HPP = Rp2.000 / biji!
        $prodRes = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/quick_production", [
            'operation_id' => (string) Str::uuid(),
            'store_id' => $store->id,
            'recipe_id' => $recipe['id'],
            'runs' => 1,
            'produced_on' => $today,
            'expires_on' => $expProd,
            'good_packs' => 6,
            'extra_outputs' => [$prod10->id => 5],
            'failed_pieces' => 0,
            'labor_cost' => 60000,
            'overhead_cost' => 40000,
            'auto_release' => true,
            'note' => 'Produksi multi kemasan harian',
        ])->assertCreated()->json('data');
        $this->assertSame('released', $prodRes['status']);

        $batch25 = InventoryBatch::where('product_id', $prod25->id)->firstOrFail();
        $batch10 = InventoryBatch::where('product_id', $prod10->id)->firstOrFail();
        $this->assertSame(150, $batch25->usable_pieces);
        $this->assertSame(50, $batch10->usable_pieces);
        $this->assertSame(300000, (int) DB::table('inventory_values')->where('inventory_batch_id', $batch25->id)->value('remaining_value'));
        $this->assertSame(100000, (int) DB::table('inventory_values')->where('inventory_batch_id', $batch10->id)->value('remaining_value'));
        $this->assertSame(300000, (int) $lot->fresh()->remaining_value);

        // 5. Repack #1: Unpack 1 pack of 25 -> 1 Box Ultah Isi 16 + Rp4.000 box cost + 9 leftover pieces to opened!
        $repackPayload = [
            'operation_id' => (string) Str::uuid(),
            'source_batch_id' => $batch25->id,
            'expected_revision' => $batch25->stock_revision,
            'source_bucket' => 'usable',
            'source_packs' => 1,
            'target_product_id' => $prod16->id,
            'target_packs' => 1,
            'waste_pieces' => 0,
            'packaging_cost' => 4000,
            'note' => 'Kemas ulang pesanan box ultah isi 16',
        ];
        // ACL check: cashier & cross-tenant outsider denied
        $this->actingAs($cashier)->postJson("/api/v1/stores/{$store->id}/inventory/repack", $repackPayload)->assertForbidden();
        $this->actingAs($outsider)->postJson("/api/v1/stores/{$store->id}/inventory/repack", $repackPayload)->assertForbidden();
        // Bundle cannot be repacked as physical stock
        $this->actingAs($owner)->postJson("/api/v1/stores/{$store->id}/inventory/repack", [
            ...$repackPayload,
            'operation_id' => (string) Str::uuid(),
            'target_product_id' => $bundleUltah->id,
        ])->assertStatus(422);

        $repack1 = $this->actingAs($owner)->postJson("/api/v1/stores/{$store->id}/inventory/repack", $repackPayload)
            ->assertCreated()
            ->json('data');
        // Replay with identical operation_id is strictly idempotent
        $repack1Replay = $this->actingAs($owner)->postJson("/api/v1/stores/{$store->id}/inventory/repack", $repackPayload)
            ->assertCreated()
            ->json('data');
        $this->assertSame($repack1['id'], $repack1Replay['id']);

        $this->assertSame(25, $repack1['in_pieces']);
        $this->assertSame(16, $repack1['out_pieces']);
        $this->assertSame(9, $repack1['leftover_opened_pieces']);
        $this->assertSame(32000, $repack1['transferred_cost_idr']);
        $this->assertSame(4000, $repack1['packaging_cost_idr']);
        $this->assertSame(36000, $repack1['target_total_cost_idr']);
        $this->assertSame(2250, $repack1['target_unit_cost_floor_idr']);
        $this->assertSame($expProd, $repack1['expires_on']);

        $batch25->refresh();
        $batch16 = InventoryBatch::findOrFail($repack1['target_batch_id']);
        $this->assertSame(125, $batch25->usable_pieces);
        $this->assertSame(9, $batch25->opened_pieces);
        $this->assertSame(16, $batch16->usable_pieces);
        $this->assertSame($expProd, $batch16->expires_on->format('Y-m-d'));
        // Exact HPP conservation: 268.000 + 36.000 === 300.000 + 4.000 (0 Rupiah drift!)
        $this->assertSame(268000, (int) DB::table('inventory_values')->where('inventory_batch_id', $batch25->id)->value('remaining_value'));
        $this->assertSame(36000, (int) DB::table('inventory_values')->where('inventory_batch_id', $batch16->id)->value('remaining_value'));

        // 6. Repack #2 with waste: Unpack 1 pack of 25 -> 2 packs of 10 (20 pcs) + 5 broken pieces (waste = Rp10.000)
        $repack2 = $this->actingAs($owner)->postJson("/api/v1/stores/{$store->id}/inventory/repack", [
            'operation_id' => (string) Str::uuid(),
            'source_batch_id' => $batch25->id,
            'expected_revision' => $batch25->stock_revision,
            'source_bucket' => 'usable',
            'source_packs' => 1,
            'target_product_id' => $prod10->id,
            'target_packs' => 2,
            'waste_pieces' => 5,
            'packaging_cost' => 0,
            'note' => 'Pecah pack 25 ke frozen isi 10 (5 biji rusak)',
        ])->assertCreated()->json('data');
        $this->assertSame(40000, $repack2['transferred_cost_idr']);
        $this->assertSame(10000, $repack2['waste_cost_idr']);
        $batch25->refresh();
        $this->assertSame(100, $batch25->usable_pieces);
        $this->assertSame(9, $batch25->opened_pieces);
        $this->assertSame(218000, (int) DB::table('inventory_values')->where('inventory_batch_id', $batch25->id)->value('remaining_value'));

        // 7. Booth Open + Cook on DMS-OUT-25: open 1 pack (25 pcs -> opened = 34), cook 30 pcs -> 30 ready
        $this->actingAs($cashier)->postJson("/api/v1/stores/{$store->id}/inventory/processes", [
            'operation_id' => (string) Str::uuid(),
            'batch_id' => $batch25->id,
            'expected_revision' => $batch25->stock_revision,
            'kind' => 'open',
            'quantity_packs' => 1,
            'reason' => 'Buka pagi booth',
        ])->assertCreated();
        $batch25->refresh();

        $this->actingAs($cashier)->postJson("/api/v1/stores/{$store->id}/inventory/processes", [
            'operation_id' => (string) Str::uuid(),
            'batch_id' => $batch25->id,
            'expected_revision' => $batch25->stock_revision,
            'kind' => 'cook',
            'input_pieces' => 30,
            'output_pieces' => 30,
            'reason' => 'Kukus sesi pagi',
        ])->assertCreated();
        $batch25->refresh();
        $this->assertSame(30, $batch25->ready_pieces);

        // 8. POS Shift Open -> Sale #1 (10 pcs = Rp30.000, HPP Rp20.000) -> Sale #2 (1 Birthday Bundle 16 pcs = Rp52.000, HPP Rp32.000) -> End-of-day return -> Close Shift
        $shift = $this->actingAs($cashier)->postJson("/api/v1/stores/{$store->id}/shifts", [
            'operation_id' => (string) Str::uuid(),
            'device_name' => 'Tablet Kasir 1',
            'opening_cash' => 100000,
            'note' => 'Buka shift pagi',
        ])->assertCreated()->json('data');

        // Sale 1: 10 pcs ready DMS-OUT-25
        $intent1 = $this->actingAs($cashier)->postJson("/api/v1/stores/{$store->id}/sales/intents", [
            'operation_id' => (string) Str::uuid(),
            'shift_id' => $shift['id'],
            'lines' => [[
                'product_id' => $prod25->id,
                'unit' => 'piece',
                'quantity' => 10,
                'allocations' => [['batch_id' => $batch25->id, 'bucket' => 'ready', 'quantity' => 10]],
            ]],
        ])->assertCreated()->json('data');
        $this->actingAs($cashier)->postJson("/api/v1/sales/intents/{$intent1['id']}/pay", [
            'operation_id' => (string) Str::uuid(),
            'payment_method' => 'cash',
            'cash_received' => 50000,
        ])->assertOk();

        // Sale 2: 1 Paket Ultah Mix 16 (Bundle dynamically consumes 16 ready pieces from DMS-OUT-25!)
        $intent2 = $this->actingAs($cashier)->postJson("/api/v1/stores/{$store->id}/sales/intents", [
            'operation_id' => (string) Str::uuid(),
            'shift_id' => $shift['id'],
            'lines' => [[
                'product_id' => $bundleUltah->id,
                'unit' => 'piece',
                'quantity' => 1,
                'allocations' => [[
                    'batch_id' => $batch25->id,
                    'bucket' => 'ready',
                    'component_product_id' => $prod25->id,
                    'quantity' => 16,
                ]],
            ]],
        ])->assertCreated()->json('data');
        $this->actingAs($cashier)->postJson("/api/v1/sales/intents/{$intent2['id']}/pay", [
            'operation_id' => (string) Str::uuid(),
            'payment_method' => 'cash',
            'cash_received' => 60000,
        ])->assertOk();

        // Remaining ready = 30 - 10 - 16 = 4 pcs -> End-of-day return: 3 pcs chiller_ok + 1 pc waste (Rp2.000 loss)
        $batch25->refresh();
        $this->assertSame(4, $batch25->ready_pieces);
        $this->actingAs($cashier)->postJson("/api/v1/stores/{$store->id}/inventory/processes", [
            'operation_id' => (string) Str::uuid(),
            'batch_id' => $batch25->id,
            'expected_revision' => $batch25->stock_revision,
            'kind' => 'return_cooked',
            'return_pieces' => 3,
            'waste_pieces' => 1,
            'condition_status' => 'mixed',
            'reason' => 'Sisa kukus tutup hari',
        ])->assertCreated();

        // Check remaining value on batch25: 109 - 26 sold - 1 waste = 82 pcs -> 82 * 2000 = Rp164.000 EXACTLY!
        $batch25->refresh();
        $this->assertSame(82, $batch25->usable_pieces + $batch25->opened_pieces + $batch25->ready_pieces);
        $this->assertSame(164000, (int) DB::table('inventory_values')->where('inventory_batch_id', $batch25->id)->value('remaining_value'));

        // Close shift (opening 100.000 + sales 82.000 = 182.000)
        $shiftDetail = $this->actingAs($cashier)->getJson("/api/v1/shifts/{$shift['id']}")->assertOk()->json('data');
        $this->actingAs($cashier)->postJson("/api/v1/shifts/{$shift['id']}/close", [
            'operation_id' => (string) Str::uuid(),
            'version' => (int) $shiftDetail['version'],
            'counted_cash' => 182000,
            'note' => 'Tutup shift sesuai',
        ])->assertOk();

        // 9. Retail Frozen Consignment (5 packs of DMS-FRZ-10) -> Reconcile 2 remaining (3 sold = Rp66.000) -> Payment
        $cust = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/retail-frozen/customers", [
            'operation_id' => (string) Str::uuid(),
            'name' => 'Toko Frozen Bu Siti',
            'phone' => '0812345',
            'address' => 'Pacitan',
            'default_scheme' => 'consignment',
            'credit_days' => 7,
        ])->assertCreated()->json('data');

        $rfTx = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/retail-frozen/transactions", [
            'operation_id' => (string) Str::uuid(),
            'customer_id' => $cust['id'],
            'store_id' => $store->id,
            'number' => 'RF-E2E-001',
            'scheme' => 'consignment',
            'sent_on' => $today,
            'lines' => [[
                'batch_id' => $batch10->id,
                'packs' => 5,
                'unit_price' => 22000,
            ]],
            'note' => 'Titip mingguan',
        ])->assertCreated()->json('data');

        $rfRec = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/retail-frozen/transactions/{$rfTx['id']}/reconcile", [
            'operation_id' => (string) Str::uuid(),
            'version' => (int) $rfTx['version'],
            'reconciled_on' => $today,
            'lines' => [[
                'batch_id' => $batch10->id,
                'remaining_packs' => 2,
                'return_packs' => 0,
            ]],
            'note' => 'Rekon minggu 1',
        ])->assertOk()->json('data');
        $this->assertSame(66000, (int) $rfRec['total_sold_value']);

        $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/retail-frozen/transactions/{$rfTx['id']}/payments", [
            'operation_id' => (string) Str::uuid(),
            'version' => (int) $rfRec['version'],
            'amount' => 66000,
            'method' => 'bank_transfer',
            'cash_account' => 'bank',
            'paid_on' => $today,
            'reference' => 'TRF-SITI-01',
            'note' => 'Transfer lunas rekon',
        ])->assertOk();

        // 10. Record Operating Expense (Rp25.000) -> Admin posts draft journal (dual-control)
        $expJournal = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/expense", [
            'operation_id' => (string) Str::uuid(),
            'period_id' => $period['id'],
            'number' => 'EXP-LISTRIK-01',
            'posted_on' => $today,
            'expense_account_id' => $expenseAcc['id'],
            'payment_account_id' => $roleAccounts['cash_account'],
            'amount' => 25000,
            'evidence' => 'Struk token PLN',
            'note' => 'Token listrik booth',
        ])->assertCreated()->json('data');

        $this->actingAs($admin)->postJson("/api/v1/organizations/{$org->id}/erp/journal_decide", [
            'operation_id' => (string) Str::uuid(),
            'id' => $expJournal['id'],
            'version' => (int) $expJournal['version'],
            'decision' => 'post',
            'note' => 'Setuju & posting biaya listrik',
        ])->assertCreated();

        // 10a. Cash Sales Report (explicit ISO-8601 WIB boundaries)
        $fromIso = urlencode($today.'T00:00:00+07:00');
        $toIso = urlencode(now('Asia/Jakarta')->addDay()->format('Y-m-d').'T00:00:00+07:00');
        $cashReport = $this->actingAs($owner)->getJson("/api/v1/organizations/{$org->id}/reports/cash-sales?from={$fromIso}&to={$toIso}&store_id={$store->id}")
            ->assertOk()
            ->json('data');
        $this->assertSame(82000, (int) ($cashReport['totals']['net_sales'] ?? 0));
        $this->assertSame(2, (int) ($cashReport['totals']['transaction_count'] ?? 0));

        // 10b. Cash Flow Report (section=cash_flow)
        $cf = $this->actingAs($owner)->getJson("/api/v1/organizations/{$org->id}/erp/context?section=cash_flow&from={$today}&to={$today}")
            ->assertOk()
            ->json();
        $this->assertNotEmpty($cf['data']);

        // Run the automatic accounting worker (scheduled every minute in Compose) to post all queued operational journals
        $postedCount = app(AutomaticPosting::class)->drain(500);
        $this->assertGreaterThan(0, $postedCount);

        // 10c. Trial Balance (server itself aborts 409 if sumDebit !== sumCredit; verify exact COGS Rp112.000 [52k POS + 60k Retail Frozen] & Sales Rp148.000 [82k POS + 66k Retail Frozen]!)
        $tb = $this->actingAs($owner)->getJson("/api/v1/organizations/{$org->id}/erp/context?section=trial_balance&period_id={$period['id']}")
            ->assertOk()
            ->json('data');
        $cogsRow = collect($tb)->firstWhere('id', $roleAccounts['cogs_account']);
        $salesRow = collect($tb)->firstWhere('id', $roleAccounts['sales_account']);
        $totalRow = collect($tb)->firstWhere('id', 'TOTAL');
        $this->assertNotNull($cogsRow);
        $this->assertNotNull($salesRow);
        $this->assertNotNull($totalRow);
        $this->assertStringContainsString('debit Rp112000', $cogsRow['summary']);
        $this->assertStringContainsString('kredit Rp148000', $salesRow['summary']);

        // 10d. Income Statement & Balance Sheet load cleanly
        $this->actingAs($owner)->getJson("/api/v1/organizations/{$org->id}/erp/context?section=income_statement&period_id={$period['id']}")->assertOk();
        $this->actingAs($owner)->getJson("/api/v1/organizations/{$org->id}/erp/context?section=balance_sheet&period_id={$period['id']}")->assertOk();

        // 10e. Retail Frozen now auto-posts cleanly to GL — zero review_required events should remain!
        $events = DB::table('accounting_events')->where('organization_id', $org->id)->where('status', 'review_required')->get();
        $this->assertCount(0, $events, 'Semua event POS & Retail Frozen harus otomatis terposting tanpa antrean review_required.');

        // Formal Period Closing (Owner proposes -> Admin approves) using latest period version
        $latestPeriodVersion = (int) DB::table('accounting_periods')->where('id', $period['id'])->value('version');
        $closing = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/closing_propose", [
            'operation_id' => (string) Str::uuid(),
            'id' => $period['id'],
            'version' => $latestPeriodVersion,
            'retained_account_id' => $retainedAcc['id'],
            'note' => 'Tutup buku akhir bulan',
        ])->assertCreated()->json('data');

        $closed = $this->actingAs($admin)->postJson("/api/v1/organizations/{$org->id}/erp/closing_decide", [
            'operation_id' => (string) Str::uuid(),
            'id' => $closing['id'],
            'version' => (int) $closing['version'],
            'decision' => 'approve',
            'note' => 'Setuju tutup buku formal',
        ])->assertCreated()->json('data');
        $this->assertSame('posted', $closed['status']);
        // Exact Net Profit/Loss check: Sales 148.000 (82k POS + 66k Retail Frozen) - COGS 112.000 (52k + 60k) - Waste Loss (10.000 + 2.000) - Expense 25.000 = -1.000!
        $this->assertSame(-1000, (int) $closing['profit']);
        $this->assertSame('closed', DB::table('accounting_periods')->where('id', $period['id'])->value('status'));
    }

    public function test_multi_ingredient_recipes_and_multi_product_dimsum_sosis_tahu_tuna_exact_hpp(): void
    {
        $today = now('Asia/Jakarta')->format('Y-m-d');
        $expMat = now('Asia/Jakarta')->addDays(14)->format('Y-m-d');
        $expProd = now('Asia/Jakarta')->addDays(30)->format('Y-m-d');
        $periodStart = now('Asia/Jakarta')->startOfMonth()->format('Y-m-d');

        $org = Organization::create(['name' => 'TestyCo Dapur Multi Produk', 'type' => 'center', 'contact' => '0812', 'address' => 'Pacitan', 'active' => true]);
        $store = Store::create(['organization_id' => $org->id, 'name' => 'Dapur & Booth Pusat', 'region' => 'Pacitan', 'address' => 'Pacitan', 'active' => true]);
        $owner = User::factory()->create(['email' => 'owner@multi.test', 'active' => true]);
        $admin = User::factory()->create(['email' => 'admin@multi.test', 'active' => true]);
        $cashier = User::factory()->create(['email' => 'cashier@multi.test', 'active' => true]);

        DB::table('organization_user')->insert([
            ['organization_id' => $org->id, 'user_id' => $owner->id, 'role' => 'owner'],
            ['organization_id' => $org->id, 'user_id' => $admin->id, 'role' => 'admin'],
            ['organization_id' => $org->id, 'user_id' => $cashier->id, 'role' => 'cashier'],
        ]);
        DB::table('store_user')->insert([
            ['store_id' => $store->id, 'user_id' => $owner->id],
            ['store_id' => $store->id, 'user_id' => $admin->id],
            ['store_id' => $store->id, 'user_id' => $cashier->id],
        ]);

        // Setup COA, period, active automatic posting policy
        $roleAccounts = [];
        $codeNum = 1000;
        foreach (AutomaticPosting::ROLES as $role => [$label, $kind, $normal]) {
            $codeNum += 10;
            $acc = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/account", [
                'operation_id' => (string) Str::uuid(),
                'code' => (string) $codeNum,
                'name' => $label,
                'kind' => $kind,
                'normal_balance' => $normal,
            ])->assertCreated()->json('data');
            $roleAccounts[$role.'_account'] = $acc['id'];
        }
        $period = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/accounting_period", [
            'operation_id' => (string) Str::uuid(),
            'name' => 'Periode Multi Produk',
            'starts_on' => $periodStart,
            'ends_on' => $today,
            'note' => 'Periode multi produk',
        ])->assertCreated()->json('data');
        $policy = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/posting_policy", [
            'operation_id' => (string) Str::uuid(),
            ...$roleAccounts,
            'note' => 'Aktivasi jurnal otomatis',
        ])->assertCreated()->json('data');
        $this->actingAs($admin)->postJson("/api/v1/organizations/{$org->id}/erp/posting_decide", [
            'operation_id' => (string) Str::uuid(),
            'id' => $policy['id'],
            'version' => 1,
            'decision' => 'approve',
            'note' => 'Approve mapping',
        ])->assertCreated();

        // 1. Register 9 realistic materials across kg, g, l, ml, pcs (protein, spices, sauces, wrappers)
        $defs = [
            'ayam' => ['AYAM', 'Daging Ayam Fillet', 'kg', '10', 400000],
            'tuna' => ['TUNA', 'Daging Ikan Tuna', 'kg', '5', 250000],
            'tahu' => ['TAHU', 'Tahu Putih Segar', 'pcs', '200', 100000],
            'baput' => ['BAPUT', 'Bawang Putih', 'kg', '2', 80000],
            'bamer' => ['BAMER', 'Bawang Merah', 'kg', '1', 40000],
            'kecap' => ['KECAP', 'Kecap Asin', 'l', '1', 30000],
            'tapioka' => ['TAPIOKA', 'Tepung Tapioka', 'kg', '5', 75000],
            'kulit' => ['KULIT', 'Kulit Pangsit Dimsum', 'pcs', '500', 50000],
            'selongsong' => ['CASING', 'Selongsong Sosis', 'pcs', '200', 40000],
        ];
        $mats = [];
        $buyQty = [];
        $buyAmt = [];
        foreach ($defs as $k => [$code, $name, $unit, $qty, $amt]) {
            $m = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/material", [
                'operation_id' => (string) Str::uuid(),
                'code' => $code,
                'name' => $name,
                'category' => in_array($k, ['kulit', 'selongsong'], true) ? 'packaging' : 'raw_material',
                'unit' => $unit,
                'minimum' => '0',
                'expiry_required' => true,
                'fefo_required' => true,
                'qc_required' => false,
            ])->assertCreated()->json('data');
            $mats[$k] = $m['id'];
            $buyQty[$m['id']] = $qty;
            $buyAmt[$m['id']] = $amt;
        }

        // 2. ONE single Quick Purchase buying ALL 9 ingredients + Rp45.000 delivery fee allocated proportionally!
        $totalBaseBuy = array_sum($buyAmt); // Rp1.065.000
        $deliveryFee = 45000;
        $totalBuyWithFreight = $totalBaseBuy + $deliveryFee; // Rp1.110.000
        $buy = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/quick_purchase", [
            'operation_id' => (string) Str::uuid(),
            'store_id' => $store->id,
            'ordered_on' => $today,
            'quantities' => $buyQty,
            'amounts' => $buyAmt,
            'default_expires_on' => $expMat,
            'additional_cost' => $deliveryFee,
            'additional_cost_note' => 'Ongkir pasar pagi 9 bahan',
            'cash_account' => 'kas_besar',
            'paid_now' => true,
            'note' => 'Belanja 9 bahan sekaligus (dimsum, tahu tuna, sosis)',
        ])->assertCreated()->json('data');
        $this->assertSame('completed', $buy['quick_status']);
        $this->assertSame($totalBuyWithFreight, (int) $buy['total_amount']);
        $this->assertSame($totalBuyWithFreight, (int) MaterialLot::where('organization_id', $org->id)->sum('remaining_value'));

        // 3. Create 4 finished SKUs across 3 distinct product lines (Dimsum, Tahu Tuna, Sosis)
        $dimsum25 = Product::create(['organization_id' => $org->id, 'sku' => 'DMS-25', 'name' => 'Dimsum Ayam Outlet Isi 25', 'condition' => 'frozen', 'pack_size' => 25, 'portion_size' => 1, 'wholesale_price' => 50000, 'retail_price' => 3000, 'active' => true]);
        $dimsum10 = Product::create(['organization_id' => $org->id, 'sku' => 'DMS-10', 'name' => 'Dimsum Ayam Frozen Isi 10', 'condition' => 'frozen', 'pack_size' => 10, 'portion_size' => 1, 'wholesale_price' => 22000, 'retail_price' => 3000, 'active' => true]);
        $tahuTuna10 = Product::create(['organization_id' => $org->id, 'sku' => 'TTN-10', 'name' => 'Tahu Tuna Pacitan Isi 10', 'condition' => 'frozen', 'pack_size' => 10, 'portion_size' => 1, 'wholesale_price' => 20000, 'retail_price' => 2500, 'active' => true]);
        $sosis10 = Product::create(['organization_id' => $org->id, 'sku' => 'SOS-10', 'name' => 'Sosis Ayam Homemade Isi 10', 'condition' => 'frozen', 'pack_size' => 10, 'portion_size' => 1, 'wholesale_price' => 24000, 'retail_price' => 3500, 'active' => true]);

        // 4. Create 3 Multi-Ingredient Recipes sharing common spices (bawang putih, bawang merah, kecap asin, tapioka)
        $recipeDimsum = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/recipe", [
            'operation_id' => (string) Str::uuid(),
            'product_id' => $dimsum25->id,
            'title' => 'Resep Dimsum Ayam Bumbu Lengkap',
            'output_packs' => 8,
            'ingredients' => [
                $mats['ayam'] => '4',
                $mats['tapioka'] => '1',
                $mats['baput'] => '0.25', // 250g
                $mats['bamer'] => '0.15', // 150g
                $mats['kecap'] => '0.2',  // 200ml
                $mats['kulit'] => '200',
            ],
            'instructions' => 'Giling ayam + bawang + kecap + tapioka, bungkus kulit pangsit.',
        ])->assertCreated()->json('data');

        $recipeTahuTuna = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/recipe", [
            'operation_id' => (string) Str::uuid(),
            'product_id' => $tahuTuna10->id,
            'title' => 'Resep Tahu Tuna Pacitan',
            'output_packs' => 12,
            'ingredients' => [
                $mats['tuna'] => '3',
                $mats['tahu'] => '120',
                $mats['tapioka'] => '1',
                $mats['baput'] => '0.2',  // 200g
                $mats['bamer'] => '0.1',  // 100g
                $mats['kecap'] => '0.1',  // 100ml
            ],
            'instructions' => 'Haluskan ikan tuna + bumbu + tapioka, isikan ke tahu putih lalu kukus.',
        ])->assertCreated()->json('data');

        $recipeSosis = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/recipe", [
            'operation_id' => (string) Str::uuid(),
            'product_id' => $sosis10->id,
            'title' => 'Resep Sosis Ayam Homemade',
            'output_packs' => 10,
            'ingredients' => [
                $mats['ayam'] => '3',
                $mats['tapioka'] => '0.5',
                $mats['baput'] => '0.15', // 150g
                $mats['kecap'] => '0.1',  // 100ml
                $mats['selongsong'] => '100',
            ],
            'instructions' => 'Emulsi ayam + bumbu + tapioka, masukkan ke selongsong sosis lalu rebus.',
        ])->assertCreated()->json('data');

        // 5. Run all 3 productions via quick_production (auto-FEFO consumes all shared spices & proteins accurately!)
        $laborAndOverhead = 0;
        $p1 = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/quick_production", [
            'operation_id' => (string) Str::uuid(),
            'store_id' => $store->id,
            'recipe_id' => $recipeDimsum['id'],
            'runs' => 1,
            'produced_on' => $today,
            'expires_on' => $expProd,
            'good_packs' => 6,
            'extra_outputs' => [$dimsum10->id => 5], // 150 + 50 = 200 pcs
            'labor_cost' => 30000,
            'overhead_cost' => 20000,
            'auto_release' => true,
            'note' => 'Masak Dimsum Multi Kemasan',
        ])->assertCreated()->json('data');
        $laborAndOverhead += 50000;

        $p2 = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/quick_production", [
            'operation_id' => (string) Str::uuid(),
            'store_id' => $store->id,
            'recipe_id' => $recipeTahuTuna['id'],
            'runs' => 1,
            'produced_on' => $today,
            'expires_on' => $expProd,
            'good_packs' => 12, // 120 pcs
            'labor_cost' => 25000,
            'overhead_cost' => 15000,
            'auto_release' => true,
            'note' => 'Masak Tahu Tuna',
        ])->assertCreated()->json('data');
        $laborAndOverhead += 40000;

        $p3 = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/quick_production", [
            'operation_id' => (string) Str::uuid(),
            'store_id' => $store->id,
            'recipe_id' => $recipeSosis['id'],
            'runs' => 1,
            'produced_on' => $today,
            'expires_on' => $expProd,
            'good_packs' => 10, // 100 pcs
            'labor_cost' => 20000,
            'overhead_cost' => 10000,
            'auto_release' => true,
            'note' => 'Masak Sosis Ayam',
        ])->assertCreated()->json('data');
        $laborAndOverhead += 30000;

        $this->assertSame('released', $p1['status']);
        $this->assertSame('released', $p2['status']);
        $this->assertSame('released', $p3['status']);

        // EXACT RUPIAH CONSERVATION CHECK across ALL 9 material lots & ALL 4 finished product batches!
        $remainingRawValue = (int) MaterialLot::where('organization_id', $org->id)->sum('remaining_value');
        $finishedValue = (int) DB::table('inventory_values')->where('organization_id', $org->id)->sum('remaining_value');
        $this->assertSame(
            $totalBuyWithFreight + $laborAndOverhead,
            $remainingRawValue + $finishedValue,
            'Total aset sisa 9 bahan + HPP 4 batch produk jadi (Dimsum 25, Dimsum 10, Tahu Tuna, Sosis) harus persis sama dengan total belanja + ongkir + tenaga + overhead (selisih Rp0)!',
        );

        // Verify shared spice Bawang Putih quantity: bought 2kg - 0.25kg (dimsum) - 0.20kg (tahu tuna) - 0.15kg (sosis) = 1.40kg (1.400.000 mg) EXACTLY!
        $baputLot = MaterialLot::where('material_id', $mats['baput'])->firstOrFail();
        $this->assertSame(1400000, (int) $baputLot->usable_quantity);

        // Verify shared Kecap Asin quantity: bought 1l - 0.2l - 0.1l - 0.1l = 0.6l (600.000 ul) EXACTLY!
        $kecapLot = MaterialLot::where('material_id', $mats['kecap'])->firstOrFail();
        $this->assertSame(600000, (int) $kecapLot->usable_quantity);

        // 6. Sell ALL 3 product lines (Dimsum + Tahu Tuna + Sosis) in ONE POS receipt and verify Trial Balance COGS!
        $bDimsum = InventoryBatch::where('product_id', $dimsum25->id)->firstOrFail();
        $bTahu = InventoryBatch::where('product_id', $tahuTuna10->id)->firstOrFail();
        $bSosis = InventoryBatch::where('product_id', $sosis10->id)->firstOrFail();

        // Open 1 pack + cook 10 pcs of each
        foreach ([$bDimsum, $bTahu, $bSosis] as $b) {
            $this->actingAs($cashier)->postJson("/api/v1/stores/{$store->id}/inventory/processes", [
                'operation_id' => (string) Str::uuid(),
                'batch_id' => $b->id,
                'expected_revision' => $b->stock_revision,
                'kind' => 'open',
                'quantity_packs' => 1,
                'reason' => 'Buka jualan',
            ])->assertCreated();
            $b->refresh();
            $this->actingAs($cashier)->postJson("/api/v1/stores/{$store->id}/inventory/processes", [
                'operation_id' => (string) Str::uuid(),
                'batch_id' => $b->id,
                'expected_revision' => $b->stock_revision,
                'kind' => 'cook',
                'input_pieces' => 10,
                'output_pieces' => 10,
                'reason' => 'Kukus/goreng siap saji',
            ])->assertCreated();
            $b->refresh();
        }

        $shift = $this->actingAs($cashier)->postJson("/api/v1/stores/{$store->id}/shifts", [
            'operation_id' => (string) Str::uuid(),
            'device_name' => 'POS Multi Produk',
            'opening_cash' => 50000,
            'note' => 'Shift multi produk',
        ])->assertCreated()->json('data');

        $beforeFinished = (int) DB::table('inventory_values')->where('organization_id', $org->id)->sum('remaining_value');
        $intent = $this->actingAs($cashier)->postJson("/api/v1/stores/{$store->id}/sales/intents", [
            'operation_id' => (string) Str::uuid(),
            'shift_id' => $shift['id'],
            'lines' => [
                ['product_id' => $dimsum25->id, 'unit' => 'piece', 'quantity' => 5, 'allocations' => [['batch_id' => $bDimsum->id, 'bucket' => 'ready', 'quantity' => 5]]],
                ['product_id' => $tahuTuna10->id, 'unit' => 'piece', 'quantity' => 4, 'allocations' => [['batch_id' => $bTahu->id, 'bucket' => 'ready', 'quantity' => 4]]],
                ['product_id' => $sosis10->id, 'unit' => 'piece', 'quantity' => 2, 'allocations' => [['batch_id' => $bSosis->id, 'bucket' => 'ready', 'quantity' => 2]]],
            ],
        ])->assertCreated()->json('data');
        // Total price = 5*3000 (15.000) + 4*2500 (10.000) + 2*3500 (7.000) = Rp32.000
        $this->actingAs($cashier)->postJson("/api/v1/sales/intents/{$intent['id']}/pay", [
            'operation_id' => (string) Str::uuid(),
            'payment_method' => 'cash',
            'cash_received' => 50000,
        ])->assertOk();

        $afterFinished = (int) DB::table('inventory_values')->where('organization_id', $org->id)->sum('remaining_value');
        $actualCogs = $beforeFinished - $afterFinished;
        $this->assertGreaterThan(0, $actualCogs);

        app(AutomaticPosting::class)->drain(500);
        $tb = $this->actingAs($owner)->getJson("/api/v1/organizations/{$org->id}/erp/context?section=trial_balance&period_id={$period['id']}")
            ->assertOk()
            ->json('data');
        $cogsRow = collect($tb)->firstWhere('id', $roleAccounts['cogs_account']);
        $salesRow = collect($tb)->firstWhere('id', $roleAccounts['sales_account']);
        $this->assertStringContainsString('debit Rp'.$actualCogs, $cogsRow['summary']);
        $this->assertStringContainsString('kredit Rp32000', $salesRow['summary']);
    }
}
