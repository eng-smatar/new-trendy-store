<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OwnProductInput;
use App\Mcp\Support\ProductFormatter;
use App\Models\Product;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;

#[Name('update_product')]
#[Title('Update product')]
#[Description('Update an own product (Mart products are read-only). Only the fields you send are changed. Passing images replaces the whole gallery (first is cover); passing options replaces the variants and preserves existing option IDs when group and name match. Use options=[] to remove options.')]
class UpdateProductTool extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $found = $request->validate([
            'product_id' => ['required', 'integer'],
        ]);

        $product = Product::with('category')->find((int) $found['product_id']);

        if ($product === null) {
            return Response::error("Product {$found['product_id']} was not found.");
        }

        if (! $product->is_own) {
            return Response::error('Only own products can be updated through MCP. Mart products are read-only.');
        }

        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'name' => ['sometimes', 'required', 'string', 'max:500'],
            'category_id' => ['sometimes', 'required', 'integer', OwnProductInput::categoryRule()],
            'cost_price' => ['sometimes', 'required', 'numeric', 'min:0', 'max:1000000'],
            'public_price' => ['sometimes', 'required', 'numeric', 'min:0', 'max:1000000'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:255', OwnProductInput::referenceRule((int) $product->id)],
            'brand_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'description_short' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'stock' => ['sometimes', 'required', 'integer', 'min:0', 'max:100000'],
            'options' => ['sometimes', 'array', 'max:100'],
            'options.*.group' => ['required', 'string', 'max:100'],
            'options.*.name' => ['required', 'string', 'max:100'],
            'options.*.quantity' => ['required', 'integer', 'min:0', 'max:100000'],
            'images' => ['sometimes', 'array', 'max:8'],
            'images.*' => ['string', 'max:1000', OwnProductInput::imageReferenceRule()],
            'hidden' => ['sometimes', 'boolean'],
            'featured' => ['sometimes', 'boolean'],
        ]);

        $cost = array_key_exists('cost_price', $data) ? (float) $data['cost_price'] : (float) $product->cost_price;
        $public = array_key_exists('public_price', $data)
            ? (float) $data['public_price']
            : ($product->public_price === null ? null : (float) $product->public_price);

        if ($public !== null && $public < $cost) {
            throw ValidationException::withMessages([
                'public_price' => 'public_price must be greater than or equal to cost_price.',
            ]);
        }

        if (array_key_exists('options', $data) && $data['options'] !== [] && array_key_exists('stock', $data)) {
            throw ValidationException::withMessages([
                'stock' => 'stock cannot be set together with non-empty options. Set quantity on each option instead.',
            ]);
        }

        $changes = [];

        if (array_key_exists('name', $data)) {
            $changes['name'] = trim($data['name']);
        }

        if (array_key_exists('category_id', $data)) {
            $changes['category_id'] = (int) $data['category_id'];
        }

        if (array_key_exists('cost_price', $data)) {
            $changes['cost_price'] = (float) $data['cost_price'];
        }

        if (array_key_exists('public_price', $data)) {
            $changes['public_price'] = (float) $data['public_price'];
        }

        if (array_key_exists('reference', $data)) {
            $changes['reference'] = OwnProductInput::nullableString($data['reference']);
        }

        if (array_key_exists('brand_name', $data)) {
            $changes['brand_name'] = OwnProductInput::nullableString($data['brand_name']);
        }

        if (array_key_exists('description', $data)) {
            $changes['description'] = OwnProductInput::description($data['description']);
        }

        if (array_key_exists('description_short', $data)) {
            $changes['description_short'] = OwnProductInput::nullableString($data['description_short']);
        }

        if (array_key_exists('images', $data)) {
            $changes['images'] = OwnProductInput::images($data['images']);
        }

        if (array_key_exists('hidden', $data)) {
            $changes['hidden'] = (bool) $data['hidden'];
        }

        if (array_key_exists('featured', $data)) {
            $changes['featured'] = (bool) $data['featured'];
        }

        if (array_key_exists('options', $data)) {
            $options = array_map(fn (array $option): array => [
                'group' => $option['group'],
                'name' => $option['name'],
                'quantity' => $option['quantity'],
            ], $data['options']);

            $changes['combinations'] = OwnProductInput::combinations($options, $product->combinations ?? []);

            if ($options === []) {
                $changes['total_quantity'] = array_key_exists('stock', $data)
                    ? (int) $data['stock']
                    : (int) $product->total_quantity;
            }
        } elseif (array_key_exists('stock', $data)) {
            if (! empty($product->combinations)) {
                throw ValidationException::withMessages([
                    'stock' => 'This product has options. Send options with quantities to change stock instead of stock.',
                ]);
            }

            $changes['total_quantity'] = (int) $data['stock'];
        }

        $product->fill($changes);

        if (array_key_exists('category_id', $changes)) {
            $product->unsetRelation('category');
        }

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
            'product_id' => $schema->integer()->required()->description('ID of the own product to update.'),
            'name' => $schema->string()->max(500),
            'category_id' => $schema->integer()->description('Category ID from list_categories.'),
            'cost_price' => $schema->number()->min(0)->max(1000000),
            'public_price' => $schema->number()->min(0)->max(1000000)->description('Selling price in ILS; must be at least cost_price.'),
            'reference' => $schema->string()->nullable()->max(255)->description('Barcode/SKU; pass null or an empty string to clear.'),
            'brand_name' => $schema->string()->nullable()->max(255),
            'description' => $schema->string()->nullable()->max(20000),
            'description_short' => $schema->string()->nullable()->max(1000),
            'stock' => $schema->integer()->min(0)->max(100000)->description('Total stock. Only valid when the product has no options, or together with options=[] to clear options.'),
            'options' => $schema->array()->max(100)->items($schema->object([
                'group' => $schema->string()->required()->max(100),
                'name' => $schema->string()->required()->max(100),
                'quantity' => $schema->integer()->required()->min(0)->max(100000),
            ]))->description('Replacement list of options/variants. Empty array removes all options.'),
            'images' => $schema->array()->max(8)->items($schema->string()->max(1000))
                ->description('Replacement list of up to 8 images; first is the cover. Empty array removes all images.'),
            'hidden' => $schema->boolean(),
            'featured' => $schema->boolean(),
        ];
    }
}
