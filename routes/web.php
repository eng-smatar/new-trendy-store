<?php

use App\Livewire\CartPage;
use App\Livewire\Catalog;
use App\Livewire\CheckoutPage;
use App\Livewire\Home;
use App\Livewire\ProductPage;
use App\Livewire\TrackOrder;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Services\FacebookFeed;
use Illuminate\Support\Facades\Route;

Route::get('/robots.txt', fn () => response(
    "User-agent: *\nAllow: /\nDisallow: /admin\n\nSitemap: ".url('/sitemap.xml')."\n",
    200,
    ['Content-Type' => 'text/plain; charset=UTF-8'],
));

Route::get('/sitemap.xml', function () {
    return response()->stream(function () {
        $xml = fn (?string $value) => htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $line = fn (string $loc, ?string $lastmod = null, ?string $image = null, string $changefreq = 'weekly', string $priority = '0.6') => implode('', array_filter([
            "  <url>\n    <loc>{$xml($loc)}</loc>\n",
            $lastmod ? "    <lastmod>{$xml($lastmod)}</lastmod>\n" : null,
            $image ? "    <image:image>\n      <image:loc>{$xml($image)}</image:loc>\n    </image:image>\n" : null,
            "    <changefreq>{$changefreq}</changefreq>\n    <priority>{$priority}</priority>\n  </url>\n",
        ]));

        echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        echo "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\" xmlns:image=\"http://www.google.com/schemas/sitemap-image/1.1\">\n";

        echo $line(url('/'), null, null, 'daily', '1.0');
        echo $line(url('/search'), null, null, 'daily', '0.9');
        echo $line(url('/categories'), null, null, 'weekly', '0.8');
        echo $line(url('/brands'), null, null, 'weekly', '0.7');

        foreach (Brand::tiles() as $tile) {
            echo $line(url('/brands/'.$tile['brand']->id), null, $tile['brand']->logoUrl(), 'weekly', '0.6');
        }

        // An empty policy page only says "coming soon", so it stays out of the index.
        foreach (['about', 'delivery', 'privacy', 'terms'] as $page) {
            $html = str((string) Setting::get("page_$page"))->sanitizeHtml();
            $text = trim(str_replace("\u{00A0}", ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if ($text !== '') {
                echo $line(url('/pages/'.$page), null, null, 'monthly', '0.3');
            }
        }

        // Only categories that actually hold visible products, including their ancestors.
        $listed = Category::listed()->get(['id', 'name'])->keyBy('name');
        $productCategories = Category::whereIn(
            'id',
            Product::visible()->whereNotNull('category_id')->distinct()->pluck('category_id'),
        )->get(['id', 'name'])->flatMap(function (Category $category) use ($listed) {
            $parts = explode(' > ', $category->name);
            $ids = [];

            foreach (array_keys($parts) as $i) {
                $path = implode(' > ', array_slice($parts, 0, $i + 1));

                if ($listed->has($path)) {
                    $ids[] = $listed[$path]->id;
                }
            }

            return $ids;
        })->unique()->sort()->values();

        foreach ($productCategories as $id) {
            echo $line(url('/categories/'.$id), null, null, 'weekly', '0.7');
        }

        $absolute = fn (?string $url) => $url ? (preg_match('#^https?://#i', $url) ? $url : url($url)) : null;

        Product::visible(soldOutToo: true)->select(['id', 'cover_image', 'updated_at'])->orderBy('id')
            ->chunkById(1000, function ($products) use ($line, $absolute) {
                foreach ($products as $product) {
                    echo $line(url('/products/'.$product->id), $product->updated_at?->toAtomString(), $absolute($product->cover_image), 'weekly', '0.8');
                }
            });

        echo "</urlset>\n";
    }, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
})->name('sitemap');

// Read by Facebook on a schedule. The key in the address keeps the catalogue from anyone else.
Route::get('/feeds/facebook/{key}.csv', function (string $key) {
    abort_unless(Setting::get('facebook_enabled') && hash_equals(FacebookFeed::key(), $key), 404);
    Setting::set('facebook_fetched_at', now()->toIso8601String());

    return response()->streamDownload(function () {
        $out = fopen('php://output', 'w');
        fputcsv($out, FacebookFeed::COLUMNS);

        // lazyById: the whole catalogue may be chosen, and it must not be held in memory.
        foreach (FacebookFeed::products()->with('category')->lazyById(500) as $product) {
            foreach (FacebookFeed::lines($product) as $line) {
                fputcsv($out, $line);
            }
        }

        fclose($out);
    }, 'facebook.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
})->middleware('throttle:30,1');

Route::livewire('/', Home::class);
Route::livewire('/search', Catalog::class);
Route::get('/categories', fn () => view('categories', ['tiles' => Category::tiles()]));
Route::livewire('/categories/{id}', Catalog::class)->whereNumber('id');
Route::get('/brands', fn () => view('brands', ['tiles' => Brand::tiles()]));
Route::livewire('/brands/{id}', Catalog::class)->whereNumber('id');
Route::livewire('/products/{id}', ProductPage::class)->whereNumber('id');
Route::livewire('/cart', CartPage::class);
Route::livewire('/checkout', CheckoutPage::class);
Route::livewire('/track', TrackOrder::class);

Route::get('/pages/{page}', fn (string $page) => view('page', ['page' => $page, 'body' => Setting::get("page_$page")]))
    ->whereIn('page', ['about', 'delivery', 'privacy', 'terms']);

Route::get('/orders/{reference}/done', function (string $reference) {
    // An order placed with products from two sources comes back as several; the others ride along.
    $references = array_values(array_unique([$reference, ...array_map('strval', (array) request('with'))]));
    abort_unless(! array_diff($references, session('placed_orders', [])), 404);

    $orders = Order::whereIn('reference', $references)->with('items')->orderBy('id')->get();
    $contents = $orders->flatMap->items->map(fn ($item) => [
        'id' => FacebookFeed::id($item->product_id, $item->combination_id), 'quantity' => $item->quantity, 'item_price' => (float) $item->unit_price,
    ])->values();

    return view('order-done', ['orders' => $orders, 'purchase' => ['Purchase', [
        'content_ids' => $contents->pluck('id')->unique()->values(),
        'content_type' => 'product',
        'contents' => $contents,
        'num_items' => $contents->sum('quantity'),
        'value' => round($orders->sum('customer_total'), 2),
        'currency' => 'ILS',
    ], $orders->pluck('reference')->implode('+')]]); // the reference stops a reload from counting the purchase twice
});
