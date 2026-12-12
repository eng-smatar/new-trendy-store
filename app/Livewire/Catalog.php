<?php

namespace App\Livewire;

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
        $this->categoryId = $id === null ? null : Category::findOrFail($id)->id;
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    public function render()
    {
        $category = $this->categoryId ? Category::find($this->categoryId) : null;
        $words = array_filter(explode(' ', ArabicText::normalize(mb_substr($this->q, 0, 100))), 'strlen');

        $arabicCategories = $words ? Category::arabicSearchIndex() : collect();

        $products = Product::visible()
            ->when($category, fn ($query) => $query->whereIn('category_id', $category->branchIds()))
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
            'products' => $products,
        ])->title($category?->label() ?? ($this->q !== '' ? __('store.results_for', ['q' => $this->q]) : __('store.all_products')))
            ->layoutData($this->seoData($category, $products->total()));
    }

    /** Meta tags and structured data for the listing; filtered or sorted views stay out of the index. */
    private function seoData(?Category $category, int $total): array
    {
        $filtered = $this->q !== '' || $this->min !== '' || $this->max !== '';
        $base = $category ? url('/categories/'.$category->id) : url('/search');
        $page = max(1, (int) $this->getPage());

        $description = match (true) {
            $this->q !== '' => __('store.search_meta', ['q' => $this->q, 'store' => Setting::get('store_name')]),
            $category !== null => __('store.category_meta', [
                'category' => $category->label(),
                'count' => number_format($total),
                'store' => Setting::get('store_name'),
            ]),
            default => __('store.all_products_meta', ['count' => number_format($total), 'store' => Setting::get('store_name')]),
        };

        $name = $category?->label() ?? __('store.all_products');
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
