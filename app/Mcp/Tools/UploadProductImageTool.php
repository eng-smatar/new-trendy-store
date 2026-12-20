<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OwnProductInput;
use App\Mcp\Support\ProductFormatter;
use App\Models\Product;
use App\Support\ImageUrl;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Throwable;

#[Name('upload_product_image')]
#[Title('Upload product image')]
#[Description('Upload a PNG, JPEG or WebP raster image (max 2 MB; SVG is rejected) to the public product image storage. Accepts base64 image bytes, optionally with a data: URI prefix. Optionally pass product_id to append it to an own product (max 8 images; the first image is the cover). Returns the own-products/... path to use in product images plus the public URL.')]
class UploadProductImageTool extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'data_base64' => ['required', 'string', 'max:3000000'],
            'filename' => ['sometimes', 'nullable', 'string', 'max:255'],
            'product_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        $product = null;

        if (isset($data['product_id'])) {
            $product = Product::find((int) $data['product_id']);

            if ($product === null) {
                return Response::error("Product {$data['product_id']} was not found.");
            }

            if (! $product->is_own) {
                return Response::error('Images can only be attached to own products. Mart products are read-only.');
            }

            if (count($product->images ?? []) >= OwnProductInput::MAX_IMAGES) {
                throw ValidationException::withMessages([
                    'product_id' => 'This product already has 8 images (the maximum). Remove one with update_product before uploading another.',
                ]);
            }
        }

        $image = OwnProductInput::decodeImage($data['data_base64']);
        $path = OwnProductInput::storeImage($image['bytes'], $image['extension']);

        try {
            if ($product !== null) {
                $product->images = array_values([...($product->images ?? []), $path]);
                $product->save();
                $product->refresh()->load('category');
            }
        } catch (Throwable $e) {
            Storage::disk('public')->delete($path);

            throw $e;
        }

        $payload = [
            'image' => [
                'path' => $path,
                'url' => ImageUrl::absolute($path),
                'mime_type' => $image['mime_type'],
                'size_bytes' => strlen($image['bytes']),
                'width' => $image['width'],
                'height' => $image['height'],
                'filename' => $data['filename'] ?? null,
            ],
        ];

        if ($product !== null) {
            $payload['product'] = ProductFormatter::detail($product);
        }

        return Response::structured($payload);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'data_base64' => $schema->string()->required()->max(3000000)
                ->description('Base64-encoded PNG, JPEG or WebP bytes (max 2 MB decoded). A data:image/...;base64, prefix is accepted.'),
            'filename' => $schema->string()->nullable()->max(255)
                ->description('Optional original file name for reference; the stored extension is chosen from the detected image type.'),
            'product_id' => $schema->integer()->nullable()
                ->description('Optional own product ID to append the image to immediately. Leave empty to upload first and pass the returned path in create_product/update_product.'),
        ];
    }
}
