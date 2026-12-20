<?php

namespace App\Mcp\Tools;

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

#[Name('get_product')]
#[Title('Get product')]
#[Description('Get one product by ID with full details: descriptions, images, prices in ILS, stock and options/combinations.')]
class GetProductTool extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
        ]);

        $product = Product::with('category')->find((int) $data['product_id']);

        if ($product === null) {
            return Response::error("Product {$data['product_id']} was not found.");
        }

        return Response::structured([
            'product' => ProductFormatter::detail($product),
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'product_id' => $schema->integer()->required()->description('Product ID.'),
        ];
    }
}
