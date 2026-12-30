<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Setting;
use App\Support\ImageUrl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/** The product list Facebook (Meta Commerce Manager) reads on a schedule: the chosen products, one line per option. */
class FacebookFeed
{
    public const COLUMNS = [
        'id', 'item_group_id', 'title', 'description', 'availability', 'condition', 'price', 'link',
        'image_link', 'additional_image_link', 'brand', 'product_type', 'color', 'size', 'additional_variant_attribute',
    ];

    /** The secret in the feed address, made the first time it is needed. */
    public static function key(): string
    {
        if (! $key = Setting::get('facebook_feed_key')) {
            Setting::set('facebook_feed_key', $key = Str::random(40));
        }

        return $key;
    }

    public static function url(): string
    {
        return url('/feeds/facebook/'.self::key().'.csv');
    }

    /** A catalogue item's id, as the feed lists it and as the pixel's events must name it. */
    public static function id(int $productId, ?int $combinationId = null): string
    {
        return $combinationId ? $productId.'-'.$combinationId : (string) $productId;
    }

    /** Chosen products that shoppers can buy now: a sold-out one leaves the feed, and Facebook removes it. */
    public static function products(): Builder
    {
        return Product::visible()->where('facebook', true);
    }

    /** @return array<int, array<string, string>> one line for the product, or one per option that is in stock */
    public static function lines(Product $product): array
    {
        $images = fn (?array $own) => array_values(array_unique(array_filter(array_map(
            ImageUrl::absolute(...), $own ?: ($product->images ?: [$product->cover_image]),
        ))));
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['<br', '</p>'], [' <br', ' </p>'], (string) ($product->description ?: $product->description_short))), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        $base = [
            'item_group_id' => '',
            'title' => Str::limit($product->name, 197),
            'description' => Str::limit($text !== '' ? $text : $product->name, 4997),
            'condition' => 'new',
            'price' => number_format((float) $product->selling_price, 2, '.', '').' ILS',
            'link' => url('/products/'.$product->id),
            'brand' => Str::limit($product->brand_name ?: (Setting::get('facebook_default_brand') ?: Setting::get('store_name')), 97),
            'product_type' => (string) $product->category?->name,
            'color' => '', 'size' => '', 'additional_variant_attribute' => '',
        ];

        $line = function (string $id, int $stock, array $pictures, array $extra = []) use ($base) {
            return array_merge(array_fill_keys(self::COLUMNS, ''), $base, [
                'id' => $id,
                'availability' => $stock > 0 ? 'in stock' : 'out of stock',
                'image_link' => $pictures[0] ?? '',
                'additional_image_link' => implode(',', array_slice($pictures, 1, 20)),
            ], $extra);
        };

        if (! $product->combinations) {
            return [$line((string) $product->id, $product->stock(), $images(null))];
        }

        return array_map(function (array $c) use ($product, $line, $images) {
            $extra = ['item_group_id' => (string) $product->id];
            $other = [];

            // Facebook knows colour and size by name; anything else goes in as "label:value".
            foreach ($c['attributes'] ?? [] as $a) {
                $group = ArabicText::normalize($a['group'] ?? '');
                $field = match (true) {
                    (bool) preg_match('/لون|colou?r/u', $group) => 'color',
                    (bool) preg_match('/مقاس|قياس|حجم|size/u', $group) => 'size',
                    default => null,
                };
                $field ? $extra[$field] = (string) ($a['name'] ?? '') : $other[] = ($a['group'] ?? '').':'.($a['name'] ?? '');
            }

            return $line(self::id($product->id, $c['id']), $product->stock($c['id']), $images($c['images'] ?? null), $extra + ['additional_variant_attribute' => implode(',', $other)]);
        }, array_values(array_filter($product->combinations, fn (array $c) => $product->stock($c['id']) > 0)));
    }
}
