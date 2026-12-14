<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariation;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class SaleInventory
{
    public static function adjust(array $items, iterable $previousItems = []): array
    {
        $old = collect($previousItems);
        $new = collect($items);
        $products = self::applyChanges(Product::class, 'product_id', $old, $new);
        $variations = self::applyChanges(ProductVariation::class, 'product_variation_id', $old, $new);

        foreach ($items as &$item) {
            $product = $products->get($item['product_id'] ?? null);
            $variation = $variations->get($item['product_variation_id'] ?? null);
            if ($variation && (!$product || (int) $variation->product_id !== (int) $product->id)) {
                throw ValidationException::withMessages(['sale_items' => __('The variation does not belong to the selected product.')]);
            }
            if ($product && $product->has_variations && !$variation) {
                throw ValidationException::withMessages(['sale_items' => __('Select a variation for this product.')]);
            }
            if ($variation) {
                $item['attributes_and_values'] = $variation->attributes_and_values ?? [];
            }
            $item['category_id'] = $item['category_id'] ?? $product?->category_id;
            $item['current_purchase_price'] = $variation?->purchase_price ?? $product?->purchase_price;
        }

        return $items;
    }

    private static function applyChanges(string $model, string $key, Collection $old, Collection $new): Collection
    {
        $before = $old->filter(fn ($item) => !empty($item[$key]))->groupBy($key)->map->sum('quantity');
        $after = $new->filter(fn ($item) => !empty($item[$key]))->groupBy($key)->map->sum('quantity');
        $ids = $before->keys()->merge($after->keys())->unique()->sort()->values();
        $records = $model::whereKey($ids->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        foreach ($ids as $id) {
            $record = $records->get($id);
            $requested = (int) $after->get($id, 0);
            $delta = $requested - (int) $before->get($id, 0);
            if (($requested > 0 && !$record) || ($record && $delta > $record->quantity)) {
                throw ValidationException::withMessages(['sale_items' => __('Insufficient stock for an item in this sale.')]);
            }
            if ($record && $delta > 0) {
                if (!$model::whereKey($id)->where('quantity', '>=', $delta)->decrement('quantity', $delta)) {
                    throw ValidationException::withMessages(['sale_items' => __('Insufficient stock for an item in this sale.')]);
                }
            } elseif ($record && $delta < 0) {
                $record->increment('quantity', -$delta);
            }
        }

        return $records;
    }
}
