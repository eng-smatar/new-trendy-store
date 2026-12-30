<?php

namespace App\Livewire;

use App\Models\Product;
use App\Models\Setting;
use App\Services\Cart;
use App\Services\FacebookFeed;
use App\Support\ImageUrl;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('components.layouts.store')]
class ProductPage extends Component
{
    #[Locked]
    public int $productId;

    public ?int $combinationId = null;

    public int $quantity = 1;

    public string $message = '';

    public function mount(int $id): void
    {
        // Mart asks to keep a sold-out product's page live; it only leaves the listings.
        $product = Product::visible(soldOutToo: true)->findOrFail($id);
        $this->productId = $product->id;
        $this->combinationId = collect($product->combinations)->firstWhere('available_quantity', '>', 0)['id']
            ?? $product->combinations[0]['id'] ?? null;
    }

    public function addToCart(Cart $cart): void
    {
        $product = Product::visible(soldOutToo: true)->findOrFail($this->productId);
        $inCart = $cart->raw()[$product->id.':'.$this->combinationId] ?? 0;
        $quantity = max(1, $this->quantity);

        if ($product->stock($this->combinationId) < $inCart + $quantity) {
            $this->message = __('store.not_enough_stock');

            return;
        }

        $cart->add($product->id, $this->combinationId, $quantity);
        $this->message = '';
        $this->dispatch('cart-updated');
        $this->dispatch('toast', message: __('store.added'));
        $this->dispatch('pixel', name: 'AddToCart', data: [
            'content_ids' => [$id = FacebookFeed::id($product->id, $this->combinationId)],
            'content_type' => 'product',
            'contents' => [['id' => $id, 'quantity' => $quantity, 'item_price' => (float) $product->selling_price]],
            'value' => round($product->selling_price * $quantity, 2),
            'currency' => 'ILS',
        ]);
    }

    public function render()
    {
        $product = Product::visible(soldOutToo: true)->findOrFail($this->productId);
        $images = $product->combination($this->combinationId)['images'] ?? [];
        $images = array_values(array_filter($images ?: ($product->images ?: [$product->cover_image])));
        $images = array_map(fn (?string $image) => ImageUrl::absolute($image), $images);
        $stock = $product->stock($this->combinationId);

        $url = url('/products/'.$product->id);
        $description = $product->metaDescription();
        $shareImage = ImageUrl::absolute($product->cover_image ?: ($images[0] ?? null));
        $absolute = fn (?string $url) => ImageUrl::absolute($url);

        $productImages = collect($product->images ?: $images)
            ->filter()->map($absolute)->unique()->take(8)->values()->all();

        $breadcrumbs = [['@type' => 'ListItem', 'position' => 1, 'name' => __('store.home'), 'item' => url('/')]];

        if ($product->category) {
            $breadcrumbs[] = [
                '@type' => 'ListItem', 'position' => 2,
                'name' => $product->category->label(), 'item' => url('/categories/'.$product->category->id),
            ];
        }

        $breadcrumbs[] = [
            '@type' => 'ListItem', 'position' => count($breadcrumbs) + 1,
            'name' => $product->name, 'item' => $url,
        ];

        $structuredData = [
            [
                '@context' => 'https://schema.org',
                '@type' => 'Product',
                'name' => $product->name,
                'url' => $url,
                'sku' => $product->reference ?: (string) $product->id,
                'description' => $description,
                'image' => $productImages,
                'brand' => ['@type' => 'Brand', 'name' => $product->brand_name ?: Setting::get('store_name')],
                'offers' => [
                    '@type' => 'Offer',
                    'url' => $url,
                    'priceCurrency' => 'ILS',
                    'price' => number_format((float) $product->selling_price, 2, '.', ''),
                    'availability' => $stock > 0 ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
                    'itemCondition' => 'https://schema.org/NewCondition',
                    'seller' => ['@type' => 'Organization', 'name' => Setting::get('store_name')],
                ],
            ],
            [
                '@context' => 'https://schema.org',
                '@type' => 'BreadcrumbList',
                'itemListElement' => $breadcrumbs,
            ],
        ];

        return view('livewire.product-page', [
            'product' => $product,
            'images' => $images,
            'stock' => $stock,
            'related' => $product->category_id
                ? Product::visible()->where('category_id', $product->category_id)->where('id', '!=', $product->id)
                    ->orderByDesc('id')->limit(4)->get()
                : collect(),
        ])->title($product->name)->layoutData([
            'metaDescription' => $description,
            'image' => $shareImage,
            'imageAlt' => $product->name,
            'type' => 'product',
            'canonical' => $url,
            'price' => number_format((float) $product->selling_price, 2, '.', ''),
            'availability' => $stock > 0 ? 'instock' : 'out of stock',
            'structuredData' => $structuredData,
            // With options the feed lists each one under the product's id as its group.
            'pixelEvents' => [['ViewContent', [
                'content_ids' => [(string) $product->id],
                'content_type' => $product->combinations ? 'product_group' : 'product',
                'content_name' => $product->name,
                'value' => (float) $product->selling_price,
                'currency' => 'ILS',
            ]]],
        ]);
    }
}
