<?php

namespace App\Mcp\Tools;

use App\Models\Category;
use App\Services\ArabicText;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;

#[Name('list_categories')]
#[Title('List categories')]
#[Description('List the store categories with their IDs, Arabic labels, full paths and whether each one was created by the store. Use a returned id as category_id when creating or updating products.')]
class ListCategoriesTool extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:500'],
            'offset' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ]);

        $search = ArabicText::normalize((string) ($data['search'] ?? ''));
        $paths = Category::pathLabels();

        $categories = Category::orderBy('name')->get()
            ->map(fn (Category $category): array => [
                'id' => (int) $category->id,
                'label' => $category->label(),
                'path' => implode(' › ', $paths->get($category->id, [$category->label()])),
                'name' => $category->name,
                'parent' => $category->parent_path,
                'is_own' => (bool) $category->is_own,
            ])
            ->when($search !== '', fn ($items) => $items->filter(
                fn (array $category) => str_contains(
                    ArabicText::normalize($category['label'].' '.$category['path'].' '.$category['name']),
                    $search,
                ),
            ))
            ->values()
            ->all();

        // Mart's tree can hold thousands of categories: page through them, or search.
        $limit = (int) ($data['limit'] ?? 200);
        $offset = (int) ($data['offset'] ?? 0);

        return Response::structured([
            'count' => count($categories),
            'limit' => $limit,
            'offset' => $offset,
            'categories' => array_slice($categories, $offset, $limit),
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->nullable()->max(255)
                ->description('Optional text to filter categories by label, path or raw name (Arabic or English).'),
            'limit' => $schema->integer()->nullable()->min(1)->max(500)->default(200)
                ->description('Categories per page (default 200). count is the total that matched; use offset to read the rest.'),
            'offset' => $schema->integer()->nullable()->min(0)->default(0),
        ];
    }
}
