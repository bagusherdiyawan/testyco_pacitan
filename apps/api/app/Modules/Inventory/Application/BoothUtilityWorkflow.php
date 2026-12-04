<?php

namespace App\Modules\Inventory\Application;

use App\Models\User;
use App\Modules\Accounting\Application\AutomaticPosting;
use App\Modules\Identity\Application\Audit;
use App\Shared\Application\Operations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Tracks booth operational utilities (LPG gas cylinders, frying/cooking oil) per store/shift.
 */
final class BoothUtilityWorkflow
{
    public function __construct(
        private StockAccess $access,
        private Operations $ops,
    ) {}

    public function list(User $u, string $storeId): array
    {
        $store = $this->access->processStaff($u, $storeId);
        $rows = DB::table('booth_utilities')
            ->where('store_id', $store->id)
            ->orderByDesc('recorded_on')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn ($r) => (array) $r)
            ->all();

        return [
            'store_id' => $store->id,
            'total_cost' => array_sum(array_map(fn ($r) => (int) $r['cost_amount'], $rows)),
            'data' => $rows,
        ];
    }

    public function record(User $u, string $storeId, array $v): array
    {
        $store = $this->access->processStaff($u, $storeId, operating: true);

        return $this->ops->run($store->organization_id, $u->id, $v['operation_id'], 'booth.utility:'.$store->id, $v, function () use ($u, $store, $v) {
            $id = (string) Str::ulid();
            $day = (string) ($v['recorded_on'] ?? now('Asia/Jakarta')->format('Y-m-d'));
            $cashAccount = (string) ($v['cash_account'] ?? 'kas_kecil');
            $row = [
                'id' => $id,
                'organization_id' => $store->organization_id,
                'store_id' => $store->id,
                'shift_id' => $v['shift_id'] ?? null,
                'utility_type' => (string) $v['utility_type'],
                'quantity_label' => (string) $v['quantity_label'],
                'cost_amount' => (int) $v['cost_amount'],
                'cash_account' => $cashAccount,
                'recorded_on' => $day,
                'note' => $v['note'] ?? null,
                'actor_id' => $u->id,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            DB::table('booth_utilities')->insert($row);

            $cashRole = $cashAccount === 'bank' ? 'bank' : 'cash';
            app(AutomaticPosting::class)->record(
                $store->organization_id,
                $u->id,
                'booth_utility',
                $id,
                $day,
                [['overhead', $cashRole, (int) $v['cost_amount']]],
                strtoupper($row['utility_type']).' ('.$row['quantity_label'].') · '.($row['note'] ?? $store->name),
            );

            Audit::record($u->id, $store->organization_id, 'booth.utility_recorded', $id, null, $row);

            return [...$row, 'operation_id' => $v['operation_id']];
        });
    }
}
