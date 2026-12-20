<?php

namespace App\Mcp\Support;

use App\Models\Category;
use App\Services\ArabicText;
use App\Services\ProductImport;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

/** Shared input schema, validation, and execution for the spreadsheet MCP tools. */
class ProductImportPayload
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    /** A big sheet takes about 30 ms a row, longer than a web request may last: the agent sends it in parts. */
    public const MAX_ROWS = 250;

    private const CELL_LIMIT = 200;

    private const MAX_BASE64_LENGTH = 14_000_000;

    /** @return array<string, mixed> */
    public static function schema(JsonSchema $schema): array
    {
        return [
            'file_base64' => $schema->string()->required()->max(self::MAX_BASE64_LENGTH)
                ->description('Base64-encoded XLSX or CSV spreadsheet content (max 10 MB). A data: URI prefix is accepted.'),
            'filename' => $schema->string()->nullable()->max(255)
                ->description('Original file name, for example products.xlsx. Used for reference only.'),
            'mapping' => $schema->object(function (JsonSchema $schema): array {
                $properties = [];

                foreach (ProductImport::FIELDS as $field => [$required, $heading]) {
                    $properties[$field] = $schema->integer()->nullable()->min(0)
                        ->description("Zero-based column index for {$heading}".($required ? ' (required)' : '').'.');
                }

                return $properties;
            })->nullable()->description('Optional column mapping overrides as field => zero-based column index. Set a field to null to leave it unmapped. Fields omitted here use auto-detection.'),
            'update_existing' => $schema->boolean()->nullable()->default(true)
                ->description('Update own products whose barcode/reference already exists. When false those rows are skipped. Default true.'),
            'category_resolutions' => $schema->array()->nullable()->max(500)->items($schema->object([
                'value' => $schema->string()->required()->max(500)->description('Category value as it appears in the file.'),
                'category_id' => $schema->integer()->nullable()->description('Existing category ID from list_categories.'),
                'new_name' => $schema->string()->nullable()->max(255)->description('Name for a new own category.'),
                'parent_id' => $schema->integer()->nullable()->description('Optional parent category ID when creating a new category.'),
                'skip' => $schema->boolean()->nullable()->description('Skip rows with this category.'),
            ]))->description('How to resolve category values that do not match exactly one existing category. Give one of category_id, new_name, or skip=true for each value.'),
            'brand_aliases' => $schema->array()->nullable()->max(500)->items($schema->object([
                'from' => $schema->string()->required()->max(255)->description('Brand text in the file.'),
                'to' => $schema->string()->nullable()->max(255)->description('Replacement brand text; empty or null clears the brand.'),
            ]))->description('Rename or unify brand values, for example Chaina -> China.'),
            'option_aliases' => $schema->array()->nullable()->max(500)->items($schema->object([
                'from' => $schema->string()->required()->max(100)->description('Colour/option text in the file.'),
                'to' => $schema->string()->nullable()->max(100)->description('Replacement colour/option text; empty or null clears the value.'),
            ]))->description('Rename or unify colour/option values, for example "فضي " -> "فضي".'),
        ];
    }

    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        return [
            'file_base64' => ['required', 'string', 'max:'.self::MAX_BASE64_LENGTH],
            'filename' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mapping' => ['sometimes', 'nullable', 'array'],
            'mapping.*' => ['nullable', 'integer', 'min:0'],
            'update_existing' => ['sometimes', 'nullable', 'boolean'],
            'category_resolutions' => ['sometimes', 'nullable', 'array', 'max:500'],
            'category_resolutions.*.value' => ['required', 'string', 'max:500'],
            'category_resolutions.*.category_id' => ['sometimes', 'nullable', 'integer', Rule::exists('categories', 'id')],
            'category_resolutions.*.new_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'category_resolutions.*.parent_id' => ['sometimes', 'nullable', 'integer', Rule::exists('categories', 'id')],
            'category_resolutions.*.skip' => ['sometimes', 'nullable', 'boolean'],
            'brand_aliases' => ['sometimes', 'nullable', 'array', 'max:500'],
            'brand_aliases.*.from' => ['required', 'string', 'max:255'],
            'brand_aliases.*.to' => ['sometimes', 'nullable', 'string', 'max:255'],
            'option_aliases' => ['sometimes', 'nullable', 'array', 'max:500'],
            'option_aliases.*.from' => ['required', 'string', 'max:100'],
            'option_aliases.*.to' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function inspect(array $validated): array
    {
        return self::withFile($validated['file_base64'], function (string $path) use ($validated): array {
            try {
                [$headings, $rows] = ProductImport::read($path, self::MAX_ROWS);
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(['file_base64' => $e->getMessage()]);
            }

            $headings = array_values(array_map(fn ($heading) => trim((string) $heading), $headings));
            $mapping = self::normalizeMapping($headings, $validated['mapping'] ?? null);
            $categories = Category::all()->groupBy(fn (Category $category) => ArabicText::normalize($category->label()));
            $distinct = [];

            foreach (['category', 'brand', 'option'] as $field) {
                $column = $mapping[$field] ?? null;

                if ($column === null) {
                    $distinct[$field] = [];

                    continue;
                }

                $distinct[$field] = collect(ProductImport::distinct($rows, $column))
                    ->map(function (array $value, string $key) use ($field, $categories): array {
                        $item = ['value' => $value['value'], 'normalized' => $key, 'count' => $value['count']];

                        if ($field === 'category') {
                            $item['matches'] = ($categories->get($key) ?? collect())
                                ->map(fn (Category $category) => ['id' => (int) $category->id, 'label' => $category->label()])
                                ->values()->all();
                        }

                        return $item;
                    })->values()->all();
            }

            $limit = (int) ($validated['rows'] ?? 100);
            $visibleRows = [];

            foreach (array_slice($rows, 0, $limit, true) as $line => $cells) {
                $visibleRows[] = [
                    'line' => (int) $line,
                    'values' => array_map(self::cell(...), array_values($cells)),
                ];
            }

            return [
                'headings' => $headings,
                'row_count' => count($rows),
                'returned_rows' => count($visibleRows),
                'mapping' => $mapping,
                'mapped_headings' => collect(ProductImport::FIELDS)->mapWithKeys(fn ($spec, $field) => [
                    $field => isset($mapping[$field]) ? ($headings[$mapping[$field]] ?? null) : null,
                ])->all(),
                'missing_required' => collect(ProductImport::FIELDS)
                    ->filter(fn (array $spec, string $field): bool => ($spec[0] || $field === 'reference') && ! isset($mapping[$field]))
                    ->keys()->values()->all(),
                'distinct_values' => $distinct,
                'rows' => $visibleRows,
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function run(array $validated, bool $dryRun): array
    {
        return self::withFile($validated['file_base64'], function (string $path) use ($validated, $dryRun): array {
            try {
                [$headings] = ProductImport::read($path, self::MAX_ROWS);
                $headings = array_values(array_map(fn ($heading) => trim((string) $heading), $headings));
                $mapping = self::normalizeMapping($headings, $validated['mapping'] ?? null);
                $result = (new ProductImport)->run(
                    $path,
                    $mapping,
                    self::values($validated),
                    dryRun: $dryRun,
                    update: (bool) ($validated['update_existing'] ?? true),
                    maxRows: self::MAX_ROWS,
                    requireReference: true,
                );
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(['file_base64' => $e->getMessage()]);
            }

            return self::result($result);
        });
    }

    /**
     * @param  array<int, mixed>  $headings
     * @param  array<string, mixed>|null  $overrides
     * @return array<string, int|null>
     */
    private static function normalizeMapping(array $headings, ?array $overrides): array
    {
        $mapping = ProductImport::autoMap($headings);

        foreach ($overrides ?? [] as $field => $column) {
            if (! array_key_exists($field, ProductImport::FIELDS)) {
                throw ValidationException::withMessages([
                    'mapping' => "The mapping field \"{$field}\" is not a valid field.",
                ]);
            }

            if ($column !== null) {
                $column = (int) $column;

                if ($column < 0 || $column >= count($headings)) {
                    throw ValidationException::withMessages([
                        "mapping.{$field}" => "mapping.{$field} points to column {$column}, but the file has ".count($headings).' column(s).',
                    ]);
                }
            }

            $mapping[$field] = $column;
        }

        return $mapping;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, array<string, mixed>>
     */
    private static function values(array $validated): array
    {
        $values = ['category' => [], 'brand' => [], 'option' => []];

        foreach ($validated['category_resolutions'] ?? [] as $index => $resolution) {
            $key = ArabicText::normalize((string) $resolution['value']);

            if (($resolution['skip'] ?? false) === true) {
                $values['category'][$key] = ['skip' => true];

                continue;
            }

            if (isset($resolution['category_id'])) {
                $values['category'][$key] = ['id' => (int) $resolution['category_id']];

                continue;
            }

            $newName = trim((string) ($resolution['new_name'] ?? ''));

            if ($newName !== '') {
                $values['category'][$key] = [
                    'new' => $newName,
                    'parent' => isset($resolution['parent_id']) ? (int) $resolution['parent_id'] : null,
                ];

                continue;
            }

            throw ValidationException::withMessages([
                "category_resolutions.{$index}" => 'Each category resolution needs category_id, new_name, or skip=true.',
            ]);
        }

        foreach ($validated['brand_aliases'] ?? [] as $alias) {
            if (array_key_exists('to', $alias)) {
                $values['brand'][ArabicText::normalize((string) $alias['from'])] = trim((string) ($alias['to'] ?? ''));
            }
        }

        foreach ($validated['option_aliases'] ?? [] as $alias) {
            if (array_key_exists('to', $alias)) {
                $values['option'][ArabicText::normalize((string) $alias['from'])] = trim((string) ($alias['to'] ?? ''));
            }
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private static function result(array $result): array
    {
        $list = fn (array $items): array => collect($items)
            ->map(fn ($message, $line) => ['line' => (int) $line, 'message' => (string) $message])
            ->values()->all();

        return [
            'created' => (int) $result['created'],
            'updated' => (int) $result['updated'],
            'skipped' => (int) $result['skipped'],
            'categories_created' => (int) $result['categories'],
            'errors' => $list($result['errors']),
            'updated_rows' => $list($result['updated_rows']),
            'conflicts' => $list($result['conflicts']),
        ];
    }

    /** @template T @param Closure(string): T $callback @return T */
    private static function withFile(string $encoded, Closure $callback): mixed
    {
        $bytes = Base64Input::decode($encoded, self::MAX_BYTES, 'file_base64');
        $base = tempnam(sys_get_temp_dir(), 'mcp-import-');

        if ($base === false) {
            throw new RuntimeException('Could not create a temporary file for the spreadsheet.');
        }

        $path = $base.(str_starts_with($bytes, 'PK') ? '.xlsx' : '.csv');

        if (! @rename($base, $path)) {
            @unlink($base);

            throw new RuntimeException('Could not prepare a temporary file for the spreadsheet.');
        }

        if (file_put_contents($path, $bytes) === false) {
            @unlink($path);

            throw new RuntimeException('Could not write the temporary spreadsheet file.');
        }

        try {
            return $callback($path);
        } finally {
            @unlink($path);
        }
    }

    private static function cell(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        // A supplier's long descriptions would fill the agent's context: the heading and first words are enough to map columns.
        if (is_string($value) && mb_strlen($value) > self::CELL_LIMIT) {
            return mb_substr($value, 0, self::CELL_LIMIT).'…';
        }

        if (is_scalar($value) || $value === null) {
            return $value;
        }

        return (string) $value;
    }
}
