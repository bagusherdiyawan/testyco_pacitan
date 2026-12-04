<?php

namespace App\Modules\Catalog\Application;

use App\Modules\Catalog\Infrastructure\Product;
use App\Shared\Domain\Rupiah;
use Illuminate\Support\Facades\DB;

final class RetailPricing
{
    public function snapshot(string $organization, array $requested, bool $lock = false, string $channel = 'direct'): array
    {
        $ids = array_column($requested, 'product_id');
        $query = Product::where('organization_id', $organization)->where('active', true)->whereIn('id', $ids)->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }
        $products = $query->get()->keyBy('id');
        $allModifierIds = [];
        foreach ($requested as $row) {
            foreach ($row['modifier_ids'] ?? [] as $mid) {
                $allModifierIds[] = (string) $mid;
            }
            if (is_array($row['modifiers'] ?? null)) {
                foreach ($row['modifiers'] as $m) {
                    if (is_array($m) && ! empty($m['id'])) {
                        $allModifierIds[] = (string) $m['id'];
                    }
                }
            }
        }
        $modifierCatalog = $allModifierIds
            ? DB::table('product_modifiers')->where('organization_id', $organization)->where('active', true)->whereIn('id', array_unique($allModifierIds))->get()->keyBy('id')
            : collect();

        usort($requested, fn ($a, $b) => strcmp($a['product_id'], $b['product_id']));
        $items = [];
        $total = 0;
        $modifiersGrandTotal = 0;
        foreach ($requested as $row) {
            $product = $products->get($row['product_id']);
            abort_unless($product, 404, 'Produk aktif tidak ditemukan pada organisasi toko.');
            $quantity = (int) $row['quantity'];

            $modIds = [];
            if (! empty($row['modifier_ids'])) {
                $modIds = array_values(array_unique(array_map('strval', $row['modifier_ids'])));
            } elseif (! empty($row['modifiers']) && is_array($row['modifiers'])) {
                $modIds = array_values(array_unique(array_filter(array_map(fn ($m) => is_array($m) ? (string) ($m['id'] ?? '') : '', $row['modifiers']))));
            }
            sort($modIds);
            $resolvedModifiers = [];
            $modUnitSum = 0;
            foreach ($modIds as $mid) {
                $mod = $modifierCatalog->get($mid);
                abort_unless($mod, 422, 'Topping / add-on tidak aktif atau bukan milik organisasi ini.');
                $resolvedModifiers[] = ['id' => $mod->id, 'name' => $mod->name, 'price' => (int) $mod->price];
                $modUnitSum = Rupiah::add($modUnitSum, (int) $mod->price);
            }
            $lineModTotal = Rupiah::multiply($modUnitSum, $quantity);
            $modifiersGrandTotal = Rupiah::add($modifiersGrandTotal, $lineModTotal);
            $itemNote = isset($row['item_note']) && trim((string) $row['item_note']) !== '' ? mb_substr(trim((string) $row['item_note']), 0, 255) : null;

            $recipe = BundlePricing::recipe($product->id);
            if ($recipe) {
                $item = BundlePricing::item($product, $row, $recipe, $channel);
                if ($resolvedModifiers) {
                    $item['modifiers'] = $resolvedModifiers;
                    $item['modifiers_total'] = $lineModTotal;
                    $item['line_total'] = Rupiah::add($item['line_total'], $lineModTotal);
                }
                if ($itemNote !== null) {
                    $item['item_note'] = $itemNote;
                }
                $items[] = $item;
                $total = Rupiah::add($total, $item['line_total']);

                continue;
            }
            $pieces = match ($row['unit']) {
                'piece' => 1,'portion' => $product->portion_size,'pack' => $product->pack_size
            };
            $baseRetail = ($channel !== 'direct' && is_array($product->channel_prices) && isset($product->channel_prices[$channel]))
                ? (int) $product->channel_prices[$channel]
                : EffectivePrice::for($product, 'retail');
            $price = Rupiah::multiply($baseRetail, $pieces);
            $amount = Rupiah::add(Rupiah::multiply($price, $quantity), $lineModTotal);
            $total = Rupiah::add($total, $amount);
            $allocations = [];
            $allocated = 0;
            $seen = [];
            foreach ($row['allocations'] as $allocation) {
                $key = $allocation['batch_id'].':'.$allocation['bucket'];
                abort_if(isset($seen[$key]), 422, 'Batch/bucket tidak boleh diulang dalam item yang sama.');
                $seen[$key] = true;
                $q = (int) $allocation['quantity'];
                $allocated += $q;
                $allocations[] = ['batch_id' => $allocation['batch_id'], 'bucket' => $allocation['bucket'], 'quantity' => $q, 'pieces' => $q * $pieces];
            }
            abort_unless($allocated === $quantity, 422, 'Alokasi stok harus sama dengan jumlah unit dalam keranjang.');
            usort($allocations, fn ($a, $b) => strcmp($a['batch_id'].':'.$a['bucket'], $b['batch_id'].':'.$b['bucket']));
            $item = ['product_id' => $product->id, 'sku' => $product->sku, 'name' => $product->name, 'condition' => $product->condition, 'catalog_pack_size' => $product->pack_size, 'unit' => $row['unit'], 'quantity' => $quantity, 'pieces_per_unit' => $pieces, 'unit_price' => $price, 'line_total' => $amount, 'allocations' => $allocations];
            if ($resolvedModifiers) {
                $item['modifiers'] = $resolvedModifiers;
                $item['modifiers_total'] = $lineModTotal;
            }
            if ($itemNote !== null) {
                $item['item_note'] = $itemNote;
            }
            $items[] = $item;
        }

        return ['items' => $items, 'total_amount' => $total, 'modifiers_total' => $modifiersGrandTotal, 'price_hash' => hash('sha256', json_encode($items, JSON_THROW_ON_ERROR))];
    }
}
