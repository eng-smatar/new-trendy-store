<?php

namespace App\Livewire;

use App\Services\Cart;
use Livewire\Attributes\On;
use Livewire\Component;

class CartBadge extends Component
{
    /** True on the phone tab bar, where only the count shows. */
    public bool $tab = false;

    #[On('cart-updated')]
    public function refresh(): void {}

    public function render(Cart $cart)
    {
        return view('livewire.cart-badge', ['count' => $cart->count()]);
    }
}
