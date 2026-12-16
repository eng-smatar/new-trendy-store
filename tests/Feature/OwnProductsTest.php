<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Livewire\CheckoutPage;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Town;
use App\Models\User;
use App\Services\Cart;
use App\Services\Checkout;
use App\Services\OrderApproval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class OwnProductsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Town::create(['id' => 673, 'district_id' => 254, 'district_name' => 'اريحا', 'name' => 'أريحا', 'available' => true,
            'fees' => [['from_total' => 0, 'to_total' => null, 'fee' => 20]]]);
    }

    public function test_the_admin_adds_a_product_with_options(): void
    {
        $this->actingAs(User::factory()->create());
        Category::create(['id' => 5, 'name' => 'Shoes']);

        Livewire::test(CreateProduct::class)->fillForm([
            'name' => 'حذاء', 'category_id' => 5, 'cost_price' => 80, 'public_price' => 110,
            'combinations' => [
                ['attributes' => [['group' => 'المقاس', 'name' => '40']], 'available_quantity' => 2],
                ['attributes' => [['group' => 'المقاس', 'name' => '41']], 'available_quantity' => 3],
            ],
        ])->call('create')->assertHasNoFormErrors();

        $product = Product::sole();
        $this->assertTrue($product->is_own);
        $this->assertGreaterThan(999_999_999_999, $product->id); // far from Mart's ids
        $this->assertEquals(110, $product->selling_price);
        $this->assertSame(5, $product->total_quantity);
        $this->assertSame([1, 2], array_column($product->combinations, 'id'));
        $this->assertTrue($product->isVisible());
        $this->assertStringContainsString('حذاء', $product->search_text);
    }

    public function test_only_own_products_can_be_edited(): void
    {
        $this->actingAs(User::factory()->create());
        $own = Product::factory()->create(['is_own' => true, 'combinations' => [['id' => 1, 'available_quantity' => 2, 'attributes' => [['group' => 'g', 'name' => 'n']]]]]);
        $mart = Product::factory()->create();

        $this->get("/admin/products/{$own->id}/edit")->assertOk();
        $this->get("/admin/products/{$mart->id}/edit")->assertForbidden();
    }

    public function test_a_catalogue_sync_leaves_own_products_alone(): void
    {
        $own = Product::factory()->create(['is_own' => true]);
        Product::factory()->create(['id' => 1]);
        Http::fake([
            '*/categories' => Http::response(['data' => ['categories' => []]]),
            '*/products*' => Http::response(['data' => ['products' => [CatalogTest::martProduct(1)]], 'meta' => ['pagination' => ['has_next' => false]]]),
        ]);

        $this->artisan('mart:sync-catalog')->assertSuccessful();

        $this->assertNull($own->fresh()->removed_at);
        $this->assertTrue($own->fresh()->isVisible());
    }

    public function test_a_mixed_cart_becomes_two_orders_and_only_mart_hears_of_its_own(): void
    {
        CheckoutTest::fakeMart();
        $mart = Product::factory()->create();
        $own = Product::factory()->create(['is_own' => true, 'total_quantity' => 3]);
        app(Cart::class)->add($mart->id, null, 1);
        app(Cart::class)->add($own->id, null, 2);

        Livewire::test(CheckoutPage::class)
            ->set('first_name', 'سارة')->set('last_name', 'خليل')->set('phone', '0599000000')->set('gender', 'female')
            ->set('district_id', '254')->set('town_id', '673')->set('address_line1', 'الشارع الرئيسي')
            ->assertSet('shownTotal', 400.0) // 120 + 20, and 240 + 20
            ->call('place')->assertHasNoErrors()->assertRedirect();

        [$martOrder, $ownOrder] = Order::orderBy('id')->get()->all();
        $this->assertFalse($martOrder->is_own);
        $this->assertTrue($ownOrder->is_own);
        $this->assertTrue($ownOrder->quote_verified);
        $this->assertEquals(260, $ownOrder->customer_total);
        $this->assertSame(1, $own->fresh()->total_quantity);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/orders/validate') && array_column($r['products'], 'product_id') === [$mart->id]);
        $this->get("/orders/{$martOrder->reference}/done?with[]={$ownOrder->reference}")
            ->assertOk()->assertSee($martOrder->reference)->assertSee($ownOrder->reference);

        // The admin delivers these himself: approving and cancelling never reach Mart.
        Bus::fake();
        $sent = Http::recorded()->count();
        app(OrderApproval::class)->approve($ownOrder);
        $this->assertSame(OrderStatus::Submitted, $ownOrder->fresh()->status);
        app(OrderApproval::class)->cancel($ownOrder->fresh());
        $this->assertSame(OrderStatus::Cancelled, $ownOrder->fresh()->status);
        $this->assertCount($sent, Http::recorded());
        Bus::assertNothingDispatched();
    }

    public function test_own_orders_follow_the_same_free_delivery_rules_and_are_priced_alone(): void
    {
        Setting::set('free_from', ['default' => 100, 'Jerusalem' => 100, 'Isreal' => 100]);
        Http::fake(['*/account' => Http::response(['data' => ['account' => ['free_shipping_allowed' => false]]])]);
        $own = Product::factory()->create(['is_own' => true]);
        $draft = new Order(['is_own' => true]);
        $draft->setRelation('items', collect([new OrderItem(['product_id' => $own->id, 'quantity' => 1, 'unit_price' => 120, 'unit_cost' => 100])]));
        $town = Town::find(673);

        $this->assertFalse(app(Checkout::class)->localFigures($draft, $town, app(Checkout::class)->freeShippingAllowed())['free_shipping']);
        $this->assertTrue(app(Checkout::class)->localFigures($draft, $town, true)['free_shipping']); // margin 20 covers fee 20
    }

    public function test_an_own_product_cannot_be_bought_beyond_its_stock(): void
    {
        $own = Product::factory()->create(['is_own' => true, 'total_quantity' => 1]);
        app(Cart::class)->add($own->id, null, 2);

        $this->assertFalse(app(Cart::class)->lines()->first()['available']);
    }
}
