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

#[Name('import_products')]
#[Title('Import products')]
#[Description('Import products from an XLSX or CSV spreadsheet sent as base64 (max 2,000 rows, 10 MB). Creates own products; rows with a barcode/reference matching an own product update that product when update_existing is true (default); barcodes belonging to Mart products are never touched and are reported as conflicts. Category values must match exactly one existing category or be resolved with category_resolutions; brand/option values can be unified with aliases. Images in the sheet must be HTTPS URLs. Run preview_product_import first to check errors.')]
class ImportProductsTool extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate(ProductImportPayload::rules());

        return Response::structured(ProductImportPayload::run($data, dryRun: false));
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return ProductImportPayload::schema($schema);
    }
}
