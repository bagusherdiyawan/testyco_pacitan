<?php

namespace App\Modules\Materials\Application;

use App\Modules\Materials\Domain\Quantity;
use App\Modules\Materials\Infrastructure\Material;

final class MaterialConfiguration
{
    public function update(string $org, array $v): array
    {
        $m = Material::where('organization_id', $org)->lockForUpdate()->findOrFail($v['id']);
        abort_unless($m->version === $v['version'], 409, 'Versi bahan berubah.');
        $conv = array_key_exists('purchase_conversion', $v)
            ? ($v['purchase_conversion'] !== null && $v['purchase_conversion'] !== '' ? Quantity::parse((string) $v['purchase_conversion'], $m->unit) : null)
            : $m->purchase_conversion;
        $pUnit = array_key_exists('purchase_unit', $v)
            ? (trim((string) ($v['purchase_unit'] ?? '')) !== '' ? trim((string) $v['purchase_unit']) : null)
            : $m->purchase_unit;
        $m->fill(['name' => $v['name'], 'category' => $v['category'] ?? $m->category ?? 'raw_material', 'purchase_unit' => $pUnit, 'purchase_conversion' => $pUnit ? $conv : null, 'minimum_quantity' => Quantity::parse($v['minimum'], $m->unit, true), 'expiry_required' => $v['expiry_required'], 'fefo_required' => $v['fefo_required'], 'qc_required' => $v['qc_required'] ?? $m->qc_required ?? true, 'active' => $v['active'], 'version' => $m->version + 1]);
        $m->save();

        return $m->toArray();
    }
}
