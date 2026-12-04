<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Identity\Infrastructure\Organization;
use App\Modules\Identity\Infrastructure\Store;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Seeds a complete end-to-end local demonstration dataset across every implemented module
 * through the real API controllers so stock_revision, ledger, audit, and accounting invariants stay intact.
 *
 * Requires DEMO_SEED_PASSWORD (12+ chars, upper/lower/digit) in environment; never hardcodes credentials.
 */
class DemoFlowSeeder extends Seeder
{
    private Kernel $kernel;

    private string $password;

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('DemoFlowSeeder only runs in local or testing environments.');
        }

        $password = (string) env('DEMO_SEED_PASSWORD', '');
        if (strlen($password) < 12 || ! preg_match('/[A-Z]/', $password) || ! preg_match('/[a-z]/', $password) || ! preg_match('/\d/', $password)) {
            throw new RuntimeException('Set DEMO_SEED_PASSWORD (min 12 chars with uppercase, lowercase, and digit) before running DemoFlowSeeder.');
        }
        $this->password = $password;
        $this->kernel = app(Kernel::class);
        Model::reguard();

        $today = now('Asia/Jakarta')->toDateString();
        $nextYear = now('Asia/Jakarta')->addYear()->toDateString();
        $expirySoon = now('Asia/Jakarta')->addDays(45)->toDateString();
        $expiryFar = now('Asia/Jakarta')->addDays(180)->toDateString();

        // 1. Center Organization & Owner (reuse existing local owner if present)
        $center = Organization::where('type', 'center')->first()
            ?? Organization::create(['name' => 'Testyco Pusat', 'type' => 'center']);

        $owner = User::where('email', 'test@gmail.com')->first();
        if (! $owner) {
            $owner = User::create([
                'name' => 'Owner Testyco Pusat',
                'email' => 'test@gmail.com',
                'password' => Hash::make($this->password),
                'active' => true,
            ]);
            DB::table('organization_user')->insert([
                'organization_id' => $center->id,
                'user_id' => $owner->id,
                'role' => 'owner',
            ]);
        }
        $ownerToken = $this->tokenFor($owner);

        // Ensure center stores: reuse existing booth/store + create central warehouse
        $centerBooth = Store::where('organization_id', $center->id)->first();
        if (! $centerBooth) {
            $centerBooth = Store::findOrFail($this->api('POST', "organizations/{$center->id}/stores", [
                'name' => 'Booth Pusat Alun-Alun',
                'region' => 'Pacitan Kota',
                'address' => 'Jl. Ahmad Yani No. 12, Pacitan',
            ], $ownerToken, 201)['data']['id']);
        }
        $warehouse = Store::where('organization_id', $center->id)->where('name', 'Gudang Utama Pacitan')->first();
        if (! $warehouse) {
            $warehouse = Store::findOrFail($this->api('POST', "organizations/{$center->id}/stores", [
                'name' => 'Gudang Utama Pacitan',
                'region' => 'Pacitan',
                'address' => 'Jl. Raya Pacitan-Solo KM 3, Pacitan',
            ], $ownerToken, 201)['data']['id']);
        }

        // Center staff (for dual-control QC, opname review, accounting review, warehouse & cashier)
        $centerAdmin = $this->ensureUser($center->id, 'admin.pusat@testyco.local', 'Rina Admin Pusat', 'admin', [], $ownerToken);
        $centerWarehouse = $this->ensureUser($center->id, 'gudang.pusat@testyco.local', 'Budi Gudang Pusat', 'warehouse', [$warehouse->id], $ownerToken);
        $centerManager = $this->ensureUser($center->id, 'manajer.pusat@testyco.local', 'Dina Kepala Toko', 'store_manager', [$centerBooth->id], $ownerToken);
        $centerCashier = $this->ensureUser($center->id, 'kasir.pusat@testyco.local', 'Sari Kasir Booth', 'cashier', [$centerBooth->id], $ownerToken);

        $centerAdminToken = $this->tokenFor($centerAdmin);
        $centerWarehouseToken = $this->tokenFor($centerWarehouse);
        $centerManagerToken = $this->tokenFor($centerManager);
        $centerCashierToken = $this->tokenFor($centerCashier);

        // Ensure owner is also assigned to center booth & warehouse for convenient browsing
        foreach ([$centerBooth->id, $warehouse->id] as $sid) {
            DB::table('store_user')->updateOrInsert(['user_id' => $owner->id, 'store_id' => $sid]);
        }

        // 2. Partner Organization, Booth & Staff
        $partner = Organization::where('name', 'Mitra Testyco Pantai Teleng')->first();
        if (! $partner) {
            $partner = Organization::findOrFail($this->api('POST', 'organizations', [
                'name' => 'Mitra Testyco Pantai Teleng',
            ], $ownerToken, 201)['data']['id']);
        }
        $partnerBooth = Store::where('organization_id', $partner->id)->first();
        if (! $partnerBooth) {
            $partnerBooth = Store::findOrFail($this->api('POST', "organizations/{$partner->id}/stores", [
                'name' => 'Booth Pantai Teleng 1',
                'region' => 'Pacitan Selatan',
                'address' => 'Kawasan Wisata Pantai Teleng Ria, Pacitan',
            ], $ownerToken, 201)['data']['id']);
        }

        $partnerLead = $this->ensureUser($partner->id, 'mitra.lead@testyco.local', 'Hendra Pimpinan Mitra', 'partner_lead', [], $ownerToken);
        $partnerManager = $this->ensureUser($partner->id, 'mitra.manajer@testyco.local', 'Dewi Manajer Mitra', 'store_manager', [$partnerBooth->id], $ownerToken);
        $partnerCashier = $this->ensureUser($partner->id, 'mitra.kasir@testyco.local', 'Andi Kasir Mitra', 'cashier', [$partnerBooth->id], $ownerToken);
        $inactiveStaff = $this->ensureUser($partner->id, 'staf.nonaktif@testyco.local', 'Rudi Mantan Kasir', 'cashier', [$partnerBooth->id], $ownerToken);

        $partnerLeadToken = $this->tokenFor($partnerLead);
        $partnerManagerToken = $this->tokenFor($partnerManager);
        $partnerCashierToken = $this->tokenFor($partnerCashier);

        // Deactivate inactiveStaff so reactivation workflow can be demonstrated
        if ($inactiveStaff->fresh()->active) {
            $this->api('POST', "organizations/{$partner->id}/users/{$inactiveStaff->id}/deactivate", [], $partnerLeadToken, 204);
        }

        // 3. Catalog Products, Private Product Images, Effective Price Periods & Bundle Recipes
        $samplePng = $this->samplePngBase64();
        $centerAyam = $this->ensureProduct($center->id, $ownerToken, [
            'sku' => 'AYAM-10', 'name' => 'Dimsum Ayam Original', 'condition' => 'frozen',
            'pack_size' => 10, 'portion_size' => 4, 'wholesale_price' => 20000, 'retail_price' => 3000,
        ]);
        $centerUdang = $this->ensureProduct($center->id, $ownerToken, [
            'sku' => 'UDANG-10', 'name' => 'Dimsum Udang Spesial', 'condition' => 'frozen',
            'pack_size' => 10, 'portion_size' => 4, 'wholesale_price' => 25000, 'retail_price' => 4000,
        ]);
        $centerKeju = $this->ensureProduct($center->id, $ownerToken, [
            'sku' => 'KEJU-10', 'name' => 'Dimsum Keju Lumer', 'condition' => 'frozen',
            'pack_size' => 10, 'portion_size' => 4, 'wholesale_price' => 24000, 'retail_price' => 3500,
        ]);
        $centerBundle = $this->ensureProduct($center->id, $ownerToken, [
            'sku' => 'PAKET-MIX', 'name' => 'Paket Hemat Mix 6 Biji', 'condition' => 'frozen',
            'pack_size' => 1, 'portion_size' => 1, 'wholesale_price' => 0, 'retail_price' => 19000,
        ]);

        foreach ([$centerAyam, $centerUdang, $centerKeju] as $prod) {
            if (! DB::table('product_images')->where('product_id', $prod['id'])->exists()) {
                $this->api('POST', "organizations/{$center->id}/products/{$prod['id']}/image", [
                    'operation_id' => (string) Str::uuid(),
                    'version' => 0,
                    'image_base64' => $samplePng,
                ], $ownerToken, 200);
            }
        }
        if (! DB::table('product_price_periods')->where('product_id', $centerUdang['id'])->exists()) {
            $this->api('POST', "organizations/{$center->id}/products/{$centerUdang['id']}/prices", [
                'operation_id' => (string) Str::uuid(),
                'channel' => 'retail',
                'starts_on' => $today,
                'ends_on' => $expirySoon,
                'price' => 4000,
                'reason' => 'Harga promo musiman eceran',
            ], $ownerToken, 201);
        }
        if (! DB::table('product_recipes')->where('product_id', $centerBundle['id'])->exists()) {
            $this->api('POST', "organizations/{$center->id}/products/{$centerBundle['id']}/recipe", [
                'operation_id' => (string) Str::uuid(),
                'version' => 0,
                'active' => true,
                'components' => [
                    ['product_id' => $centerAyam['id'], 'pieces' => 4],
                    ['product_id' => $centerUdang['id'], 'pieces' => 2],
                ],
            ], $ownerToken, 200);
        }

        // Partner Catalog Products
        $partnerAyam = $this->ensureProduct($partner->id, $partnerLeadToken, [
            'sku' => 'M-AYAM-10', 'name' => 'Dimsum Ayam Original', 'condition' => 'frozen',
            'pack_size' => 10, 'portion_size' => 4, 'wholesale_price' => 20000, 'retail_price' => 3500,
        ]);
        $partnerUdang = $this->ensureProduct($partner->id, $partnerLeadToken, [
            'sku' => 'M-UDANG-10', 'name' => 'Dimsum Udang Spesial', 'condition' => 'frozen',
            'pack_size' => 10, 'portion_size' => 4, 'wholesale_price' => 25000, 'retail_price' => 4500,
        ]);
        $partnerKeju = $this->ensureProduct($partner->id, $partnerLeadToken, [
            'sku' => 'M-KEJU-10', 'name' => 'Dimsum Keju Lumer', 'condition' => 'frozen',
            'pack_size' => 10, 'portion_size' => 4, 'wholesale_price' => 24000, 'retail_price' => 4000,
        ]);
        $partnerBundle = $this->ensureProduct($partner->id, $partnerLeadToken, [
            'sku' => 'M-PAKET-MIX', 'name' => 'Paket Hemat Pantai 6 Biji', 'condition' => 'frozen',
            'pack_size' => 1, 'portion_size' => 1, 'wholesale_price' => 0, 'retail_price' => 21000,
        ]);
        if (! DB::table('product_recipes')->where('product_id', $partnerBundle['id'])->exists()) {
            $this->api('POST', "organizations/{$partner->id}/products/{$partnerBundle['id']}/recipe", [
                'operation_id' => (string) Str::uuid(),
                'version' => 0,
                'active' => true,
                'components' => [
                    ['product_id' => $partnerAyam['id'], 'pieces' => 4],
                    ['product_id' => $partnerUdang['id'], 'pieces' => 2],
                ],
            ], $partnerLeadToken, 200);
        }

        $this->clearRateLimits();

        // 4. ERP Manufacturing (Materials, Suppliers, Purchases, Lots, QC, Recipes, Production, Operator Grant)
        $erp = "organizations/{$center->id}/erp";
        if (! DB::table('erp_productions')->where('organization_id', $center->id)->exists()) {
            $matAyam = $this->ensureMaterial($center->id, $erp, $ownerToken, [
                'code' => 'BB-AYAM', 'name' => 'Daging Ayam Fillet Giling', 'unit' => 'kg',
                'minimum' => '5', 'expiry_required' => true, 'fefo_required' => true,
            ]);
            $matTepung = $this->ensureMaterial($center->id, $erp, $ownerToken, [
                'code' => 'BB-TEPUNG', 'name' => 'Tepung Tapioka Premium', 'unit' => 'kg',
                'minimum' => '5', 'expiry_required' => true, 'fefo_required' => true,
            ]);
            $matKulit = $this->ensureMaterial($center->id, $erp, $ownerToken, [
                'code' => 'BB-KULIT', 'name' => 'Kulit Pangsit Dimsum', 'unit' => 'pcs',
                'minimum' => '200', 'expiry_required' => true, 'fefo_required' => true,
            ]);

            $supplier = $this->erpPost($erp, 'supplier', [
                'name' => 'CV Sumber Pangan Pacitan',
                'contact' => '0812-3456-7890',
                'address' => 'Jl. Veteran No. 8, Pacitan',
            ], $ownerToken);

            // Purchase workflow (create -> approve -> receive lots from purchase -> QC release -> payment)
            $purchase = $this->erpPost($erp, 'purchase', [
                'store_id' => $warehouse->id,
                'supplier_id' => $supplier['id'],
                'number' => 'PO-BB-DEMO-01',
                'ordered_on' => $today,
                'due_on' => $expirySoon,
                'quantities' => [$matAyam['id'] => '20', $matTepung['id'] => '15'],
                'amounts' => [$matAyam['id'] => 840000, $matTepung['id'] => 240000],
                'note' => 'Pembelian bahan baku produksi mingguan',
            ], $ownerToken);
            $this->erpPost($erp, 'purchase_decide', [
                'id' => $purchase['id'], 'version' => 1, 'decision' => 'approve', 'note' => 'Disetujui owner pusat',
            ], $ownerToken);

            // Receive raw material lots linked to purchase & release QC
            $lotAyam = $this->erpPost($erp, 'receive', [
                'source' => 'purchase', 'purchase_id' => $purchase['id'], 'version' => 2,
                'store_id' => $warehouse->id, 'material_id' => $matAyam['id'],
                'quantity' => '20', 'batch_code' => 'LOT-AYAM-01',
                'received_on' => $today, 'expires_on' => $expirySoon,
                'evidence' => 'Surat Jalan SJ-001 · Timbang aktual', 'note' => 'Kondisi dingin segar',
            ], $ownerToken);
            $lotAyam = $this->erpPost($erp, 'material_quality', [
                'id' => $lotAyam['id'], 'version' => 1, 'decision' => 'release',
                'quantity' => '20', 'note' => 'Lolos pemeriksaan suhu & kesegaran',
            ], $ownerToken);

            $lotTepung = $this->erpPost($erp, 'receive', [
                'source' => 'purchase', 'purchase_id' => $purchase['id'], 'version' => 3,
                'store_id' => $warehouse->id, 'material_id' => $matTepung['id'],
                'quantity' => '15', 'batch_code' => 'LOT-TEPUNG-01',
                'received_on' => $today, 'expires_on' => $expiryFar,
                'evidence' => 'Surat Jalan SJ-001 · Kemasan segel baik', 'note' => 'Kering dan utuh',
            ], $ownerToken);
            $lotTepung = $this->erpPost($erp, 'material_quality', [
                'id' => $lotTepung['id'], 'version' => 1, 'decision' => 'release',
                'quantity' => '15', 'note' => 'Lolos QC kering & segel utuh',
            ], $ownerToken);

            $this->erpPost($erp, 'payment', [
                'id' => $purchase['id'], 'version' => 4, 'amount' => 1080000,
                'method' => 'bank_transfer', 'reference' => 'TRF-PO-BB-01', 'paid_on' => $today,
                'verified' => true, 'note' => 'Pelunasan bahan baku mingguan',
            ], $ownerToken);

            // Opening lot for Kulit Pangsit
            $lotKulit = $this->erpPost($erp, 'receive', [
                'source' => 'opening', 'store_id' => $warehouse->id, 'material_id' => $matKulit['id'],
                'quantity' => '1000', 'opening_value' => 150000, 'batch_code' => 'LOT-KULIT-01',
                'received_on' => $today, 'expires_on' => $expirySoon,
                'evidence' => 'Penerimaan fisik kulit dimsum', 'note' => '1000 lembar kulit segar',
            ], $ownerToken);
            $lotKulit = $this->erpPost($erp, 'material_quality', [
                'id' => $lotKulit['id'], 'version' => 1, 'decision' => 'release',
                'quantity' => '1000', 'note' => 'Lolos QC elastisitas kulit',
            ], $ownerToken);

            // Grant ERP operator permission to warehouse staff
            $assignment = "{$centerWarehouse->id}:{$warehouse->id}";
            $this->erpPost($erp, 'operator_grant', [
                'assignment' => $assignment, 'grant_versions' => [], 'enabled' => true,
                'note' => 'Izin operator produksi untuk kepala gudang pusat',
            ], $ownerToken);

            // Recipe & Production 1 (Completed + QC Released -> becomes usable finished stock!)
            $recipe = $this->erpPost($erp, 'recipe', [
                'product_id' => $centerAyam['id'],
                'title' => 'Resep Standar Dimsum Ayam 20 Kemasan',
                'output_packs' => 20,
                'ingredients' => [
                    $matAyam['id'] => '4',
                    $matTepung['id'] => '2',
                    $matKulit['id'] => '200',
                ],
                'instructions' => 'Giling halus ayam + tepung, bungkus 200 biji (20 kemasan x 10 biji), bekukan -18C.',
            ], $ownerToken);

            $prod1 = $this->erpPost($erp, 'production', [
                'store_id' => $warehouse->id, 'recipe_id' => $recipe['id'],
                'recipe_versions' => [$recipe['id'] => $recipe['version']],
                'number' => 'PROD-DEMO-01', 'runs' => 2, 'note' => 'Produksi batch utama Dimsum Ayam',
            ], $centerWarehouseToken);
            $done1 = $this->erpPost($erp, 'complete', [
                'id' => $prod1['id'], 'version' => 1,
                'allocations' => [$lotAyam['id'] => '8', $lotTepung['id'] => '4', $lotKulit['id'] => '400'],
                'allocation_revisions' => [$lotAyam['id'] => 2, $lotTepung['id'] => 2, $lotKulit['id'] => 2],
                'batch_code' => 'PROD-AYAM-01', 'produced_on' => $today, 'expires_on' => $expiryFar,
                'good_packs' => 40, 'failed_pieces' => 2, 'labor_cost' => 120000, 'overhead_cost' => 60000,
                'cost_allocation' => 'all_to_good_output',
                'cost_evidence' => 'Upah produksi harian & listrik freezer', 'note' => 'Hasil produksi 40 kemasan baik',
            ], $centerWarehouseToken);
            $this->erpPost($erp, 'production_quality', [
                'id' => $done1['id'], 'version' => 2, 'stock_revision' => 1,
                'decision' => 'release', 'note' => 'QC lolos uji rasa, berat & pembekuan',
            ], $ownerToken);

            // Production 2 (Completed, intentionally left awaiting QC for user to try QC release!)
            $prod2 = $this->erpPost($erp, 'production', [
                'store_id' => $warehouse->id, 'recipe_id' => $recipe['id'],
                'recipe_versions' => [$recipe['id'] => $recipe['version']],
                'number' => 'PROD-DEMO-02-QC', 'runs' => 1, 'note' => 'Produksi batch kedua (menunggu QC owner/admin)',
            ], $centerWarehouseToken);
            $this->erpPost($erp, 'complete', [
                'id' => $prod2['id'], 'version' => 1,
                'allocations' => [$lotAyam['id'] => '4', $lotTepung['id'] => '2', $lotKulit['id'] => '200'],
                'allocation_revisions' => [$lotAyam['id'] => 3, $lotTepung['id'] => 3, $lotKulit['id'] => 3],
                'batch_code' => 'PROD-AYAM-02', 'produced_on' => $today, 'expires_on' => $expiryFar,
                'good_packs' => 20, 'failed_pieces' => 0, 'labor_cost' => 60000, 'overhead_cost' => 30000,
                'cost_allocation' => 'all_to_good_output',
                'cost_evidence' => 'Biaya produksi batch kedua', 'note' => 'Siap diperiksa QC owner/admin',
            ], $centerWarehouseToken);
        }

        // Warehouse Intake for Udang & Keju finished goods
        if (! DB::table('inventory_batches')->where('store_id', $warehouse->id)->where('batch_code', 'WH-UDANG-01')->exists()) {
            $this->api('POST', "stores/{$warehouse->id}/inventory/intakes", [
                'operation_id' => (string) Str::uuid(), 'product_id' => $centerUdang['id'],
                'batch_code' => 'WH-UDANG-01', 'expires_on' => $expiryFar, 'quantity_packs' => 40,
                'note' => 'Penerimaan fisik Dimsum Udang ke gudang pusat',
            ], $ownerToken, 201);
        }
        if (! DB::table('inventory_batches')->where('store_id', $warehouse->id)->where('batch_code', 'WH-KEJU-01')->exists()) {
            $this->api('POST', "stores/{$warehouse->id}/inventory/intakes", [
                'operation_id' => (string) Str::uuid(), 'product_id' => $centerKeju['id'],
                'batch_code' => 'WH-KEJU-01', 'expires_on' => $expirySoon, 'quantity_packs' => 30,
                'note' => 'Penerimaan fisik Dimsum Keju ke gudang pusat',
            ], $ownerToken, 201);
        }

        $this->clearRateLimits();

        // 5. Consumables (Packaging & Cutlery) + Shipments from Center to Both Booths
        if (! DB::table('consumable_rules')->where('organization_id', $center->id)->exists()) {
            $cBox = $this->ensureConsumableItem($center->id, $ownerToken, 'Box Mika 4 Pcs', 'pcs');
            $cChop = $this->ensureConsumableItem($center->id, $ownerToken, 'Sumpit Bambu', 'pcs');
            $cSauce = $this->ensureConsumableItem($center->id, $ownerToken, 'Chili Oil Sachet', 'pcs');

            $this->api('POST', "organizations/{$center->id}/consumables/rules", ['operation_id' => (string) Str::uuid(), 'service_type' => 'takeaway', 'consumable_item_id' => $cBox['id'], 'basis' => 'portion', 'quantity' => 1], $ownerToken, 200);
            $this->api('POST', "organizations/{$center->id}/consumables/rules", ['operation_id' => (string) Str::uuid(), 'service_type' => 'takeaway', 'consumable_item_id' => $cChop['id'], 'basis' => 'transaction', 'quantity' => 1], $ownerToken, 200);
            $this->api('POST', "organizations/{$center->id}/consumables/rules", ['operation_id' => (string) Str::uuid(), 'service_type' => 'dine_in', 'consumable_item_id' => $cSauce['id'], 'basis' => 'portion', 'quantity' => 1], $ownerToken, 200);

            foreach ([$cBox, $cChop, $cSauce] as $item) {
                $this->api('POST', "stores/{$warehouse->id}/consumables/purchases", ['operation_id' => (string) Str::uuid(), 'consumable_item_id' => $item['id'], 'quantity' => 300], $ownerToken, 201);
            }
            $cs1 = $this->api('POST', "stores/{$warehouse->id}/consumable-shipments", [
                'operation_id' => (string) Str::uuid(), 'destination_store_id' => $centerBooth->id,
                'note' => 'Kirim pasokan kemasan mingguan ke booth pusat',
                'lines' => [
                    ['consumable_item_id' => $cBox['id'], 'quantity' => 100],
                    ['consumable_item_id' => $cChop['id'], 'quantity' => 100],
                    ['consumable_item_id' => $cSauce['id'], 'quantity' => 100],
                ],
            ], $centerWarehouseToken, 201)['data'];
            $this->api('POST', "consumable-shipments/{$cs1['id']}/receive", [
                'operation_id' => (string) Str::uuid(), 'version' => $cs1['version'],
                'note' => 'Diterima lengkap di booth pusat',
                'lines' => [
                    ['line_id' => $cs1['lines'][0]['id'], 'destination_item_id' => $cBox['id'], 'quantity_received' => 100],
                    ['line_id' => $cs1['lines'][1]['id'], 'destination_item_id' => $cChop['id'], 'quantity_received' => 100],
                    ['line_id' => $cs1['lines'][2]['id'], 'destination_item_id' => $cSauce['id'], 'quantity_received' => 100],
                ],
            ], $centerManagerToken, 200);

            // Partner consumables + shipment
            $pBox = $this->ensureConsumableItem($partner->id, $partnerLeadToken, 'Box Mika Booth Mitra', 'pcs');
            $this->api('POST', "organizations/{$partner->id}/consumables/rules", ['operation_id' => (string) Str::uuid(), 'service_type' => 'takeaway', 'consumable_item_id' => $pBox['id'], 'basis' => 'portion', 'quantity' => 1], $partnerLeadToken, 200);
            $cs2 = $this->api('POST', "stores/{$warehouse->id}/consumable-shipments", [
                'operation_id' => (string) Str::uuid(), 'destination_store_id' => $partnerBooth->id,
                'note' => 'Kirim kemasan ke booth mitra Pantai Teleng',
                'lines' => [['consumable_item_id' => $cBox['id'], 'quantity' => 80]],
            ], $centerWarehouseToken, 201)['data'];
            $this->api('POST', "consumable-shipments/{$cs2['id']}/receive", [
                'operation_id' => (string) Str::uuid(), 'version' => $cs2['version'],
                'note' => 'Diterima baik di booth mitra',
                'lines' => [['line_id' => $cs2['lines'][0]['id'], 'destination_item_id' => $pBox['id'], 'quantity_received' => 80]],
            ], $partnerManagerToken, 200);
        }

        // 6. Supply Orders: Internal Transfer (Center -> Booth), Wholesale + Discrepancy + Replacement, Wholesale + Revision + Return + Billing
        $whBatches = $this->api('GET', "stores/{$warehouse->id}/inventory/batches", [], $ownerToken)['data'];
        $whAyam = collect($whBatches)->firstWhere('product_id', $centerAyam['id']);
        $whUdang = collect($whBatches)->firstWhere('product_id', $centerUdang['id']);
        $whKeju = collect($whBatches)->firstWhere('product_id', $centerKeju['id']);

        // 6A. Internal transfer to Center Booth so center booth has stock for POS & Stock Control
        if (! DB::table('inventory_batches')->where('store_id', $centerBooth->id)->exists()) {
            $intOrder = $this->api('POST', "stores/{$centerBooth->id}/orders", [
                'operation_id' => (string) Str::uuid(),
                'delivery_mode' => 'delivery',
                'note' => 'Distribusi stok rutin ke booth pusat',
                'lines' => [
                    ['supplier_product_id' => $centerAyam['id'], 'local_product_id' => $centerAyam['id'], 'quantity_packs' => 10],
                    ['supplier_product_id' => $centerUdang['id'], 'local_product_id' => $centerUdang['id'], 'quantity_packs' => 8],
                    ['supplier_product_id' => $centerKeju['id'], 'local_product_id' => $centerKeju['id'], 'quantity_packs' => 5],
                ],
            ], $ownerToken, 201)['data'];
            $intOrder = $this->api('POST', "orders/{$intOrder['id']}/approve", ['operation_id' => (string) Str::uuid(), 'version' => $intOrder['version']], $ownerToken)['data'];
            $intOrder = $this->api('POST', "orders/{$intOrder['id']}/process", ['operation_id' => (string) Str::uuid(), 'version' => $intOrder['version'], 'source_store_id' => $warehouse->id], $ownerToken)['data'];
            $intShip = $this->api('POST', "orders/{$intOrder['id']}/shipments", [
                'operation_id' => (string) Str::uuid(), 'version' => $intOrder['version'], 'handler' => 'Kurir Internal Testyco',
                'lines' => [
                    ['order_line_id' => $intOrder['lines'][0]['id'], 'allocations' => [['batch_id' => $whAyam['id'], 'quantity_packs' => 10]]],
                    ['order_line_id' => $intOrder['lines'][1]['id'], 'allocations' => [['batch_id' => $whUdang['id'], 'quantity_packs' => 8]]],
                    ['order_line_id' => $intOrder['lines'][2]['id'], 'allocations' => [['batch_id' => $whKeju['id'], 'quantity_packs' => 5]]],
                ],
            ], $centerWarehouseToken, 201)['data'];
            $this->api('POST', "shipments/{$intShip['shipment']['id']}/receive", [
                'operation_id' => (string) Str::uuid(), 'version' => $intShip['order']['version'],
                'lines' => [
                    ['shipment_line_id' => $intShip['shipment']['lines'][0]['id'], 'good_packs' => 10, 'damaged_packs' => 0],
                    ['shipment_line_id' => $intShip['shipment']['lines'][1]['id'], 'good_packs' => 8, 'damaged_packs' => 0],
                    ['shipment_line_id' => $intShip['shipment']['lines'][2]['id'], 'good_packs' => 5, 'damaged_packs' => 0],
                ],
            ], $centerManagerToken, 200);

            // Pending order awaiting approval (for user to try approving/rejecting!)
            $this->api('POST', "stores/{$centerBooth->id}/orders", [
                'operation_id' => (string) Str::uuid(), 'delivery_mode' => 'pickup',
                'note' => 'Pengajuan tambah stok akhir pekan (menunggu persetujuan)',
                'lines' => [['supplier_product_id' => $centerAyam['id'], 'local_product_id' => $centerAyam['id'], 'quantity_packs' => 5]],
            ], $centerManagerToken, 201);
        }

        // 6B. Wholesale Order #1: Discrepancy Case + Confirmed Replacement Execution
        $this->clearRateLimits();
        if (! DB::table('shipment_discrepancies')->exists()) {
            $wo1 = $this->api('POST', "stores/{$partnerBooth->id}/orders", [
                'operation_id' => (string) Str::uuid(), 'delivery_mode' => 'delivery',
                'note' => 'Pesanan grosir perdana Mitra Pantai Teleng',
                'lines' => [['supplier_product_id' => $centerAyam['id'], 'local_product_id' => $partnerAyam['id'], 'quantity_packs' => 10]],
            ], $partnerLeadToken, 201)['data'];
            $wo1 = $this->api('POST', "orders/{$wo1['id']}/approve", ['operation_id' => (string) Str::uuid(), 'version' => $wo1['version']], $partnerLeadToken)['data'];
            $wo1 = $this->api('POST', "orders/{$wo1['id']}/process", ['operation_id' => (string) Str::uuid(), 'version' => $wo1['version'], 'source_store_id' => $warehouse->id], $ownerToken)['data'];
            $ws1 = $this->api('POST', "orders/{$wo1['id']}/shipments", [
                'operation_id' => (string) Str::uuid(), 'version' => $wo1['version'], 'handler' => 'Armada Cold-Box 01',
                'lines' => [['order_line_id' => $wo1['lines'][0]['id'], 'allocations' => [['batch_id' => $whAyam['id'], 'quantity_packs' => 10]]]],
            ], $centerWarehouseToken, 201)['data'];
            $wr1 = $this->api('POST', "shipments/{$ws1['shipment']['id']}/receive", [
                'operation_id' => (string) Str::uuid(), 'version' => $ws1['order']['version'],
                'lines' => [['shipment_line_id' => $ws1['shipment']['lines'][0]['id'], 'good_packs' => 8, 'damaged_packs' => 2, 'condition_note' => '2 kemasan sobek saat pengiriman']],
            ], $partnerLeadToken, 200)['data'];

            $discPath = "orders/{$wo1['id']}/shipments/{$ws1['shipment']['id']}/discrepancy";
            $this->api('POST', $discPath, [
                'operation_id' => (string) Str::uuid(), 'order_version' => $wr1['order']['version'],
                'reason' => '2 kemasan dimsum sobek dan masuk karantina', 'reference' => 'BA-SELISIH-001',
            ], $partnerLeadToken, 201);
            $plan = $this->api('POST', "{$discPath}/resolutions", [
                'operation_id' => (string) Str::uuid(), 'version' => 1, 'type' => 'replacement',
                'proposal' => 'Pusat kirim ulang 2 kemasan pengganti tanpa biaya tambahan',
            ], $ownerToken, 201)['data'];
            $this->api('POST', "{$discPath}/resolutions/{$plan['resolution']['id']}/confirm", [
                'operation_id' => (string) Str::uuid(), 'version' => 2, 'reason' => 'Mitra menyetujui rencana penggantian',
            ], $partnerLeadToken, 200);
            $rep = $this->api('POST', "{$discPath}/replacements", [
                'operation_id' => (string) Str::uuid(), 'version' => 3, 'handler' => 'Kurir Pengganti',
                'note' => 'Kirim 2 kemasan pengganti',
                'lines' => [['original_shipment_line_id' => $ws1['shipment']['lines'][0]['id'], 'allocations' => [['batch_id' => $whAyam['id'], 'quantity_packs' => 2]]]],
            ], $centerWarehouseToken, 201)['data'];
            $this->api('POST', "{$discPath}/replacements/{$rep['replacement']['id']}/receive", [
                'operation_id' => (string) Str::uuid(), 'version' => $rep['case_version'],
                'note' => 'Penggantian 2 kemasan diterima dalam kondisi baik',
                'lines' => [['replacement_line_id' => $rep['replacement']['lines'][0]['id'], 'good_packs' => 2, 'damaged_packs' => 0]],
            ], $partnerLeadToken, 200);
        }

        // 6C. Wholesale Order #2: Advanced Revision + Physical Return + Buyout Invoice + Payment + Credit Note
        if (! DB::table('invoices')->exists()) {
            $wo2 = $this->api('POST', "stores/{$partnerBooth->id}/orders", [
                'operation_id' => (string) Str::uuid(), 'delivery_mode' => 'delivery',
                'note' => 'Pesanan grosir Udang & tambahan Keju',
                'lines' => [['supplier_product_id' => $centerUdang['id'], 'local_product_id' => $partnerUdang['id'], 'quantity_packs' => 6]],
            ], $partnerLeadToken, 201)['data'];
            $wo2 = $this->api('POST', "orders/{$wo2['id']}/approve", ['operation_id' => (string) Str::uuid(), 'version' => $wo2['version']], $partnerLeadToken)['data'];
            $wo2 = $this->api('POST', "orders/{$wo2['id']}/process", ['operation_id' => (string) Str::uuid(), 'version' => $wo2['version'], 'source_store_id' => $warehouse->id], $ownerToken)['data'];
            $ws2 = $this->api('POST', "orders/{$wo2['id']}/shipments", [
                'operation_id' => (string) Str::uuid(), 'version' => $wo2['version'], 'handler' => 'Armada Cold-Box 02',
                'lines' => [['order_line_id' => $wo2['lines'][0]['id'], 'allocations' => [['batch_id' => $whUdang['id'], 'quantity_packs' => 6]]]],
            ], $centerWarehouseToken, 201)['data'];
            $wr2 = $this->api('POST', "shipments/{$ws2['shipment']['id']}/receive", [
                'operation_id' => (string) Str::uuid(), 'version' => $ws2['order']['version'],
                'lines' => [['shipment_line_id' => $ws2['shipment']['lines'][0]['id'], 'good_packs' => 5, 'damaged_packs' => 1, 'condition_note' => '1 kemasan penyok untuk diretur']],
            ], $partnerLeadToken, 200)['data'];

            // Revision adding Keju
            $revBody = [
                'version' => $wr2['order']['version'],
                'reason' => 'Tambahan permintaan Dimsum Keju Lumer untuk akhir pekan',
                'existing' => [['order_line_id' => $wo2['lines'][0]['id'], 'quantity_packs' => 6]],
                'additions' => [['supplier_product_id' => $centerKeju['id'], 'local_product_id' => $partnerKeju['id'], 'quantity_packs' => 4]],
            ];
            $revPreview = $this->api('POST', "orders/{$wo2['id']}/revisions/preview", $revBody, $partnerLeadToken)['data'];
            $revCreated = $this->api('POST', "orders/{$wo2['id']}/revisions", [
                'operation_id' => (string) Str::uuid(), 'review_hash' => $revPreview['review_hash'], ...$revBody,
            ], $partnerLeadToken, 201)['data'];
            $this->api('POST', "orders/{$wo2['id']}/revisions/{$revCreated['revision']['id']}/approve", [
                'operation_id' => (string) Str::uuid(), 'version' => $revCreated['order']['version'],
                'reason' => 'Stok Keju tersedia di gudang pusat',
            ], $ownerToken, 200);
            $wo2Refreshed = $this->api('GET', "orders/{$wo2['id']}", [], $ownerToken)['data'];
            $kejuLine = collect($wo2Refreshed['lines'])->firstWhere('supplier_product_id', $centerKeju['id']);
            $ws2Extra = $this->api('POST', "orders/{$wo2['id']}/shipments", [
                'operation_id' => (string) Str::uuid(), 'version' => $wo2Refreshed['version'], 'handler' => 'Armada Susulan',
                'lines' => [['order_line_id' => $kejuLine['id'], 'allocations' => [['batch_id' => $whKeju['id'], 'quantity_packs' => 4]]]],
            ], $centerWarehouseToken, 201)['data'];
            $wr2Extra = $this->api('POST', "shipments/{$ws2Extra['shipment']['id']}/receive", [
                'operation_id' => (string) Str::uuid(), 'version' => $ws2Extra['order']['version'],
                'lines' => [['shipment_line_id' => $ws2Extra['shipment']['lines'][0]['id'], 'good_packs' => 4, 'damaged_packs' => 0]],
            ], $partnerLeadToken, 200)['data'];

            // Return damaged Udang pack + Invoice + Partial Payment + Credit Note
            $disc2Path = "orders/{$wo2['id']}/shipments/{$ws2['shipment']['id']}/discrepancy";
            $case2 = $this->api('POST', $disc2Path, [
                'operation_id' => (string) Str::uuid(), 'order_version' => $wr2Extra['order']['version'],
                'reason' => '1 kemasan Udang penyok diretur ke karantina pusat', 'reference' => 'BA-RETUR-002',
            ], $partnerLeadToken, 201)['data'];
            $plan2 = $this->api('POST', "{$disc2Path}/resolutions", [
                'operation_id' => (string) Str::uuid(), 'version' => 1, 'type' => 'return',
                'proposal' => 'Retur fisik 1 kemasan rusak dan kreditkan pada invoice',
            ], $ownerToken, 201)['data'];
            $this->api('POST', "{$disc2Path}/resolutions/{$plan2['resolution']['id']}/confirm", [
                'operation_id' => (string) Str::uuid(), 'version' => 2,
            ], $partnerLeadToken, 200);
            $retCtx = $this->api('GET', "{$disc2Path}/returns", [], $partnerLeadToken);
            $retShip = $this->api('POST', "{$disc2Path}/returns", [
                'operation_id' => (string) Str::uuid(), 'version' => 3,
                'destination_bucket' => 'quarantined', 'handler' => 'Kurir Retur',
                'lines' => [[
                    'original_shipment_line_id' => $ws2['shipment']['lines'][0]['id'],
                    'allocations' => [['batch_id' => $retCtx['batches'][0]['id'], 'quantity_packs' => 1]],
                ]],
            ], $partnerLeadToken, 201)['data'];
            $this->api('POST', "{$disc2Path}/returns/{$retShip['return']['id']}/receive", [
                'operation_id' => (string) Str::uuid(), 'version' => $retShip['case_version'],
                'lines' => [['return_line_id' => $retShip['return']['lines'][0]['id'], 'received_packs' => 1]],
            ], $centerWarehouseToken, 200);

            $inv = $this->api('POST', "orders/{$wo2['id']}/billing/invoices", [
                'operation_id' => (string) Str::uuid(), 'mode' => 'buyout', 'basis' => 'dispatched',
                'shipment_ids' => [$ws2['shipment']['id']], 'due_on' => $expirySoon,
                'discount_amount' => 0, 'shipping_amount' => 15000, 'tax_basis_points' => 1100,
                'rounding' => 'half_up', 'note' => 'Tagihan pengiriman Dimsum Udang + PPN 11%',
            ], $ownerToken, 201)['data'];
            $inv = $this->api('POST', "orders/{$wo2['id']}/billing/invoices/{$inv['id']}/accept", [
                'operation_id' => (string) Str::uuid(), 'version' => $inv['version'],
                'consent' => true, 'reason' => 'Invoice diverifikasi pimpinan mitra',
            ], $partnerLeadToken, 200)['data'];
            $inv = $this->api('POST', "orders/{$wo2['id']}/billing/invoices/{$inv['id']}/payments", [
                'operation_id' => (string) Str::uuid(), 'version' => $inv['version'], 'kind' => 'collection',
                'method' => 'bank_transfer', 'amount' => 100000, 'reference' => 'BCA-MITRA-001',
                'paid_on' => $today, 'verified' => true, 'note' => 'Pembayaran termin pertama terverifikasi mutasi bank',
            ], $ownerToken, 201)['data'];
            $inv = $this->api('POST', "orders/{$wo2['id']}/billing/invoices/{$inv['id']}/credits", [
                'operation_id' => (string) Str::uuid(), 'version' => $inv['version'], 'case_id' => $case2['case']['id'],
                'base_amount' => 25000, 'tax_amount' => 2750, 'reason' => 'Kredit 1 kemasan Udang yang diretur',
            ], $ownerToken, 201)['data'];
            $this->api('POST', "orders/{$wo2['id']}/billing/invoices/{$inv['id']}/credits/{$inv['credits'][0]['id']}/accept", [
                'operation_id' => (string) Str::uuid(), 'version' => $inv['version'],
                'consent' => true, 'reason' => 'Nota kredit disetujui mitra',
            ], $partnerLeadToken, 200);
        }

        $this->clearRateLimits();

        // 7. Stock Control (Open -> Cook -> Ready), Stock Counts (1 approved + 1 pending) & Stock Minimums
        $boothBatches = $this->api('GET', "stores/{$centerBooth->id}/inventory/batches", [], $centerManagerToken)['data'];
        $bAyam = collect($boothBatches)->firstWhere('product_id', $centerAyam['id']);
        $bUdang = collect($boothBatches)->firstWhere('product_id', $centerUdang['id']);

        if ($bAyam && ($bAyam['ready_pieces'] ?? 0) === 0) {
            // Open 3 packs (30 pcs) & cook 22 pcs -> 20 ready, 2 waste
            $this->api('POST', "stores/{$centerBooth->id}/inventory/processes", [
                'operation_id' => (string) Str::uuid(), 'batch_id' => $bAyam['id'], 'expected_revision' => $bAyam['stock_revision'],
                'kind' => 'open', 'quantity_packs' => 3, 'reason' => 'Buka 3 kemasan Dimsum Ayam untuk sesi jual pagi',
            ], $centerManagerToken, 201);
            $bAyam = collect($this->api('GET', "stores/{$centerBooth->id}/inventory/batches", [], $centerManagerToken)['data'])->firstWhere('id', $bAyam['id']);
            $this->api('POST', "stores/{$centerBooth->id}/inventory/processes", [
                'operation_id' => (string) Str::uuid(), 'batch_id' => $bAyam['id'], 'expected_revision' => $bAyam['stock_revision'],
                'kind' => 'cook', 'input_pieces' => 22, 'output_pieces' => 20, 'reason' => 'Kukus sesi pagi (2 biji pecah saat kukus)',
            ], $centerManagerToken, 201);
            $bAyam = collect($this->api('GET', "stores/{$centerBooth->id}/inventory/batches", [], $centerManagerToken)['data'])->firstWhere('id', $bAyam['id']);

            // 1 approved waste count (manager proposes, owner approves) + 1 pending stocktake (for user to try reviewing!)
            $cnt1 = $this->api('POST', "stores/{$centerBooth->id}/inventory/counts", [
                'operation_id' => (string) Str::uuid(), 'batch_id' => $bAyam['id'], 'expected_revision' => $bAyam['stock_revision'],
                'purpose' => 'waste', 'bucket' => 'opened', 'counted_pieces' => 7, 'reason' => '1 biji jatuh saat persiapan',
            ], $centerManagerToken, 201)['data'];
            $this->api('POST', "inventory/counts/{$cnt1['id']}/approve", [
                'operation_id' => (string) Str::uuid(), 'version' => 1, 'review_note' => 'Diverifikasi owner',
            ], $ownerToken, 200);
            $bAyam = collect($this->api('GET', "stores/{$centerBooth->id}/inventory/batches", [], $centerManagerToken)['data'])->firstWhere('id', $bAyam['id']);
            $this->api('POST', "stores/{$centerBooth->id}/inventory/counts", [
                'operation_id' => (string) Str::uuid(), 'batch_id' => $bAyam['id'], 'expected_revision' => $bAyam['stock_revision'],
                'purpose' => 'stocktake', 'bucket' => 'opened', 'counted_pieces' => 7, 'reason' => 'Cek opname siang (menunggu tinjauan)',
            ], $centerManagerToken, 201);
        }
        if ($bUdang && ($bUdang['ready_pieces'] ?? 0) === 0) {
            $this->api('POST', "stores/{$centerBooth->id}/inventory/processes", [
                'operation_id' => (string) Str::uuid(), 'batch_id' => $bUdang['id'], 'expected_revision' => $bUdang['stock_revision'],
                'kind' => 'open', 'quantity_packs' => 2, 'reason' => 'Buka 2 kemasan Dimsum Udang',
            ], $centerManagerToken, 201);
            $bUdang = collect($this->api('GET', "stores/{$centerBooth->id}/inventory/batches", [], $centerManagerToken)['data'])->firstWhere('id', $bUdang['id']);
            $this->api('POST', "stores/{$centerBooth->id}/inventory/processes", [
                'operation_id' => (string) Str::uuid(), 'batch_id' => $bUdang['id'], 'expected_revision' => $bUdang['stock_revision'],
                'kind' => 'cook', 'input_pieces' => 14, 'output_pieces' => 14, 'reason' => 'Kukus Dimsum Udang siap jual',
            ], $centerManagerToken, 201);
        }
        // NOTE: KEJU-10 in centerBooth is intentionally left as Utuh (0 opened, 0 ready) so the POS prep helper banner shows!

        // Also open & cook at partner booth
        $pbBatches = $this->api('GET', "stores/{$partnerBooth->id}/inventory/batches", [], $partnerManagerToken)['data'];
        $pbAyam = collect($pbBatches)->firstWhere('product_id', $partnerAyam['id']);
        if ($pbAyam && ($pbAyam['ready_pieces'] ?? 0) === 0) {
            $this->api('POST', "stores/{$partnerBooth->id}/inventory/processes", [
                'operation_id' => (string) Str::uuid(), 'batch_id' => $pbAyam['id'], 'expected_revision' => $pbAyam['stock_revision'],
                'kind' => 'open', 'quantity_packs' => 2, 'reason' => 'Buka 2 kemasan booth mitra',
            ], $partnerManagerToken, 201);
            $pbAyam = collect($this->api('GET', "stores/{$partnerBooth->id}/inventory/batches", [], $partnerManagerToken)['data'])->firstWhere('id', $pbAyam['id']);
            $this->api('POST', "stores/{$partnerBooth->id}/inventory/processes", [
                'operation_id' => (string) Str::uuid(), 'batch_id' => $pbAyam['id'], 'expected_revision' => $pbAyam['stock_revision'],
                'kind' => 'cook', 'input_pieces' => 15, 'output_pieces' => 15, 'reason' => 'Kukus siap jual booth mitra',
            ], $partnerManagerToken, 201);
        }

        // Stock minimums (set KEJU high enough to trigger a real low-stock warning!)
        if (! DB::table('inventory_minimums')->where('store_id', $centerBooth->id)->exists()) {
            $this->api('POST', "stores/{$centerBooth->id}/inventory/minimums/{$centerAyam['id']}", [
                'operation_id' => (string) Str::uuid(), 'version' => 0, 'minimum_pieces' => 40, 'reason' => 'Batas aman harian Ayam',
            ], $centerManagerToken, 200);
            $this->api('POST', "stores/{$centerBooth->id}/inventory/minimums/{$centerKeju['id']}", [
                'operation_id' => (string) Str::uuid(), 'version' => 0, 'minimum_pieces' => 80, 'reason' => 'Target stok akhir pekan Keju (memicu peringatan stok rendah)',
            ], $centerManagerToken, 200);
        }

        $this->clearRateLimits();

        // 8. Vouchers + POS Shifts + Cash/QRIS/Bundle Sales + Manager Refund + Cash Movement + Blind Close + Active Shift
        if (! DB::table('vouchers')->where('organization_id', $center->id)->exists()) {
            $this->api('POST', "organizations/{$center->id}/vouchers", [
                'operation_id' => (string) Str::uuid(), 'code' => 'HEMAT5000',
                'funding_organization_id' => $center->id, 'kind' => 'fixed', 'value' => 5000,
                'maximum_discount' => 5000, 'minimum_subtotal' => 15000, 'usage_limit' => 50,
                'starts_on' => $today, 'ends_on' => $expirySoon, 'store_ids' => [$centerBooth->id],
                'product_ids' => [], 'restore_policy' => 'on_full_refund',
                'terms' => 'Promo potongan Rp 5.000 minimal belanja Rp 15.000',
            ], $ownerToken, 201);
            $this->api('POST', "organizations/{$center->id}/vouchers", [
                'operation_id' => (string) Str::uuid(), 'code' => 'DISKON10',
                'funding_organization_id' => $center->id, 'kind' => 'percent', 'value' => 1000,
                'maximum_discount' => 15000, 'minimum_subtotal' => 0, 'usage_limit' => 100,
                'starts_on' => $today, 'ends_on' => $expirySoon, 'store_ids' => [$centerBooth->id],
                'product_ids' => [], 'restore_policy' => 'never',
                'terms' => 'Diskon 10% semua produk dimsum maks Rp 15.000',
            ], $ownerToken, 201);
        }
        if (! DB::table('vouchers')->where('organization_id', $partner->id)->exists()) {
            $this->api('POST', "organizations/{$partner->id}/vouchers", [
                'operation_id' => (string) Str::uuid(), 'code' => 'MITRA10',
                'funding_organization_id' => $partner->id, 'kind' => 'percent', 'value' => 1000,
                'maximum_discount' => 10000, 'minimum_subtotal' => 0, 'usage_limit' => 50,
                'starts_on' => $today, 'ends_on' => $expirySoon, 'store_ids' => [$partnerBooth->id],
                'product_ids' => [], 'restore_policy' => 'on_full_refund',
                'terms' => 'Promo 10% khusus Booth Pantai Teleng',
            ], $partnerLeadToken, 201);
        }

        if (! DB::table('sales')->where('store_id', $centerBooth->id)->exists()) {
            $boothBatches = $this->api('GET', "stores/{$centerBooth->id}/inventory/batches", [], $centerCashierToken)['data'];
            $bAyam = collect($boothBatches)->firstWhere('product_id', $centerAyam['id']);
            $bUdang = collect($boothBatches)->firstWhere('product_id', $centerUdang['id']);

            // Shift 1 (Closed with Cash, QRIS + Voucher, Bundle, Cash Movement Out, Manager Refund, Retained/Deposit Handover)
            $shift1 = $this->api('POST', "stores/{$centerBooth->id}/shifts", [
                'operation_id' => (string) Str::uuid(), 'device_name' => 'Kasir-Pagi-01', 'opening_cash' => 200000,
            ], $centerCashierToken, 201)['data'];

            // Sale 1: Cash (dine_in)
            $i1 = $this->api('POST', "stores/{$centerBooth->id}/sales/intents", [
                'operation_id' => (string) Str::uuid(), 'shift_id' => $shift1['id'], 'service_type' => 'dine_in',
                'lines' => [
                    ['product_id' => $centerAyam['id'], 'unit' => 'portion', 'quantity' => 2, 'allocations' => [['batch_id' => $bAyam['id'], 'bucket' => 'ready', 'quantity' => 2]]],
                ],
            ], $centerCashierToken, 201)['data'];
            $s1 = $this->api('POST', "sales/intents/{$i1['id']}/pay", [
                'operation_id' => (string) Str::uuid(), 'payment_method' => 'cash', 'cash_received' => 50000,
            ], $centerCashierToken, 200)['data'];

            // Sale 2: QRIS Manual + Voucher HEMAT5000 (takeaway)
            $i2 = $this->api('POST', "stores/{$centerBooth->id}/sales/intents", [
                'operation_id' => (string) Str::uuid(), 'shift_id' => $shift1['id'], 'service_type' => 'takeaway',
                'voucher_code' => 'HEMAT5000',
                'lines' => [
                    ['product_id' => $centerUdang['id'], 'unit' => 'portion', 'quantity' => 1, 'allocations' => [['batch_id' => $bUdang['id'], 'bucket' => 'ready', 'quantity' => 1]]],
                    ['product_id' => $centerAyam['id'], 'unit' => 'piece', 'quantity' => 2, 'allocations' => [['batch_id' => $bAyam['id'], 'bucket' => 'ready', 'quantity' => 2]]],
                ],
            ], $centerCashierToken, 201)['data'];
            $this->api('POST', "sales/intents/{$i2['id']}/pay", [
                'operation_id' => (string) Str::uuid(), 'payment_method' => 'qris_manual',
                'payment_reference' => 'QRIS-DEMO-001', 'verified' => true, 'verified_amount' => $i2['total_amount'],
            ], $centerCashierToken, 200);

            // Sale 3: Bundle Paket Mix (Cash, takeaway)
            $i3 = $this->api('POST', "stores/{$centerBooth->id}/sales/intents", [
                'operation_id' => (string) Str::uuid(), 'shift_id' => $shift1['id'], 'service_type' => 'takeaway',
                'lines' => [[
                    'product_id' => $centerBundle['id'], 'unit' => 'piece', 'quantity' => 1,
                    'allocations' => [
                        ['component_product_id' => $centerAyam['id'], 'batch_id' => $bAyam['id'], 'bucket' => 'ready', 'quantity' => 4],
                        ['component_product_id' => $centerUdang['id'], 'batch_id' => $bUdang['id'], 'bucket' => 'ready', 'quantity' => 2],
                    ],
                ]],
            ], $centerCashierToken, 201)['data'];
            $this->api('POST', "sales/intents/{$i3['id']}/pay", [
                'operation_id' => (string) Str::uuid(), 'payment_method' => 'cash', 'cash_received' => 20000,
            ], $centerCashierToken, 200);

            // Cash movement out by manager (Rp 15.000 for ice)
            $shDetail = $this->api('GET', "shifts/{$shift1['id']}", [], $centerManagerToken)['data'];
            $this->api('POST', "shifts/{$shift1['id']}/cash-movements", [
                'operation_id' => (string) Str::uuid(), 'version' => $shDetail['version'], 'kind' => 'out',
                'amount' => 15000, 'category' => 'Operasional', 'reason' => 'Beli es batu & tisu booth',
            ], $centerManagerToken, 201);

            // Partial manager refund on Sale 1 (1 portion returned to quarantine)
            $shDetail = $this->api('GET', "shifts/{$shift1['id']}", [], $centerManagerToken)['data'];
            $refBody = [
                'version' => $s1['version'],
                'shift_id' => $shift1['id'], 'shift_version' => $shDetail['version'],
                'stock_disposition' => 'quarantine', 'reference' => 'REF-DEMO-01',
                'reason' => '1 porsi dikembalikan pelanggan',
                'lines' => [['sale_line_id' => $s1['lines'][0]['id'], 'quantity' => 1]],
            ];
            $refPrev = $this->api('POST', "sales/{$s1['id']}/refunds/preview", $refBody, $centerManagerToken, 200)['data'];
            $this->api('POST', "sales/{$s1['id']}/refunds", [
                'operation_id' => (string) Str::uuid(), 'review_hash' => $refPrev['review_hash'],
                'verified' => true, ...$refBody,
            ], $centerManagerToken, 201);

            // Close Shift 1 (Blind Close with handover retained_cash = 150000)
            $shDetail = $this->api('GET', "shifts/{$shift1['id']}", [], $centerManagerToken)['data'];
            $expected = (int) $shDetail['expected_cash'];
            $this->api('POST', "shifts/{$shift1['id']}/close", [
                'operation_id' => (string) Str::uuid(), 'version' => $shDetail['version'],
                'counted_cash' => $expected, 'retained_cash' => 150000,
                'closing_note' => 'Tutup shift pagi pas, modal Rp 150.000 ditinggal untuk shift siang',
            ], $centerCashierToken, 200);

            // Open Shift 2 under Owner so logged-in test@gmail.com lands directly on active POS!
            $this->api('POST', "stores/{$centerBooth->id}/shifts", [
                'operation_id' => (string) Str::uuid(), 'device_name' => 'Kasir-Siang-Owner',
                'opening_cash' => 150000, 'opening_note' => 'Serah terima modal shift pagi Rp 150.000',
            ], $ownerToken, 201);
        }

        // Offline Cash Permit + Sync on Partner Booth
        if (! DB::table('offline_permits')->where('store_id', $partnerBooth->id)->exists()) {
            $pShift = $this->api('POST', "stores/{$partnerBooth->id}/shifts", [
                'operation_id' => (string) Str::uuid(), 'device_name' => 'Booth-Mitra-01', 'opening_cash' => 100000,
            ], $partnerCashierToken, 201)['data'];
            $permit = $this->api('POST', "stores/{$partnerBooth->id}/sales/offline/permits", [
                'operation_id' => (string) Str::uuid(), 'shift_id' => $pShift['id'], 'duration_minutes' => 30,
            ], $partnerCashierToken, 201)['data'];
            $pBatch = collect($permit['snapshot']['batches'])->firstWhere('product_id', $partnerAyam['id']);
            if ($pBatch && ($pBatch['ready_pieces'] ?? 0) >= 2) {
                $this->api('POST', "stores/{$partnerBooth->id}/sales/offline", [
                    'operation_id' => (string) Str::uuid(), 'permit_id' => $permit['id'],
                    'captured_at' => now()->toIso8601String(), 'client_total' => 7000, 'cash_received' => 10000,
                    'lines' => [['product_id' => $partnerAyam['id'], 'unit' => 'piece', 'quantity' => 2, 'allocations' => [['batch_id' => $pBatch['id'], 'bucket' => 'ready', 'quantity' => 2]]]],
                ], $partnerCashierToken, 201);
            }
            $this->api('POST', "sales/offline/permits/{$permit['id']}/end", [
                'operation_id' => (string) Str::uuid(), 'queue_empty' => true,
            ], $partnerCashierToken, 200);
            $pShiftDetail = $this->api('GET', "shifts/{$pShift['id']}", [], $partnerManagerToken)['data'];
            $this->api('POST', "shifts/{$pShift['id']}/close", [
                'operation_id' => (string) Str::uuid(), 'version' => $pShiftDetail['version'],
                'counted_cash' => (int) $pShiftDetail['expected_cash'], 'retained_cash' => 100000,
                'closing_note' => 'Shift mitra ditutup setelah sinkronisasi offline',
            ], $partnerCashierToken, 200);
        }

        $this->clearRateLimits();

        // 9. Partnership Contracts, Business Assets (Freezer), Food Safety SOP & Recall, Commercial Cost Evidence
        $buyoutContractRow = DB::table('partnership_contracts')->where('partner_id', $partner->id)->first();
        if (! $buyoutContractRow) {
            $buyoutContract = $this->api('POST', "organizations/{$center->id}/contracts", [
                'operation_id' => (string) Str::uuid(), 'partner_id' => $partner->id,
                'title' => 'Perjanjian Kemitraan Putus (Buyout) 2026', 'mode' => 'buyout',
                'starts_on' => $today, 'ends_on' => $nextYear,
                'terms' => 'Pembelian putus grosir dengan pembayaran maksimal 14 hari.',
                'brand_terms' => 'Wajib menggunakan logo dan standar penyajian Testyco Pacitan.',
                'data_scope' => 'Data onboarding dan pemesanan stok.',
                'facilities' => 'Peminjaman 1 unit chest freezer sesuai berita acara aset.',
            ], $ownerToken, 201)['data'];
            $this->api('POST', "organizations/{$center->id}/contracts/{$buyoutContract['id']}/publish", [
                'operation_id' => (string) Str::uuid(), 'version' => 1,
            ], $ownerToken, 200);
            $this->api('POST', "organizations/{$partner->id}/contracts/{$buyoutContract['id']}/accept", [
                'operation_id' => (string) Str::uuid(), 'version' => 2, 'consent' => true, 'consent_name' => 'Hendra Pimpinan Mitra',
            ], $partnerLeadToken, 200);
            $buyoutContractId = $buyoutContract['id'];
        } else {
            $buyoutContractId = $buyoutContractRow->id;
        }

        // Business Asset (Freezer) placed at Partner Booth + Incident resolved
        if (! DB::table('asset_placements')->exists()) {
            $assetRow = DB::table('business_assets')->where('organization_id', $center->id)->where('number', 'FREEZER-001')->first();
            $assetId = $assetRow ? $assetRow->id : $this->api('POST', "organizations/{$center->id}/assets", [
                'operation_id' => (string) Str::uuid(), 'number' => 'FREEZER-001', 'kind' => 'freezer',
                'brand' => 'GEA 300L', 'serial_number' => 'GEA-PCT-2026-01',
                'condition_note' => 'Baru, suhu stabil -20C', 'ownership_reference' => 'FAKTUR-ASET-001',
            ], $ownerToken, 201)['data']['id'];
            $place = $this->api('POST', "assets/{$assetId}/placements", [
                'operation_id' => (string) Str::uuid(), 'version' => 1, 'store_id' => $partnerBooth->id,
                'contract_id' => $buyoutContractId, 'responsible_name' => 'Hendra Pimpinan Mitra',
                'handed_over_on' => $today, 'condition_note' => 'Berfungsi normal saat serah terima',
                'agreement_reference' => 'Kontrak Buyout 2026', 'evidence_reference' => 'BAST-FREEZER-001',
            ], $ownerToken, 201)['data'];
            $this->api('POST', "assets/{$assetId}/placements/{$place['placement']['id']}/accept", [
                'operation_id' => (string) Str::uuid(), 'version' => 2, 'consent' => true, 'reason' => 'Freezer diterima fisik di booth',
            ], $partnerLeadToken, 200);
            $inc = $this->api('POST', "assets/{$assetId}/incidents", [
                'operation_id' => (string) Str::uuid(), 'version' => 3, 'description' => 'Karet pintu freezer perlu dibersihkan/disetel',
                'evidence_reference' => 'LAP-SERVIS-01', 'reported_on' => $today,
            ], $partnerLeadToken, 201)['data'];
            $this->api('POST', "assets/{$assetId}/incidents/{$inc['incident']['id']}/resolve", [
                'operation_id' => (string) Str::uuid(), 'version' => 4, 'resolution' => 'Teknisi mengganti karet seal pintu',
                'cost_basis_reference' => 'NOTA-SERVIS-01', 'owner_cost' => 75000, 'recipient_cost' => 0, 'completed_on' => $today,
            ], $ownerToken, 200);
        }

        // Food Safety SOP + Example Recall History (withdrawn so sales aren't blocked)
        if (! DB::table('food_sops')->where('organization_id', $center->id)->exists()) {
            $this->api('POST', "organizations/{$center->id}/food-safety", [
                'operation_id' => (string) Str::uuid(), 'version' => 0, 'enabled' => true,
                'block_expired' => true, 'fefo' => 'suggest', 'ready_life_minutes' => 240,
                'reference' => 'SOP-PANGAN-TESTYCO-2026',
            ], $ownerToken, 200);
            $this->api('POST', "organizations/{$partner->id}/food-safety", [
                'operation_id' => (string) Str::uuid(), 'version' => 0, 'enabled' => true,
                'block_expired' => true, 'fefo' => 'suggest', 'ready_life_minutes' => 240,
                'reference' => 'SOP-PANGAN-MITRA-2026',
            ], $partnerLeadToken, 200);
        }
        if (! DB::table('batch_recalls')->where('organization_id', $center->id)->exists()) {
            $rec = $this->api('POST', "organizations/{$center->id}/food-safety/recalls", [
                'operation_id' => (string) Str::uuid(), 'product_id' => $centerKeju['id'],
                'batch_code' => 'WH-KEJU-01', 'reason' => 'Contoh simulasi penarikan batch uji mutu',
                'reference' => 'RECALL-DEMO-01',
            ], $ownerToken, 201)['data'];
            $this->api('POST', "organizations/{$center->id}/recalls", [
                'operation_id' => (string) Str::uuid(), 'recall_id' => $rec['id'],
                'instructions' => 'Periksa suhu dan kemasan batch WH-KEJU-01 (simulasi selesai)',
            ], $ownerToken, 201);
            $this->api('POST', "organizations/{$center->id}/food-safety/recalls/{$rec['id']}/withdraw", [
                'operation_id' => (string) Str::uuid(), 'version' => 1, 'reason' => 'Simulasi selesai diperiksa dan ditutup',
            ], $ownerToken, 200);
        }

        // 10. Manual Accounting (COA, Period, Balanced Journal Posted by Independent Admin -> Trial Balance populated!)
        if (! DB::table('accounting_accounts')->where('organization_id', $center->id)->exists()) {
            $accKas = $this->erpPost($erp, 'account', ['code' => '1101', 'name' => 'Kas Operasional Pusat', 'kind' => 'asset', 'normal_balance' => 'debit'], $ownerToken);
            $accPersediaan = $this->erpPost($erp, 'account', ['code' => '1201', 'name' => 'Persediaan Bahan & Produk', 'kind' => 'asset', 'normal_balance' => 'debit'], $ownerToken);
            $accModal = $this->erpPost($erp, 'account', ['code' => '3101', 'name' => 'Modal Disetor Pemilik', 'kind' => 'equity', 'normal_balance' => 'credit'], $ownerToken);
            $accPenjualan = $this->erpPost($erp, 'account', ['code' => '4101', 'name' => 'Pendapatan Penjualan', 'kind' => 'revenue', 'normal_balance' => 'credit'], $ownerToken);
            $accHpp = $this->erpPost($erp, 'account', ['code' => '5101', 'name' => 'Beban Pokok Penjualan', 'kind' => 'expense', 'normal_balance' => 'debit'], $ownerToken);

            $monthStart = now('Asia/Jakarta')->startOfMonth()->toDateString();
            $monthEnd = now('Asia/Jakarta')->endOfMonth()->toDateString();
            $period = $this->erpPost($erp, 'accounting_period', [
                'name' => 'Periode '.now('Asia/Jakarta')->format('F Y'),
                'starts_on' => $monthStart, 'ends_on' => $monthEnd,
                'note' => 'Periode akuntansi bulanan aktif',
            ], $ownerToken);

            $j1 = $this->erpPost($erp, 'journal', [
                'period_id' => $period['id'], 'number' => 'JU-DEMO-001', 'posted_on' => $today,
                'debits' => [$accKas['id'] => 10000000, $accPersediaan['id'] => 5000000],
                'credits' => [$accModal['id'] => 15000000],
                'evidence' => 'Setoran modal awal & persediaan awal usaha', 'note' => 'Jurnal pembuka demo',
            ], $ownerToken);
            $this->erpPost($erp, 'journal_decide', [
                'id' => $j1['id'], 'version' => 1, 'decision' => 'post', 'note' => 'Disetujui dan diposting admin pusat',
            ], $centerAdminToken);

            $j2 = $this->erpPost($erp, 'journal', [
                'period_id' => $period['id'], 'number' => 'JU-DEMO-002', 'posted_on' => $today,
                'debits' => [$accKas['id'] => 250000, $accHpp['id'] => 150000],
                'credits' => [$accPenjualan['id'] => 250000, $accPersediaan['id'] => 150000],
                'evidence' => 'Rekap penjualan harian demo', 'note' => 'Contoh jurnal penjualan & HPP',
            ], $ownerToken);
            $this->erpPost($erp, 'journal_decide', [
                'id' => $j2['id'], 'version' => 1, 'decision' => 'post', 'note' => 'Diverifikasi admin pusat',
            ], $centerAdminToken);
        }

        // Commercial cost evidence on first sale so commercial report shows margin too
        $firstSale = DB::table('sales')->where('store_id', $centerBooth->id)->first();
        if ($firstSale && ! DB::table('cost_declarations')->where('source_id', $firstSale->id)->exists()) {
            $this->api('POST', "organizations/{$center->id}/reports/commercial/costs", [
                'operation_id' => (string) Str::uuid(), 'source_type' => 'pos_sale', 'source_id' => $firstSale->id,
                'version' => 0, 'goods_cost' => 12000, 'operating_cost' => 2000,
                'evidence_reference' => 'HPP-DEMO-01', 'reason' => 'Estimasi HPP bahan & kemasan transaksi demo',
            ], $ownerToken, 201);
        }

        // Run commercial accrual command cleanly
        Artisan::call('commercial:accrue', ['--limit' => 50]);

        $this->command?->info('DemoFlowSeeder selesai: seluruh alur (ERP, Kemasan, Supply, Selisih/Penggantian/Retur, Invoice/Kredit, Stok/Opname, POS/Voucher/Bundle/Refund/Offline, Kontrak, Aset, SOP/Recall, Pembukuan) telah terisi.');
    }

    private function tokenFor(User $user): string
    {
        return $user->createToken('demo-seed')->plainTextToken;
    }

    private function clearRateLimits(): void
    {
        Cache::flush();
    }

    private function ensureUser(string $orgId, string $email, string $name, string $role, array $storeIds, string $actorToken): User
    {
        $existing = User::where('email', $email)->first();
        if ($existing) {
            return $existing;
        }
        $created = $this->api('POST', "organizations/{$orgId}/users", [
            'name' => $name,
            'email' => $email,
            'password' => $this->password,
            'role' => $role,
            'store_ids' => $storeIds,
        ], $actorToken, 201)['data'];

        return User::findOrFail($created['id']);
    }

    private function ensureProduct(string $orgId, string $token, array $payload): array
    {
        $existing = DB::table('products')->where('organization_id', $orgId)->where('sku', $payload['sku'])->first();
        if ($existing) {
            return (array) $existing;
        }

        return $this->api('POST', "organizations/{$orgId}/products", $payload, $token, 201)['data'];
    }

    private function ensureConsumableItem(string $orgId, string $token, string $name, string $unit): array
    {
        $existing = DB::table('consumable_items')->where('organization_id', $orgId)->where('name', $name)->first();
        if ($existing) {
            return (array) $existing;
        }

        return $this->api('POST', "organizations/{$orgId}/consumables/items", [
            'operation_id' => (string) Str::uuid(), 'name' => $name, 'unit' => $unit,
        ], $token, 201)['data'];
    }

    private function ensureMaterial(string $orgId, string $erpBase, string $token, array $payload): array
    {
        $existing = DB::table('erp_materials')->where('organization_id', $orgId)->where('code', $payload['code'])->first();
        if ($existing) {
            return (array) $existing;
        }

        return $this->erpPost($erpBase, 'material', $payload, $token);
    }

    private function erpPost(string $erpBase, string $action, array $body, string $token): array
    {
        return $this->api('POST', "{$erpBase}/{$action}", [
            'operation_id' => (string) Str::uuid(),
            ...$body,
        ], $token, 201)['data'];
    }

    private function api(string $method, string $path, array $body, string $token, int $expected = 200): array
    {
        app('auth')->forgetGuards();
        $uri = '/api/v1/'.ltrim($path, '/');
        $content = in_array($method, ['GET', 'DELETE'], true) ? null : json_encode($body, JSON_THROW_ON_ERROR);
        $request = Request::create(
            $uri,
            $method,
            in_array($method, ['GET', 'DELETE'], true) ? $body : [],
            [],
            [],
            [
                'HTTP_ACCEPT' => 'application/json',
                'CONTENT_TYPE' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            ],
            $content
        );
        $response = $this->kernel->handle($request);
        $status = $response->getStatusCode();
        $raw = (string) $response->getContent();
        $this->kernel->terminate($request, $response);

        if ($status !== $expected) {
            throw new RuntimeException("{$method} {$uri} expected {$expected}, got {$status}: {$raw}");
        }

        return $raw !== '' ? (json_decode($raw, true, 512, JSON_THROW_ON_ERROR) ?? []) : [];
    }

    private function samplePngBase64(): string
    {
        // Minimal valid 1x1 crimson PNG for demo product thumbnails
        return 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
    }
}
