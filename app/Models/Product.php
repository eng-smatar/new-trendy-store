<?php

namespace App\Models;

use App\Services\ArabicText;
use App\Services\CheckoutException;
use App\Services\Pricing;
use App\Support\ImageUrl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
            'is_own' => 'boolean',
            'facebook' => 'boolean',
            'hidden' => 'boolean',
            'featured' => 'boolean',
            'removed_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $product) {
            // shortcut: Mart ids stay far below this floor; if Mart ever reaches it, move own products.
            $product->id ??= max((int) static::where('is_own', true)->max('id'), 999_999_999_999) + 1;
        });

        static::saving(function (self $product) {
            if ($product->is_own) {
                $product->prepareOwn();
            }

            $product->selling_price = Pricing::selling(
                (float) $product->cost_price,
                $product->public_price === null ? null : (float) $product->public_price,
                $product->price_override === null ? null : (float) $product->price_override,
            );
        });

        // A brand typed on a product is listed at once; Mart's arrive in bulk and are listed by brands:sync.
        static::saved(function (self $product) {
            if ($product->brand_name && ($product->wasRecentlyCreated || $product->wasChanged('brand_name')) && ! $product->brand()->exists()) {
                Brand::insertOrIgnore(['name' => $product->brand_name]);
            }
        });
    }

    /** What a Mart sync would have filled in, for a product the admin typed in. */
    private function prepareOwn(): void
    {
        $next = (int) max([0, ...array_column($this->combinations ?? [], 'id')]);
        $combinations = [];

        foreach ($this->combinations ?? [] as $c) {
            $combinations[] = [
                'id' => (int) ($c['id'] ?? ++$next),
                'available_quantity' => max(0, (int) ($c['available_quantity'] ?? 0)),
                'attributes' => $c['attributes'] ?? [],
            ];
        }

        $this->combinations = $combinations;
        $this->mart_active = true;
        $this->cover_image = ($this->images ?? [])[0] ?? null;

        if ($combinations) {
            $this->total_quantity = array_sum(array_column($combinations, 'available_quantity'));
        }

        $this->search_text = ArabicText::normalize(implode(' ', [
            $this->name, $this->reference, $this->brand_name, $this->category?->label(),
        ]));
    }

    /**
     * Take units of an own product out of stock. Call inside a transaction.
     *
     * @throws CheckoutException when there is not enough left
     */
    public static function takeStock(int $id, ?int $combinationId, int $quantity): void
    {
        $product = static::lockForUpdate()->findOrFail($id);

        if ($product->stock($combinationId) < $quantity) {
            throw new CheckoutException(__('store.not_enough_stock'));
        }

        if ($product->combinations) {
            $product->combinations = array_map(
                fn (array $c) => $c['id'] === $combinationId ? [...$c, 'available_quantity' => $c['available_quantity'] - $quantity] : $c,
                $product->combinations,
            );
        } else {
            $product->total_quantity -= $quantity;
        }

        $product->save();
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

    /** Tied by name: the Mart sync writes brand names, not ids. */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class, 'brand_name', 'name');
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
