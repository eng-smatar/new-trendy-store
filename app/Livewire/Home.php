<?php

namespace App\Livewire;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Support\ImageUrl;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('components.layouts.store')]
class Home extends Component
{
    /** Five random products, kept for the period set in settings (0 = new on every visit). */
    private function slides(): Collection
    {
        $buyable = fn () => Product::visible()->whereNotNull('cover_image');
        $pick = fn () => $buyable()->inRandomOrder()->limit(5)->pluck('id')->all();
        $hours = (int) Setting::get('slider_cache_hours');
        $ids = $hours > 0 ? Cache::remember('home.slides', now()->addHours($hours), $pick) : $pick();

        // Only ids are cached, so price and availability are always current.
        $slides = $buyable()->findMany($ids);

        if ($slides->isEmpty()) {
            Cache::forget('home.slides');
            $slides = $buyable()->findMany($ids = $pick());
        }

        return $slides->sortBy(fn (Product $product) => array_search($product->id, $ids))->values();
    }

    public function render()
    {
        $arrivals = Product::visible()->orderByDesc('id')->limit(12)->get();
        $home = url('/');
        $storeName = Setting::get('store_name');

        $structuredData = [
            [
                '@context' => 'https://schema.org',
                '@type' => 'Organization',
                '@id' => $home.'#organization',
                'name' => $storeName,
                'url' => $home,
                'logo' => ImageUrl::absolute(Setting::logoUrl()),
                'sameAs' => collect((array) Setting::get('social_links'))->pluck('url')->filter()->values()->all(),
            ],
            [
                '@context' => 'https://schema.org',
                '@type' => 'WebSite',
                '@id' => $home.'#website',
                'name' => $storeName,
                'url' => $home,
                'inLanguage' => 'ar',
                'publisher' => ['@id' => $home.'#organization'],
                'potentialAction' => [
                    '@type' => 'SearchAction',
                    'target' => ['@type' => 'EntryPoint', 'urlTemplate' => url('/search').'?q={search_term_string}'],
                    'query-input' => 'required name=search_term_string',
                ],
            ],
        ];

        return view('livewire.home', [
            'announcement' => Setting::get('announcement'),
            'slides' => $this->slides(),
            'categories' => Category::tiles($arrivals->modelKeys()),
            'brands' => Brand::tiles(),
            'featured' => Product::visible()->where('featured', true)->orderByDesc('id')->limit(8)->get(),
            'arrivals' => $arrivals,
        ])->layoutData([
            'canonical' => $home,
            'structuredData' => $structuredData,
        ]);
    }
}
