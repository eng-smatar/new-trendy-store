<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use App\Support\ImageUrl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Exception\IOException;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\Exception\ReaderException;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Creates the admin's own products from a spreadsheet, or updates the ones with the same barcode.
 *
 * $mapping is field => column index (null when not in the file). $values holds the admin's answers
 * for values he had to decide on: category => [normalised text => ['id'=>..] | ['new'=>name,'parent'=>id] | ['skip'=>true]],
 * brand and option => [normalised text => final text].
 */
class ProductImport
{
    public const MAX_ROWS = 2000;

    /** The store speaks Arabic whatever language the admin panel is in. */
    private const DEFAULT_OPTION_GROUP = 'اللون';

    /** field => [required, the heading used in the template, other headings it is known by]. */
    public const FIELDS = [
        'name' => [true, 'اسم المنتج', ['الاسم', 'اسم', 'name', 'title', 'product name']],
        'description' => [false, 'وصف عام المنتج', ['الوصف', 'وصف المنتج', 'وصف', 'description', 'details']],
        'short_description' => [false, 'وصف مختصر', ['وصف قصير', 'short description']],
        'category' => [true, 'التصنيف', ['القسم', 'الفئة', 'category']],
        'reference' => [false, 'باركود المنتج', ['الباركود', 'رمز المنتج', 'barcode', 'sku', 'reference', 'code']],
        'stock' => [true, 'الكمية', ['المخزون', 'quantity', 'stock', 'qty']],
        'option' => [false, 'اللون', ['الخيار', 'المقاس', 'color', 'colour', 'size']],
        'brand' => [false, 'الماركة', ['العلامة التجارية', 'brand']],
        'cost' => [true, 'سعر الجملة', ['التكلفة', 'سعر التكلفة', 'cost', 'wholesale']],
        'price' => [true, 'سعر البيع', ['سعر البيع المقترح في مارت', 'السعر', 'price', 'selling price']],
        'images' => [false, 'روابط الصور', ['الصور', 'صورة', 'images', 'image']],
        'hidden' => [false, 'مخفي', ['hidden']],
        'featured' => [false, 'مميز', ['featured']],
    ];

    /**
     * Which column feeds each field: the one used last time, then an exact known heading, then a heading containing one.
     *
     * @param  array<int, mixed>  $headings
     * @param  array<string, string>  $remembered  field => heading used in the previous import
     * @return array<string, int|null>
     */
    public static function autoMap(array $headings, array $remembered = []): array
    {
        $norm = array_map(fn ($h) => ArabicText::normalize((string) $h), $headings);
        $map = array_fill_keys(array_keys(self::FIELDS), null);
        $used = [];
        $known = fn (string $field) => array_map(ArabicText::normalize(...), [self::FIELDS[$field][1], ...self::FIELDS[$field][2]]);

        $passes = [
            fn (string $field, string $h) => isset($remembered[$field]) && $h === ArabicText::normalize($remembered[$field]),
            fn (string $field, string $h) => in_array($h, $known($field), true),
            fn (string $field, string $h) => collect($known($field))->contains(fn ($s) => mb_strlen($s) >= 3 && str_contains($h, $s)),
        ];

        foreach ($passes as $matches) {
            foreach ($map as $field => $column) {
                foreach ($norm as $i => $h) {
                    if ($column === null && $h !== '' && ! isset($used[$i]) && $matches($field, $h)) {
                        $map[$field] = $i;
                        $used[$i] = true;
                        $column = $i;
                    }
                }
            }
        }

        return $map;
    }

    /**
     * What one column holds, each different value once.
     *
     * @return array<string, array{value: string, count: int}> keyed by the normalised text
     */
    public static function distinct(array $rows, int $column): array
    {
        $found = [];

        foreach ($rows as $cells) {
            if (($value = self::clean($cells[$column] ?? null)) !== null) {
                $key = ArabicText::normalize((string) $value);
                $found[$key] = ['value' => (string) $value, 'count' => ($found[$key]['count'] ?? 0) + 1];
            }
        }

        return $found;
    }

    /**
     * @param  array<string, int|null>  $mapping
     * @return array{created: int, updated: int, skipped: int, categories: int, errors: array<int, string>, updated_rows: array<int, string>, conflicts: array<int, string>}
     *
     * @throws InvalidArgumentException when the file cannot be read or a required field has no column
     */
    public function run(string $path, array $mapping, array $values = [], bool $dryRun = false, bool $update = true, int $maxRows = self::MAX_ROWS, bool $requireReference = false): array
    {
        [$headings, $rows] = self::read($path, $maxRows);

        $labels = array_map(fn ($f) => $f[1], self::FIELDS);
        // Without a barcode a second run cannot tell a product it already made, so callers that may retry insist on one.
        $missing = array_filter(array_keys(self::FIELDS), fn ($f) => (self::FIELDS[$f][0] || ($requireReference && $f === 'reference')) && ! isset($mapping[$f]));

        if ($missing) {
            throw new InvalidArgumentException(__('admin.import.missing_columns', ['columns' => implode('، ', array_map(fn ($f) => $labels[$f], $missing))]));
        }

        $categories = Category::all()->groupBy(fn (Category $c) => ArabicText::normalize($c->label()));
        $group = isset($mapping['option']) ? trim((string) ($headings[$mapping['option']] ?? '')) : '';
        $result = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'categories' => 0, 'errors' => [], 'updated_rows' => [], 'conflicts' => []];
        $seen = [];
        $made = [];

        // A check runs the whole import and then undoes it, so its numbers are the real ones.
        DB::beginTransaction();

        try {
            foreach ($rows as $number => $cells) {
                $row = [];

                foreach (array_filter($mapping, fn ($c) => $c !== null) as $field => $column) {
                    $row[$field] = self::clean($cells[$column] ?? null);
                }

                if (! array_filter($row, fn ($v) => $v !== null)) {
                    continue; // a blank line
                }

                foreach (['brand', 'option'] as $field) {
                    if (isset($row[$field], $values[$field][ArabicText::normalize((string) $row[$field])])) {
                        $row[$field] = self::clean($values[$field][ArabicText::normalize((string) $row[$field])]);
                    }
                }

                foreach (['hidden', 'featured'] as $field) {
                    if (isset($row[$field])) {
                        $row[$field] = match (ArabicText::normalize((string) $row[$field])) {
                            '1', 'نعم', 'yes', 'true', 'y' => true,
                            '0', 'لا', 'no', 'false', 'n' => false,
                            default => $row[$field],
                        };
                    }
                }

                if (isset($row['images'])) {
                    $row['images'] = array_map(fn ($image) => ImageUrl::ownPath($image) ?? $image, array_values(array_filter(preg_split('/[\s,|]+/', (string) $row['images']))));
                }

                $validator = Validator::make($row, [
                    'name' => 'required|string|max:500',
                    'description' => 'nullable|string|max:20000',
                    'short_description' => 'nullable|string|max:1000',
                    'category' => 'required|string',
                    'reference' => ($requireReference ? 'required' : 'nullable').'|string|max:255',
                    'stock' => 'required|integer|min:0|max:100000',
                    'option' => 'nullable|string|max:100',
                    'brand' => 'nullable|string|max:255',
                    'cost' => 'required|numeric|min:0|max:1000000',
                    'price' => 'required|numeric|gte:cost|max:1000000',
                    'images' => 'nullable|array|max:8',
                    'images.*' => ['max:1000', self::imageRule(...)],
                    'hidden' => 'nullable|boolean',
                    'featured' => 'nullable|boolean',
                ], [], $labels);

                $problem = $validator->fails() ? $validator->errors()->first() : null;
                $choice = $values['category'][ArabicText::normalize((string) ($row['category'] ?? ''))] ?? null;
                $matches = $categories->get(ArabicText::normalize((string) ($row['category'] ?? '')), collect());

                if (! $problem && ! $choice) {
                    $problem = match (true) {
                        $matches->isEmpty() => __('admin.import.unknown_category', ['name' => $row['category']]),
                        $matches->count() > 1 => __('admin.import.ambiguous_category', ['name' => $row['category']]),
                        default => null,
                    };
                    $choice = ['id' => $matches->first()?->id];
                }

                if (! $problem && isset($row['reference']) && isset($seen[$row['reference']])) {
                    $problem = __('admin.import.duplicate_reference', ['reference' => $row['reference'], 'row' => $seen[$row['reference']]]);
                }

                if ($problem) {
                    $result['errors'][$number] = $problem;

                    continue;
                }

                if (isset($choice['skip'])) {
                    $result['skipped']++;

                    continue;
                }

                if (isset($row['reference'])) {
                    $seen[$row['reference']] = $number;
                }

                // A barcode Mart already uses is never touched: the admin is told, and the row is left out.
                if (isset($row['reference']) && $mart = Product::where('is_own', false)->where('reference', $row['reference'])->first()) {
                    $result['conflicts'][$number] = __('admin.import.mart_reference', ['reference' => $row['reference'], 'name' => $mart->name]);

                    continue;
                }

                $product = isset($row['reference']) ? Product::where('is_own', true)->where('reference', $row['reference'])->first() : null;

                if ($product && ! $update) {
                    $result['skipped']++;

                    continue;
                }

                if (isset($choice['new'])) {
                    $key = ($choice['parent'] ?? '').'|'.$choice['new'];

                    if (! isset($made[$key])) {
                        $before = Category::count();
                        $made[$key] = Category::createOwn($choice['new'], $choice['parent'] ?? null)->id;
                        $result['categories'] += Category::count() - $before;
                    }

                    $choice = ['id' => $made[$key]];
                }

                $product ??= new Product(['is_own' => true]);
                $result[$product->exists ? 'updated' : 'created']++;

                if ($product->exists) {
                    $result['updated_rows'][$number] = __('admin.import.updated_note', ['reference' => $row['reference'], 'name' => $product->name]);
                }

                $attributes = [
                    'name' => $row['name'],
                    'category_id' => $choice['id'],
                    'cost_price' => $row['cost'],
                    'public_price' => $row['price'],
                    'total_quantity' => (int) $row['stock'],
                    'reference' => $row['reference'] ?? null,
                    'brand_name' => $row['brand'] ?? null,
                    // A line of the sheet is one product; an option such as a colour is its only option, counted on its own.
                    'combinations' => isset($row['option']) ? [[
                        'id' => $product->combinations[0]['id'] ?? null,
                        'available_quantity' => (int) $row['stock'],
                        'attributes' => [['group' => $group ?: self::DEFAULT_OPTION_GROUP, 'name' => $row['option']]],
                    ]] : [],
                ];

                // Typed text is never markup. What the sheet leaves blank stays as it was.
                if (isset($row['description'])) {
                    $attributes['description'] = '<p>'.nl2br(e($row['description'])).'</p>';
                }

                foreach (['short_description', 'images', 'hidden', 'featured'] as $field) {
                    if (isset($row[$field])) {
                        $attributes[$field === 'short_description' ? 'description_short' : $field] = $row[$field];
                    }
                }

                $product->fill($attributes)->save();
            }

            $dryRun ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return $result;
    }

    /** An https link, or the path of an image already uploaded to the store (own-products/...). */
    private static function imageRule(string $attribute, mixed $value, \Closure $fail): void
    {
        if (is_string($value) && preg_match('#^own-products/[A-Za-z0-9][A-Za-z0-9._-]*$#', $value)) {
            Storage::disk('public')->exists($value) || $fail(__('admin.import.image_missing', ['image' => $value]));

            return;
        }

        Validator::make(['image' => $value], ['image' => 'url:https'])->passes() || $fail(__('admin.import.bad_image'));
    }

    /** @return array{0: array, 1: array<int, array>} the heading cells, and the other rows keyed by their line in the file */
    public static function read(string $path, int $maxRows = self::MAX_ROWS): array
    {
        // A spreadsheet is a zip file; anything else is read as CSV.
        $reader = str_starts_with((string) @file_get_contents($path, false, null, 0, 2), 'PK') ? new XlsxReader : new CsvReader;
        $headings = null;
        $rows = [];

        try {
            $reader->open($path);

            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $line => $row) {
                    if ($headings === null) {
                        $headings = self::values($row);
                    } elseif (count($rows) >= $maxRows) {
                        throw new InvalidArgumentException(__('admin.import.too_many', ['max' => $maxRows]));
                    } else {
                        $rows[$line] = self::values($row);
                    }
                }

                break; // the first sheet only
            }
        } catch (IOException|ReaderException) {
            throw new InvalidArgumentException(__('admin.import.unreadable'));
        } finally {
            $reader->close();
        }

        return [$headings ?? [], $rows];
    }

    /** Cell values, with a formula's last calculated result instead of its text. */
    private static function values(Row $row): array
    {
        return array_map(fn (Cell $cell) => $cell instanceof FormulaCell ? $cell->getComputedValue() : $cell->getValue(), $row->getCells());
    }

    /** A trimmed value with Western digits, or null when the cell is blank. */
    private static function clean(mixed $value): mixed
    {
        $value = is_string($value) ? trim(ArabicText::digits($value)) : $value;

        return $value === '' ? null : $value;
    }

    /** The template the admin fills in: an example sheet, the store's categories and a few notes. */
    public static function template(string $path): void
    {
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName(__('admin.import.sheet_products', [], 'ar'));
        $writer->addRow(Row::fromValues(array_map(fn ($f) => $f[1], array_values(self::FIELDS))));

        $categories = Category::orderBy('name')->get();
        $example = $categories->first()?->label() ?? '';
        $writer->addRow(Row::fromValues(['مطحنة ملح وفلفل', 'وصف المنتج', 'مطحنة يدوية', $example, 'KS-001', 5, 'أسود', 'Brand', 30, 45, 'https://example.com/a.jpg', 'لا', 'لا']));

        $writer->addNewSheetAndMakeItCurrent()->setName(__('admin.import.sheet_categories', [], 'ar'));
        $writer->addRow(Row::fromValues([self::FIELDS['category'][1], __('admin.import.path', [], 'ar')]));
        $categories->each(fn (Category $c) => $writer->addRow(Row::fromValues([$c->label(), $c->name])));

        $writer->addNewSheetAndMakeItCurrent()->setName(__('admin.import.sheet_notes', [], 'ar'));
        collect(trans('admin.import.notes', [], 'ar'))->each(fn ($line) => $writer->addRow(Row::fromValues([$line])));
        $writer->close();
    }
}
