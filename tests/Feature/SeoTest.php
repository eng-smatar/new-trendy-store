<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeoTest extends TestCase
{
    use RefreshDatabase;

    public function test_product_page_shares_the_product_image_and_schema(): void
    {
        Category::create(['id' => 5, 'name' => 'clothing > shoes']);
        Product::factory()->create([
            'id' => 122359,
            'name' => 'Adidas Runfalcon',
            'reference' => 'REF-1',
            'brand_name' => 'adidas',
            'category_id' => 5,
            'cover_image' => 'https://cdn.mart.ps/one.jpg',
            'images' => ['https://cdn.mart.ps/one.jpg', 'https://cdn.mart.ps/two.jpg'],
            'description_short' => '<p>حذاء مريح للجري اليومي</p>',
        ]);

        $this->get('/products/122359')->assertOk()
            ->assertSee('<meta property="og:image" content="https://cdn.mart.ps/one.jpg">', false)
            ->assertSee('<meta property="og:type" content="product">', false)
            ->assertSee('<meta property="og:image:alt" content="Adidas Runfalcon">', false)
            ->assertSee('<meta name="description" content="حذاء مريح للجري اليومي">', false)
            ->assertSee('<link rel="canonical" href="'.url('/products/122359').'">', false)
            ->assertSee('<meta property="product:price:amount" content="120.00">', false)
            ->assertSee('"@type":"Product"', false)
            ->assertSee('"sku":"REF-1"', false)
            ->assertSee('"availability":"https://schema.org/InStock"', false)
            ->assertSee('"@type":"BreadcrumbList"', false);
    }

    public function test_product_without_cover_shares_its_first_image(): void
    {
        Product::factory()->create([
            'id' => 99,
            'cover_image' => null,
            'images' => ['https://cdn.mart.ps/second.jpg'],
        ]);

        $this->get('/products/99')->assertOk()
            ->assertSee('<meta property="og:image" content="https://cdn.mart.ps/second.jpg">', false);
    }

    public function test_product_sharing_image_is_cdn_hosted_and_percent_encoded(): void
    {
        Product::factory()->create([
            'id' => 101,
            'cover_image' => 'https://sandbox.mart.ps/1-thickbox_default/عطر.jpg',
            'images' => [],
        ]);

        $encoded = 'https://cdn.mart.ps/1-thickbox_default/%D8%B9%D8%B7%D8%B1.jpg';

        $this->get('/products/101')->assertOk()
            ->assertSee('<meta property="og:image" content="'.$encoded.'">', false)
            ->assertSee('"image":["'.$encoded.'"]', false)
            ->assertDontSee('sandbox.mart.ps');
    }

    public function test_product_description_is_plain_text_and_leaves_out_scripts(): void
    {
        Product::factory()->create([
            'id' => 100,
            'description_short' => '<p>وصف</p><script>alert(1)</script>',
        ]);

        $this->get('/products/100')->assertOk()
            ->assertSee('<meta name="description" content="وصف">', false)
            ->assertDontSee('alert(1)');
    }

    public function test_filtered_listings_are_noindex_but_clean_pages_are_indexable(): void
    {
        Category::create(['id' => 5, 'name' => 'clothing > shoes']);
        Product::factory()->create(['id' => 1, 'name' => 'Oud', 'category_id' => 5]);

        $this->get('/search')->assertOk()
            ->assertSee('<meta name="robots" content="index, follow', false);

        $this->get('/search?q=oud')->assertOk()
            ->assertSee('<meta name="robots" content="noindex, follow">', false);

        $this->get('/categories/5')->assertOk()
            ->assertSee('<meta name="robots" content="index, follow', false)
            ->assertSee('<link rel="canonical" href="'.url('/categories/5').'">', false)
            ->assertSee('"@type":"CollectionPage"', false);
    }

    public function test_sitemap_lists_indexable_urls_and_product_images(): void
    {
        Category::create(['id' => 5, 'name' => 'clothing > shoes']);
        Category::create(['id' => 6, 'name' => 'empty']);
        Product::factory()->create(['id' => 1, 'cover_image' => 'https://cdn.mart.ps/one.jpg', 'category_id' => 5]);
        Setting::set('page_about', '<p>من نحن</p>');
        Setting::set('page_privacy', '<p></p>');

        $response = $this->get('/sitemap.xml')->assertOk()
            ->assertHeader('Content-Type', 'application/xml; charset=UTF-8');

        $sitemap = $response->streamedContent();

        $this->assertStringContainsString('<loc>'.url('/products/1').'</loc>', $sitemap);
        $this->assertStringContainsString('<loc>'.url('/categories/5').'</loc>', $sitemap);
        $this->assertStringContainsString('<loc>'.url('/pages/about').'</loc>', $sitemap);
        $this->assertStringContainsString('<image:loc>https://cdn.mart.ps/one.jpg</image:loc>', $sitemap);
        $this->assertStringNotContainsString(url('/pages/privacy'), $sitemap);
        $this->assertStringNotContainsString(url('/categories/6'), $sitemap);
    }

    public function test_robots_points_search_engines_to_the_sitemap(): void
    {
        $this->get('/robots.txt')->assertOk()
            ->assertSee('Sitemap: '.url('/sitemap.xml'))->assertSee('Disallow: /admin');
    }

    public function test_cart_and_tracking_pages_stay_out_of_the_index(): void
    {
        $this->get('/cart')->assertOk()->assertSee('<meta name="robots" content="noindex, nofollow">', false);
        $this->get('/track')->assertOk()->assertSee('<meta name="robots" content="noindex, nofollow">', false);
    }
}
