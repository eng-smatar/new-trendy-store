<?php

namespace Tests\Feature;

use App\Filament\Resources\Brands\Pages\ListBrands;
use App\Models\Brand;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class BrandsTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    /** A different valid PNG, served for every brand that has no logo. */
    private const STOCK = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    public function test_shoppers_browse_and_filter_by_brand(): void
    {
        $nike = Product::factory()->create(['brand_name' => 'Nike', 'name' => 'حذاء جري']);
        Product::factory()->create(['brand_name' => 'Puma', 'name' => 'قميص رياضي']);
        Product::factory()->create(['brand_name' => 'Hidden Brand', 'hidden' => true]);
        $brand = Brand::where('name', 'Nike')->sole(); // listed when the product was saved

        // Only brands with something to buy are offered.
        $this->get('/brands')->assertOk()->assertSee('Nike')->assertSee('Puma')->assertDontSee('Hidden Brand');
        $this->get('/')->assertOk()->assertSee('href="'.url('/brands/'.$brand->id).'"', false);
        $this->get('/brands/'.$brand->id)->assertOk()->assertSee('حذاء جري')->assertDontSee('قميص رياضي');
        $this->get('/brands/999')->assertNotFound();
        $this->get('/products/'.$nike->id)->assertOk()->assertSee('href="'.url('/brands/'.$brand->id).'"', false);
        $this->get('/search?brand='.$brand->id)->assertOk()->assertSee('حذاء جري')->assertDontSee('قميص رياضي')->assertSee('noindex', false);
        $this->assertStringContainsString(url('/brands/'.$brand->id), $this->get('/sitemap.xml')->streamedContent());
    }

    public function test_missing_logos_come_from_mart_but_not_its_stock_picture(): void
    {
        Storage::fake('public');
        Product::factory()->create(['brand_name' => 'Nike']);
        Product::factory()->create(['brand_name' => 'NoLogo']);
        Product::factory()->create(['brand_name' => 'NoLogo Two']);
        Product::factory()->create(['brand_name' => 'Unknown']);
        Brand::query()->delete(); // as after a Mart sync, which writes names without listing brands

        $box = fn (string $name, string $file) => '<div class="manufacturer_list_box" data-count="1" data-name="'.$name.'" data-names="'.$name.'" data-id_manufacturer="1"><div class="manufacturer_logo"> <img src="https://cdn.mart.ps/img/m/'.$file.'" /></div></div>';
        Http::fake([
            'mart.ps/manufacturers' => Http::response($box('NIKE', 'nike.jpg').$box('NoLogo', 'stock.jpg').$box('NoLogo Two', 'stock2.jpg')),
            'cdn.mart.ps/img/m/nike.jpg' => Http::response(base64_decode(self::PNG)),
            'cdn.mart.ps/img/m/stock*' => Http::response(base64_decode(self::STOCK)),
        ]);

        $this->artisan('brands:sync')->assertSuccessful();

        $this->assertSame(4, Brand::count());
        $logo = Brand::where('name', 'Nike')->value('logo');
        Storage::disk('public')->assertExists($logo);
        $this->assertSame(1, Brand::whereNotNull('logo')->count());
    }

    public function test_the_admin_lists_brands_and_sets_a_logo(): void
    {
        $this->actingAs(User::factory()->create());
        Product::factory()->count(2)->create(['brand_name' => 'Nike']);
        $brand = Brand::sole();

        Livewire::test(ListBrands::class)->assertCanSeeTableRecords([$brand])->assertTableColumnStateSet('products_count', 2, $brand)
            ->callTableAction('edit', $brand, ['logo' => null])->assertHasNoTableActionErrors();
    }
}
