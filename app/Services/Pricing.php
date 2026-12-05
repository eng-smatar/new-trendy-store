<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class Pricing
{
    /** The admin's own price, else Mart's public price. Never below cost. */
    public static function selling(float $cost, ?float $public, ?float $override = null): float
    {
        // An override the cost has overtaken would lose money: fall back to Mart's price.
        return $override !== null && $override >= $cost
            ? $override
            : max($cost, $public ?? $cost);
    }

    /** Re-price the whole catalogue from what is stored. */
    public static function recalculate(): void
    {
        DB::table('products')->update(['selling_price' => DB::raw(
            'CASE WHEN price_override IS NOT NULL AND price_override >= cost_price THEN price_override '
            .'WHEN public_price > cost_price THEN public_price ELSE cost_price END',
        )]);
    }
}
