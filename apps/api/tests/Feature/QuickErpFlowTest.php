<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Catalog\Infrastructure\Product;
use App\Modules\Identity\Infrastructure\Organization;
use App\Modules\Identity\Infrastructure\Store;
use App\Modules\Inventory\Infrastructure\InventoryBatch;
use App\Modules\Materials\Infrastructure\MaterialLot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class QuickErpFlowTest extends TestCase
{
    use RefreshDatabase;

    private function seedActors(): array
    {
        $org = Organization::create(['name' => 'TestyCo Pusat', 'type' => 'center', 'contact' => '0812', 'address' => 'Pacitan', 'active' => true]);
        $otherOrg = Organization::create(['name' => 'Mitra Lain', 'type' => 'partner', 'contact' => '0899', 'address' => 'Solo', 'active' => true]);
        $store = Store::create(['organization_id' => $org->id, 'name' => 'Gudang Besar Pusat', 'region' => 'Pacitan', 'address' => 'Pacitan', 'active' => true]);

        $owner = User::factory()->create(['email' => 'owner@quick.test', 'active' => true]);
        $admin = User::factory()->create(['email' => 'admin@quick.test', 'active' => true]);
        $warehouse = User::factory()->create(['email' => 'warehouse@quick.test', 'active' => true]);
        $cashier = User::factory()->create(['email' => 'cashier@quick.test', 'active' => true]);
        $outsider = User::factory()->create(['email' => 'outsider@quick.test', 'active' => true]);

        DB::table('organization_user')->insert([
            ['organization_id' => $org->id, 'user_id' => $owner->id, 'role' => 'owner'],
            ['organization_id' => $org->id, 'user_id' => $admin->id, 'role' => 'admin'],
            ['organization_id' => $org->id, 'user_id' => $warehouse->id, 'role' => 'warehouse'],
            ['organization_id' => $org->id, 'user_id' => $cashier->id, 'role' => 'cashier'],
            ['organization_id' => $otherOrg->id, 'user_id' => $outsider->id, 'role' => 'owner'],
        ]);
        DB::table('store_user')->insert([
            ['store_id' => $store->id, 'user_id' => $owner->id],
            ['store_id' => $store->id, 'user_id' => $admin->id],
            ['store_id' => $store->id, 'user_id' => $warehouse->id],
            ['store_id' => $store->id, 'user_id' => $cashier->id],
        ]);

        return [$org, $otherOrg, $store, $owner, $admin, $warehouse, $cashier, $outsider];
    }

    public function test_quick_purchase_respects_approval_limit_landed_cost_and_acl(): void
    {
        [$org, , $store, $owner, $admin, $warehouse, $cashier, $outsider] = $this->seedActors();
        $today = now('Asia/Jakarta')->format('Y-m-d');
        $exp = now('Asia/Jakarta')->addDays(14)->format('Y-m-d');

        // Configure manager purchase limit Rp500.000
        $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/approval_policy", [
            'operation_id' => (string) Str::uuid(),
            'version' => 0,
            'purchase_manager_limit' => 500000,
            'note' => 'Batas belanja admin',
        ])->assertCreated();

        $mat = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/material", [
            'operation_id' => (string) Str::uuid(),
            'code' => 'AYAM-Q1',
            'name' => 'Daging Ayam Fillet',
            'category' => 'raw_material',
            'unit' => 'kg',
            'minimum' => '2',
            'expiry_required' => true,
            'fefo_required' => true,
            'qc_required' => true,
        ])->assertCreated()->json('data');

        $payload = [
            'operation_id' => (string) Str::uuid(),
            'store_id' => $store->id,
            'ordered_on' => $today,
            'quantities' => [$mat['id'] => '5'],
            'amounts' => [$mat['id'] => 250000],
            'expires_on' => [$mat['id'] => $exp],
            'additional_cost' => 15000,
            'additional_cost_note' => 'Ongkir pasar',
            'cash_account' => 'kas_kecil',
            'paid_now' => true,
            'note' => 'Belanja harian cepat',
        ];

        // Denied roles & cross-tenant blocked
        $this->actingAs($cashier)->postJson("/api/v1/organizations/{$org->id}/erp/quick_purchase", $payload)->assertForbidden();
        $this->actingAs($warehouse)->postJson("/api/v1/organizations/{$org->id}/erp/quick_purchase", $payload)->assertForbidden();
        $this->actingAs($outsider)->postJson("/api/v1/organizations/{$org->id}/erp/quick_purchase", $payload)->assertForbidden();

        // Admin within limit -> auto-approved, auto-received, auto-QC released, auto-paid
        $res = $this->actingAs($admin)->postJson("/api/v1/organizations/{$org->id}/erp/quick_purchase", $payload)
            ->assertCreated()
            ->json('data');
        $this->assertSame('completed', $res['quick_status']);
        $this->assertSame('approved', $res['status']);
        $this->assertSame(265000, $res['total_amount']);
        $this->assertSame(265000, $res['received_amount']);
        $this->assertSame(265000, $res['paid_amount']);

        // Idempotent replay with same operation_id returns identical result without duplicating stock
        $replay = $this->actingAs($admin)->postJson("/api/v1/organizations/{$org->id}/erp/quick_purchase", $payload)
            ->assertCreated()
            ->json('data');
        $this->assertSame($res['id'], $replay['id']);
        $this->assertSame(1, MaterialLot::where('material_id', $mat['id'])->count());
        $lot = MaterialLot::where('material_id', $mat['id'])->firstOrFail();
        $this->assertSame(5000000, $lot->usable_quantity);
        $this->assertSame(0, $lot->quarantined_quantity);
        $this->assertSame(265000, $lot->remaining_value);

        // Admin ABOVE limit (Rp600.000 > Rp500.000) -> gracefully stays draft awaiting Owner approval
        $highRes = $this->actingAs($admin)->postJson("/api/v1/organizations/{$org->id}/erp/quick_purchase", [
            ...$payload,
            'operation_id' => (string) Str::uuid(),
            'quantities' => [$mat['id'] => '12'],
            'amounts' => [$mat['id'] => 600000],
            'additional_cost' => 0,
        ])->assertCreated()->json('data');
        $this->assertSame('awaiting_owner_approval', $highRes['quick_status']);
        $this->assertSame('draft', $highRes['status']);
        $this->assertSame(0, $highRes['received_amount']);
        $this->assertSame(1, MaterialLot::where('material_id', $mat['id'])->count());
    }

    public function test_quick_production_auto_fefo_multi_output_and_operator_qc_guard(): void
    {
        [$org, , $store, $owner, , $warehouse, $cashier, $outsider] = $this->seedActors();
        $today = now('Asia/Jakarta')->format('Y-m-d');
        $expSoon = now('Asia/Jakarta')->addDays(5)->format('Y-m-d');
        $expLater = now('Asia/Jakarta')->addDays(20)->format('Y-m-d');
        $prodExp = now('Asia/Jakarta')->addDays(30)->format('Y-m-d');

        $mat = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/material", [
            'operation_id' => (string) Str::uuid(),
            'code' => 'UDANG-Q1',
            'name' => 'Udang Kupas',
            'category' => 'raw_material',
            'unit' => 'kg',
            'minimum' => '1',
            'expiry_required' => true,
            'fefo_required' => true,
            'qc_required' => false,
        ])->assertCreated()->json('data');

        // Stock 2 lots with different expiries via quick_purchase: 2kg expiring soon, 5kg expiring later
        $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/quick_purchase", [
            'operation_id' => (string) Str::uuid(),
            'store_id' => $store->id,
            'ordered_on' => $today,
            'quantities' => [$mat['id'] => '2'],
            'amounts' => [$mat['id'] => 200000],
            'expires_on' => [$mat['id'] => $expSoon],
            'note' => 'Lot cepat kadaluarsa',
        ])->assertCreated();

        $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/quick_purchase", [
            'operation_id' => (string) Str::uuid(),
            'store_id' => $store->id,
            'ordered_on' => $today,
            'quantities' => [$mat['id'] => '5'],
            'amounts' => [$mat['id'] => 500000],
            'expires_on' => [$mat['id'] => $expLater],
            'note' => 'Lot kadaluarsa lama',
        ])->assertCreated();

        $prodA = Product::create(['organization_id' => $org->id, 'sku' => 'DMS-28', 'name' => 'Dimsum Isi 28', 'condition' => 'frozen', 'pack_size' => 28, 'wholesale_price' => 45000, 'retail_price' => 3000, 'active' => true]);
        $prodB = Product::create(['organization_id' => $org->id, 'sku' => 'DMS-10', 'name' => 'Dimsum Isi 10', 'condition' => 'frozen', 'pack_size' => 10, 'wholesale_price' => 20000, 'retail_price' => 3000, 'active' => true]);

        $recipe = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/recipe", [
            'operation_id' => (string) Str::uuid(),
            'product_id' => $prodA->id,
            'title' => 'Resep Dimsum Udang',
            'output_packs' => 10,
            'ingredients' => [$mat['id'] => '3'],
            'instructions' => 'Cincang, aduk, kukus.',
        ])->assertCreated()->json('data');

        // Ungranted warehouse, cashier, outsider denied
        $prodPayload = [
            'operation_id' => (string) Str::uuid(),
            'store_id' => $store->id,
            'recipe_id' => $recipe['id'],
            'runs' => 1,
            'produced_on' => $today,
            'expires_on' => $prodExp,
            'good_packs' => 8,
            'extra_outputs' => [$prodB->id => 4],
            'labor_cost' => 20000,
            'overhead_cost' => 10000,
            'auto_release' => true,
            'note' => 'Masak pagi',
        ];
        $this->actingAs($warehouse)->postJson("/api/v1/organizations/{$org->id}/erp/quick_production", $prodPayload)->assertForbidden();
        $this->actingAs($cashier)->postJson("/api/v1/organizations/{$org->id}/erp/quick_production", $prodPayload)->assertForbidden();
        $this->actingAs($outsider)->postJson("/api/v1/organizations/{$org->id}/erp/quick_production", $prodPayload)->assertForbidden();

        // Owner runs quick_production (needs 3kg -> consumes ALL 2kg from expSoon lot + 1kg from expLater lot!)
        $done = $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/quick_production", $prodPayload)
            ->assertCreated()
            ->json('data');
        $this->assertSame('released', $done['quick_status']);
        $this->assertSame('released', $done['status']);
        $this->assertCount(2, $done['outputs']);

        // Verify FEFO consumption: soon lot = 0, later lot = 4kg
        $lots = MaterialLot::where('material_id', $mat['id'])->orderBy('expires_on')->get();
        $this->assertSame(0, $lots[0]->usable_quantity);
        $this->assertSame(4000000, $lots[1]->usable_quantity);

        // Verify both output batches released to usable_pieces
        $batchA = InventoryBatch::where('product_id', $prodA->id)->firstOrFail();
        $batchB = InventoryBatch::where('product_id', $prodB->id)->firstOrFail();
        $this->assertSame(8 * 28, $batchA->usable_pieces);
        $this->assertSame(4 * 10, $batchB->usable_pieces);

        // Grant production permission to warehouse operator -> operator quick_production MUST stop at awaiting_quality even if auto_release=true
        $this->actingAs($owner)->postJson("/api/v1/organizations/{$org->id}/erp/operator_grant", [
            'operation_id' => (string) Str::uuid(),
            'assignment' => $warehouse->id.':'.$store->id,
            'scope' => 'production',
            'grant_versions' => [],
            'enabled' => true,
            'note' => 'Beri izin masak operator',
        ])->assertCreated();

        $opDone = $this->actingAs($warehouse)->postJson("/api/v1/organizations/{$org->id}/erp/quick_production", [
            ...$prodPayload,
            'operation_id' => (string) Str::uuid(),
            'extra_outputs' => [],
            'good_packs' => 10,
            'auto_release' => true,
        ])->assertCreated()->json('data');
        $this->assertSame('awaiting_quality', $opDone['status']);
        $this->assertSame('awaiting_quality', $opDone['quick_status']);
    }
}
