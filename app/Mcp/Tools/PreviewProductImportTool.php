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

#[Name('preview_product_import')]
#[Title('Preview product import')]
#[Description('Dry-run a product spreadsheet import (max 250 rows per call, every row needs a barcode) without saving anything. Accepts the same file, mapping, category_resolutions, brand_aliases, option_aliases and update_existing options as import_products. Returns real counts plus row errors, updated rows and Mart barcode conflicts so they can be fixed before importing.')]
class PreviewProductImportTool extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate(ProductImportPayload::rules());

        return Response::structured(ProductImportPayload::run($data, dryRun: true));
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return ProductImportPayload::schema($schema);
    }
}
