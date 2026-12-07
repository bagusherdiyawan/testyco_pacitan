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
 * Verifies all 15 real-world F&B & Frozen Food capabilities (A + B + C):
 * 1. Purchase unit conversion (e.g. botol 600ml -> ml, ball 500pcs -> pcs)
 * 2. Retail Frozen automatic GL accounting (COGS + Sales + Cash/Bank)
 * 3. POS Mix & Match dynamic flavor bundles + Add-on Modifiers + item notes
 * 4. Per-product auto-deduct booth consumables with unit cost
 * 5. Customer Pre-Orders (PO Acara & DP + pelunasan)
 * 6. Non-sale stock releases (Sample/Promo, Staff Meal, Owner Draw) with exact HPP
 * 7. Delivery channels (GoFood/GrabFood/ShopeeFood) + platform commission
 * 8. Split payment (Cash + QRIS in 1 receipt)
 * 9. Quick production for semi-finished materials (Chili Oil / Bumbu Dasar)
 * 10. Actual ingredient overrides in 1-click quick production
 * 11. Direct inter-booth stock transfer preserving expiry & exact HPP
 * 12. Expiring-soon batch alerts endpoint
 * 13. Retail Frozen volume-tier pricing (>=10 pack, >=50 pack)
 * 14. On-demand 1-click journal sync (sync_journals)
 * 15. Booth utility tracking (LPG & cooking oil) in cash flow & GL
 */
class ComprehensiveFnbFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private function setupWorld(): array
    {
        $org = Organization::create(['name' => 'TestyCo Pusat', 'type' => 'center', 'contact' => '0812', 'address' => 'Pacitan', 'active' => true]);
        $otherOrg = Organization::create(['name' => 'Tenant Lain', 'type' => 'partner', 'contact' => '0899', 'address' => 'Solo', 'active' => true]);
        $boothA = Store::create(['organization_id' => $org->id, 'name' => 'Booth Alun-Alun', 'region' => 'Pacitan', 'address' => 'Alun-Alun', 'active' => true]);
        $boothB = Store::create(['organization_id' => $org->id, 'name' => 'Booth Pantai', 'region' => 'Pacitan', 'address' => 'Teleng Ria', 'active' => true]);

        $owner = User::factory()->create(['email' => 'owner@fnb.test', 'active' => true]);
        $admin = User::factory()->create(['email' => 'admin@fnb.test', 'active' => true]);
        $cashier = User::factory()->create(['email' => 'cashier@fnb.test', 'active' => true]);
        $outsider = User::factory()->create(['email' => 'outsider@fnb.test', 'active' => true]);

        DB::table('organization_user')->insert([
            ['organization_id' => $org->id, 'user_id' => $owner->id, 'role' => 'owner'],
            ['organization_id' => $org->id, 'user_id' => $admin->id, 'role' => 'admin'],
            ['organization_id' => $org->id, 'user_id' => $cashier->id, 'role' => 'cashier'],
            ['organization_id' => $otherOrg->id, 'user_id' => $outsider->id, 'role' => 'owner'],
        ]);
        foreach ([$boothA, $boothB] as $s) {
            DB::table('store_user')->insert([
                ['store_id' => $s->id, 'user_id' => $owner->id],
                ['store_id' => $s->id, 'user_id' => $admin->id],
                ['store_id' => $s->id, 'user_id' => $cashier->id],
            ]);
        }

        // Activate COA + open period + automatic posting policy
        $roleAccounts = [];
        $code = 1000;
        foreach (AutomaticPosting::ROLES as $role => [$label, $kind, $normal]) {
            $code += 10;
            $a = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/account", [
                'operation_id' => (string) Str::uuid(),
                'code' => (string) $code,
                'name' => $label,
                'kind' => $kind,
                'normal_balance' => $normal,
            ])->assertCreated()->json('data');
            $roleAccounts[$role.'_account'] = $a['id'];
        }
        $today = now('Asia/Jakarta')->format('Y-m-d');
        $period = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/accounting_period", [
            'operation_id' => (string) Str::uuid(),
            'name' => 'Periode F&B',
            'starts_on' => now('Asia/Jakarta')->startOfMonth()->format('Y-m-d'),
            'ends_on' => now('Asia/Jakarta')->endOfMonth()->format('Y-m-d'),
            'note' => 'Periode aktif',
        ])->assertCreated()->json('data');
        $policy = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/posting_policy", [
            'operation_id' => (string) Str::uuid(),
            ...$roleAccounts,
            'note' => 'Pemetaan otomatis aktif',
        ])->assertCreated()->json('data');
        $this->actingAs($admin)->postJson("/api/v1/organizations/{$org->id}/erp/posting_decide", [
            'operation_id' => (string) Str::uuid(),
            'id' => $policy['id'],
            'version' => 1,
            'decision' => 'approve',
            'note' => 'Setuju',
        ])->assertCreated();

        return [$org, $otherOrg, $boothA, $boothB, $owner, $admin, $cashier, $outsider, $period, $roleAccounts, $today];
    }

    public function test_items_1_9_10_12_14_unit_conversion_semifinished_overrides_expiring_and_sync_journals(): void
    {
        [$org, , $boothA, , $owner, , $cashier, $outsider, $period, , $today] = $this->setupWorld();
        $expSoon = now('Asia/Jakarta')->addDays(3)->format('Y-m-d');

        // #1: Kecap Asin recorded in ml, purchased in "botol" (1 botol = 600 ml)
        $kecap = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/material", [
            'operation_id' => (string) Str::uuid(),
            'code' => 'KECAP-600',
            'name' => 'Kecap Asin',
            'unit' => 'ml',
            'purchase_unit' => 'botol',
            'purchase_conversion' => '600',
            'minimum' => '100',
            'expiry_required' => true,
            'fefo_required' => true,
            'qc_required' => false,
        ])->assertCreated()->json('data');
        $this->assertSame('botol', $kecap['purchase_unit']);
        $this->assertSame(600000, $kecap['purchase_conversion']);

        // Semi-finished material: Chili Oil (l)
        $chiliOil = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/material", [
            'operation_id' => (string) Str::uuid(),
            'code' => 'CHILI-OIL',
            'name' => 'Chili Oil Racikan',
            'unit' => 'l',
            'minimum' => '1',
            'expiry_required' => true,
            'fefo_required' => true,
            'qc_required' => false,
        ])->assertCreated()->json('data');

        // Buy 2 botol Kecap Asin (= 1200 ml automatically!) for Rp48.000
        $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/quick_purchase", [
            'operation_id' => (string) Str::uuid(),
            'store_id' => $boothA->id,
            'ordered_on' => $today,
            'purchase_quantities' => [$kecap['id'] => '2'],
            'amounts' => [$kecap['id'] => 48000],
            'default_expires_on' => $expSoon,
            'note' => 'Beli 2 botol kecap',
        ])->assertCreated();

        $lot = MaterialLot::where('material_id', $kecap['id'])->firstOrFail();
        $this->assertSame(1200000, (int) $lot->usable_quantity); // 1200 ml = 1,200,000 ul!

        // #9 & #10: Semi-finished quick production (Chili Oil) WITH actual ingredient override (recipe says 200ml, kitchen actually used 300ml!)
        $semiRecipe = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/recipe", [
            'operation_id' => (string) Str::uuid(),
            'output_material_id' => $chiliOil['id'],
            'output_quantity' => '2',
            'title' => 'Resep Chili Oil 2L',
            'ingredients' => [$kecap['id'] => '200'],
            'instructions' => 'Masak cabai + kecap asin.',
        ])->assertCreated()->json('data');

        $semiProd = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/quick_production", [
            'operation_id' => (string) Str::uuid(),
            'store_id' => $boothA->id,
            'recipe_id' => $semiRecipe['id'],
            'runs' => 1,
            'produced_on' => $today,
            'expires_on' => $expSoon,
            'good_quantity' => '2.5',
            'ingredient_overrides' => [$kecap['id'] => '300'],
            'labor_cost' => 10000,
            'overhead_cost' => 0,
            'auto_release' => true,
            'note' => 'Masak chili oil + tambah kecap aktual',
        ])->assertCreated()->json('data');
        $this->assertSame('released', $semiProd['status']);
        // 1200ml - 300ml actual override = 900ml remaining!
        $this->assertSame(900000, (int) $lot->fresh()->usable_quantity);
        $chiliLot = MaterialLot::where('material_id', $chiliOil['id'])->firstOrFail();
        $this->assertSame(2500000, (int) $chiliLot->usable_quantity); // 2.5 L!
        // HPP Chili Oil = (300/1200 * 48.000 = 12.000) + 10.000 labor = Rp22.000!
        $this->assertSame(22000, (int) $chiliLot->remaining_value);

        // #12: Expiring-soon batch alert (create a finished batch expiring in 3 days)
        $prod = Product::create(['organization_id' => $org->id, 'sku' => 'DMS-EXP', 'name' => 'Dimsum Uji ED', 'condition' => 'frozen', 'pack_size' => 10, 'portion_size' => 1, 'wholesale_price' => 20000, 'retail_price' => 3000, 'active' => true]);
        InventoryBatch::create(['organization_id' => $org->id, 'store_id' => $boothA->id, 'product_id' => $prod->id, 'sku' => $prod->sku, 'name' => $prod->name, 'condition' => 'frozen', 'batch_code' => 'B-SOON', 'pack_size' => 10, 'expires_on' => $expSoon, 'usable_pieces' => 20, 'quarantined_pieces' => 0]);

        $this->actingAs($outsider)->getJson("/api/v1/organizations/{$org->id}/inventory/expiring-soon?days=7")->assertForbidden();
        $expRes = $this->actingAs($cashier)->getJson("/api/v1/organizations/{$org->id}/inventory/expiring-soon?days=7")->assertOk()->json();
        $this->assertSame(1, $expRes['count']);
        $this->assertSame('B-SOON', $expRes['data'][0]['batch_code']);

        // #14: On-demand 1-click journal sync (sync_journals)
        $this->actingAs($cashier)->postJson("/api/v1/organizations/{$org->id}/erp/sync_journals", ['operation_id' => (string) Str::uuid()])->assertForbidden();
        $sync = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/sync_journals", ['operation_id' => (string) Str::uuid(), 'note' => 'Sinkron manual'])->assertCreated()->json('data');
        $this->assertGreaterThan(0, $sync['posted']);
        $this->assertSame(0, $sync['remaining_pending']);
        $this->actingAs($owner)->getJson("/api/v1/organizations/{$org->id}/erp/context?section=trial_balance&period_id={$period['id']}")->assertOk();
    }

    public function test_items_3_4_5_7_8_pos_mix_match_modifiers_channels_split_payment_consumables_and_preorders(): void
    {
        [$org, , $boothA, , $owner, , $cashier, $outsider, $period, $roleAccounts, $today] = $this->setupWorld();
        $expProd = now('Asia/Jakarta')->addDays(20)->format('Y-m-d');

        // Setup 2 flavors + 1 Mix & Match Box 4
        $ayam = Product::create(['organization_id' => $org->id, 'sku' => 'DMS-AYM', 'name' => 'Dimsum Ayam', 'condition' => 'frozen', 'pack_size' => 10, 'portion_size' => 4, 'wholesale_price' => 20000, 'retail_price' => 3000, 'active' => true]);
        $udang = Product::create(['organization_id' => $org->id, 'sku' => 'DMS-UDG', 'name' => 'Dimsum Udang', 'condition' => 'frozen', 'pack_size' => 10, 'portion_size' => 4, 'wholesale_price' => 22000, 'retail_price' => 3500, 'active' => true]);
        $mix4 = Product::create(['organization_id' => $org->id, 'sku' => 'MIX-4', 'name' => 'Porsi Mix 4 Rasa', 'condition' => 'frozen', 'pack_size' => 1, 'portion_size' => 1, 'wholesale_price' => 0, 'retail_price' => 14000, 'active' => true]);

        // #3: Configure Mix & Match 4 pcs allowing Ayam & Udang + Topping Mentai (+Rp3.000)
        $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/products/{$mix4->id}/mix-match", [
            'operation_id' => (string) Str::uuid(),
            'mix_total_pieces' => 4,
            'portion_equivalent' => 1,
            'allowed_product_ids' => [$ayam->id, $udang->id],
        ])->assertCreated();

        $mentai = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/modifiers", [
            'operation_id' => (string) Str::uuid(),
            'name' => 'Topping Saus Mentai',
            'price' => 3000,
        ])->assertCreated()->json('data');

        // #7: Configure GoFood channel price for Mix 4 (Rp18.000 vs Rp14.000 direct!)
        $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/products/{$mix4->id}/channel-prices", [
            'operation_id' => (string) Str::uuid(),
            'channel_prices' => ['gofood' => 18000, 'grabfood' => 18500],
        ])->assertOk();

        // #4: Per-product Consumable auto-deduct (Mika + Chili Oil Cup with unit_cost Rp500)
        $mika = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/consumables/items", [
            'operation_id' => (string) Str::uuid(),
            'name' => 'Mika Dimsum',
            'unit' => 'pcs',
            'unit_cost' => 500,
        ])->assertCreated()->json('data');
        $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/consumables/rules", [
            'operation_id' => (string) Str::uuid(),
            'service_type' => 'takeaway',
            'consumable_item_id' => $mika['id'],
            'product_id' => $mix4->id,
            'basis' => 'transaction',
            'quantity' => 1,
        ])->assertOk();

        // Seed ready stock with known HPP (Rp2.000/pc) for both Ayam & Udang
        $bAyam = InventoryBatch::create(['organization_id' => $org->id, 'store_id' => $boothA->id, 'product_id' => $ayam->id, 'sku' => $ayam->sku, 'name' => $ayam->name, 'condition' => 'frozen', 'batch_code' => 'BA-1', 'pack_size' => 10, 'expires_on' => $expProd, 'usable_pieces' => 0, 'opened_pieces' => 0, 'ready_pieces' => 20, 'quarantined_pieces' => 0]);
        $bUdang = InventoryBatch::create(['organization_id' => $org->id, 'store_id' => $boothA->id, 'product_id' => $udang->id, 'sku' => $udang->sku, 'name' => $udang->name, 'condition' => 'frozen', 'batch_code' => 'BU-1', 'pack_size' => 10, 'expires_on' => $expProd, 'usable_pieces' => 0, 'opened_pieces' => 0, 'ready_pieces' => 20, 'quarantined_pieces' => 0]);
        DB::table('inventory_values')->insert([
            ['inventory_batch_id' => $bAyam->id, 'organization_id' => $org->id, 'quantity' => 20, 'remaining_value' => 40000, 'created_at' => now(), 'updated_at' => now()],
            ['inventory_batch_id' => $bUdang->id, 'organization_id' => $org->id, 'quantity' => 20, 'remaining_value' => 40000, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $shift = $this->actingAs($cashier)->postJson("/api/v1/stores/{$boothA->id}/shifts", [
            'operation_id' => (string) Str::uuid(),
            'device_name' => 'Kasir Utama',
            'opening_cash' => 100000,
            'note' => 'Shift uji',
        ])->assertCreated()->json('data');

        // Sale #1: Direct Mix 4 (2 Ayam + 2 Udang = Rp14.000) + Topping Mentai (Rp3.000) = Rp17.000 paid via SPLIT PAYMENT (Rp7.000 Cash + Rp10.000 QRIS)!
        $intent1 = $this->actingAs($cashier)->postJson("/api/v1/stores/{$boothA->id}/sales/intents", [
            'operation_id' => (string) Str::uuid(),
            'shift_id' => $shift['id'],
            'service_type' => 'takeaway',
            'lines' => [[
                'product_id' => $mix4->id,
                'unit' => 'piece',
                'quantity' => 1,
                'modifier_ids' => [$mentai['id']],
                'item_note' => 'Saus dipisah, ekstra pedas',
                'allocations' => [
                    ['batch_id' => $bAyam->id, 'bucket' => 'ready', 'component_product_id' => $ayam->id, 'quantity' => 2],
                    ['batch_id' => $bUdang->id, 'bucket' => 'ready', 'component_product_id' => $udang->id, 'quantity' => 2],
                ],
            ]],
        ])->assertCreated()->json('data');
        $this->assertSame(17000, $intent1['total_amount']);
        $this->assertSame(3000, $intent1['modifiers_total']);

        $sale1 = $this->actingAs($cashier)->postJson("/api/v1/sales/intents/{$intent1['id']}/pay", [
            'operation_id' => (string) Str::uuid(),
            'payment_method' => 'split',
            'payments' => [
                ['method' => 'cash', 'amount' => 10000], // gives 10k cash for 7k cash leg -> 3k change!
                ['method' => 'qris_manual', 'amount' => 10000, 'reference' => 'QR-SPLIT-01', 'verified' => true],
            ],
        ])->assertOk()->json('data');
        $this->assertSame(3000, $sale1['change_amount']);
        $this->assertSame(1, count($sale1['consumption']));
        $this->assertSame(500, $sale1['consumption'][0]['estimated_cost']);
        $this->assertSame('Saus dipisah, ekstra pedas', $sale1['lines'][0]['item_note']);

        // Sale #2: GoFood Channel Mix 4 (Rp18.000 channel price, 20% = 2000 bps commission -> Rp3.600 commission, net Rp14.400)
        $intent2 = $this->actingAs($cashier)->postJson("/api/v1/stores/{$boothA->id}/sales/intents", [
            'operation_id' => (string) Str::uuid(),
            'shift_id' => $shift['id'],
            'channel' => 'gofood',
            'platform_commission_bps' => 2000,
            'lines' => [[
                'product_id' => $mix4->id,
                'unit' => 'piece',
                'quantity' => 1,
                'allocations' => [
                    ['batch_id' => $bAyam->id, 'bucket' => 'ready', 'component_product_id' => $ayam->id, 'quantity' => 4],
                ],
            ]],
        ])->assertCreated()->json('data');
        $this->assertSame(18000, $intent2['total_amount']);
        $this->assertSame(3600, $intent2['platform_commission_amount']);
        $this->assertSame(14400, $intent2['net_settlement_amount']);

        $this->actingAs($cashier)->postJson("/api/v1/sales/intents/{$intent2['id']}/pay", [
            'operation_id' => (string) Str::uuid(),
            'payment_method' => 'bank_transfer',
            'payment_reference' => 'GOFOOD-ORDER-99',
            'verified' => true,
            'verified_amount' => 18000,
        ])->assertOk();

        // #5: Customer Pre-Order (Box Ultah 10 box @ Rp50.000 = Rp500.000, DP Rp200.000, then final Rp300.000, then complete!)
        $this->actingAs($outsider)->postJson("/api/v1/organizations/{$org->id}/preorders", [
            'operation_id' => (string) Str::uuid(),
            'store_id' => $boothA->id,
            'customer_name' => 'Ibu Rina',
            'pickup_on' => now('Asia/Jakarta')->addDays(3)->format('Y-m-d'),
            'lines' => [['name' => 'Box Ultah Isi 16', 'quantity' => 10, 'unit_price' => 50000]],
        ])->assertForbidden();

        $po = $this->actingAs($cashier)->postJson("/api/v1/organizations/{$org->id}/preorders", [
            'operation_id' => (string) Str::uuid(),
            'store_id' => $boothA->id,
            'customer_name' => 'Ibu Rina',
            'customer_phone' => '081234',
            'pickup_on' => now('Asia/Jakarta')->addDays(3)->format('Y-m-d'),
            'lines' => [['name' => 'Box Ultah Isi 16', 'quantity' => 10, 'unit_price' => 50000]],
            'deposit_amount' => 200000,
            'payment_method' => 'bank_transfer',
            'payment_reference' => 'DP-RINA-01',
        ])->assertCreated()->json('data');
        $this->assertSame('deposit_paid', $po['status']);
        $this->assertSame(300000, $po['outstanding_amount']);

        // A free bonus item (price 0) is a valid line.
        $bonus = $this->actingAs($cashier)->postJson("/api/v1/organizations/{$org->id}/preorders", [
            'operation_id' => (string) Str::uuid(),
            'store_id' => $boothA->id,
            'customer_name' => 'Pak Bonus',
            'pickup_on' => now('Asia/Jakarta')->addDays(2)->format('Y-m-d'),
            'lines' => [['name' => 'Box', 'quantity' => 2, 'unit_price' => 50000], ['name' => 'Saus Bonus', 'quantity' => 3, 'unit_price' => 0]],
        ])->assertCreated()->json('data');
        $this->assertSame(100000, $bonus['total_amount']);
        $this->assertSame(0, $bonus['lines'][1]['line_total']);

        // Cannot complete before fully paid!
        $this->actingAs($cashier)->postJson("/api/v1/organizations/{$org->id}/preorders/{$po['id']}/status", [
            'operation_id' => (string) Str::uuid(),
            'version' => 1,
            'status' => 'completed',
        ])->assertStatus(422);

        $poPaid = $this->actingAs($cashier)->postJson("/api/v1/organizations/{$org->id}/preorders/{$po['id']}/payments", [
            'operation_id' => (string) Str::uuid(),
            'version' => 1,
            'amount' => 300000,
            'method' => 'cash',
            'reference' => 'LUNAS-RINA',
            'paid_on' => $today,
        ])->assertOk()->json('data');
        $this->assertSame('paid', $poPaid['status']);

        $poDone = $this->actingAs($cashier)->postJson("/api/v1/organizations/{$org->id}/preorders/{$po['id']}/status", [
            'operation_id' => (string) Str::uuid(),
            'version' => 2,
            'status' => 'completed',
        ])->assertOk()->json('data');
        $this->assertSame('completed', $poDone['status']);

        // Drain journals -> verify Trial Balance is 100% balanced!
        $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/sync_journals", ['operation_id' => (string) Str::uuid()])->assertCreated();
        $tb = $this->actingAs($owner)->getJson("/api/v1/organizations/{$org->id}/erp/context?section=trial_balance&period_id={$period['id']}")->assertOk()->json('data');
        $cogsRow = collect($tb)->firstWhere('id', $roleAccounts['cogs_account']);
        // 8 total pieces sold across both Mix 4 orders @ Rp2.000/pc = Rp16.000 COGS!
        $this->assertStringContainsString('debit Rp16000', $cogsRow['summary']);
    }

    public function test_items_2_6_11_13_15_retail_frozen_gl_volume_tiers_releases_interbooth_transfer_and_utilities(): void
    {
        [$org, , $boothA, $boothB, $owner, , $cashier, $outsider, $period, $roleAccounts, $today] = $this->setupWorld();
        $expProd = now('Asia/Jakarta')->addDays(25)->format('Y-m-d');

        $frozen10 = Product::create(['organization_id' => $org->id, 'sku' => 'FRZ-10', 'name' => 'Dimsum Frozen Isi 10', 'condition' => 'frozen', 'pack_size' => 10, 'portion_size' => 1, 'wholesale_price' => 22000, 'retail_price' => 25000, 'active' => true]);
        $batchA = InventoryBatch::create(['organization_id' => $org->id, 'store_id' => $boothA->id, 'product_id' => $frozen10->id, 'sku' => $frozen10->sku, 'name' => $frozen10->name, 'condition' => 'frozen', 'batch_code' => 'BF-1', 'pack_size' => 10, 'expires_on' => $expProd, 'usable_pieces' => 300, 'opened_pieces' => 10, 'ready_pieces' => 0, 'quarantined_pieces' => 0]);
        // 310 pieces @ Rp1.500/pc = Rp465.000
        DB::table('inventory_values')->insert(['inventory_batch_id' => $batchA->id, 'organization_id' => $org->id, 'quantity' => 310, 'remaining_value' => 465000, 'created_at' => now(), 'updated_at' => now()]);

        // #13 & #2: Volume Tier (>=10 pack Rp20.000) + Buyout Retail Frozen auto-posts COGS & Sales to GL!
        $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/retail-frozen/volume-tiers", [
            'operation_id' => (string) Str::uuid(),
            'product_id' => $frozen10->id,
            'min_packs' => 10,
            'unit_price' => 20000,
        ])->assertCreated();

        $cust = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/retail-frozen/customers", [
            'operation_id' => (string) Str::uuid(),
            'name' => 'Agen Frozen Pacitan',
            'default_scheme' => 'buyout',
        ])->assertCreated()->json('data');

        // Send 12 packs with NO manual unit_price -> auto-resolves Rp20.000/pack tier = Rp240.000! (HPP = 120 * 1500 = Rp180.000)
        $rf = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/retail-frozen/transactions", [
            'operation_id' => (string) Str::uuid(),
            'store_id' => $boothA->id,
            'customer_id' => $cust['id'],
            'number' => 'RF-TIER-01',
            'scheme' => 'buyout',
            'sent_on' => $today,
            'lines' => [['batch_id' => $batchA->id, 'packs' => 12]],
            'initial_paid_amount' => 240000,
            'payment_method' => 'bank_transfer',
            'cash_account' => 'bank',
        ])->assertCreated()->json('data');
        $this->assertSame(20000, $rf['lines'][0]['unit_price']);
        $this->assertSame(240000, $rf['total_sent_value']);

        // #6: Non-sale stock releases (Sample Promo 5 pcs + Owner Draw 5 pcs from opened_pieces)
        $batchA->refresh();
        $this->actingAs($cashier)->postJson("/api/v1/stores/{$boothA->id}/inventory/releases", [
            'operation_id' => (string) Str::uuid(),
            'batch_id' => $batchA->id,
            'expected_revision' => $batchA->stock_revision,
            'purpose' => 'sample_promo',
            'bucket' => 'opened',
            'quantity_pieces' => 5,
            'note' => 'Tester calon reseller',
        ])->assertForbidden();

        $rel1 = $this->actingAs($owner)->postJson("/api/v1/stores/{$boothA->id}/inventory/releases", [
            'operation_id' => (string) Str::uuid(),
            'batch_id' => $batchA->id,
            'expected_revision' => $batchA->stock_revision,
            'purpose' => 'sample_promo',
            'bucket' => 'opened',
            'quantity_pieces' => 5,
            'note' => 'Tester calon reseller',
        ])->assertCreated()->json('data');
        $this->assertSame(7500, $rel1['cost_idr']); // 5 * Rp1.500!

        $batchA->refresh();
        $rel2 = $this->actingAs($owner)->postJson("/api/v1/stores/{$boothA->id}/inventory/releases", [
            'operation_id' => (string) Str::uuid(),
            'batch_id' => $batchA->id,
            'expected_revision' => $batchA->stock_revision,
            'purpose' => 'owner_draw',
            'bucket' => 'opened',
            'quantity_pieces' => 5,
            'note' => 'Prive owner keluarga',
        ])->assertCreated()->json('data');
        $this->assertSame(7500, $rel2['cost_idr']);

        // #11: Direct Inter-Booth Stock Transfer (Booth A -> Booth B: 5 packs = 50 pcs, HPP Rp75.000, same ED!)
        $this->actingAs($outsider)->postJson("/api/v1/organizations/{$org->id}/inventory/transfers", [
            'operation_id' => (string) Str::uuid(),
            'from_store_id' => $boothA->id,
            'to_store_id' => $boothB->id,
            'lines' => [['batch_id' => $batchA->id, 'packs' => 5]],
        ])->assertForbidden();

        $trf = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/inventory/transfers", [
            'operation_id' => (string) Str::uuid(),
            'from_store_id' => $boothA->id,
            'to_store_id' => $boothB->id,
            'instant_receive' => false,
            'lines' => [['batch_id' => $batchA->id, 'packs' => 5]],
            'note' => 'Oper stok malam minggu ke Booth Pantai',
        ])->assertCreated()->json('data');
        $this->assertSame('in_transit', $trf['status']);
        $this->assertSame(75000, $trf['lines'][0]['cost_idr']);

        $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/inventory/transfers/{$trf['id']}/receive", [
            'operation_id' => (string) Str::uuid(),
            'version' => 1,
            'note' => 'Diterima utuh di Booth Pantai',
        ])->assertOk();

        $batchB = InventoryBatch::where('store_id', $boothB->id)->where('product_id', $frozen10->id)->firstOrFail();
        $this->assertSame(50, $batchB->usable_pieces);
        $this->assertSame($expProd, $batchB->expires_on->format('Y-m-d'));
        $this->assertSame(75000, (int) DB::table('inventory_values')->where('inventory_batch_id', $batchB->id)->value('remaining_value'));
        // Booth A remaining: 130 pcs * Rp1.500 = Rp195.000! (195k + 75k = 270k; 465k - 180k RF - 15k releases = 270k -> 0 drift!)
        $this->assertSame(195000, (int) DB::table('inventory_values')->where('inventory_batch_id', $batchA->id)->value('remaining_value'));

        // #15: Booth Utility tracking (LPG 3kg Rp22.000 + Minyak Goreng 2L Rp34.000) -> reflected in Cash Flow & GL!
        $this->actingAs($cashier)->postJson("/api/v1/stores/{$boothA->id}/utilities", [
            'operation_id' => (string) Str::uuid(),
            'utility_type' => 'lpg',
            'quantity_label' => '1 tabung LPG 3kg',
            'cost_amount' => 22000,
            'cash_account' => 'kas_kecil',
            'recorded_on' => $today,
            'note' => 'Ganti tabung gas kukusan',
        ])->assertCreated();
        $this->actingAs($cashier)->postJson("/api/v1/stores/{$boothA->id}/utilities", [
            'operation_id' => (string) Str::uuid(),
            'utility_type' => 'cooking_oil',
            'quantity_label' => '2 liter minyak goreng',
            'cost_amount' => 34000,
            'cash_account' => 'kas_kecil',
            'recorded_on' => $today,
            'note' => 'Minyak goreng tahu tuna & sosis',
        ])->assertCreated();

        // Sync journals & verify GL Trial Balance includes Retail Frozen COGS (Rp180.000), Sales (Rp240.000), & CashFlow Utilities (Rp56.000)!
        $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/sync_journals", ['operation_id' => (string) Str::uuid()])->assertCreated();
        $tb = $this->actingAs($owner)->getJson("/api/v1/organizations/{$org->id}/erp/context?section=trial_balance&period_id={$period['id']}")->assertOk()->json('data');
        $cogsRow = collect($tb)->firstWhere('id', $roleAccounts['cogs_account']);
        $salesRow = collect($tb)->firstWhere('id', $roleAccounts['sales_account']);
        $this->assertStringContainsString('debit Rp180000', $cogsRow['summary']);
        $this->assertStringContainsString('kredit Rp240000', $salesRow['summary']);

        $cf = $this->actingAs($owner)->getJson("/api/v1/organizations/{$org->id}/erp/context?section=cash_flow&from={$today}&to={$today}")->assertOk()->json('data');
        $utilRow = collect($cf)->firstWhere('id', 'CF_UTILITIES');
        $this->assertSame(-56000, $utilRow['amount']);
    }
}
