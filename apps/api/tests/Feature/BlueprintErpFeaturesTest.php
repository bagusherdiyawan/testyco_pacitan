<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Catalog\Infrastructure\Product;
use App\Modules\Identity\Infrastructure\Organization;
use App\Modules\Identity\Infrastructure\Store;
use App\Modules\Inventory\Infrastructure\InventoryBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class BlueprintErpFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private function seedOrg(): array
    {
        $org = Organization::create(['name' => 'TestyCo Pusat', 'type' => 'center', 'contact' => '0812', 'address' => 'Pacitan', 'active' => true]);
        $otherOrg = Organization::create(['name' => 'Mitra Lain', 'type' => 'partner', 'contact' => '0899', 'address' => 'Solo', 'active' => true]);
        $store = Store::create(['organization_id' => $org->id, 'name' => 'Gudang Besar Pusat', 'region' => 'Pacitan', 'address' => 'Pacitan', 'active' => true]);

        $owner = User::factory()->create(['email' => 'owner@blueprint.test', 'active' => true]);
        $admin = User::factory()->create(['email' => 'admin@blueprint.test', 'active' => true]);
        $cashier = User::factory()->create(['email' => 'cashier@blueprint.test', 'active' => true]);
        $outsider = User::factory()->create(['email' => 'outsider@blueprint.test', 'active' => true]);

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

        return [$org, $otherOrg, $store, $owner, $admin, $cashier, $outsider];
    }

    public function test_configurable_approval_limits_landed_cost_purchase_and_cash_flow(): void
    {
        [$org, $otherOrg, $store, $owner, $admin, $cashier, $outsider] = $this->seedOrg();
        $today = now('Asia/Jakarta')->format('Y-m-d');

        // 1. Only Owner may configure approval limits (admin & outsider denied)
        $policyPayload = [
            'operation_id' => (string) Str::uuid(),
            'version' => 0,
            'purchase_manager_limit' => 500000,
            'expense_manager_limit' => 300000,
            'adjustment_manager_limit' => 200000,
            'note' => 'Batas persetujuan Manager Rp500rb',
        ];
        $this->actingAs($admin)->postJson("/api/v1/organizations/{$org->id}/erp/approval_policy", $policyPayload)->assertForbidden();
        $this->actingAs($outsider)->postJson("/api/v1/organizations/{$org->id}/erp/approval_policy", $policyPayload)->assertForbidden();
        $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/approval_policy", $policyPayload)->assertCreated();

        // 2. Register raw material with category
        $mat = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/material", [
            'operation_id' => (string) Str::uuid(),
            'code' => 'AYAM-01',
            'name' => 'Daging Ayam',
            'category' => 'raw_material',
            'unit' => 'kg',
            'minimum' => '5',
            'expiry_required' => true,
            'fefo_required' => true,
            'qc_required' => false,
        ])->assertCreated()->json('data');
        $this->assertSame('raw_material', $mat['category']);

        // 3. Purchase WITHOUT supplier (optional) + Landed Cost: Ayam 10 kg Rp500.000 + Ongkir Rp10.000 = Rp510.000 -> Rp51.000/kg
        $po = $this->actingAs($admin)->postJson("/api/v1/organizations/{$org->id}/erp/purchase", [
            'operation_id' => (string) Str::uuid(),
            'store_id' => $store->id,
            'supplier_id' => null,
            'number' => 'PO-LANDED-01',
            'ordered_on' => $today,
            'due_on' => $today,
            'quantities' => [$mat['id'] => '10'],
            'amounts' => [$mat['id'] => 500000],
            'additional_cost' => 10000,
            'additional_cost_note' => 'Ongkir pasar',
            'cash_account' => 'kas_kecil',
            'note' => 'Beli langsung di pasar',
        ])->assertCreated()->json('data');

        $this->assertSame(510000, $po['total_amount']);
        $this->assertSame(10000, $po['additional_cost']);
        $this->assertNull($po['supplier_id']);

        // 4. Approval limit enforcement: Rp510.000 > Rp500.000 -> Admin DENIED (403), Owner ALLOWED (201)
        $this->actingAs($admin)->postJson("/api/v1/organizations/{$org->id}/erp/purchase_decide", [
            'operation_id' => (string) Str::uuid(),
            'id' => $po['id'],
            'version' => $po['version'],
            'decision' => 'approve',
            'note' => 'Coba setujui oleh admin',
        ])->assertForbidden();

        $approvedPo = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/purchase_decide", [
            'operation_id' => (string) Str::uuid(),
            'id' => $po['id'],
            'version' => $po['version'],
            'decision' => 'approve',
            'note' => 'Disetujui Owner karena di atas batas Manager',
        ])->assertCreated()->json('data');

        // 5. Receive 10 kg -> lot remaining_value = Rp510.000 (Rp51.000/kg landed cost)
        $lot = $this->actingAs($admin)->postJson("/api/v1/organizations/{$org->id}/erp/receive", [
            'operation_id' => (string) Str::uuid(),
            'source' => 'purchase',
            'store_id' => $store->id,
            'material_id' => $mat['id'],
            'purchase_id' => $approvedPo['id'],
            'version' => $approvedPo['version'],
            'quantity' => '10',
            'batch_code' => 'LOT-AYAM-01',
            'received_on' => $today,
            'expires_on' => now('Asia/Jakarta')->addDays(14)->format('Y-m-d'),
            'evidence' => 'Nota pasar #1',
            'note' => 'Diterima lengkap',
        ])->assertCreated()->json('data');

        $this->assertSame(510000, $lot['remaining_value']);

        // 6. Pay from Kas Kecil & verify Cash Flow report
        $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/payment", [
            'operation_id' => (string) Str::uuid(),
            'id' => $approvedPo['id'],
            'version' => $approvedPo['version'] + 1,
            'amount' => 510000,
            'method' => 'cash',
            'cash_account' => 'kas_kecil',
            'reference' => 'KAS-KECIL-01',
            'paid_on' => $today,
            'verified' => true,
            'note' => 'Lunas dari Kas Kecil',
        ])->assertCreated();

        $cf = $this->actingAs($owner)->getJson("/api/v1/organizations/{$org->id}/erp/context?section=cash_flow")->assertOk()->json();
        $this->assertSame(510000, $cf['totals']['purchase_wallets']['kas_kecil']);
        $this->assertSame(-510000, $cf['totals']['net']);
    }

    public function test_multi_output_production_and_return_cooked_stock_to_booth(): void
    {
        [$org, $otherOrg, $store, $owner, $admin, $cashier] = $this->seedOrg();
        $today = now('Asia/Jakarta')->format('Y-m-d');
        $exp = now('Asia/Jakarta')->addDays(30)->format('Y-m-d');

        $p12 = Product::create(['organization_id' => $org->id, 'sku' => 'DMS-12', 'name' => 'Dimsum Isi 12', 'condition' => 'frozen', 'pack_size' => 12, 'portion_size' => 4, 'wholesale_price' => 24000, 'retail_price' => 3000, 'active' => true]);
        $p28 = Product::create(['organization_id' => $org->id, 'sku' => 'DMS-28', 'name' => 'Dimsum Isi 28', 'condition' => 'frozen', 'pack_size' => 28, 'portion_size' => 4, 'wholesale_price' => 56000, 'retail_price' => 3000, 'active' => true]);
        $pCurah = Product::create(['organization_id' => $org->id, 'sku' => 'DMS-CURAH', 'name' => 'Dimsum Curah', 'condition' => 'frozen', 'pack_size' => 1, 'portion_size' => 1, 'wholesale_price' => 2000, 'retail_price' => 3000, 'active' => true]);

        $mat = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/material", [
            'operation_id' => (string) Str::uuid(),
            'code' => 'ADN-01',
            'name' => 'Adonan Ayam',
            'unit' => 'kg',
            'minimum' => '1',
            'expiry_required' => false,
            'fefo_required' => false,
            'qc_required' => false,
        ])->assertCreated()->json('data');

        $lot = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/receive", [
            'operation_id' => (string) Str::uuid(),
            'source' => 'opening',
            'store_id' => $store->id,
            'material_id' => $mat['id'],
            'quantity' => '10',
            'opening_value' => 400000,
            'batch_code' => 'LOT-ADN-1',
            'received_on' => $today,
            'evidence' => 'Saldo awal',
            'note' => 'Siap produksi',
        ])->assertCreated()->json('data');

        $recipe = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/recipe", [
            'operation_id' => (string) Str::uuid(),
            'product_id' => $p12->id,
            'title' => 'Resep Adonan Dimsum Standar',
            'output_packs' => 10,
            'ingredients' => [$mat['id'] => '10'],
            'instructions' => 'Cetak ke berbagai pack',
        ])->assertCreated()->json('data');

        $prod = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/production", [
            'operation_id' => (string) Str::uuid(),
            'store_id' => $store->id,
            'recipe_id' => $recipe['id'],
            'recipe_versions' => [$recipe['id'] => $recipe['version']],
            'number' => 'PRD-MULTI-01',
            'runs' => 1,
            'note' => 'Produksi multi-ukuran',
        ])->assertCreated()->json('data');

        // Complete 1 batch into 3 finished products simultaneously: 10 pack isi 12 (120) + 10 pack isi 28 (280) + 10 pcs curah (10) = 410 pcs!
        $done = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/complete", [
            'operation_id' => (string) Str::uuid(),
            'id' => $prod['id'],
            'version' => $prod['version'],
            'allocations' => [$lot['id'] => '10'],
            'allocation_revisions' => [$lot['id'] => $lot['version']],
            'batch_code' => 'B-MULTI-01',
            'produced_on' => $today,
            'expires_on' => $exp,
            'good_packs' => 10,
            'extra_outputs' => [$p28->id => 10, $pCurah->id => 10],
            'failed_pieces' => 5,
            'labor_cost' => 10000,
            'overhead_cost' => 0,
            'cost_allocation' => 'all_to_good_output',
            'cost_evidence' => 'Actual 410 pcs',
            'note' => 'Multi output',
        ])->assertCreated()->json('data');

        $this->assertCount(3, $done['outputs']);
        $this->assertSame(410000, array_sum(array_column($done['outputs'], 'allocated_cost')));
        $this->assertSame(1000, $done['costs']['unit_cost_floor_idr']); // 410.000 / 410 pcs = Rp 1.000/pcs!

        // Release ALL 3 batches atomically via production QC
        $primaryBatch = InventoryBatch::findOrFail($done['output_batch_id']);
        $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/production_quality", [
            'operation_id' => (string) Str::uuid(),
            'id' => $done['id'],
            'version' => $done['version'],
            'stock_revision' => $primaryBatch->stock_revision,
            'decision' => 'release',
            'note' => 'Lolos QC semua 3 ukuran',
        ])->assertCreated();

        $batch28 = InventoryBatch::where('product_id', $p28->id)->firstOrFail();
        $this->assertSame(280, $batch28->usable_pieces);

        // Booth Stock Control: Open 1 pack isi 28 -> Cook 28 pcs -> End-of-day Return 10 pcs chiller + 2 pcs waste!
        $this->actingAs($owner)->postJson("/api/v1/stores/{$store->id}/inventory/processes", [
            'operation_id' => (string) Str::uuid(),
            'batch_id' => $batch28->id,
            'expected_revision' => $batch28->stock_revision,
            'kind' => 'open',
            'quantity_packs' => 1,
            'reason' => 'Buka pagi',
        ])->assertCreated();
        $batch28->refresh();

        $this->actingAs($owner)->postJson("/api/v1/stores/{$store->id}/inventory/processes", [
            'operation_id' => (string) Str::uuid(),
            'batch_id' => $batch28->id,
            'expected_revision' => $batch28->stock_revision,
            'kind' => 'cook',
            'input_pieces' => 28,
            'output_pieces' => 28,
            'reason' => 'Kukus 1 pack isi 28',
        ])->assertCreated();
        $batch28->refresh();
        $this->assertSame(28, $batch28->ready_pieces);

        $this->actingAs($owner)->postJson("/api/v1/stores/{$store->id}/inventory/processes", [
            'operation_id' => (string) Str::uuid(),
            'batch_id' => $batch28->id,
            'expected_revision' => $batch28->stock_revision,
            'kind' => 'return_cooked',
            'return_pieces' => 10,
            'waste_pieces' => 2,
            'condition_status' => 'mixed',
            'reason' => '10 layak chiller besok, 2 pecah susut',
        ])->assertCreated();
        $batch28->refresh();
        $this->assertSame(16, $batch28->ready_pieces);
        $this->assertSame(10, $batch28->opened_pieces);
        $this->assertSame(2, $batch28->waste_pieces);
    }

    public function test_retail_frozen_crm_consignment_weekly_reconciliation_and_tenant_isolation(): void
    {
        [$org, $otherOrg, $store, $owner, $admin, $cashier, $outsider] = $this->seedOrg();
        $today = now('Asia/Jakarta')->format('Y-m-d');

        // Cross-tenant & cashier denied
        $this->actingAs($outsider)->getJson("/api/v1/organizations/{$org->id}/retail-frozen/context")->assertForbidden();
        $this->actingAs($cashier)->getJson("/api/v1/organizations/{$org->id}/retail-frozen/context")->assertForbidden();

        $product = Product::create(['organization_id' => $org->id, 'sku' => 'FRZ-10', 'name' => 'Dimsum Frozen Pack', 'condition' => 'frozen', 'pack_size' => 10, 'portion_size' => 5, 'wholesale_price' => 10000, 'retail_price' => 1500, 'active' => true]);
        $batch = InventoryBatch::create([
            'organization_id' => $org->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'sku' => $product->sku,
            'name' => $product->name,
            'batch_code' => 'B-FRZ-01',
            'condition' => 'frozen',
            'pack_size' => 10,
            'usable_pieces' => 200, // 20 packs
            'opened_pieces' => 0,
            'ready_pieces' => 0,
            'quarantined_pieces' => 0,
            'waste_pieces' => 0,
            'stock_revision' => 1,
            'packaged_on' => $today,
            'expires_on' => now('Asia/Jakarta')->addDays(60)->format('Y-m-d'),
        ]);

        // 1. Register retail customer (non-login)
        $cust = $this->actingAs($admin)->postJson("/api/v1/organizations/{$org->id}/retail-frozen/customers", [
            'operation_id' => (string) Str::uuid(),
            'name' => 'Toko Frozen Bu Siti',
            'phone' => '08123456789',
            'address' => 'Pacitan Kota',
            'default_scheme' => 'consignment',
            'credit_days' => 7,
        ])->assertCreated()->json('data');

        // 2. Dispatch 10 packs @ Rp10.000 = Rp100.000 (Titip Stok)
        $tx = $this->actingAs($admin)->postJson("/api/v1/organizations/{$org->id}/retail-frozen/transactions", [
            'operation_id' => (string) Str::uuid(),
            'store_id' => $store->id,
            'customer_id' => $cust['id'],
            'number' => 'RF-TITIP-001',
            'scheme' => 'consignment',
            'sent_on' => $today,
            'due_on' => now('Asia/Jakarta')->addDays(7)->format('Y-m-d'),
            'lines' => [['batch_id' => $batch->id, 'packs' => 10, 'unit_price' => 10000]],
            'note' => 'Titip mingguan',
        ])->assertCreated()->json('data');

        $batch->refresh();
        $this->assertSame(100, $batch->usable_pieces); // 200 - 100 = 100 pieces left
        $this->assertSame(100000, $tx['total_sent_value']);
        $this->assertSame(0, $tx['outstanding_amount']);

        // A visit where nothing was sold (the web/POS form default) must be recorded, not crash.
        $idle = $this->actingAs($admin)->postJson("/api/v1/organizations/{$org->id}/retail-frozen/transactions/{$tx['id']}/reconcile", [
            'operation_id' => (string) Str::uuid(),
            'version' => $tx['version'],
            'reconciled_on' => $today,
            'lines' => [['batch_id' => $batch->id, 'remaining_packs' => 10, 'returned_packs' => 0]],
            'collected_amount' => 0,
        ])->assertOk()->json('data');
        $this->assertSame(0, $idle['total_sold_value']);
        $this->assertSame(10, $idle['lines'][0]['remaining_packs']);
        $tx = $idle;

        // 3. Weekly reconciliation (exact Blueprint example): 5 packs left -> 5 packs sold -> Rp50.000 collected!
        $rec = $this->actingAs($admin)->postJson("/api/v1/organizations/{$org->id}/retail-frozen/transactions/{$tx['id']}/reconcile", [
            'operation_id' => (string) Str::uuid(),
            'version' => $tx['version'],
            'reconciled_on' => $today,
            'lines' => [['batch_id' => $batch->id, 'remaining_packs' => 5, 'returned_packs' => 0]],
            'collected_amount' => 50000,
            'method' => 'cash',
            'cash_account' => 'kas_besar',
            'reference' => 'TARIK-W1',
            'note' => 'Cek minggu 1',
        ])->assertOk()->json('data');

        $this->assertSame(50000, $rec['total_sold_value']);
        $this->assertSame(50000, $rec['total_paid_amount']);
        $this->assertSame(0, $rec['outstanding_amount']);
        $this->assertSame(5, $rec['lines'][0]['sold_packs']);
        $this->assertSame(5, $rec['lines'][0]['remaining_packs']);

        // 4. Week 2 reconciliation with physical return: 0 left, 2 returned -> 3 more sold (Rp30.000 outstanding), 2 packs back to quarantine!
        $rec2 = $this->actingAs($admin)->postJson("/api/v1/organizations/{$org->id}/retail-frozen/transactions/{$tx['id']}/reconcile", [
            'operation_id' => (string) Str::uuid(),
            'version' => $rec['version'],
            'reconciled_on' => $today,
            'lines' => [['batch_id' => $batch->id, 'remaining_packs' => 0, 'returned_packs' => 2]],
            'collected_amount' => 0,
            'note' => 'Tarik sisa 2 pack',
        ])->assertOk()->json('data');

        $batch->refresh();
        $this->assertSame(20, $batch->quarantined_pieces);
        $this->assertSame(80000, $rec2['total_sold_value']);
        $this->assertSame(30000, $rec2['outstanding_amount']);

        // 5. Pay remaining Rp30.000 -> status becomes 'paid' & appears in Cash Flow report!
        $paid = $this->actingAs($admin)->postJson("/api/v1/organizations/{$org->id}/retail-frozen/transactions/{$tx['id']}/payments", [
            'operation_id' => (string) Str::uuid(),
            'version' => $rec2['version'],
            'amount' => 30000,
            'method' => 'bank_transfer',
            'cash_account' => 'bank',
            'reference' => 'TRF-BU-SITI',
            'paid_on' => $today,
            'note' => 'Pelunasan minggu 2',
        ])->assertOk()->json('data');

        $this->assertSame('paid', $paid['status']);
        $this->assertSame(0, $paid['outstanding_amount']);

        $cf = $this->actingAs($owner)->getJson("/api/v1/organizations/{$org->id}/erp/context?section=cash_flow")->assertOk()->json();
        $this->assertSame(80000, $cf['totals']['inflow']);
    }
}
