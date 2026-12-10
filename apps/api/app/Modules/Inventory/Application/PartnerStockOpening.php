<?php

namespace App\Modules\Inventory\Application;

use App\Models\User;
use App\Modules\Catalog\Application\SupplyCatalog;
use App\Modules\Identity\Application\Access;
use App\Modules\Identity\Application\Audit;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\Organization;
use App\Modules\Identity\Infrastructure\Store;
use App\Modules\Inventory\Infrastructure\InventoryBatch;
use App\Shared\Application\Operations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stock a partner store already holds. The partner lead proposes it; stock is only
 * credited after a center owner/admin approves. The center sees the proposal, not
 * the partner's stock.
 */
final class PartnerStockOpening
{
    public function __construct(private Access $access, private SupplyCatalog $catalog, private StockLedger $stock, private Operations $operations) {}

    /** @return array<int, string> Active partner organizations this user leads. */
    private function ledOrganizations(User $user): array
    {
        return DB::table('organization_user as m')->join('organizations as o', 'o.id', '=', 'm.organization_id')
            ->where('m.user_id', $user->id)->where('m.role', Role::PartnerLead->value)
            ->where('o.type', 'partner')->where('o.active', true)->pluck('o.id')->all();
    }

    public function list(User $user): array
    {
        $center = $this->access->centralAdministrator($user);
        $led = $this->ledOrganizations($user);
        abort_unless($center || $led, 403, 'Stok awal mitra hanya untuk pimpinan mitra atau owner/admin pusat.');

        $query = DB::table('partner_stock_openings as p')
            ->join('organizations as o', 'o.id', '=', 'p.organization_id')
            ->join('stores as s', 's.id', '=', 'p.store_id')
            ->join('users as u', 'u.id', '=', 'p.created_by');
        if (! $center) {
            $query->whereIn('p.organization_id', $led);
        }
        $page = $query->orderByRaw("CASE WHEN p.status = 'pending' THEN 0 ELSE 1 END")->orderByDesc('p.id')
            ->paginate(50, ['p.*', 'o.name as organization_name', 's.name as store_name', 'u.name as created_by_name']);

        $page->through(function ($row) use ($user, $center, $led) {
            $pending = $row->status === 'pending';

            return [
                ...(array) $row,
                'expires_on' => substr((string) $row->expires_on, 0, 10),
                'quantity_pieces' => (int) $row->quantity_packs * (int) $row->pack_size,
                'can_review' => $pending && $center && (int) $row->created_by !== $user->id,
                'can_cancel' => $pending && in_array($row->organization_id, $led, true),
            ];
        });

        return [...$page->toArray(), 'can_propose' => (bool) $led];
    }

    public function propose(User $user, string $storeId, array $v): array
    {
        $store = $this->access->operatingStore($user, $storeId, [Role::PartnerLead->value]);
        abort_unless(Organization::findOrFail($store->organization_id)->type === 'partner', 403, 'Stok awal pusat memakai Penerimaan awal gudang.');

        return $this->operations->run($store->organization_id, $user->id, $v['operation_id'], 'inventory.partner_opening:'.$store->id, $v, function () use ($user, $store, $v) {
            $product = $this->catalog->intakeProduct($v['product_id'], $store->organization_id);
            $this->assertBatchMatches($store->id, $product, $v['batch_code'], $v['expires_on']);

            $id = (string) Str::ulid();
            $row = [
                'id' => $id,
                'organization_id' => $store->organization_id,
                'store_id' => $store->id,
                'product_id' => $product['id'],
                'sku' => $product['sku'],
                'name' => $product['name'],
                'condition' => $product['condition'],
                'pack_size' => $product['pack_size'],
                'batch_code' => $v['batch_code'],
                'expires_on' => $v['expires_on'],
                'quantity_packs' => (int) $v['quantity_packs'],
                'note' => $v['note'],
                'status' => 'pending',
                'version' => 1,
                'created_by' => $user->id,
                'created_at' => now()->toDateTimeString(),
                'updated_at' => now()->toDateTimeString(),
            ];
            DB::table('partner_stock_openings')->insert($row);
            Audit::record($user->id, $store->organization_id, 'partner_opening.created', $id, null, $row);

            return $row;
        });
    }

    public function decide(User $user, string $id, string $action, array $v): array
    {
        $initial = DB::table('partner_stock_openings')->where('id', $id)->first();
        abort_unless($initial, 404);
        if ($action === 'cancel') {
            abort_unless(in_array($initial->organization_id, $this->ledOrganizations($user), true), 403, 'Hanya pimpinan mitra pengaju yang dapat membatalkan.');
        } else {
            abort_unless($this->access->centralAdministrator($user), 403, 'Persetujuan stok awal mitra hanya oleh owner/admin pusat.');
            abort_if((int) $initial->created_by === $user->id, 403, 'Pengaju tidak dapat menyetujui pengajuannya sendiri.');
        }

        return $this->operations->run($initial->organization_id, $user->id, $v['operation_id'], 'inventory.partner_opening.'.$action.':'.$id, $v, function () use ($user, $id, $action, $v) {
            $row = DB::table('partner_stock_openings')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row->status === 'pending' && (int) $row->version === (int) $v['version'], 409, 'Status atau versi pengajuan berubah. Muat ulang.');

            $changes = [
                'status' => ['approve' => 'approved', 'reject' => 'rejected', 'cancel' => 'cancelled'][$action],
                'version' => (int) $row->version + 1,
                'decided_by' => $user->id,
                'decision_note' => $v['note'] ?? null,
                'decided_at' => now()->toDateTimeString(),
                'updated_at' => now()->toDateTimeString(),
            ];
            if ($action === 'approve') {
                $changes['inventory_batch_id'] = $this->credit($user, $row);
            }
            DB::table('partner_stock_openings')->where('id', $id)->update($changes);
            $after = [...(array) $row, ...$changes];
            Audit::record($user->id, $row->organization_id, 'partner_opening.'.$changes['status'], $id, (array) $row, $after);

            return $after;
        });
    }

    private function credit(User $reviewer, object $row): string
    {
        abort_unless(Organization::whereKey($row->organization_id)->where('active', true)->exists(), 409, 'Organisasi mitra nonaktif.');
        $store = Store::whereKey($row->store_id)->lockForUpdate()->firstOrFail();
        abort_unless($store->active, 409, 'Toko nonaktif.');
        $product = $this->catalog->intakeProduct($row->product_id, $row->organization_id);
        abort_unless($product['pack_size'] === (int) $row->pack_size && $product['condition'] === $row->condition, 409, 'Kemasan atau kondisi produk berubah. Tolak lalu minta mitra mengajukan ulang.');
        $expiry = substr((string) $row->expires_on, 0, 10);
        $this->assertBatchMatches($store->id, $product, $row->batch_code, $expiry);

        return $this->stock->credit($row->organization_id, $store->id, $product, $row->batch_code, $expiry, (int) $row->quantity_packs, $reviewer->id, 'partner_opening', $row->id, 'usable', $row->note)['id'];
    }

    private function assertBatchMatches(string $store, array $product, string $batch, string $expiry): void
    {
        $existing = InventoryBatch::where('store_id', $store)->where('product_id', $product['id'])->where('batch_code', $batch)->where('pack_size', $product['pack_size'])->first();
        abort_if($existing && ($existing->expires_on->format('Y-m-d') !== $expiry || $existing->condition !== $product['condition']), 409, 'Kode batch sudah dipakai dengan tanggal kedaluwarsa atau kondisi berbeda.');
    }
}
