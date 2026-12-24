<?php

namespace App\Livewire;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Services\ArabicText;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('components.layouts.store')]
class Catalog extends Component
{
    use WithPagination;

    #[Locked]
    public ?int $categoryId = null;

    #[Locked]
    public ?int $brandId = null;

    /** The brand picked in the filters (a brand id). */
    #[Url]
    public string $brand = '';

    #[Url]
    public string $q = '';

    #[Url]
    public string $min = '';

    #[Url]
    public string $max = '';

    #[Url]
    public string $sort = 'newest';

    public function mount(?int $id = null): void
    {
        // The same listing serves /categories/{id} and /brands/{id}.
        if (request()->is('brands/*')) {
            $this->brandId = Brand::findOrFail($id)->id;
        } else {
            $this->categoryId = $id === null ? null : Category::findOrFail($id)->id;
        }
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    public function render()
    {
        $category = $this->categoryId ? Category::find($this->categoryId) : null;
        $page = $this->brandId ? Brand::find($this->brandId) : null;
        $brand = $page ?? (ctype_digit($this->brand) ? Brand::find((int) $this->brand) : null);
        $words = array_filter(explode(' ', ArabicText::normalize(mb_substr($this->q, 0, 100))), 'strlen');

        $arabicCategories = $words ? Category::arabicSearchIndex() : collect();

        $inCategory = fn () => Product::visible()->when($category, fn ($query) => $query->whereIn('category_id', $category->branchIds()));

        $products = $inCategory()
            ->when($brand, fn ($query) => $query->where('brand_name', $brand->name))
            ->where(function ($query) use ($words, $arabicCategories) {
                // Every word must match the product text or its category's Arabic name.
                foreach ($words as $word) {
                    $categoryIds = $arabicCategories->filter(fn (string $names) => str_contains($names, $word))->keys();

                    $query->where(fn ($match) => $match
                        ->where('search_text', 'like', '%'.addcslashes($word, '%_\\').'%')
                        ->orWhereIn('category_id', $categoryIds));
                }
            })
            ->when(is_numeric($this->min), fn ($query) => $query->where('selling_price', '>=', (float) $this->min))
            ->when(is_numeric($this->max), fn ($query) => $query->where('selling_price', '<=', (float) $this->max));

        match ($this->sort) {
            'price_asc' => $products->orderBy('selling_price'),
            'price_desc' => $products->orderByDesc('selling_price'),
            default => $products,
        };

        $products = $products->orderByDesc('id')->paginate(24);

        return view('livewire.catalog', [
            'category' => $category,
            'subcategories' => $category
                ? Category::listed()->where('parent_path', $category->name)->orderBy('name')->get()
                : collect(),
            // The brands to pick from are those with products in this listing; a brand's own page has no picker.
            'brands' => $page ? collect() : Brand::whereIn('name', $inCategory()->whereNotNull('brand_name')->distinct()->pluck('brand_name'))->orderBy('name')->get(),
            'page' => $page,
            'products' => $products,
        ])->title($page?->name ?? $category?->label() ?? ($this->q !== '' ? __('store.results_for', ['q' => $this->q]) : __('store.all_products')))
            ->layoutData($this->seoData($category, $page, $products->total()));
    }

    /** Meta tags and structured data for the listing; filtered or sorted views stay out of the index. */
    private function seoData(?Category $category, ?Brand $brand, int $total): array
    {
        $filtered = $this->q !== '' || $this->min !== '' || $this->max !== '' || $this->brand !== '';
        $base = match (true) {
            $brand !== null => url('/brands/'.$brand->id),
            $category !== null => url('/categories/'.$category->id),
            default => url('/search'),
        };
        $page = max(1, (int) $this->getPage());

        $description = match (true) {
            $this->q !== '' => __('store.search_meta', ['q' => $this->q, 'store' => Setting::get('store_name')]),
            $brand !== null => __('store.brand_meta', ['brand' => $brand->name, 'count' => number_format($total), 'store' => Setting::get('store_name')]),
            $category !== null => __('store.category_meta', [
                'category' => $category->label(),
                'count' => number_format($total),
                'store' => Setting::get('store_name'),
            ]),
            default => __('store.all_products_meta', ['count' => number_format($total), 'store' => Setting::get('store_name')]),
        };

        $name = $brand?->name ?? $category?->label() ?? __('store.all_products');
        $structuredData = [];

        if (! $filtered) {
            $crumbs = [
                ['@type' => 'ListItem', 'position' => 1, 'name' => __('store.home'), 'item' => url('/')],
                ['@type' => 'ListItem', 'position' => 2, 'name' => $name, 'item' => $base],
            ];

            $structuredData = [
                [
                    '@context' => 'https://schema.org',
                    '@type' => 'CollectionPage',
                    'name' => $name,
                    'url' => $base,
                    'description' => $description,
                    'inLanguage' => 'ar',
                ],
                ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $crumbs],
            ];
        }

        return [
            'metaDescription' => $description,
            'canonical' => $filtered ? $base : $base.($page > 1 ? '?page='.$page : ''),
            'robots' => $filtered || $total === 0 ? 'noindex, follow' : 'index, follow, max-image-preview:large, max-snippet:-1',
            'structuredData' => $structuredData,
        ];
    }
}
