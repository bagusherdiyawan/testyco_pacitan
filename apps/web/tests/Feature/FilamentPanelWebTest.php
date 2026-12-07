<?php

namespace Tests\Feature;

use App\Filament\Pages\AccountingBooksPage;
use App\Filament\Pages\AuditTrailPage;
use App\Filament\Pages\GovernanceHubPage;
use App\Filament\Pages\OperatingExpensesPage;
use App\Filament\Pages\OrganizationsDirectory;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FilamentPanelWebTest extends TestCase
{
    private function auth(): array
    {
        return ['api_token' => 'filament-secret-token', 'api_user' => ['id' => 1, 'name' => 'Owner Pusat'], 'api_expires_at' => time() + 1000];
    }

    private function fake(mixed $responses): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake($responses);
    }

    private function comprehensiveApiMock(): \Closure
    {
        return function ($r) {
            $path = parse_url($r->url(), PHP_URL_PATH);

            if (str_ends_with($path, '/organizations')) {
                return Http::response([
                    'data' => [['id' => 'ORG1', 'name' => 'Pusat Pacitan', 'type' => 'center', 'role' => 'owner', 'active' => true]],
                    'current_page' => 1,
                    'next_page_url' => null,
                ]);
            }
            if (str_ends_with($path, '/organizations/ORG1')) {
                return Http::response(['data' => ['id' => 'ORG1', 'name' => 'Pusat Pacitan', 'type' => 'center', 'contact' => '081234', 'address' => 'Pacitan', 'active' => true]]);
            }
            if (str_ends_with($path, '/stores') || str_ends_with($path, '/organizations/ORG1/stores')) {
                return Http::response([
                    'data' => [['id' => 'ST1', 'organization_id' => 'ORG1', 'name' => 'Booth Alun-Alun', 'region' => 'Pacitan', 'address' => 'Jl. Sudirman', 'role' => 'owner', 'active' => true]],
                    'current_page' => 1,
                    'next_page_url' => null,
                ]);
            }
            if (str_ends_with($path, '/organizations/ORG1/users')) {
                return Http::response([
                    'data' => [['id' => 2, 'name' => 'Kasir Satu', 'email' => 'kasir@testyco.local', 'role' => 'cashier', 'active' => true, 'store_ids' => ['ST1']]],
                    'current_page' => 1,
                    'next_page_url' => null,
                ]);
            }
            if (str_contains($path, '/reports/sales-trend')) {
                return Http::response(['data' => [
                    'organization' => ['id' => 'ORG1', 'name' => 'Pusat Pacitan'],
                    'days' => [['date' => now('Asia/Jakarta')->format('Y-m-d'), 'cash' => 125000, 'noncash' => 25000, 'transactions' => 4]],
                    'totals' => ['cash' => 125000, 'noncash' => 25000, 'transactions' => 4],
                    'top_products' => [],
                ]]);
            }
            if (str_contains($path, '/erp/context')) {
                return Http::response([
                    'organization_id' => 'ORG1',
                    'section' => $r['section'] ?? 'materials',
                    'can_manage' => true,
                    'allowed_sections' => ['materials', 'suppliers', 'purchases', 'lots', 'recipes', 'productions', 'accounts', 'periods', 'journals', 'trial_balance'],
                    'current_page' => 1,
                    'next_page_url' => null,
                    'forms' => [],
                    'filter_stores' => ['ST1' => 'Gudang Pusat'],
                    'filter_materials' => [],
                    'data' => [[
                        'id' => 'MAT1',
                        'organization_id' => 'ORG1',
                        'name' => 'Tepung Tapioka <script>xss()</script>',
                        'code' => 'BHN-01',
                        'unit' => 'kg',
                        'summary' => "Kode: BHN-01\nNama: Tepung Tapioka <script>xss()</script>\nBatas minimum: 5 kg; wajib kedaluwarsa: ya",
                        'forms' => [['key' => 'mat-1', 'operation' => 'material_configure', 'label' => 'Ubah', 'fields' => [], 'fixed' => []]],
                    ]],
                ]);
            }
            if (str_ends_with($path, '/supply/orders')) {
                return Http::response([
                    'data' => [['id' => 'ORD1', 'destination_name' => 'Booth Pacitan Kota', 'kind' => 'purchase', 'total_amount' => 450000, 'status' => 'approved']],
                    'current_page' => 1,
                    'next_page_url' => null,
                ]);
            }
            if (str_ends_with($path, '/orders/ORD1')) {
                return Http::response(['data' => ['id' => 'ORD1', 'destination_name' => 'Booth Pacitan Kota', 'kind' => 'purchase', 'status' => 'approved', 'version' => 1, 'total_amount' => 450000, 'lines' => [], 'can_process' => false, 'recipient_actions' => []]]);
            }
            if (str_contains($path, '/operations-context')) {
                return Http::response(['data' => ['id' => 'ST1', 'name' => 'Booth Alun-Alun', 'region' => 'Pacitan', 'role' => 'owner', 'active' => true, 'can_pos' => true, 'can_order' => true, 'can_intake' => true, 'can_manage_stock' => true, 'can_process_stock' => true]]);
            }
            if (str_contains($path, '/pos/context')) {
                return Http::response(['data' => ['store' => ['id' => 'ST1', 'name' => 'Booth Alun-Alun'], 'shift' => null]]);
            }
            if (str_contains($path, '/inventory/ledger')) {
                return Http::response([
                    'store' => ['id' => 'ST1', 'name' => 'Booth Alun-Alun'],
                    'observed_at' => '2026-11-28T03:00:00Z',
                    'data' => [[
                        'id' => 'LED1',
                        'occurred_at' => '2026-11-28T02:00:00Z',
                        'name' => 'Dimsum Ayam',
                        'sku' => 'DMS-8',
                        'batch_code' => 'B-01',
                        'pack_size' => 8,
                        'bucket' => 'ready',
                        'quantity_pieces' => 16,
                        'source_type' => 'stock_cook',
                        'note' => 'Kukus pagi',
                    ]],
                ]);
            }
            if (str_contains($path, '/inventory/expiring-soon')) {
                return Http::response([
                    'data' => [[
                        'id' => 'BAT1',
                        'store_name' => 'Booth Alun-Alun',
                        'product_name' => 'Dimsum Ayam',
                        'sku' => 'DMS-8',
                        'batch_code' => 'B-01',
                        'expires_on' => '2026-12-07',
                        'days_left' => 3,
                        'usable_pieces' => 32,
                        'opened_pieces' => 4,
                        'ready_pieces' => 8,
                        'total_pieces' => 44,
                    ]],
                ]);
            }
            if (str_ends_with($path, '/organizations/ORG1/preorders')) {
                return Http::response([
                    'data' => [[
                        'id' => 'PO1',
                        'number' => 'PO-2026-0001',
                        'customer_name' => 'Ibu Rina (Ultah)',
                        'customer_phone' => '0812999888',
                        'pickup_at' => '2026-12-08 10:00',
                        'total_amount' => 320000,
                        'dp_amount' => 150000,
                        'paid_amount' => 150000,
                        'remaining_amount' => 170000,
                        'status' => 'confirmed',
                        'version' => 1,
                        'items' => [['name' => 'Dimsum Box Ultah 16', 'qty' => 4, 'unit_price' => 80000]],
                    ]],
                ]);
            }
            if (str_contains($path, '/inventory/batches')) {
                return Http::response([
                    'store' => ['id' => 'ST1', 'name' => 'Booth Alun-Alun'],
                    'data' => [[
                        'id' => 'BAT1',
                        'sku' => 'DMS-8',
                        'name' => 'Dimsum Ayam',
                        'batch_code' => 'B-01',
                        'pack_size' => 8,
                        'usable_pieces' => 32,
                        'opened_pieces' => 4,
                        'ready_pieces' => 8,
                        'quarantined_pieces' => 0,
                        'expires_on' => '2026-12-20',
                        'packaged_on' => '2026-11-25',
                    ]],
                ]);
            }
            if (str_contains($path, '/inventory/minimums')) {
                return Http::response([
                    'store' => ['id' => 'ST1', 'name' => 'Booth Alun-Alun'],
                    'can_manage' => true,
                    'data' => [[
                        'product_id' => 'P1',
                        'sku' => 'DMS-8',
                        'name' => 'Dimsum Ayam',
                        'available_pieces' => 40,
                        'minimum_pieces' => 24,
                        'below_minimum' => false,
                        'version' => 1,
                    ]],
                ]);
            }
            if (str_contains($path, '/stores/ST1/consumables')) {
                return Http::response([
                    'data' => [
                        'store' => ['id' => 'ST1', 'name' => 'Booth Alun-Alun'],
                        'items' => [['id' => 'C1', 'name' => 'Mika Dimsum', 'unit' => 'pcs', 'balance' => 150, 'minimum_balance' => 50, 'short' => false]],
                        'recent' => [],
                    ],
                ]);
            }
            if (str_ends_with($path, '/stores/ST1/sales')) {
                return Http::response([
                    'store' => ['id' => 'ST1', 'name' => 'Booth Alun-Alun'],
                    'scope' => 'store',
                    'total' => 1,
                    'per_page' => 50,
                    'current_page' => 1,
                    'data' => [[
                        'id' => 'SL1',
                        'store_id' => 'ST1',
                        'receipt_number' => 'POS-2026-0001',
                        'sold_at' => '2026-11-28T03:00:00Z',
                        'cashier_name' => 'Kasir Satu',
                        'payment_method' => 'cash',
                        'total' => 24000,
                        'discount_total' => 0,
                    ]],
                ]);
            }
            if (str_ends_with($path, '/organizations/ORG1/vouchers')) {
                return Http::response([
                    'organization_id' => 'ORG1',
                    'current_page' => 1,
                    'per_page' => 50,
                    'total' => 1,
                    'data' => [[
                        'id' => 'V1',
                        'organization_id' => 'ORG1',
                        'funding_organization_id' => 'ORG1',
                        'code' => 'HEMAT10',
                        'kind' => 'percent',
                        'value' => 10,
                        'maximum_discount' => 15000,
                        'minimum_subtotal' => 25000,
                        'usage_limit' => 50,
                        'used_count' => 3,
                        'starts_on' => '2026-11-01',
                        'ends_on' => '2026-12-31',
                        'active' => true,
                        'version' => 1,
                    ]],
                ]);
            }
            if (str_contains($path, '/organizations/ORG1/audit')) {
                return Http::response([
                    'organization' => ['id' => 'ORG1', 'name' => 'Pusat Pacitan'],
                    'visibility' => 'organization',
                    'total' => 1,
                    'per_page' => 50,
                    'current_page' => 1,
                    'data' => [[
                        'id' => 'AUD1',
                        'organization_id' => 'ORG1',
                        'created_at' => '2026-11-28T03:00:00Z',
                        'action' => 'user.created',
                        'actor_name' => 'Owner Pusat',
                        'subject_type' => 'user',
                        'subject_id' => '2',
                        'metadata' => ['role' => 'cashier'],
                    ]],
                ]);
            }
            if (str_ends_with($path, '/auth/security')) {
                return Http::response(['data' => ['mfa_enabled' => false, 'version' => 1]]);
            }
            if (str_ends_with($path, '/auth/sessions')) {
                return Http::response(['data' => [['id' => '99', 'name' => 'web', 'current' => true, 'created_at' => '2026-11-28T01:00:00Z', 'last_used_at' => '2026-11-28T03:00:00Z']]]);
            }
            if (str_ends_with($path, '/inbox')) {
                return Http::response([
                    'user_id' => 1,
                    'current_page' => 1,
                    'per_page' => 50,
                    'total' => 1,
                    'preferences' => ['email_enabled' => false, 'version' => 1],
                    'data' => [[
                        'id' => 'INB1',
                        'title' => 'Stok Dimsum Menipis',
                        'body' => 'Booth Alun-Alun di bawah minimum.',
                        'local_path' => '/app/stores/ST1/operations',
                        'created_at' => '2026-11-28T03:00:00Z',
                        'read_at' => null,
                    ]],
                ]);
            }
            if (str_ends_with($path, '/organizations/ORG1/contracts')) {
                return Http::response([
                    'organization_id' => 'ORG1',
                    'can_create' => true,
                    'current_page' => 1,
                    'per_page' => 50,
                    'total' => 1,
                    'data' => [[
                        'id' => 'CTR1',
                        'organization_id' => 'ORG1',
                        'partner_id' => 'ORG2',
                        'title' => 'Kontrak Mitra Pacitan 2026',
                        'mode' => 'buyout',
                        'starts_on' => '2026-01-01',
                        'ends_on' => '2026-12-31',
                        'status' => 'accepted',
                        'version' => 2,
                    ]],
                ]);
            }
            if (str_ends_with($path, '/organizations/ORG1/commercial-agreements')) {
                return Http::response(['organization_id' => 'ORG1', 'current_page' => 1, 'per_page' => 50, 'total' => 0, 'data' => []]);
            }
            if (str_ends_with($path, '/organizations/ORG1/assets')) {
                return Http::response([
                    'organization_id' => 'ORG1',
                    'current_page' => 1,
                    'per_page' => 50,
                    'total' => 1,
                    'data' => [['id' => 'AST1', 'number' => 'FRZ-01', 'kind' => 'freezer', 'brand' => 'RSA 200L', 'serial_number' => 'SN123', 'condition_note' => 'Baik', 'status' => 'available', 'version' => 1]],
                ]);
            }
            if (str_ends_with($path, '/organizations/ORG1/food-safety')) {
                return Http::response([
                    'organization_id' => 'ORG1',
                    'policy' => ['organization_id' => 'ORG1', 'version' => 1, 'enabled' => true, 'block_expired' => true, 'fefo' => 'suggest', 'ready_life_minutes' => 240],
                    'products' => [],
                    'recalls' => ['data' => [], 'total' => 0, 'per_page' => 50, 'current_page' => 1],
                    'ready_batches' => ['data' => [], 'total' => 0, 'per_page' => 50, 'current_page' => 1],
                ]);
            }
            if (str_ends_with($path, '/organizations/ORG1/recalls')) {
                return Http::response(['organization_id' => 'ORG1', 'current_page' => 1, 'per_page' => 50, 'total' => 0, 'data' => []]);
            }
            if (str_ends_with($path, '/organizations/ORG1/retail-frozen/context')) {
                return Http::response([
                    'organization_id' => 'ORG1',
                    'customers' => [['id' => 'CUST1', 'name' => 'Toko Frozen Bu Siti', 'phone' => '0812', 'address' => 'Pacitan', 'default_scheme' => 'consignment', 'credit_days' => 7, 'active' => true, 'version' => 1]],
                    'stores' => [['id' => 'ST1', 'name' => 'Gudang Pusat']],
                    'batches' => [],
                    'transactions' => [['id' => 'RF1', 'customer_id' => 'CUST1', 'customer_name' => 'Toko Frozen Bu Siti', 'number' => 'RF-001', 'scheme' => 'consignment', 'sent_on' => '2026-12-03', 'due_on' => '2026-12-10', 'total_sent_value' => 100000, 'total_sold_value' => 50000, 'total_paid_amount' => 50000, 'outstanding_amount' => 0, 'lines' => [['sent_packs' => 10, 'sold_packs' => 5, 'remaining_packs' => 5]], 'status' => 'reconciled', 'version' => 2]],
                    'summary' => ['customer_count' => 1, 'active_consignment_value' => 50000, 'total_outstanding' => 0, 'total_collected' => 50000],
                ]);
            }
            if (str_contains($path, '/products')) {
                return Http::response(['data' => [['id' => 'P1', 'organization_id' => 'ORG1', 'sku' => 'DMS-8', 'name' => 'Dimsum Ayam', 'condition' => 'frozen', 'pack_size' => 8, 'portion_size' => 4, 'wholesale_price' => 18000, 'retail_price' => 3000, 'active' => true]], 'current_page' => 1, 'next_page_url' => null]);
            }
            if (str_contains($path, '/reports/commercial')) {
                return Http::response([
                    'organization_id' => 'ORG1',
                    'side' => 'seller',
                    'currency' => 'IDR',
                    'basis' => 'document_cohort_current_adjustments',
                    'observed_at' => '2026-11-28T03:00:00Z',
                    'metrics' => ['net_goods_amount' => 300000, 'evidenced_goods_cost' => 180000, 'evidenced_operating_cost' => 20000, 'evidenced_profit_amount' => 100000],
                    'balances' => [],
                    'data' => [[
                        'id' => 'SL1',
                        'organization_id' => 'ORG1',
                        'source_type' => 'pos_sale',
                        'number' => 'POS-2026-0001',
                        'occurred_at' => '2026-11-28T03:00:00Z',
                        'method' => 'cash',
                        'gross_amount' => 300000,
                        'discount_amount' => 0,
                        'refund_credit_amount' => 0,
                        'net_goods_amount' => 300000,
                        'goods_cost' => 180000,
                        'operating_cost' => 20000,
                        'profit_amount' => 100000,
                        'cost_version' => 1,
                    ]],
                ]);
            }
            if (str_contains($path, '/reports/cash-sales/products')) {
                return Http::response(['data' => [['sku' => 'DMS-8', 'name' => 'Dimsum Ayam', 'sold_pieces' => 50, 'gross_sales' => 150000]]]);
            }
            if (str_contains($path, '/reports/cash-sales')) {
                return Http::response(['data' => ['transactions' => 5, 'total_sales' => 150000, 'sold_pieces' => 50]]);
            }

            return Http::response(['data' => [], 'current_page' => 1, 'next_page_url' => null]);
        };
    }

    public function test_unauthenticated_filament_requests_redirect_to_login(): void
    {
        foreach (['/dashboard', '/erp', '/stores', '/pos', '/receipts', '/accounting', '/governance', '/account'] as $url) {
            $this->get($url)->assertRedirect('/login');
        }
    }

    public function test_all_filament_pages_render_over_backend_http_in_light_theme_and_escape_xss(): void
    {
        $this->fake($this->comprehensiveApiMock());

        $this->withSession($this->auth())
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('Beranda Operasional TestyCo')
            ->assertSee('Alur Kerja Harian TestyCo')
            ->assertSee('Owner Pusat')
            ->assertSee('filament-elegant-light.css')
            ->assertDontSee('soft-ui')
            ->assertDontSee('filament-secret-token');

        $this->get('/erp')
            ->assertOk()
            ->assertSee('Mode Cepat Dapur Pusat')
            ->assertSee('Belanja Cepat (1 Klik)')
            ->assertSee('Masak Cepat (1 Klik)')
            ->assertSee('Bahan Baku')
            ->assertSee('QC Lot')
            ->assertSee('Tepung Tapioka')
            ->assertDontSee('<script>xss()</script>', false)
            ->assertDontSee('filament-secret-token');

        $this->get('/stores')->assertOk()->assertSee('Booth Alun-Alun');
        $this->get('/store-operations?store=ST1')->assertOk()->assertSee('Booth Alun-Alun');
        $this->get('/stock-control?store=ST1')->assertOk()->assertSee('Alur Cepat Stok Booth')->assertSee('Buka Kemasan');
        $this->get('/pos?store=ST1')->assertOk()->assertSee('Shift Kasir Belum Dibuka');
        $this->get('/stock-ledger?store=ST1')->assertOk()->assertSee('Kukus pagi');
        $this->get('/batch-expiry?store=ST1')->assertOk()->assertSee('B-01');
        $this->get('/stock-minimums?store=ST1')->assertOk()->assertSee('Dimsum Ayam');
        $this->get('/consumables?store=ST1')->assertOk()->assertSee('Mika Dimsum');
        $this->get('/receipts?store=ST1')->assertOk()->assertSee('POS-2026-0001');
        $this->get('/catalog?organization=ORG1')->assertOk()->assertSee('Dimsum Ayam');
        $this->get('/vouchers?organization=ORG1')->assertOk()->assertSee('HEMAT10');
        $this->get('/organizations')->assertOk()->assertSee('Pusat Pacitan');
        $this->get('/team?organization=ORG1')->assertOk()->assertSee('Kasir Satu');
        $this->get('/team?organization=ORG1&tab=stores')->assertOk()->assertSee('Booth Alun-Alun');
        $this->get('/inbox')->assertOk()->assertSee('Stok Dimsum Menipis');
        $this->get('/governance?organization=ORG1&tab=contracts')->assertOk()->assertSee('Kontrak Mitra Pacitan 2026');
        $this->get('/governance?organization=ORG1&tab=commercial')->assertOk()->assertSee('Konsinyasi &amp; Sponsor', false);
        $this->get('/governance?organization=ORG1&tab=assets')->assertOk()->assertSee('RSA 200L');
        $this->get('/governance?organization=ORG1&tab=food_safety')->assertOk()->assertSee('240 menit');
        $this->get('/governance?organization=ORG1&tab=recalls')->assertOk()->assertSee('Recall Terkoordinasi');
        $this->get('/audit?organization=ORG1')->assertOk()->assertSee('user.created');
        $this->get('/account')->assertOk()->assertSee('Ganti Kata Sandi')->assertSee('Autentikasi Dua Faktor');
        $this->get('/orders')->assertOk()->assertSee('Booth Pacitan Kota');
        $this->get('/order-detail?order=ORD1')->assertOk()->assertSee('Booth Pacitan Kota');
        $this->get('/expenses')->assertOk()->assertSee('Biaya Operasional');
        $this->get('/accounting?organization=ORG1&section=trial_balance')->assertOk()->assertSee('Neraca Saldo');
        $this->get('/accounting?organization=ORG1&section=cash_flow')->assertOk()->assertSee('Arus Kas');
        $this->get('/accounting?organization=ORG1&section=approval_policies')->assertOk()->assertSee('Batas Persetujuan');
        $this->get('/retail-frozen?organization=ORG1')->assertOk()->assertSee('Toko Frozen Bu Siti');
        $this->get('/retail-frozen?organization=ORG1&tab=customers')->assertOk()->assertSee('Toko Frozen Bu Siti');
        $this->get('/preorders?organization=ORG1')->assertOk()->assertSee('Ibu Rina (Ultah)');
        $this->get('/reports?organization=ORG1')->assertOk()->assertSee('Laporan Omzet');
        $this->get('/reports?organization=ORG1&tab=commercial')->assertOk()->assertSee('POS-2026-0001');
    }

    public function test_legacy_app_routes_redirect_cleanly_to_filament(): void
    {
        $this->withSession($this->auth())->get('/app')->assertRedirect('/dashboard');
        $this->get('/app/account')->assertRedirect('/account');
        $this->get('/app/inbox')->assertRedirect('/inbox');
        $this->get('/app/stores/ST1/pos')->assertRedirect('/pos?store=ST1');
        $this->get('/app/stores/ST1/stock-control')->assertRedirect('/stock-control?store=ST1');
        $this->get('/app/stores/ST1/inventory/ledger?batch_id=B1')->assertRedirect('/stock-ledger?store=ST1&batch_id=B1');
        $this->get('/app/stores/ST1/inventory/batch-expiry')->assertRedirect('/batch-expiry?store=ST1');
        $this->get('/app/stores/ST1/stock-minimums')->assertRedirect('/stock-minimums?store=ST1');
        $this->get('/app/stores/ST1/consumables')->assertRedirect('/consumables?store=ST1');
        $this->get('/app/organizations/ORG1/erp?section=materials')->assertRedirect('/erp?organization=ORG1&section=materials');
        $this->get('/app/organizations/ORG1/erp?section=trial_balance')->assertRedirect('/accounting?organization=ORG1&section=trial_balance');
        $this->get('/app/organizations/ORG1/contracts')->assertRedirect('/governance?organization=ORG1&tab=contracts');
    }

    public function test_preserved_thermal_receipt_print_and_private_pdf_and_image_proxies_work(): void
    {
        $this->fake([
            '*/sales/SL1' => Http::response(['data' => [
                'id' => 'SL1',
                'store_id' => 'ST1',
                'number' => 'POS-1',
                'store_name' => 'Booth Alun-Alun',
                'store_address' => 'Pacitan',
                'cashier_name' => 'Kasir',
                'sold_at' => '2026-11-28T03:00:00Z',
                'payment_method' => 'cash',
                'subtotal' => 24000,
                'discount_amount' => 0,
                'total_amount' => 24000,
                'cash_received' => 50000,
                'change_amount' => 26000,
                'currency' => 'IDR',
                'status' => 'paid',
                'lines' => [],
            ]]),
            '*/contracts/CTR1/attachment' => Http::response('%PDF-1.4 sample', 200, ['Content-Type' => 'application/pdf']),
        ]);

        $this->withSession($this->auth())
            ->get('/app/pos/sales/SL1')
            ->assertOk()
            ->assertSee('58 mm')
            ->assertSee('80 mm')
            ->assertSee('/pos?store=ST1')
            ->assertDontSee('soft-ui');

        $this->get('/app/organizations/ORG1/contracts/CTR1/attachment')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_filament_modal_form_executor_preserves_uuid_through_unknown_and_retry(): void
    {
        $sent = [];
        $this->fake(function ($r) use (&$sent) {
            $sent[] = $r->data();
            $n = count($sent);

            return $n === 1
                ? Http::response(['message' => 'Down'], 503)
                : ($n === 2
                    ? Http::response(['message' => 'Denied'], 403)
                    : Http::response(['data' => ['organization_id' => 'ORG1', 'id' => 'PO1', 'version' => 1, 'operation_id' => $r['operation_id']]], 201));
        });

        session()->put($this->auth());
        $form = [
            'key' => 'purchase-',
            'operation' => 'purchase',
            'label' => 'Buat pembelian',
            'fields' => [
                ['key' => 'quantities', 'label' => 'Jumlah', 'kind' => 'quantity_map', 'options' => ['M1' => 'Terigu (kg)'], 'optional' => false],
                ['key' => 'amounts', 'label' => 'Harga', 'kind' => 'money_map', 'options' => ['M1' => 'Terigu (kg)'], 'optional' => false],
                ['key' => 'note', 'label' => 'Catatan', 'kind' => 'text', 'options' => [], 'optional' => false],
            ],
            'fixed' => [],
            'expected_id' => null,
            'expected_version' => null,
        ];

        $this->assertFalse(\App\Filament\Support\ErpFilamentForm::submit('ORG1', $form, [
            '__purchase_lines' => [['item_id' => 'M1', 'quantity' => '5', 'amount' => '75000']],
            'note' => 'PO Filament',
        ]));
        $this->assertNotNull(session('erp_pending.ORG1'));

        $this->assertFalse(\App\Filament\Support\ErpFilamentForm::retryPending('ORG1'));
        $this->assertNotNull(session('erp_pending.ORG1'));

        $this->assertTrue(\App\Filament\Support\ErpFilamentForm::retryPending('ORG1'));
        $this->assertNull(session('erp_pending.ORG1'));
        $this->assertCount(3, $sent);
        $this->assertSame($sent[0], $sent[1]);
        $this->assertSame($sent[0], $sent[2]);
        $this->assertSame(['M1' => '5'], $sent[0]['quantities']);
        $this->assertSame(['M1' => 75000], $sent[0]['amounts']);
    }

    public function test_unified_navigation_registers_all_pages_without_mode_switcher(): void
    {
        $this->assertTrue(AccountingBooksPage::shouldRegisterNavigation());
        $this->assertTrue(GovernanceHubPage::shouldRegisterNavigation());
        $this->assertTrue(AuditTrailPage::shouldRegisterNavigation());
        $this->assertTrue(OrganizationsDirectory::shouldRegisterNavigation());
        $this->assertTrue(OperatingExpensesPage::shouldRegisterNavigation());

        $this->fake($this->comprehensiveApiMock());
        $this->withSession($this->auth())
            ->get('/dashboard')
            ->assertOk()
            ->assertDontSee('Mode Sederhana')
            ->assertDontSee('Mode Lengkap');
    }
}
