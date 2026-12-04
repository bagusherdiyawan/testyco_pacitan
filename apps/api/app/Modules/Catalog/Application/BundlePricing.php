<?php

namespace App\Modules\Catalog\Application;

use App\Modules\Catalog\Infrastructure\Product;
use App\Shared\Domain\Rupiah;
use Illuminate\Support\Facades\DB;

final class BundlePricing
{
    public static function recipe(string $product): ?array
    {
        $r = DB::table('product_recipes')->where('product_id', $product)->where('active', true)->first();
        if (! $r) {
            return null;
        }

        return [
            'id' => $r->id,
            'version' => (int) $r->version,
            'portion_equivalent' => (int) ($r->portion_equivalent ?? 0),
            'mix_match' => (bool) ($r->mix_match ?? false),
            'mix_total_pieces' => $r->mix_total_pieces !== null ? (int) $r->mix_total_pieces : null,
            'allowed_product_ids' => $r->allowed_product_ids ? json_decode($r->allowed_product_ids, true) : null,
            'components' => json_decode($r->components, true),
        ];
    }

    public static function item(Product $p, array $row, array $recipe, string $channel = 'direct'): array
    {
        abort_unless($row['unit'] === 'piece', 422, 'Paket dijual sebagai satu unit paket.');
        $quantity = (int) $row['quantity'];
        $allocations = [];
        $seen = [];

        if (! empty($recipe['mix_match'])) {
            $allowed = is_array($recipe['allowed_product_ids']) ? $recipe['allowed_product_ids'] : [];
            $targetPieces = (int) ($recipe['mix_total_pieces'] ?? 0) * $quantity;
            abort_unless($targetPieces > 0 && count($allowed) > 0, 422, 'Konfigurasi paket mix & match tidak valid.');
            $totalPieces = 0;
            foreach ($row['allocations'] as $a) {
                $id = $a['component_product_id'] ?? $a['product_id'] ?? null;
                abort_unless($id && in_array($id, $allowed, true), 422, 'Pilih varian produk yang diizinkan untuk paket mix & match.');
                $current = Product::where('organization_id', $p->organization_id)->where('active', true)->lockForUpdate()->findOrFail($id);
                $key = $a['batch_id'].':'.$a['bucket'];
                abort_if(isset($seen[$key]), 422, 'Batch/bucket komponen diulang.');
                $seen[$key] = true;
                $pieces = (int) $a['quantity'];
                $totalPieces += $pieces;
                $allocations[] = ['batch_id' => $a['batch_id'], 'bucket' => $a['bucket'], 'quantity' => $pieces, 'pieces' => $pieces, 'component_product_id' => $id, 'product_id' => $id, 'condition' => $current->condition, 'unit' => 'piece', 'pieces_per_unit' => 1];
            }
            abort_unless($totalPieces === $targetPieces, 422, 'Total isi mix & match wajib persis '.$targetPieces.' biji.');
        } else {
            $components = collect($recipe['components'])->keyBy('product_id');
            $totals = [];
            foreach ($row['allocations'] as $a) {
                $id = $a['component_product_id'] ?? $a['product_id'] ?? null;
                $component = $components->get($id);
                abort_unless($component, 422, 'Pilih SKU komponen resep untuk tiap alokasi.');
                $key = $a['batch_id'].':'.$a['bucket'];
                abort_if(isset($seen[$key]), 422, 'Batch/bucket komponen diulang.');
                $seen[$key] = true;
                $pieces = (int) $a['quantity'];
                $totals[$id] = ($totals[$id] ?? 0) + $pieces;
                $allocations[] = ['batch_id' => $a['batch_id'], 'bucket' => $a['bucket'], 'quantity' => $pieces, 'pieces' => $pieces, 'component_product_id' => $id, 'product_id' => $id, 'condition' => $component['condition'], 'unit' => 'piece', 'pieces_per_unit' => 1];
            }
            foreach ($components as $id => $component) {
                $current = Product::where('organization_id', $p->organization_id)->where('active', true)->lockForUpdate()->findOrFail($id);
                abort_unless($current->condition === $component['condition'] && ($totals[$id] ?? 0) === $component['pieces'] * $quantity, 422, 'Alokasi wajib sesuai seluruh isi resep dan jumlah paket.');
            }
        }
        usort($allocations, fn ($a, $b) => strcmp($a['batch_id'].':'.$a['bucket'], $b['batch_id'].':'.$b['bucket']));
        $channelPrice = ($channel !== 'direct' && is_array($p->channel_prices) && isset($p->channel_prices[$channel]))
            ? (int) $p->channel_prices[$channel]
            : null;
        $price = $channelPrice ?? EffectivePrice::for($p, 'retail');

        return ['product_id' => $p->id, 'sku' => $p->sku, 'name' => $p->name, 'condition' => $p->condition, 'catalog_pack_size' => 1, 'unit' => 'piece', 'quantity' => $quantity, 'pieces_per_unit' => 1, 'unit_price' => $price, 'line_total' => Rupiah::multiply($price, $quantity), 'allocations' => $allocations, 'recipe_snapshot' => $recipe];
    }
}
