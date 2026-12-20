<?php

namespace App\Mcp\Support;

use App\Models\Category;
use App\Models\Product;
use App\Support\ImageUrl;
use Closure;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class OwnProductInput
{
    public const IMAGE_PREFIX = 'own-products/';

    public const MAX_IMAGES = 8;

    public const MAX_IMAGE_BYTES = 2 * 1024 * 1024;

    public static function imageReferenceError(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return 'Each image must be a non-empty string.';
        }

        // An uploaded image's full URL (as get_product shows it) is the same image as its path.
        $value = ImageUrl::ownPath($value) ?? trim($value);

        if (mb_strlen($value) > 1000) {
            return 'Each image reference may not be longer than 1000 characters.';
        }

        if (str_starts_with($value, self::IMAGE_PREFIX)) {
            return preg_match('#^own-products/[A-Za-z0-9][A-Za-z0-9._-]*$#', $value)
                ? null
                : 'Uploaded image paths must look like own-products/file-name.png.';
        }

        $parts = parse_url($value);

        if (! is_array($parts)
            || filter_var($value, FILTER_VALIDATE_URL) === false
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host'])) {
            return 'Each image must be an HTTPS URL or an own-products/... path returned by upload_product_image.';
        }

        return null;
    }

    public static function imageReferenceRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (($error = self::imageReferenceError($value)) !== null) {
                $fail($error);
            }
        };
    }

    /**
     * @param  array<int, mixed>  $images
     * @return array<int, string>
     */
    public static function images(array $images): array
    {
        return array_values(array_map(fn ($image) => ImageUrl::ownPath((string) $image) ?? trim((string) $image), $images));
    }

    /**
     * Turn the tool's option list into product combinations, keeping existing ids when the option is unchanged.
     *
     * @param  array<int, array{group: string, name: string, quantity: int}>  $options
     * @param  array<int, array<string, mixed>>  $existing
     * @return array<int, array<string, mixed>>
     */
    public static function combinations(array $options, array $existing = []): array
    {
        $ids = [];

        foreach ($existing as $combination) {
            $attributes = $combination['attributes'] ?? [];

            if (count($attributes) !== 1 || ! isset($combination['id'])) {
                continue;
            }

            $key = self::optionKey((string) ($attributes[0]['group'] ?? ''), (string) ($attributes[0]['name'] ?? ''));
            $ids[$key][] = (int) $combination['id'];
        }

        $seen = [];
        $combinations = [];

        foreach ($options as $option) {
            $group = trim((string) $option['group']);
            $name = trim((string) $option['name']);
            $key = self::optionKey($group, $name);

            if (isset($seen[$key])) {
                throw ValidationException::withMessages([
                    'options' => "The option {$group}: {$name} is listed more than once.",
                ]);
            }

            $seen[$key] = true;

            $combination = [
                'available_quantity' => max(0, (int) $option['quantity']),
                'attributes' => [['group' => $group, 'name' => $name]],
            ];

            if (! empty($ids[$key])) {
                $combination['id'] = array_shift($ids[$key]);
            }

            $combinations[] = $combination;
        }

        return $combinations;
    }

    private static function optionKey(string $group, string $name): string
    {
        return trim($group)."\0".trim($name);
    }

    public static function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /** Typed text is never markup: wrap plain text, leave supplied HTML for the storefront sanitizer. */
    public static function description(mixed $value): ?string
    {
        $value = self::nullableString($value);

        if ($value === null) {
            return null;
        }

        return preg_match('/<\/?[a-z][a-z0-9]*(?:\s[^<>]*)?\/?>/i', $value) === 1
            ? $value
            : '<p>'.nl2br(e($value)).'</p>';
    }

    public static function categoryRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_numeric($value) || ! Category::whereKey((int) $value)->exists()) {
                $fail('The category does not exist. Call list_categories to choose a valid category_id.');
            }
        };
    }

    public static function referenceRule(?int $ignoreProductId = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($ignoreProductId): void {
            if (! is_string($value) || trim($value) === '') {
                return;
            }

            $reference = trim($value);
            $query = Product::where('reference', $reference);

            if ($ignoreProductId !== null) {
                $query->whereKeyNot($ignoreProductId);
            }

            $existing = $query->first(['id', 'is_own']);

            if ($existing === null) {
                return;
            }

            $fail($existing->is_own
                ? "Another product (ID {$existing->id}) already uses this reference."
                : "Reference \"{$reference}\" belongs to a Mart product and cannot be reused.");
        };
    }

    /**
     * @return array{bytes: string, mime_type: string, extension: string, width: int, height: int}
     *
     * @throws ValidationException
     */
    public static function decodeImage(string $encoded, string $field = 'data_base64'): array
    {
        $bytes = Base64Input::decode($encoded, self::MAX_IMAGE_BYTES, $field);
        $info = @getimagesizefromstring($bytes);
        $mime = is_array($info) ? ($info['mime'] ?? null) : null;
        $allowed = [
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
        ];

        if (! is_array($info)
            || ! is_string($mime)
            || ! isset($allowed[$mime])
            || (int) ($info[0] ?? 0) < 1
            || (int) ($info[1] ?? 0) < 1) {
            throw ValidationException::withMessages([
                $field => 'Only valid PNG, JPEG or WebP raster images are allowed (SVG is rejected).',
            ]);
        }

        return [
            'bytes' => $bytes,
            'mime_type' => $mime,
            'extension' => $allowed[$mime],
            'width' => (int) $info[0],
            'height' => (int) $info[1],
        ];
    }

    public static function storeImage(string $bytes, string $extension): string
    {
        $path = self::IMAGE_PREFIX.Str::uuid().'.'.$extension;
        $disk = Storage::disk('public');

        if (! $disk->put($path, $bytes)) {
            throw new RuntimeException('The image could not be saved.');
        }

        $disk->setVisibility($path, 'public');

        return $path;
    }
}
