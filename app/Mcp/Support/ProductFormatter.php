<?php

namespace App\Mcp\Support;

use App\Models\Product;
use App\Support\ImageUrl;

class ProductFormatter
{
    /** @return array<string, mixed> */
    public static function summary(Product $product): array
    {
        return [
            'id' => (int) $product->id,
            'name' => $product->name,
            'reference' => $product->reference,
            'category_id' => $product->category_id === null ? null : (int) $product->category_id,
            'category' => $product->category?->label(),
            'brand_name' => $product->brand_name,
            'cost_price' => (float) $product->cost_price,
            'public_price' => $product->public_price === null ? null : (float) $product->public_price,
            'selling_price' => (float) $product->selling_price,
            'price_override' => $product->price_override === null ? null : (float) $product->price_override,
            'total_quantity' => (int) $product->total_quantity,
            'hidden' => (bool) $product->hidden,
            'featured' => (bool) $product->featured,
            'is_own' => (bool) $product->is_own,
            'cover_image' => $product->cover_image,
            'images_count' => count($product->images ?? []),
        ];
    }

    /** @return array<string, mixed> */
    public static function detail(Product $product): array
    {
        $product->loadMissing('category');

        return [
            ...self::summary($product),
            'category_name' => $product->category?->name,
            'description' => $product->description,
            'description_short' => $product->description_short,
            'images' => array_values(array_map(fn (?string $image) => ImageUrl::absolute($image), $product->images ?? [])),
            'options' => array_map(fn (array $combination): array => [
                'id' => (int) ($combination['id'] ?? 0),
                'quantity' => (int) ($combination['available_quantity'] ?? 0),
                'attributes' => array_map(fn (array $attribute): array => [
                    'group' => (string) ($attribute['group'] ?? ''),
                    'name' => (string) ($attribute['name'] ?? ''),
                ], $combination['attributes'] ?? []),
            ], $product->combinations ?? []),
            'mart_active' => (bool) $product->mart_active,
            'created_at' => $product->created_at?->toIso8601String(),
            'updated_at' => $product->updated_at?->toIso8601String(),
        ];
    }
}
