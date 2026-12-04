<?php

namespace App\Modules\Manufacturing\Application;

use App\Models\User;
use App\Modules\Identity\Application\Access;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ApprovalPolicyService
{
    public function get(string $org): ?array
    {
        $row = DB::table('erp_approval_policies')->where('organization_id', $org)->first();

        return $row ? (array) $row : null;
    }

    public function set(User $actor, string $org, array $v): array
    {
        $role = app(Access::class)->role($actor, $org)?->value;
        abort_unless($role === 'owner', 403, 'Hanya Owner yang dapat mengubah batas nominal persetujuan.');

        $existing = DB::table('erp_approval_policies')->where('organization_id', $org)->lockForUpdate()->first();
        $expectedVersion = (int) ($v['version'] ?? 0);
        abort_unless(($existing?->version ?? 0) === $expectedVersion, 409, 'Versi kebijakan persetujuan berubah. Muat ulang.');

        $data = [
            'id' => $existing?->id ?? (string) Str::ulid(),
            'organization_id' => $org,
            'purchase_manager_limit' => isset($v['purchase_manager_limit']) && $v['purchase_manager_limit'] !== '' ? (int) $v['purchase_manager_limit'] : null,
            'expense_manager_limit' => isset($v['expense_manager_limit']) && $v['expense_manager_limit'] !== '' ? (int) $v['expense_manager_limit'] : null,
            'adjustment_manager_limit' => isset($v['adjustment_manager_limit']) && $v['adjustment_manager_limit'] !== '' ? (int) $v['adjustment_manager_limit'] : null,
            'updated_by' => $actor->id,
            'note' => (string) ($v['note'] ?? ''),
            'version' => ($existing?->version ?? 0) + 1,
            'updated_at' => now(),
        ];

        if ($existing) {
            DB::table('erp_approval_policies')->where('id', $existing->id)->update($data);
        } else {
            DB::table('erp_approval_policies')->insert([...$data, 'created_at' => now()]);
        }

        return $data;
    }

    public function withinLimit(User $actor, string $org, string $kind, int $amount): bool
    {
        $role = app(Access::class)->role($actor, $org)?->value;
        if ($role === 'owner') {
            return true;
        }
        $policy = DB::table('erp_approval_policies')->where('organization_id', $org)->first();
        if (! $policy) {
            return true;
        }
        $column = match ($kind) {
            'purchase' => 'purchase_manager_limit',
            'expense' => 'expense_manager_limit',
            'adjustment' => 'adjustment_manager_limit',
            default => null,
        };
        if (! $column || $policy->{$column} === null) {
            return true;
        }

        return $amount <= (int) $policy->{$column};
    }

    public function assertWithinLimit(User $actor, string $org, string $kind, int $amount): void
    {
        if ($this->withinLimit($actor, $org, $kind, $amount)) {
            return;
        }
        $policy = DB::table('erp_approval_policies')->where('organization_id', $org)->first();
        $column = match ($kind) {
            'purchase' => 'purchase_manager_limit',
            'expense' => 'expense_manager_limit',
            'adjustment' => 'adjustment_manager_limit',
            default => '',
        };
        $limit = (int) $policy->{$column};
        abort(
            403,
            'Nominal Rp'.number_format($amount, 0, ',', '.').' melebihi batas persetujuan Manager (Rp'.number_format($limit, 0, ',', '.').'); wajib disetujui Owner.',
        );
    }
}
