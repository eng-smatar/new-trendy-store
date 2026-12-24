<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

class Brand extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'brand_name', 'name');
    }

    public function logoUrl(): ?string
    {
        return $this->logo ? Storage::disk('public')->url($this->logo) : null;
    }

    /** A row for every brand name the products use. Brands are never typed in here: they come with the products. */
    public static function sync(): void
    {
        $known = static::pluck('name')->map(fn (string $name) => mb_strtolower($name))->flip();

        static::insertOrIgnore(Product::whereNotNull('brand_name')->where('brand_name', '!=', '')->distinct()->pluck('brand_name')
            ->reject(fn (string $name) => $known->has(mb_strtolower($name)))
            ->unique(fn (string $name) => mb_strtolower($name))
            ->map(fn (string $name) => ['name' => $name])->values()->all());
    }

    /**
     * Brands that have products shoppers can see, the fullest first.
     *
     * @return Collection<int, array{brand: self, products: int}>
     */
    public static function tiles(): Collection
    {
        $counts = [];

        foreach (Product::visible()->whereNotNull('brand_name')->selectRaw('brand_name, count(*) as products')->groupBy('brand_name')->pluck('products', 'brand_name') as $name => $products) {
            $counts[mb_strtolower($name)] = ($counts[mb_strtolower($name)] ?? 0) + $products;
        }

        return static::all()->map(fn (self $brand) => ['brand' => $brand, 'products' => (int) ($counts[mb_strtolower($brand->name)] ?? 0)])
            ->where('products', '>', 0)->sortByDesc('products')->values();
    }
}
