<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Livewire\ProductPage;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\FacebookFeed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class FacebookFeedTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<int, array<string, string>> the feed's lines, keyed by column */
    private function feed(): array
    {
        $rows = array_map('str_getcsv', array_filter(explode("\n", $this->get(FacebookFeed::url())->assertOk()->streamedContent())));
        $head = array_shift($rows);

        return array_map(fn (array $row) => array_combine($head, $row), $rows);
    }

    public function test_only_chosen_products_that_shoppers_can_see_are_sent(): void
    {
        Setting::set('facebook_enabled', true);
        $chosen = Product::factory()->create(['facebook' => true, 'name' => 'ساعة', 'brand_name' => null,
            'description' => '<p>وصف <b>جميل</b></p><p>سطر</p>', 'images' => ['https://cdn.example.com/a.jpg', 'own-products/b.png']]);
        Product::factory()->create(['facebook' => true, 'total_quantity' => 0]);
        Product::factory()->create(['facebook' => false]);
        Product::factory()->create(['facebook' => true, 'hidden' => true]);

        $lines = collect($this->feed())->keyBy('id');

        $this->assertEquals([$chosen->id], $lines->keys()->all()); // the sold-out one is left out
        $line = $lines[(string) $chosen->id];
        $this->assertSame(['ساعة', 'وصف جميل سطر', 'in stock', 'new', '120.00 ILS'], [$line['title'], $line['description'], $line['availability'], $line['condition'], $line['price']]);
        $this->assertSame(url('/products/'.$chosen->id), $line['link']);
        $this->assertSame('https://cdn.example.com/a.jpg', $line['image_link']);
        $this->assertStringEndsWith('/storage/own-products/b.png', $line['additional_image_link']);
        $this->assertSame(Setting::get('store_name'), $line['brand']); // no brand of its own
        $this->assertNotNull(Setting::get('facebook_fetched_at'));
    }

    public function test_options_become_grouped_lines(): void
    {
        Setting::set('facebook_enabled', true);
        Setting::set('facebook_default_brand', 'Trendy');
        $product = Product::factory()->create(['facebook' => true, 'combinations' => [
            ['id' => 1, 'available_quantity' => 2, 'attributes' => [['group' => 'اللون', 'name' => 'أحمر'], ['group' => 'المقاس', 'name' => '40']]],
            ['id' => 2, 'available_quantity' => 1, 'attributes' => [['group' => 'الخامة', 'name' => 'جلد']]],
            ['id' => 3, 'available_quantity' => 0, 'attributes' => [['group' => 'اللون', 'name' => 'أزرق']]],
        ]]);

        $this->assertCount(2, $lines = $this->feed()); // the sold-out option is left out
        [$first, $second] = $lines;

        $this->assertSame([$product->id.'-1', (string) $product->id, 'أحمر', '40', 'in stock', 'Trendy'], [$first['id'], $first['item_group_id'], $first['color'], $first['size'], $first['availability'], $first['brand']]);
        $this->assertSame([$product->id.'-2', 'الخامة:جلد', 'in stock'], [$second['id'], $second['additional_variant_attribute'], $second['availability']]);
    }

    public function test_the_feed_needs_the_key_and_the_switch(): void
    {
        Product::factory()->create(['facebook' => true]);
        $url = FacebookFeed::url();

        $this->get($url)->assertNotFound(); // switched off
        Setting::set('facebook_enabled', true);
        $this->get(url('/feeds/facebook/wrong.csv'))->assertNotFound();
        $this->get($url)->assertOk();
    }

    public function test_the_admin_chooses_products_and_can_replace_the_link(): void
    {
        $this->actingAs(User::factory()->create());
        $products = Product::factory()->count(2)->create();

        Livewire::test(ListProducts::class)->callTableBulkAction('facebook_on', $products);
        $this->assertSame(2, Product::where('facebook', true)->count());
        Livewire::test(ListProducts::class)->callTableBulkAction('facebook_off', $products->take(1));
        $this->assertSame(1, Product::where('facebook', true)->count());

        $old = FacebookFeed::url();
        Livewire::test(ManageSettings::class)->assertSet('data.facebook_feed_url', $old)
            ->set('data.facebook_enabled', true)->call('save')->assertHasNoFormErrors()
            ->callFormComponentAction('facebook_feed_url', 'facebook_new_key');

        Setting::flush();
        $this->assertNotSame($old, FacebookFeed::url());
        $this->get($old)->assertNotFound();
        $this->get(FacebookFeed::url())->assertOk();
    }

    public function test_the_pixel_names_products_by_their_feed_ids(): void
    {
        Setting::set('facebook_enabled', true);
        $plain = Product::factory()->create(['facebook' => true]);
        $withOptions = Product::factory()->create(['facebook' => true, 'combinations' => [['id' => 7, 'available_quantity' => 2, 'attributes' => []]]]);
        $feedIds = array_column($this->feed(), 'id');

        $this->get('/products/'.$plain->id)->assertSee('pixel(...["ViewContent",{"content_ids":["'.$plain->id.'"],"content_type":"product",', false);
        $this->get('/products/'.$withOptions->id)->assertSee('"content_ids":["'.$withOptions->id.'"],"content_type":"product_group"', false);

        Livewire::test(ProductPage::class, ['id' => $withOptions->id])->call('addToCart')
            ->assertDispatched('pixel', fn (string $name, array $params) => $params['name'] === 'AddToCart'
                && $params['data']['content_type'] === 'product' && in_array($params['data']['content_ids'][0], $feedIds, true));
    }
}
