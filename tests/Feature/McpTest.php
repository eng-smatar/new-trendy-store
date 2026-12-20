<?php

namespace Tests\Feature;

use App\Mcp\Servers\StoreServer;
use App\Mcp\Tools\CreateProductTool;
use App\Mcp\Tools\GetProductTool;
use App\Mcp\Tools\ImportProductsTool;
use App\Mcp\Tools\InspectImportFileTool;
use App\Mcp\Tools\ListCategoriesTool;
use App\Mcp\Tools\ListProductsTool;
use App\Mcp\Tools\PreviewProductImportTool;
use App\Mcp\Tools\UpdateProductTool;
use App\Mcp\Tools\UploadProductImageTool;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class McpTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-mcp-token';

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.mcp.token' => self::TOKEN]);
    }

    private function rpc(string $method, array $params = [], ?string $token = self::TOKEN): TestResponse
    {
        $headers = ['Accept' => 'application/json'];

        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => $params,
        ], $headers);
    }

    /** @return array<string, mixed> */
    private function callTool(string $name, array $arguments = []): array
    {
        $response = $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments]);
        $response->assertOk();
        $json = $response->json();

        $this->assertArrayNotHasKey('error', $json, json_encode($json, JSON_UNESCAPED_UNICODE));
        $result = $json['result'] ?? [];
        $this->assertFalse((bool) ($result['isError'] ?? false), json_encode($result, JSON_UNESCAPED_UNICODE));

        return $result['structuredContent'] ?? [];
    }

    private function callToolError(string $name, array $arguments = []): string
    {
        $response = $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments]);
        $response->assertOk();
        $result = $response->json('result');

        $this->assertTrue((bool) ($result['isError'] ?? false), json_encode($result, JSON_UNESCAPED_UNICODE));

        return implode("\n", array_column($result['content'] ?? [], 'text'));
    }

    private function sheet(array $rows, array $head): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mcp-test-').'.xlsx';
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

    public function test_the_store_server_registers_all_tools(): void
    {
        StoreServer::tools()->assertRegistered([
            ListCategoriesTool::class,
            ListProductsTool::class,
            GetProductTool::class,
            CreateProductTool::class,
            UpdateProductTool::class,
            UploadProductImageTool::class,
            InspectImportFileTool::class,
            PreviewProductImportTool::class,
            ImportProductsTool::class,
        ]);
    }

    public function test_the_remote_endpoint_requires_the_configured_bearer_token(): void
    {
        $payload = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []];

        $missing = $this->postJson('/mcp', $payload, []);
        $missing->assertStatus(401)->assertJsonPath('error.message', 'Unauthorized.');
        $this->assertStringStartsWith('Bearer', (string) $missing->headers->get('WWW-Authenticate'));

        $this->postJson('/mcp', $payload, ['Authorization' => 'Bearer wrong'])->assertStatus(401);

        config(['services.mcp.token' => '']);
        $this->postJson('/mcp', $payload, ['Authorization' => 'Bearer '.self::TOKEN])->assertStatus(401);
        config(['services.mcp.token' => self::TOKEN]);

        $this->rpc('tools/list')->assertOk();
    }

    public function test_the_remote_endpoint_initializes_and_lists_all_tools(): void
    {
        $initialize = $this->rpc('initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => (object) [],
            'clientInfo' => ['name' => 'test', 'version' => '1'],
        ])->assertOk();

        $initialize->assertJsonPath('result.serverInfo.name', 'Trendy Store');
        $this->assertStringContainsString('inspect_import_file', (string) $initialize->json('result.instructions'));

        $ok = $this->rpc('tools/list')->assertOk();
        $names = collect($ok->json('result.tools'))->pluck('name')->all();

        $this->assertEqualsCanonicalizing([
            'list_categories',
            'list_products',
            'get_product',
            'create_product',
            'update_product',
            'upload_product_image',
            'inspect_import_file',
            'preview_product_import',
            'import_products',
        ], $names);
    }

    public function test_categories_and_products_can_be_read_over_mcp(): void
    {
        $kitchen = $this->kitchen();
        $coffee = Category::create(['id' => 6, 'name' => 'Kitchen > Coffee', 'name_ar' => 'قهوة']);
        $ownCategory = Category::createOwn('عروض');

        $own = Product::factory()->create([
            'id' => 1001,
            'is_own' => true,
            'name' => 'مطحنة قهوة',
            'reference' => 'KS-1',
            'category_id' => $coffee->id,
            'brand_name' => 'China',
            'cost_price' => 30,
            'public_price' => 45,
            'total_quantity' => 4,
            'images' => ['own-products/x.jpg'],
        ]);
        $mart = Product::factory()->create([
            'id' => 2001,
            'name' => 'منتج مارت',
            'reference' => 'M-1',
            'category_id' => $kitchen->id,
        ]);

        $categories = $this->callTool('list_categories', ['search' => 'مطبخ']);
        $this->assertSame([5, 6], array_column($categories['categories'], 'id'));
        $this->assertSame('المطبخ › قهوة', $categories['categories'][1]['path']);

        $allCategories = $this->callTool('list_categories');
        $this->assertContains($ownCategory->id, array_column($allCategories['categories'], 'id'));

        $owned = $this->callTool('list_products');
        $this->assertSame(1, $owned['total']);
        $this->assertSame($own->id, $owned['products'][0]['id']);
        $this->assertTrue($owned['products'][0]['is_own']);
        $this->assertEquals(45, $owned['products'][0]['selling_price']);

        $filtered = $this->callTool('list_products', ['category_id' => 5, 'query' => 'قهوه']);
        $this->assertSame([$own->id], array_column($filtered['products'], 'id'));

        $all = $this->callTool('list_products', ['own_only' => false]);
        $this->assertEqualsCanonicalizing([$own->id, $mart->id], array_column($all['products'], 'id'));

        $hidden = $this->callTool('list_products', ['hidden' => true]);
        $this->assertSame([], $hidden['products']);

        $detail = $this->callTool('get_product', ['product_id' => $own->id]);
        $this->assertSame('مطحنة قهوة', $detail['product']['name']);
        $this->assertSame('قهوة', $detail['product']['category']);
        $this->assertSame('http://localhost/storage/own-products/x.jpg', $detail['product']['images'][0]);

        $this->assertStringContainsString('was not found', $this->callToolError('get_product', ['product_id' => 999999]));
    }

    public function test_an_own_product_can_be_created_and_updated_over_mcp(): void
    {
        $this->kitchen();

        $created = $this->callTool('create_product', [
            'name' => 'حذاء رياضي',
            'category_id' => 5,
            'cost_price' => 80,
            'public_price' => 110,
            'reference' => 'SH-100',
            'brand_name' => 'Nike',
            'description' => "سطر أول\nسطر ثان < 100",
            'stock' => 10,
            'options' => [
                ['group' => 'المقاس', 'name' => '40', 'quantity' => 2],
                ['group' => 'المقاس', 'name' => '41', 'quantity' => 3],
            ],
            'images' => ['https://example.com/a.jpg', 'https://example.com/b.jpg'],
            'featured' => true,
        ])['product'];

        $this->assertGreaterThan(999_999_999_999, $created['id']);
        $this->assertTrue($created['is_own']);
        $this->assertEquals(110, $created['selling_price']);
        $this->assertSame(5, $created['total_quantity']); // options win over stock
        $this->assertSame('https://example.com/a.jpg', $created['cover_image']);
        $this->assertCount(2, $created['options']);
        $this->assertSame(['المقاس', '40'], [$created['options'][0]['attributes'][0]['group'], $created['options'][0]['attributes'][0]['name']]);
        $this->assertStringContainsString('<p>سطر أول<br', $created['description']);
        $this->assertStringContainsString('&lt; 100', $created['description']); // plain text is never markup

        $product = Product::findOrFail($created['id']);
        $this->assertTrue($product->is_own);
        $this->assertStringContainsString('حذاء رياضي', $product->search_text);
        $this->assertStringContainsString('المطبخ', $product->search_text);
        $firstOptionId = $created['options'][0]['id'];

        $this->assertStringContainsString('already uses this reference', $this->callToolError('create_product', [
            'name' => 'مكرر', 'category_id' => 5, 'cost_price' => 10, 'public_price' => 15, 'reference' => 'SH-100',
        ]));
        $this->assertStringContainsString('greater than or equal', $this->callToolError('create_product', [
            'name' => 'سعر خطأ', 'category_id' => 5, 'cost_price' => 100, 'public_price' => 80,
        ]));
        $this->assertStringContainsString('category does not exist', $this->callToolError('create_product', [
            'name' => 'بلا قسم', 'category_id' => 999, 'cost_price' => 10, 'public_price' => 15,
        ]));

        $simple = $this->callTool('create_product', [
            'name' => 'منتج بسيط',
            'category_id' => 5,
            'cost_price' => 10,
            'public_price' => 15,
            'options' => null,
            'images' => null,
            'hidden' => null,
            'featured' => null,
        ])['product'];
        $this->assertSame([], $simple['options']);
        $this->assertSame([], $simple['images']);
        $this->assertSame(0, $simple['total_quantity']);
        $this->assertFalse($simple['hidden']);

        $updated = $this->callTool('update_product', [
            'product_id' => $created['id'],
            'name' => 'حذاء رياضي محدث',
            'public_price' => 120,
            'reference' => 'SH-101',
            'images' => ['own-products/replaced.jpg'],
            'hidden' => true,
            'options' => [
                ['group' => 'المقاس', 'name' => '40', 'quantity' => 5],
                ['group' => 'المقاس', 'name' => '42', 'quantity' => 1],
            ],
        ])['product'];

        $this->assertSame('حذاء رياضي محدث', $updated['name']);
        $this->assertEquals(120, $updated['selling_price']);
        $this->assertSame(6, $updated['total_quantity']);
        $this->assertTrue($updated['hidden']);
        $this->assertSame('http://localhost/storage/own-products/replaced.jpg', $updated['cover_image']);
        $this->assertSame($firstOptionId, $updated['options'][0]['id']); // unchanged option keeps its id
        $this->assertCount(2, $updated['options']);

        $this->assertStringContainsString('has options', $this->callToolError('update_product', [
            'product_id' => $created['id'],
            'stock' => 99,
        ]));
        $this->assertStringContainsString('cannot be set together', $this->callToolError('update_product', [
            'product_id' => $created['id'],
            'stock' => 99,
            'options' => [['group' => 'المقاس', 'name' => '40', 'quantity' => 5]],
        ]));
        $this->assertStringContainsString('greater than or equal', $this->callToolError('update_product', [
            'product_id' => $created['id'],
            'cost_price' => 200,
        ]));

        $cleared = $this->callTool('update_product', [
            'product_id' => $created['id'],
            'options' => [],
            'stock' => 7,
            'images' => [],
        ])['product'];

        $this->assertSame([], $cleared['options']);
        $this->assertSame([], $cleared['images']);
        $this->assertNull($cleared['cover_image']);
        $this->assertSame(7, $cleared['total_quantity']);

        $mart = Product::factory()->create(['name' => 'منتج مارت']);
        $this->assertStringContainsString('read-only', $this->callToolError('update_product', [
            'product_id' => $mart->id, 'name' => 'تغيير',
        ]));
    }

    public function test_images_can_be_uploaded_and_attached_to_own_products(): void
    {
        Storage::fake('public', ['url' => 'http://localhost/storage']);
        $this->kitchen();
        $product = Product::factory()->create(['id' => 1001, 'is_own' => true, 'category_id' => 5]);
        $mart = Product::factory()->create(['id' => 2001]);

        $uploaded = $this->callTool('upload_product_image', [
            'data_base64' => 'data:image/png;base64,'.self::PNG,
            'filename' => 'photo.png',
        ]);

        $path = $uploaded['image']['path'];
        $this->assertMatchesRegularExpression('#^own-products/[a-f0-9-]+\.png$#', $path);
        $this->assertSame('image/png', $uploaded['image']['mime_type']);
        $this->assertSame(1, $uploaded['image']['width']);
        $this->assertSame(1, $uploaded['image']['height']);
        $this->assertSame(strlen(base64_decode(self::PNG)), $uploaded['image']['size_bytes']);
        $this->assertSame('http://localhost/storage/'.$path, $uploaded['image']['url']);
        Storage::disk('public')->assertExists($path);
        $this->assertSame(base64_decode(self::PNG), Storage::disk('public')->get($path));

        $attached = $this->callTool('upload_product_image', [
            'data_base64' => chunk_split(self::PNG, 16, "\n"),
            'product_id' => $product->id,
        ]);

        $secondPath = $attached['image']['path'];
        $this->assertSame([$secondPath], $product->fresh()->images);
        $this->assertSame('http://localhost/storage/'.$secondPath, $product->fresh()->cover_image);
        $this->assertSame('http://localhost/storage/'.$secondPath, $attached['product']['cover_image']);

        $svg = base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->assertStringContainsString('Only valid PNG, JPEG or WebP', $this->callToolError('upload_product_image', [
            'data_base64' => $svg,
        ]));

        $this->assertStringContainsString('too large', $this->callToolError('upload_product_image', [
            'data_base64' => base64_encode(str_repeat('a', 2 * 1024 * 1024 + 1)),
        ]));
        $this->assertStringContainsString('valid, non-empty base64', $this->callToolError('upload_product_image', [
            'data_base64' => 'not base64!',
        ]));
        $this->assertStringContainsString('read-only', $this->callToolError('upload_product_image', [
            'data_base64' => self::PNG, 'product_id' => $mart->id,
        ]));

        $full = Product::factory()->create([
            'id' => 1002,
            'is_own' => true,
            'category_id' => 5,
            'images' => array_fill(0, 8, 'own-products/x.jpg'),
        ]);
        $this->assertStringContainsString('already has 8 images', $this->callToolError('upload_product_image', [
            'data_base64' => self::PNG, 'product_id' => $full->id,
        ]));
    }

    public function test_a_spreadsheet_can_be_inspected_previewed_and_imported_over_mcp(): void
    {
        $this->kitchen();
        $mart = Product::factory()->create(['id' => 2001, 'name' => 'منتج مارت', 'reference' => 'M-1']);

        $head = ['اسم المنتج', 'وصف عام المنتج', 'التصنيف', 'باركود المنتج', 'الكمية', 'اللون', 'الماركة', 'سعر الجملة', 'سعر البيع', 'روابط الصور'];
        $rows = [
            ['مطحنة ملح', 'وصف', 'المطبخ', 'KS1', 4, 'أسود', 'Chaina', 30, 39, 'https://example.com/a.jpg'],
            ['سماعات', 'وصف 2', 'سماعات', 'A1', 2, 'فضي ', 'Chaina', 10, 13, ''],
            ['سعر خطأ', '', 'المطبخ', 'KS2', 1, '', '', 50, 40, ''],
            ['بضاعة مارت', '', 'المطبخ', 'M-1', 1, '', '', 10, 15, ''],
        ];
        $file = $this->sheet($rows, $head);
        $encoded = base64_encode((string) file_get_contents($file));
        @unlink($file);

        $inspect = $this->callTool('inspect_import_file', [
            'file_base64' => $encoded,
            'filename' => 'products.xlsx',
            'rows' => 10,
        ]);

        $this->assertSame($head, $inspect['headings']);
        $this->assertSame(4, $inspect['row_count']);
        $this->assertSame(4, $inspect['returned_rows']);
        $this->assertSame(0, $inspect['mapping']['name']);
        $this->assertSame(8, $inspect['mapping']['price']);
        $this->assertSame('اللون', $inspect['mapped_headings']['option']);
        $this->assertSame([], $inspect['missing_required']);
        $this->assertSame('مطحنة ملح', $inspect['rows'][0]['values'][0]);
        $this->assertSame(2, $inspect['rows'][0]['line']);
        $this->assertSame('المطبخ', $inspect['distinct_values']['category'][0]['value']);
        $this->assertSame([['id' => 5, 'label' => 'المطبخ']], $inspect['distinct_values']['category'][0]['matches']);
        $this->assertSame([], $inspect['distinct_values']['category'][1]['matches']);
        $this->assertSame(['Chaina'], array_column($inspect['distinct_values']['brand'], 'value'));
        $this->assertSame(2, $inspect['distinct_values']['brand'][0]['count']);

        $arguments = [
            'file_base64' => $encoded,
            'filename' => 'products.xlsx',
            'category_resolutions' => [
                ['value' => 'سماعات', 'new_name' => 'سماعات'],
            ],
            'brand_aliases' => [
                ['from' => 'Chaina', 'to' => 'China'],
            ],
            'option_aliases' => [
                ['from' => 'فضي ', 'to' => 'فضي'],
            ],
        ];

        $preview = $this->callTool('preview_product_import', $arguments);
        $this->assertSame(2, $preview['created']);
        $this->assertSame(0, $preview['updated']);
        $this->assertSame(1, $preview['categories_created']);
        $this->assertCount(1, $preview['errors']);
        $this->assertSame(4, $preview['errors'][0]['line']);
        $this->assertCount(1, $preview['conflicts']);
        $this->assertSame(5, $preview['conflicts'][0]['line']);
        $this->assertSame(0, Product::where('is_own', true)->count());
        $this->assertSame(0, Category::where('is_own', true)->count());

        $imported = $this->callTool('import_products', $arguments);
        $this->assertSame([2, 0, 0, 1], [$imported['created'], $imported['updated'], $imported['skipped'], $imported['categories_created']]);
        $this->assertCount(1, $imported['errors']);
        $this->assertCount(1, $imported['conflicts']);
        $this->assertSame('منتج مارت', $mart->fresh()->name);

        $first = Product::where('reference', 'KS1')->sole();
        $this->assertTrue($first->is_own);
        $this->assertSame('China', $first->brand_name);
        $this->assertSame(4, $first->total_quantity);
        $this->assertEquals(39, $first->selling_price);
        $this->assertSame([['group' => 'اللون', 'name' => 'أسود']], $first->combinations[0]['attributes']);
        $this->assertSame(['https://example.com/a.jpg'], $first->images);

        $second = Product::where('reference', 'A1')->sole();
        $this->assertSame('سماعات', $second->category->label());
        $this->assertTrue((bool) $second->category->is_own);
        $this->assertSame('فضي', $second->combinations[0]['attributes'][0]['name']);

        // A second file with the same barcode updates the own product by default, or skips it on request.
        $again = $this->sheet([
            ['مطحنة ملح محدثة', '', 'المطبخ', 'KS1', 9, 'أسود', 'China', 30, 42, ''],
        ], $head);
        $againEncoded = base64_encode((string) file_get_contents($again));
        @unlink($again);

        $updated = $this->callTool('import_products', ['file_base64' => $againEncoded, 'mapping' => ['images' => null]]);
        $this->assertSame([0, 1], [$updated['created'], $updated['updated']]);
        $this->assertSame(['مطحنة ملح محدثة', 9], [$first->fresh()->name, $first->fresh()->total_quantity]);

        $skipped = $this->callTool('import_products', [
            'file_base64' => $againEncoded,
            'mapping' => ['images' => null],
            'update_existing' => false,
        ]);
        $this->assertSame([0, 0, 1], [$skipped['created'], $skipped['updated'], $skipped['skipped']]);

        $this->assertStringContainsString('valid, non-empty base64', $this->callToolError('preview_product_import', [
            'file_base64' => 'not base64!',
        ]));
        $this->assertStringContainsString('points to column', $this->callToolError('preview_product_import', [
            'file_base64' => $encoded,
            'mapping' => ['name' => 99],
        ]));
        $this->assertStringContainsString('not a valid field', $this->callToolError('inspect_import_file', [
            'file_base64' => $encoded,
            'mapping' => ['unknown' => 0],
        ]));
    }

    private function csv(array $rows, array $head): string
    {
        return base64_encode(implode("\n", array_map(fn (array $row) => implode(',', array_map(fn ($v) => '"'.$v.'"', $row)), [$head, ...$rows])));
    }

    private const SHEET_HEAD = ['اسم المنتج', 'التصنيف', 'باركود المنتج', 'الكمية', 'سعر الجملة', 'سعر البيع', 'روابط الصور'];

    public function test_uploaded_images_can_be_used_in_a_spreadsheet_import(): void
    {
        Storage::fake('public', ['url' => 'http://localhost/storage']);
        $this->kitchen();

        $path = $this->callTool('upload_product_image', ['data_base64' => self::PNG])['image']['path'];
        $file = $this->csv([
            ['صورة مرفوعة', 'المطبخ', 'IMG1', 1, 10, 15, $path],
            ['صورة ناقصة', 'المطبخ', 'IMG2', 1, 10, 15, 'own-products/missing.png'],
            ['رابط خارجي', 'المطبخ', 'IMG3', 1, 10, 15, 'http://example.com/a.jpg'],
        ], self::SHEET_HEAD);

        $result = $this->callTool('import_products', ['file_base64' => $file]);

        $this->assertSame(1, $result['created']);
        $this->assertSame([$path], Product::where('reference', 'IMG1')->sole()->images);
        $this->assertSame([3, 4], array_column($result['errors'], 'line'));
        $this->assertStringContainsString('own-products/missing.png', $result['errors'][0]['message']);
    }

    public function test_a_retried_import_cannot_duplicate_products_and_big_files_are_refused(): void
    {
        $this->kitchen();
        $row = ['بلا باركود', 'المطبخ', '', 1, 10, 15, ''];

        $result = $this->callTool('preview_product_import', ['file_base64' => $this->csv([$row], self::SHEET_HEAD)]);
        $this->assertSame([0, 1], [$result['created'], count($result['errors'])]);

        $noColumn = $this->csv([['x', 'المطبخ', 1, 10, 15]], ['اسم المنتج', 'التصنيف', 'الكمية', 'سعر الجملة', 'سعر البيع']);
        $this->assertStringContainsString('باركود', $this->callToolError('import_products', ['file_base64' => $noColumn]));
        $this->assertSame(['reference'], $this->callTool('inspect_import_file', ['file_base64' => $noColumn])['missing_required']);

        $big = $this->csv(array_fill(0, 251, ['p', 'المطبخ', 'B', 1, 10, 15, '']), self::SHEET_HEAD);
        $this->assertStringContainsString('250', $this->callToolError('import_products', ['file_base64' => $big]));
        $this->assertSame(0, Product::count());
    }

    public function test_the_endpoint_is_throttled_and_tool_calls_are_logged_without_their_arguments(): void
    {
        Log::spy();
        $this->callTool('list_categories', ['search' => 'secret-text']);

        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context) => $message === 'mcp: tool call'
            && $context['tool'] === 'list_categories' && ! str_contains(json_encode($context), 'secret-text'))->once();

        $this->rpc('tools/list', [], 'wrong');
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => $message === 'mcp: rejected request')->once();

        RateLimiter::for('mcp', fn () => Limit::perMinute(2));
        $this->rpc('tools/list')->assertOk();
        $this->rpc('tools/list')->assertOk();
        $this->rpc('tools/list')->assertStatus(429);
    }

    public function test_an_image_url_from_get_product_is_stored_as_its_path_and_unused_uploads_are_pruned(): void
    {
        Storage::fake('public', ['url' => 'http://localhost/storage']);
        $this->kitchen();

        $path = $this->callTool('upload_product_image', ['data_base64' => self::PNG])['image']['path'];
        $unused = $this->callTool('upload_product_image', ['data_base64' => self::PNG])['image']['path'];
        $product = $this->callTool('create_product', [
            'name' => 'منتج', 'category_id' => 5, 'cost_price' => 10, 'public_price' => 12, 'images' => [$path],
        ])['product'];

        // The agent sends back what it was shown: the full URL.
        $this->callTool('update_product', ['product_id' => $product['id'], 'images' => $product['images'], 'name' => 'منتج 2']);
        $this->assertSame([$path], Product::find($product['id'])->images);

        // Nothing is deleted on the day of the upload; later only the unattached file goes.
        $this->artisan('images:prune')->assertSuccessful();
        Storage::disk('public')->assertExists($unused);
        $this->travel(2)->days();
        touch(Storage::disk('public')->path($path), time() - 3 * 86400);
        touch(Storage::disk('public')->path($unused), time() - 3 * 86400);
        $this->artisan('images:prune')->assertSuccessful();
        Storage::disk('public')->assertExists($path);
        Storage::disk('public')->assertMissing($unused);
    }

    public function test_long_cells_are_cut_and_categories_are_paged(): void
    {
        $this->kitchen();
        Category::create(['id' => 6, 'name' => 'Sports', 'name_ar' => 'رياضة']);

        $long = str_repeat('و', 500);
        $file = $this->csv([['x', 'المطبخ', 'L1', 1, 10, 15, $long]], self::SHEET_HEAD);
        $inspect = $this->callTool('inspect_import_file', ['file_base64' => $file]);
        $this->assertSame(201, mb_strlen($inspect['rows'][0]['values'][6]));

        $page = $this->callTool('list_categories', ['limit' => 1, 'offset' => 1]);
        $this->assertSame([2, 1], [$page['count'], count($page['categories'])]);
    }
}
