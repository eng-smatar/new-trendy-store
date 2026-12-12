<?php

namespace App\Models;

use App\Services\Pricing;
use App\Support\ImageUrl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Product extends Model
{
    use HasFactory;

    public $incrementing = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'images' => 'array',
            'combinations' => 'array',
            'cost_price' => 'decimal:2',
            'public_price' => 'decimal:2',
            'price_override' => 'decimal:2',
            'selling_price' => 'decimal:2',
            'mart_active' => 'boolean',
            'hidden' => 'boolean',
            'featured' => 'boolean',
            'removed_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $product) {
            $product->selling_price = Pricing::selling(
                (float) $product->cost_price,
                $product->public_price === null ? null : (float) $product->public_price,
                $product->price_override === null ? null : (float) $product->price_override,
            );
        });
    }

    /**
     * Supplier HTML without scripts, and without style or class, which could lay text over the page.
     */
    public static function safeHtml(?string $html): string
    {
        // After sanitising, attributes are always double-quoted and quotes in text are encoded.
        return preg_replace('/\s(?:style|class)="[^"]*"/i', '', (string) str((string) $html)->sanitizeHtml());
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    /** Always a crawlable CDN URL, even for rows synced before the CDN switch. */
    protected function coverImage(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => ImageUrl::absolute($value),
        );
    }

    /** Could be ordered from Mart and the owner has not hidden it. */
    public function scopeSellable(Builder $query): void
    {
        // A zero price (Mart lists some at zero cost) would give the product away.
        $query->where('mart_active', true)->where('hidden', false)->whereNull('removed_at')->where('selling_price', '>', 0);
    }

    /** What shoppers see: sellable, in stock and within the listing filters in settings. */
    public function scopeVisible(Builder $query, bool $soldOutToo = false): void
    {
        $query->sellable();

        if (! $soldOutToo) {
            $query->where('total_quantity', '>', 0);
        }

        if (($minProfit = (float) Setting::get('listing_min_profit')) > 0) {
            // CAST: bound decimals arrive as text, which SQLite would not compare as numbers.
            $query->whereRaw('ROUND(selling_price - cost_price, 2) >= CAST(? AS DECIMAL(10,2))', [$minProfit]);
        }

        if (($categoryIds = Category::listedIds()) !== null) {
            $query->whereIn('category_id', $categoryIds);
        }
    }

    public function isSellable(): bool
    {
        return static::sellable()->whereKey($this->getKey())->exists();
    }

    public function isVisible(): bool
    {
        return static::visible()->whereKey($this->getKey())->exists();
    }

    public function combination(?int $id): ?array
    {
        return collect($this->combinations)->firstWhere('id', $id);
    }

    /** Units available for the product, or for one of its options. */
    public function stock(?int $combinationId = null): int
    {
        if (! $this->combinations) {
            return $combinationId === null ? max(0, (int) $this->total_quantity) : 0;
        }

        return max(0, (int) ($this->combination($combinationId)['available_quantity'] ?? 0));
    }

    public function optionLabel(?int $combinationId): ?string
    {
        $attributes = $this->combination($combinationId)['attributes'] ?? null;

        return $attributes ? collect($attributes)->map(fn ($a) => trim(($a['group'] ?? '').': '.($a['name'] ?? ''), ': '))->implode('، ') : null;
    }

    /** A short plain-text summary for search results and link previews. */
    public function metaDescription(): string
    {
        $html = static::safeHtml($this->description_short ?: $this->description);
        $text = html_entity_decode(preg_replace('/<[^>]*>/u', ' ', $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $text)));

        if ($text === '') {
            $text = __('store.product_meta', [
                'name' => $this->name,
                'category' => $this->category?->label() ?? __('store.all_products'),
                'store' => Setting::get('store_name'),
            ]);
        }

        return Str::limit($text, 160);
    }
}
