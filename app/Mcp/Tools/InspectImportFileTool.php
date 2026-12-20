<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\ProductImportPayload;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;

#[Name('inspect_import_file')]
#[Title('Inspect import file')]
#[Description('Read an XLSX or CSV product spreadsheet sent as base64. Returns its headings, auto-detected column mapping, distinct category/brand/option values (with exact category matches) and parsed rows (cells longer than 200 characters are cut; at most 250 data rows per file: split bigger sheets and send them one after another). Call this first to choose mapping overrides and category/brand/option resolutions before preview_product_import.')]
class InspectImportFileTool extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate(ProductImportPayload::rules() + [
            'rows' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:250'],
        ]);

        return Response::structured(ProductImportPayload::inspect($data));
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return ProductImportPayload::schema($schema) + [
            'rows' => $schema->integer()->nullable()->min(1)->max(250)->default(100)
                ->description('Number of data rows to return (default 100, max 250). Use the mapping and headings to interpret each row array.'),
        ];
    }
}
