<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\ProductFormatter;
use App\Models\Category;
use App\Models\Product;
use App\Services\ArabicText;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;

#[Name('list_products')]
#[Title('List products')]
#[Description('List products with filters and pagination. By default returns the store\'s own products (including hidden ones); set own_only=false to include Mart products too. Use get_product for full details including options and images.')]
class ListProductsTool extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'query' => ['sometimes', 'nullable', 'string', 'max:255'],
            'category_id' => ['sometimes', 'nullable', 'integer', Rule::exists('categories', 'id')],
            'own_only' => ['sometimes', 'nullable', 'boolean'],
            'hidden' => ['sometimes', 'nullable', 'boolean'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'offset' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ]);

        $query = Product::query()->with('category')->whereNull('removed_at');

        if ((bool) ($data['own_only'] ?? true)) {
            $query->where('is_own', true);
        }

        if (isset($data['hidden'])) {
            $query->where('hidden', (bool) $data['hidden']);
        }

        if (! empty($data['category_id'])) {
            $category = Category::findOrFail((int) $data['category_id']);
            $query->whereIn('category_id', $category->branchIds());
        }

        $search = ArabicText::normalize((string) ($data['query'] ?? ''));

        if ($search !== '') {
            $query->where('search_text', 'like', '%'.addcslashes($search, '%_\\').'%');
        }

        $total = (clone $query)->count();
        $limit = (int) ($data['limit'] ?? 20);
        $offset = (int) ($data['offset'] ?? 0);

        $products = $query->orderByDesc('id')
            ->offset($offset)
            ->limit($limit)
            ->get()
            ->map(fn (Product $product): array => ProductFormatter::summary($product))
            ->all();

        return Response::structured([
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'products' => $products,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->nullable()->max(255)
                ->description('Optional search text matched against product name, barcode, brand and category.'),
            'category_id' => $schema->integer()->nullable()
                ->description('Optional category id from list_categories; includes its subcategories.'),
            'own_only' => $schema->boolean()->nullable()->default(true)
                ->description('When true (default) returns only own products. Set false to include Mart products.'),
            'hidden' => $schema->boolean()->nullable()
                ->description('Optional hidden flag filter. Omit to return both hidden and visible products.'),
            'limit' => $schema->integer()->nullable()->min(1)->max(100)->default(20),
            'offset' => $schema->integer()->nullable()->min(0)->default(0),
        ];
    }
}
