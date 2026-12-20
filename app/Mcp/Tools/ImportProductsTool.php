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
#[Description('Import products from an XLSX or CSV spreadsheet sent as base64 (max 250 rows and 10 MB per call: split bigger sheets into parts, repeating the header row). Creates own products; rows with a barcode/reference matching an own product update that product when update_existing is true (default); barcodes belonging to Mart products are never touched and are reported as conflicts. Category values must match exactly one existing category or be resolved with category_resolutions; brand/option values can be unified with aliases. Every row needs a barcode/reference, so a repeated or retried import updates products instead of duplicating them. Images in the sheet are HTTPS URLs or own-products/... paths returned by upload_product_image (upload first, then import). Run preview_product_import first to check errors.')]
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
