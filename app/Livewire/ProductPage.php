<?php

namespace App\Livewire;

use App\Models\Product;
use App\Services\Cart;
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
    }

    public function render()
    {
        $product = Product::visible(soldOutToo: true)->findOrFail($this->productId);
        $images = $product->combination($this->combinationId)['images'] ?? [];

        return view('livewire.product-page', [
            'product' => $product,
            'images' => array_values(array_filter($images ?: ($product->images ?: [$product->cover_image]))),
            'stock' => $product->stock($this->combinationId),
            'related' => $product->category_id
                ? Product::visible()->where('category_id', $product->category_id)->where('id', '!=', $product->id)
                    ->orderByDesc('id')->limit(4)->get()
                : collect(),
        ])->title($product->name);
    }
}
