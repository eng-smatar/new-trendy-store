<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OwnProductInput;
use App\Mcp\Support\ProductFormatter;
use App\Models\Product;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;

#[Name('create_product')]
#[Title('Create product')]
#[Description('Create a new own product in the store. Requires a category_id from list_categories and prices in ILS. Upload images first with upload_product_image and pass their returned path values in images, or pass public HTTPS image URLs. Returns the created product.')]
class CreateProductTool extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:500'],
            'category_id' => ['required', 'integer', OwnProductInput::categoryRule()],
            'cost_price' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'public_price' => ['required', 'numeric', 'min:0', 'max:1000000', 'gte:cost_price'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:255', OwnProductInput::referenceRule()],
            'brand_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'description_short' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'stock' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'options' => ['sometimes', 'nullable', 'array', 'max:100'],
            'options.*.group' => ['required', 'string', 'max:100'],
            'options.*.name' => ['required', 'string', 'max:100'],
            'options.*.quantity' => ['required', 'integer', 'min:0', 'max:100000'],
            'images' => ['sometimes', 'nullable', 'array', 'max:8'],
            'images.*' => ['string', 'max:1000', OwnProductInput::imageReferenceRule()],
            'hidden' => ['sometimes', 'nullable', 'boolean'],
            'featured' => ['sometimes', 'nullable', 'boolean'],
        ], [
            'public_price.gte' => 'public_price must be greater than or equal to cost_price.',
        ]);

        $options = array_map(fn (array $option): array => [
            'group' => $option['group'],
            'name' => $option['name'],
            'quantity' => $option['quantity'],
        ], $data['options'] ?? []);

        $product = new Product(['is_own' => true]);
        $product->fill([
            'name' => trim($data['name']),
            'category_id' => (int) $data['category_id'],
            'cost_price' => (float) $data['cost_price'],
            'public_price' => (float) $data['public_price'],
            'reference' => OwnProductInput::nullableString($data['reference'] ?? null),
            'brand_name' => OwnProductInput::nullableString($data['brand_name'] ?? null),
            'description' => OwnProductInput::description($data['description'] ?? null),
            'description_short' => OwnProductInput::nullableString($data['description_short'] ?? null),
            'total_quantity' => (int) ($data['stock'] ?? 0),
            'combinations' => OwnProductInput::combinations($options),
            'images' => OwnProductInput::images($data['images'] ?? []),
            'hidden' => (bool) ($data['hidden'] ?? false),
            'featured' => (bool) ($data['featured'] ?? false),
        ]);
        $product->save();
        $product->refresh()->load('category');

        return Response::structured([
            'product' => ProductFormatter::detail($product),
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->required()->max(500)->description('Product name (usually Arabic).'),
            'category_id' => $schema->integer()->required()->description('Category ID from list_categories.'),
            'cost_price' => $schema->number()->required()->min(0)->max(1000000)->description('Wholesale cost in ILS.'),
            'public_price' => $schema->number()->required()->min(0)->max(1000000)->description('Selling price in ILS; must be greater than or equal to cost_price.'),
            'reference' => $schema->string()->nullable()->max(255)->description('Barcode/SKU. Must not match any existing product reference.'),
            'brand_name' => $schema->string()->nullable()->max(255),
            'description' => $schema->string()->nullable()->max(20000)->description('Plain text (wrapped into paragraphs) or HTML.'),
            'description_short' => $schema->string()->nullable()->max(1000),
            'stock' => $schema->integer()->nullable()->min(0)->max(100000)->default(0)->description('Total stock when options are not provided. Ignored when non-empty options are provided (stock is the sum of option quantities).'),
            ...self::optionsSchema($schema),
            'images' => $schema->array()->nullable()->max(8)->items($schema->string()->max(1000))
                ->description('Up to 8 images in display order; the first is the cover. Each item is an own-products/... path from upload_product_image or a public HTTPS image URL.'),
            'hidden' => $schema->boolean()->nullable()->default(false),
            'featured' => $schema->boolean()->nullable()->default(false),
        ];
    }

    /** @return array<string, Type> */
    private static function optionsSchema(JsonSchema $schema): array
    {
        return [
            'options' => $schema->array()->nullable()->max(100)->items($schema->object([
                'group' => $schema->string()->required()->max(100)->description('Option type, for example اللون or المقاس.'),
                'name' => $schema->string()->required()->max(100)->description('Option value, for example أسود or 42.'),
                'quantity' => $schema->integer()->required()->min(0)->max(100000),
            ]))->description('Product options/variants with their own stock, such as colour or size.'),
        ];
    }
}
