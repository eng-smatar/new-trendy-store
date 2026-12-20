<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\CreateProductTool;
use App\Mcp\Tools\GetProductTool;
use App\Mcp\Tools\ImportProductsTool;
use App\Mcp\Tools\InspectImportFileTool;
use App\Mcp\Tools\ListCategoriesTool;
use App\Mcp\Tools\ListProductsTool;
use App\Mcp\Tools\PreviewProductImportTool;
use App\Mcp\Tools\UpdateProductTool;
use App\Mcp\Tools\UploadProductImageTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Trendy Store')]
#[Version('1.0.0')]
#[Instructions(<<<'MARKDOWN'
    This server manages the Trendy Store catalogue (an Arabic/RTL store with prices in ILS).

    Tools:
    - list_categories / list_products / get_product: read the catalogue. Call list_categories before creating or updating products.
    - create_product / update_product: create or update own products. Only own products can be edited; Mart products are read-only. Prices are in ILS; public_price is the selling price and must be >= cost_price.
    - upload_product_image: upload a PNG/JPEG/WebP image (base64, max 2 MB) to public product storage. Pass the returned path (own-products/...) in a product's images list, or pass product_id to append it immediately. The first image is the product cover; max 8 images.
    - inspect_import_file: read an XLSX/CSV spreadsheet (base64) and get headings, auto-mapping, distinct category/brand/option values and rows.
    - preview_product_import: dry-run an import with mapping overrides and category/brand/option resolutions.
    - import_products: run the import. Rows update own products with the same barcode; Mart barcodes are conflicts and left untouched.

    Spreadsheet workflow: call inspect_import_file, resolve unknown or ambiguous categories with category_resolutions (category_id, new_name/parent_id, or skip=true) and unify brand/option text with brand_aliases/option_aliases, call preview_product_import, fix reported row errors, then call import_products. Spreadsheets take at most 250 rows per call (split bigger ones and import the parts one by one) and every row needs a barcode. Images in a sheet are public HTTPS URLs or own-products/... paths: upload the files first with upload_product_image, then put the returned paths in the sheet's image column. Images can also be attached by product_id or through update_product.
    MARKDOWN)]
class StoreServer extends Server
{
    protected array $capabilities = [
        self::CAPABILITY_TOOLS => [
            'listChanged' => false,
        ],
    ];

    protected array $tools = [
        ListCategoriesTool::class,
        ListProductsTool::class,
        GetProductTool::class,
        CreateProductTool::class,
        UpdateProductTool::class,
        UploadProductImageTool::class,
        InspectImportFileTool::class,
        PreviewProductImportTool::class,
        ImportProductsTool::class,
    ];
}
