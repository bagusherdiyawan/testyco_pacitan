<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Catalog\Infrastructure\Product;
use App\Modules\Identity\Infrastructure\Organization;
use App\Modules\Identity\Infrastructure\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PartnerStockOpeningTest extends TestCase
{
    use RefreshDatabase;

    private Organization $center;

    private Organization $partner;

    private Store $store;

    private Product $product;

    private User $owner;

    private User $lead;

    private User $cashier;

    private User $otherLead;

    protected function setUp(): void
    {
        parent::setUp();
        $this->center = Organization::create(['name' => 'Pusat', 'type' => 'center']);
        $this->partner = Organization::create(['name' => 'Mitra', 'type' => 'partner']);
        $other = Organization::create(['name' => 'Mitra Lain', 'type' => 'partner']);
        $this->store = Store::create(['organization_id' => $this->partner->id, 'name' => 'Booth Mitra']);
        $this->product = Product::create(['organization_id' => $this->partner->id, 'sku' => 'AYAM', 'name' => 'Dimsum Ayam', 'condition' => 'frozen', 'pack_size' => 10, 'portion_size' => 5, 'wholesale_price' => 1, 'retail_price' => 2]);
        foreach (['owner' => [$this->center, 'owner'], 'lead' => [$this->partner, 'partner_lead'], 'cashier' => [$this->partner, 'cashier'], 'otherLead' => [$other, 'partner_lead']] as $name => [$organization, $role]) {
            $this->{$name} = User::factory()->create(['active' => true]);
            DB::table('organization_user')->insert(['organization_id' => $organization->id, 'user_id' => $this->{$name}->id, 'role' => $role]);
        }
        DB::table('store_user')->insert(['store_id' => $this->store->id, 'user_id' => $this->cashier->id]);
    }

    private function body(array $overrides = []): array
    {
        return ['operation_id' => (string) Str::uuid(), 'product_id' => $this->product->id, 'batch_code' => 'LAMA-1', 'expires_on' => now()->addMonths(3)->format('Y-m-d'), 'quantity_packs' => 4, 'note' => 'Sisa stok di freezer', ...$overrides];
    }

    private function propose(array $overrides = []): array
    {
        return $this->actingAs($this->lead)->postJson("/api/v1/stores/{$this->store->id}/partner-stock-openings", $this->body($overrides))->assertCreated()->json('data');
    }

    private function decide(User $user, string $id, string $action, array $extra = []): mixed
    {
        return $this->actingAs($user)->postJson("/api/v1/partner-stock-openings/{$id}/{$action}", ['operation_id' => (string) Str::uuid(), 'version' => 1, ...$extra]);
    }

    private function pieces(): int
    {
        return (int) DB::table('inventory_batches')->where('store_id', $this->store->id)->sum('usable_pieces');
    }

    public function test_stock_enters_only_after_a_center_administrator_approves(): void
    {
        $row = $this->propose();
        $this->assertSame('pending', $row['status']);
        $this->assertSame(0, $this->pieces());

        $approved = $this->decide($this->owner, $row['id'], 'approve')->assertOk()->json('data');

        $this->assertSame('approved', $approved['status']);
        $this->assertSame(40, $this->pieces());
        $this->assertDatabaseHas('stock_entries', ['source_type' => 'partner_opening', 'source_id' => $row['id'], 'quantity_pieces' => 40]);
        // Quantity only: no cost value and no automatic journal.
        $this->assertNull(DB::table('inventory_values')->where('inventory_batch_id', $approved['inventory_batch_id'])->value('remaining_value'));
        $this->assertSame(0, DB::table('accounting_events')->count());
        $this->decide($this->owner, $row['id'], 'approve')->assertStatus(409);
        $this->assertSame(40, $this->pieces());
    }

    public function test_replayed_approval_credits_stock_once(): void
    {
        $row = $this->propose();
        $body = ['operation_id' => (string) Str::uuid(), 'version' => 1];
        $this->actingAs($this->owner)->postJson("/api/v1/partner-stock-openings/{$row['id']}/approve", $body)->assertOk();
        $this->actingAs($this->owner)->postJson("/api/v1/partner-stock-openings/{$row['id']}/approve", $body)->assertOk();

        $this->assertSame(40, $this->pieces());
    }

    public function test_only_the_partner_lead_proposes_and_only_the_center_decides(): void
    {
        $url = "/api/v1/stores/{$this->store->id}/partner-stock-openings";
        foreach ([$this->owner, $this->cashier, $this->otherLead] as $user) {
            $this->actingAs($user)->postJson($url, $this->body())->assertForbidden();
        }
        $row = $this->propose();
        foreach ([$this->lead, $this->cashier, $this->otherLead] as $user) {
            $this->decide($user, $row['id'], 'approve')->assertForbidden();
        }
        $this->decide($this->otherLead, $row['id'], 'cancel')->assertForbidden();
        $this->decide($this->owner, $row['id'], 'cancel')->assertForbidden();
        $this->assertSame(0, $this->pieces());
    }

    public function test_listing_is_scoped_and_flags_who_may_act(): void
    {
        $this->propose();

        $mine = $this->actingAs($this->lead)->getJson('/api/v1/partner-stock-openings')->assertOk()->json();
        $this->assertTrue($mine['can_propose']);
        $this->assertTrue($mine['data'][0]['can_cancel']);
        $this->assertFalse($mine['data'][0]['can_review']);

        $center = $this->actingAs($this->owner)->getJson('/api/v1/partner-stock-openings')->assertOk()->json();
        $this->assertFalse($center['can_propose']);
        $this->assertTrue($center['data'][0]['can_review']);
        $this->assertSame('Booth Mitra', $center['data'][0]['store_name']);

        $this->assertSame([], $this->actingAs($this->otherLead)->getJson('/api/v1/partner-stock-openings')->assertOk()->json('data'));
        $this->actingAs($this->cashier)->getJson('/api/v1/partner-stock-openings')->assertForbidden();
    }

    public function test_rejection_needs_a_reason_and_cancel_leaves_stock_untouched(): void
    {
        $first = $this->propose();
        $this->decide($this->owner, $first['id'], 'reject')->assertStatus(422);
        $this->assertSame('rejected', $this->decide($this->owner, $first['id'], 'reject', ['note' => 'Jumlah tidak sesuai'])->assertOk()->json('data.status'));

        $second = $this->propose(['batch_code' => 'LAMA-2']);
        $this->assertSame('cancelled', $this->decide($this->lead, $second['id'], 'cancel')->assertOk()->json('data.status'));
        $this->assertSame(0, $this->pieces());
    }

    public function test_center_and_partner_are_notified(): void
    {
        $row = $this->propose();
        $this->assertDatabaseHas('inbox_entries', ['user_id' => $this->owner->id, 'event_type' => 'partner_opening.created', 'local_path' => '/app/partner-openings']);

        $this->decide($this->owner, $row['id'], 'approve')->assertOk();
        $this->assertDatabaseHas('inbox_entries', ['user_id' => $this->lead->id, 'event_type' => 'partner_opening.approved']);
        $this->assertDatabaseMissing('inbox_entries', ['user_id' => $this->otherLead->id]);
    }

    public function test_center_stores_and_foreign_products_are_refused(): void
    {
        $warehouse = Store::create(['organization_id' => $this->center->id, 'name' => 'Gudang']);
        $this->actingAs($this->owner)->postJson("/api/v1/stores/{$warehouse->id}/partner-stock-openings", $this->body())->assertForbidden();

        $foreign = Product::create(['organization_id' => $this->center->id, 'sku' => 'X', 'name' => 'Pusat', 'condition' => 'frozen', 'pack_size' => 10, 'portion_size' => 5, 'wholesale_price' => 1, 'retail_price' => 2]);
        $this->actingAs($this->lead)->postJson("/api/v1/stores/{$this->store->id}/partner-stock-openings", $this->body(['product_id' => $foreign->id]))->assertNotFound();
    }
}
