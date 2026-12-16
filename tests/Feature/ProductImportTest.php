<?php

namespace Tests\Feature;

use App\Filament\Resources\Products\Pages\ImportProducts;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\ProductImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class ProductImportTest extends TestCase
{
    use RefreshDatabase;

    /** The supplier sheet: name, description, category, barcode, material, stock, colour, brand, cost, printed price, suggested price. */
    private const HEAD = ['اسم المنتج ', 'وصف عام المنتج', 'التصنيف', 'باركود المنتج', 'المادة المصنوعة', 'الكمية', 'اللون', 'الماركة', 'سعر الجملة', 'سعر البيع المطبوع على الباركود', 'سعر البيع المقترح في مارت '];

    private const MAP = ['name' => 0, 'description' => 1, 'category' => 2, 'reference' => 3, 'stock' => 5, 'option' => 6, 'brand' => 7, 'cost' => 8, 'price' => 10];

    private function sheet(array $rows, array $head = self::HEAD): string
    {
        $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        foreach ([$head, ...$rows] as $row) {
            $writer->addRow(Row::fromValues($row));
        }
        $writer->close();

        return $path;
    }

    private function kitchen(): Category
    {
        return Category::create(['id' => 5, 'name' => 'Kitchen', 'name_ar' => 'المطبخ']);
    }

    public function test_columns_are_matched_by_heading_and_the_printed_price_is_left_out(): void
    {
        $map = ProductImport::autoMap(self::HEAD);

        $this->assertSame(self::MAP, array_filter($map, fn ($c) => $c !== null));
        // A heading the store has no field for (4, 9) is simply unused; a remembered choice wins.
        $this->assertSame(9, ProductImport::autoMap(self::HEAD, ['price' => 'سعر البيع المطبوع على الباركود'])['price']);
        $this->assertSame(['name' => 1, 'stock' => 0], array_filter(ProductImport::autoMap(['qty', 'Product Name']), fn ($c) => $c !== null));
    }

    public function test_it_creates_updates_and_rejects_row_by_row(): void
    {
        $this->kitchen();
        $import = new ProductImport;

        $result = $import->run($this->sheet([
            ['مطحنة', "سطر أول\nسطر ثان <b>", 'المطبخ', 'KS 1', 'مواد', 4, 'أسود', 'Chaina', 30, 45, 39],
            ['بلا تصنيف', null, 'غير موجود', 'KS 2', null, 1, null, null, 10, 15, 13],
            ['سعر ناقص', null, 'المطبخ', 'KS 3', null, 1, null, null, 50, 60, 40],
            ['مكرر', null, 'المطبخ', 'KS 1', null, 1, null, null, 10, 15, 13],
            ['بلا لون', null, 'المطبخ', 'KS 4', null, '٣', null, null, 10, 15, 13],
        ]), self::MAP);

        $this->assertSame([2, 0, [3, 4, 5]], [$result['created'], $result['updated'], array_keys($result['errors'])]);

        $product = Product::where('reference', 'KS 1')->sole();
        $this->assertTrue($product->is_own);
        $this->assertEquals(39, $product->selling_price);
        $this->assertSame([['group' => 'اللون', 'name' => 'أسود']], $product->combinations[0]['attributes']);
        $this->assertStringContainsString('&lt;b&gt;', $product->description); // typed text is never markup
        $this->assertSame(3, Product::where('reference', 'KS 4')->value('total_quantity'));

        // The same barcode again updates, keeping the option's id and what the sheet leaves blank.
        $id = $product->combinations[0]['id'];
        $again = $import->run($this->sheet([['مطحنة', null, 'المطبخ', 'KS 1', null, 9, 'أسود', null, 30, 45, 42]]), self::MAP);
        $this->assertSame([0, 1], [$again['created'], $again['updated']]);
        $this->assertSame(9, $product->fresh()->total_quantity);
        $this->assertSame($id, $product->fresh()->combinations[0]['id']);
        $this->assertStringContainsString('سطر أول', $product->fresh()->description);

        $off = $import->run($this->sheet([['مطحنة', null, 'المطبخ', 'KS 1', null, 1, null, null, 30, 45, 42]]), self::MAP, update: false);
        $this->assertSame(1, $off['skipped']);
        $this->assertSame(9, $product->fresh()->total_quantity);
    }

    public function test_categories_and_values_follow_the_admins_answers(): void
    {
        $this->kitchen();

        $result = (new ProductImport)->run($this->sheet([
            ['أ', null, 'سماعات', 'A1', null, 1, 'فضي ', 'Chaina', 10, 15, 13],
            ['ب', null, 'سماعات بلوتوث', 'A2', null, 1, 'فضي', 'China', 10, 15, 13],
            ['ج', null, 'رياضة', 'A3', null, 1, null, null, 10, 15, 13],
            ['د', null, 'مطبخ آخر', 'A4', null, 1, null, null, 10, 15, 13],
        ]), self::MAP, [
            'category' => [
                'سماعات' => ['new' => 'سماعات', 'parent' => null],
                'سماعات بلوتوث' => ['new' => 'بلوتوث', 'parent' => 5],
                'رياضه' => ['skip' => true], // the keys are normalised text, as the wizard builds them
                'مطبخ اخر' => ['id' => 5],
            ],
            'brand' => ['chaina' => 'China', 'china' => 'China'],
            'option' => ['فضي' => 'فضي'],
        ]);

        $this->assertSame([3, 1, 2], [$result['created'], $result['skipped'], $result['categories']]);
        $this->assertSame(['Kitchen > بلوتوث', 'سماعات'], Category::where('is_own', true)->orderBy('name')->pluck('name')->sort()->values()->all());
        $this->assertGreaterThan(999_999_999_999, Category::where('name', 'سماعات')->value('id'));
        $this->assertSame(['China', 'China'], Product::whereIn('reference', ['A1', 'A2'])->orderBy('reference')->pluck('brand_name')->all());
        $this->assertSame('فضي', Product::where('reference', 'A1')->first()->combinations[0]['attributes'][0]['name']);
    }

    public function test_a_barcode_that_exists_updates_an_own_product_and_leaves_a_mart_one_alone(): void
    {
        $this->kitchen();
        $mart = Product::factory()->create(['reference' => 'M1', 'name' => 'منتج مارت', 'cost_price' => 100]);
        $own = Product::factory()->create(['reference' => 'O1', 'is_own' => true, 'name' => 'قديم']);

        $result = (new ProductImport)->run($this->sheet([
            ['جديد من الملف', null, 'المطبخ', 'M1', null, 1, null, null, 10, 15, 13],
            ['محدّث', null, 'المطبخ', 'O1', null, 7, null, null, 10, 15, 13],
        ]), self::MAP);

        $this->assertSame([0, 1, [2], [3]], [$result['created'], $result['updated'], array_keys($result['conflicts']), array_keys($result['updated_rows'])]);
        $this->assertStringContainsString('منتج مارت', $result['conflicts'][2]);
        $this->assertSame('منتج مارت', $mart->fresh()->name);
        $this->assertEquals(100, $mart->fresh()->cost_price);
        $this->assertSame(1, Product::where('reference', 'M1')->count());
        $this->assertSame(['محدّث', 7], [$own->fresh()->name, $own->fresh()->total_quantity]);
    }

    public function test_a_check_saves_nothing_and_missing_columns_are_named(): void
    {
        $this->kitchen();

        $result = (new ProductImport)->run($this->sheet([['م', null, 'المطبخ', 'K1', null, 4, null, null, 30, 45, 39]]), self::MAP, dryRun: true);
        $this->assertSame(1, $result['created']);
        $this->assertSame(0, Product::count());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('الكمية');
        (new ProductImport)->run($this->sheet([['م']]), ['name' => 0]);
    }

    public function test_the_template_imports_cleanly_with_no_changes(): void
    {
        $this->kitchen();
        $file = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
        ProductImport::template($file);

        [$headings] = ProductImport::read($file);
        $map = ProductImport::autoMap($headings);
        $this->assertNotContains(null, $map);

        $result = (new ProductImport)->run($file, $map);
        $this->assertSame([1, []], [$result['created'], $result['errors']]);
    }

    public function test_the_template_can_be_downloaded(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ImportProducts::class)->callAction('template')->assertFileDownloaded('products-template.xlsx');
    }

    public function test_the_wizard_maps_a_file_with_odd_headings(): void
    {
        $this->actingAs(User::factory()->create());
        $this->kitchen();
        $file = $this->sheet([['مطحنة', 'المطبخ', 'W1', 3, 30, 45, 'Chaina', 'أسود'], ['خلاط', 'أجهزة', 'W2', 2, 50, 80, 'China', 'أسود ']], ['Product Name', 'Category', 'SKU', 'Qty', 'Cost', 'Price', 'Brand', 'Color']);
        $upload = UploadedFile::fake()->createWithContent('products.xlsx', file_get_contents($file));

        Livewire::test(ImportProducts::class)
            ->fillForm(['file' => $upload])->goToNextWizardStep()
            ->assertSet('data.map.name', 0)->assertSet('data.map.reference', 2)->assertSet('data.map.price', 5)
            ->goToNextWizardStep()
            ->assertSet('data.categories.0.choice', 5) // المطبخ is found, أجهزة is not
            ->assertSet('data.categories.1.choice', '__new')
            ->goToNextWizardStep()
            ->assertSet('data.brands.0', 'Chaina') // the values step: brands and colours can be unified
            ->fillForm(['brands' => ['China', 'China'], 'options' => ['أسود']])
            ->goToNextWizardStep()
            ->assertSet('review.created', 2)->assertSet('review.categories', 1)
            ->call('import');

        $this->assertSame(['W1', 'W2'], Product::orderBy('reference')->pluck('reference')->all());
        $this->assertSame('أجهزة', Product::where('reference', 'W2')->first()->category->label());
        $this->assertSame(['China', 'China'], Product::orderBy('reference')->pluck('brand_name')->all());
    }
}
