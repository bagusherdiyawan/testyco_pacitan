<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Infrastructure\Organization;
use App\Modules\Identity\Infrastructure\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ErpEnhancementsTest extends TestCase
{
    use RefreshDatabase;

    private function setupCenter(): array
    {
        $owner = User::factory()->create(['active' => true]);
        $admin = User::factory()->create(['active' => true]);
        $cashier = User::factory()->create(['active' => true]);
        $otherOrgOwner = User::factory()->create(['active' => true]);

        $center = Organization::create(['name' => 'Pusat Pacitan', 'type' => 'center', 'active' => true]);
        $other = Organization::create(['name' => 'Mitra Lain', 'type' => 'partner', 'active' => true]);
        $store = Store::create(['organization_id' => $center->id, 'name' => 'Gudang Pusat', 'region' => 'Pacitan', 'active' => true]);

        DB::table('organization_user')->insert([
            ['organization_id' => $center->id, 'user_id' => $owner->id, 'role' => 'owner'],
            ['organization_id' => $center->id, 'user_id' => $admin->id, 'role' => 'admin'],
            ['organization_id' => $center->id, 'user_id' => $cashier->id, 'role' => 'cashier'],
            ['organization_id' => $other->id, 'user_id' => $otherOrgOwner->id, 'role' => 'partner_lead'],
        ]);
        DB::table('store_user')->insert([
            ['store_id' => $store->id, 'user_id' => $owner->id],
            ['store_id' => $store->id, 'user_id' => $admin->id],
            ['store_id' => $store->id, 'user_id' => $cashier->id],
        ]);

        return [$owner, $admin, $cashier, $otherOrgOwner, $center, $other, $store];
    }

    public function test_qc_required_false_receives_directly_into_usable_while_default_quarantines(): void
    {
        [$owner, , $cashier, $foreign, $center, , $store] = $this->setupCenter();
        $today = now('Asia/Jakarta')->format('Y-m-d');

        $salt = $this->actingAs($owner)->postJson("/api/v1/organizations/{$center->id}/erp/material", [
            'operation_id' => (string) Str::uuid(),
            'code' => 'GRM-01',
            'name' => 'Garam Halus',
            'unit' => 'kg',
            'minimum' => '1',
            'expiry_required' => false,
            'fefo_required' => false,
            'qc_required' => false,
        ])->assertCreated()->json('data');

        $this->assertFalse($salt['qc_required']);

        $lot = $this->actingAs($owner)->postJson("/api/v1/organizations/{$center->id}/erp/receive", [
            'operation_id' => (string) Str::uuid(),
            'source' => 'opening',
            'store_id' => $store->id,
            'material_id' => $salt['id'],
            'quantity' => '5',
            'batch_code' => 'LOT-SALT-1',
            'received_on' => $today,
            'opening_value' => 25000,
            'evidence' => 'Stok awal garam',
            'note' => 'Tanpa karantina',
        ])->assertCreated()->json('data');

        $this->assertSame(5000000, $lot['usable_quantity']);
        $this->assertSame(0, $lot['quarantined_quantity']);

        // Denied permission & cross-tenant checks
        $this->actingAs($cashier)->postJson("/api/v1/organizations/{$center->id}/erp/material", [
            'operation_id' => (string) Str::uuid(),
            'code' => 'X1', 'name' => 'X', 'unit' => 'kg', 'minimum' => '0', 'expiry_required' => false, 'fefo_required' => false,
        ])->assertForbidden();
        $this->actingAs($foreign)->postJson("/api/v1/organizations/{$center->id}/erp/material", [
            'operation_id' => (string) Str::uuid(),
            'code' => 'X2', 'name' => 'X', 'unit' => 'kg', 'minimum' => '0', 'expiry_required' => false, 'fefo_required' => false,
        ])->assertForbidden();
    }

    public function test_draft_purchase_can_be_edited_and_receive_accepts_actual_invoice_amount(): void
    {
        [$owner, , , , $center, , $store] = $this->setupCenter();
        $today = now('Asia/Jakarta')->format('Y-m-d');
        $due = now('Asia/Jakarta')->addDays(7)->format('Y-m-d');

        $mat = $this->actingAs($owner)->postJson("/api/v1/organizations/{$center->id}/erp/material", [
            'operation_id' => (string) Str::uuid(),
            'code' => 'AYM-01', 'name' => 'Daging Ayam', 'unit' => 'kg', 'minimum' => '5',
            'expiry_required' => true, 'fefo_required' => true, 'qc_required' => true,
        ])->assertCreated()->json('data');

        $sup = $this->actingAs($owner)->postJson("/api/v1/organizations/{$center->id}/erp/supplier", [
            'operation_id' => (string) Str::uuid(),
            'name' => 'Supplier Ayam Pacitan', 'contact' => '0812', 'address' => 'Pacitan',
        ])->assertCreated()->json('data');

        $po = $this->actingAs($owner)->postJson("/api/v1/organizations/{$center->id}/erp/purchase", [
            'operation_id' => (string) Str::uuid(),
            'store_id' => $store->id,
            'supplier_id' => $sup['id'],
            'number' => 'PO-EDIT-001',
            'ordered_on' => $today,
            'due_on' => $due,
            'quantities' => [$mat['id'] => '10'],
            'amounts' => [$mat['id'] => 350000],
            'note' => 'Draft awal',
        ])->assertCreated()->json('data');

        $edited = $this->actingAs($owner)->postJson("/api/v1/organizations/{$center->id}/erp/purchase_edit", [
            'operation_id' => (string) Str::uuid(),
            'id' => $po['id'],
            'version' => 1,
            'due_on' => $due,
            'quantities' => [$mat['id'] => '12'],
            'amounts' => [$mat['id'] => 420000],
            'note' => 'Revisi kuantitas sebelum disetujui',
        ])->assertCreated()->json('data');

        $this->assertSame(2, $edited['version']);
        $this->assertSame(420000, $edited['total_amount']);

        $approved = $this->actingAs($owner)->postJson("/api/v1/organizations/{$center->id}/erp/purchase_decide", [
            'operation_id' => (string) Str::uuid(),
            'id' => $po['id'],
            'version' => 2,
            'decision' => 'approve',
            'note' => 'Setuju PO',
        ])->assertCreated()->json('data');

        // Editing approved PO must be rejected
        $this->actingAs($owner)->postJson("/api/v1/organizations/{$center->id}/erp/purchase_edit", [
            'operation_id' => (string) Str::uuid(),
            'id' => $po['id'],
            'version' => 3,
            'due_on' => $due,
            'quantities' => [$mat['id'] => '15'],
            'amounts' => [$mat['id'] => 500000],
            'note' => 'Tidak boleh ubah setelah approved',
        ])->assertStatus(409);

        // Receive with actual invoice price variance (e.g., actual price Rp 435.000 vs PO Rp 420.000)
        $lot = $this->actingAs($owner)->postJson("/api/v1/organizations/{$center->id}/erp/receive", [
            'operation_id' => (string) Str::uuid(),
            'source' => 'purchase',
            'store_id' => $store->id,
            'material_id' => $mat['id'],
            'purchase_id' => $approved['id'],
            'version' => 3,
            'quantity' => '12',
            'batch_code' => 'LOT-AYM-01',
            'received_on' => $today,
            'expires_on' => now('Asia/Jakarta')->addDays(5)->format('Y-m-d'),
            'actual_amount' => 435000,
            'evidence' => 'Nota pasar aktual + ongkir',
            'note' => 'Harga ayam naik di pasar',
        ])->assertCreated()->json('data');

        $this->assertSame(435000, $lot['remaining_value']);
        $this->assertSame(12000000, $lot['quarantined_quantity']);
        $this->assertSame(435000, DB::table('erp_purchases')->where('id', $po['id'])->value('received_amount'));
    }

    public function test_simple_operating_expense_creates_balanced_journal_and_enforces_independent_post(): void
    {
        [$owner, $admin, $cashier, $foreign, $center] = $this->setupCenter();
        $today = now('Asia/Jakarta')->format('Y-m-d');

        $cashAcc = $this->actingAs($owner)->postJson("/api/v1/organizations/{$center->id}/erp/account", [
            'operation_id' => (string) Str::uuid(),
            'code' => '1101', 'name' => 'Kas Operasional', 'kind' => 'asset', 'normal_balance' => 'debit',
        ])->assertCreated()->json('data');

        $expAcc = $this->actingAs($owner)->postJson("/api/v1/organizations/{$center->id}/erp/account", [
            'operation_id' => (string) Str::uuid(),
            'code' => '5201', 'name' => 'Beban Listrik & Gas', 'kind' => 'expense', 'normal_balance' => 'debit',
        ])->assertCreated()->json('data');

        $period = $this->actingAs($owner)->postJson("/api/v1/organizations/{$center->id}/erp/accounting_period", [
            'operation_id' => (string) Str::uuid(),
            'name' => 'Periode Uji', 'starts_on' => now('Asia/Jakarta')->startOfMonth()->format('Y-m-d'),
            'ends_on' => now('Asia/Jakarta')->endOfMonth()->format('Y-m-d'), 'note' => 'Buka',
        ])->assertCreated()->json('data');

        $j = $this->actingAs($owner)->postJson("/api/v1/organizations/{$center->id}/erp/expense", [
            'operation_id' => (string) Str::uuid(),
            'period_id' => $period['id'],
            'number' => 'EXP-001',
            'posted_on' => $today,
            'expense_account_id' => $expAcc['id'],
            'payment_account_id' => $cashAcc['id'],
            'amount' => 175000,
            'evidence' => 'Struk token listrik PLN',
            'note' => 'Isi token dapur pusat',
        ])->assertCreated()->json('data');

        $this->assertSame('draft', $j['status']);
        $this->assertSame(175000, $j['total_amount']);

        // Same actor cannot self-post (Dual-Control preserved)
        $this->actingAs($owner)->postJson("/api/v1/organizations/{$center->id}/erp/journal_decide", [
            'operation_id' => (string) Str::uuid(),
            'id' => $j['id'], 'version' => 1, 'decision' => 'post', 'note' => 'Coba setujui sendiri',
        ])->assertForbidden();

        // Second manager posts it
        $posted = $this->actingAs($admin)->postJson("/api/v1/organizations/{$center->id}/erp/journal_decide", [
            'operation_id' => (string) Str::uuid(),
            'id' => $j['id'], 'version' => 1, 'decision' => 'post', 'note' => 'Bukti valid',
        ])->assertCreated()->json('data');
        $this->assertSame('posted', $posted['status']);

        // Cashier & foreign tenant denied
        $this->actingAs($cashier)->postJson("/api/v1/organizations/{$center->id}/erp/expense", [
            'operation_id' => (string) Str::uuid(),
            'period_id' => $period['id'], 'number' => 'EXP-002', 'posted_on' => $today,
            'expense_account_id' => $expAcc['id'], 'payment_account_id' => $cashAcc['id'],
            'amount' => 50000, 'evidence' => 'X', 'note' => 'X',
        ])->assertForbidden();
        $this->actingAs($foreign)->postJson("/api/v1/organizations/{$center->id}/erp/expense", [
            'operation_id' => (string) Str::uuid(),
            'period_id' => $period['id'], 'number' => 'EXP-003', 'posted_on' => $today,
            'expense_account_id' => $expAcc['id'], 'payment_account_id' => $cashAcc['id'],
            'amount' => 50000, 'evidence' => 'X', 'note' => 'X',
        ])->assertForbidden();
    }
}
