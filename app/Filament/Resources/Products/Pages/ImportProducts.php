<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Services\ArabicText;
use App\Services\ProductImport;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/** Upload a spreadsheet, match its columns and values to the store's, check, then import. */
class ImportProducts extends Page
{
    protected static string $resource = ProductResource::class;

    protected string $view = 'filament.pages.import-products';

    public ?array $data = [];

    /** Where the uploaded file is kept (private disk) until the import is done. */
    #[Locked]
    public string $path = '';

    /** @var array<int, string> */
    #[Locked]
    public array $headings = [];

    /** @var array<int, string> a sample value for each column */
    #[Locked]
    public array $samples = [];

    /** @var array<int, array{key: string, value: string, count: int}> */
    #[Locked]
    public array $categoryValues = [];

    #[Locked]
    public array $brandValues = [];

    #[Locked]
    public array $optionValues = [];

    #[Locked]
    public array $review = [];

    public function getTitle(): string
    {
        return __('admin.import.title');
    }

    public function mount(): void
    {
        $this->form->fill(['update_existing' => true]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('template')->label(__('admin.import.template'))->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->action(function () {
                    $file = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
                    ProductImport::template($file);

                    return response()->download($file, 'products-template.xlsx')->deleteFileAfterSend();
                }),
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Wizard::make([
                Step::make(__('admin.import.step_file'))->schema([
                    FileUpload::make('file')->label(__('admin.import.file'))->helperText(__('admin.import.file_help'))->required()->storeFiles(false)->maxSize(10240)
                        ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel']),
                ])->afterValidation(fn () => $this->readFile()),

                Step::make(__('admin.import.step_columns'))->description(__('admin.import.columns_help'))->schema(fn () => [
                    Grid::make(2)->schema(collect(ProductImport::FIELDS)->map(fn (array $field, string $name) => Select::make("map.$name")
                        ->label(__("admin.import.fields.$name"))->options($this->columnOptions())->searchable()
                        ->placeholder(__('admin.import.not_imported'))->required($field[0]))->values()->all()),
                    Toggle::make('update_existing')->label(__('admin.import.update_existing')),
                ])->afterValidation(fn () => $this->collectValues()),

                Step::make(__('admin.import.step_categories'))->description(__('admin.import.categories_help'))
                    ->schema(fn () => $this->categoryFields())->afterValidation(fn () => $this->check()),

                Step::make(__('admin.import.step_values'))->description(__('admin.import.values_help'))
                    ->visible(fn () => $this->brandValues || $this->optionValues)
                    ->schema(fn () => $this->valueFields())->afterValidation(fn () => $this->check()),

                Step::make(__('admin.import.step_review'))->schema([
                    View::make('filament.pages.import-review'),
                ]),
            ])->submitAction(new HtmlString(Blade::render('<x-filament::button type="submit">'.e(__('admin.import.run')).'</x-filament::button>'))),
        ]);
    }

    /** @return array<int, string> */
    private function columnOptions(): array
    {
        return collect($this->headings)->map(fn ($h, $i) => ($h !== '' ? $h : '#'.($i + 1)).(isset($this->samples[$i]) ? ' — '.mb_strimwidth($this->samples[$i], 0, 30, '…') : ''))->all();
    }

    private function categoryFields(): array
    {
        $existing = ManageSettings::categoryOptions();

        return collect($this->categoryValues)->map(fn (array $v, int $i) => Grid::make(3)->schema([
            Select::make("categories.$i.choice")->label($v['value'].' ('.$v['count'].')')->required()->searchable()->live()
                ->options(['__new' => __('admin.import.category_new'), '__skip' => __('admin.import.category_skip')] + $existing),
            TextInput::make("categories.$i.new_name")->label(__('admin.import.new_name'))->required()->maxLength(255)
                ->visible(fn (Get $get) => $get("categories.$i.choice") === '__new'),
            Select::make("categories.$i.parent")->label(__('admin.import.parent'))->searchable()->options($existing)
                ->visible(fn (Get $get) => $get("categories.$i.choice") === '__new'),
        ])->key("category-$i"))->all();
    }

    private function valueFields(): array
    {
        $brands = Product::whereNotNull('brand_name')->distinct()->orderBy('brand_name')->limit(300)->pluck('brand_name')->all();
        $field = fn (string $group, array $values, ?array $datalist) => collect($values)->map(fn (array $v, int $i) => TextInput::make("$group.$i")
            ->label($v['value'].' ('.$v['count'].')')->maxLength(255)->datalist($datalist))->all();

        return [
            ...($this->brandValues ? [Section::make(__('admin.import.brands'))->columns(3)->schema($field('brands', $this->brandValues, $brands))] : []),
            ...($this->optionValues ? [Section::make(__('admin.import.options'))->columns(3)->schema($field('options', $this->optionValues, null))] : []),
        ];
    }

    /** Keep the upload, read its headings and match them to the store's fields. */
    private function readFile(): void
    {
        $upload = collect($this->form->getComponent(fn ($component) => $component instanceof FileUpload)?->getRawState() ?? [])
            ->first(fn ($file) => $file instanceof TemporaryUploadedFile);

        if (! $upload) {
            throw ValidationException::withMessages(['data.file' => __('admin.import.unreadable')]);
        }

        $this->discardFile();
        $this->path = $upload->store('imports', 'local');

        try {
            [$headings, $rows] = ProductImport::read(Storage::disk('local')->path($this->path));
        } catch (InvalidArgumentException $e) {
            $this->discardFile();

            throw ValidationException::withMessages(['data.file' => $e->getMessage()]);
        }

        $this->headings = array_map(fn ($h) => trim((string) $h), array_values($headings));
        $this->samples = collect(array_keys($this->headings))->mapWithKeys(fn ($i) => [$i => (string) collect($rows)->pluck($i)->first(fn ($v) => $v !== null && $v !== '')])->all();
        $this->data['map'] = ProductImport::autoMap($this->headings, (array) Setting::get('import_mapping'));
    }

    /** Which values of the mapped columns the admin has to decide on, with a first guess for each. */
    private function collectValues(): void
    {
        [, $rows] = ProductImport::read($this->file());
        $map = $this->mapping();

        Setting::set('import_mapping', collect($map)->filter(fn ($c) => $c !== null)->map(fn ($c) => $this->headings[$c])->all());

        $list = fn (?int $column) => $column === null ? [] : collect(ProductImport::distinct($rows, $column))
            ->map(fn (array $v, string $key) => $v + ['key' => $key])->values()->all();

        $this->categoryValues = $list($map['category']);
        $this->brandValues = $list($map['brand']);
        $this->optionValues = $list($map['option']);

        $byLabel = Category::all()->groupBy(fn (Category $c) => ArabicText::normalize($c->label()));
        $this->data['categories'] = collect($this->categoryValues)->map(function (array $v) use ($byLabel) {
            $exact = $byLabel->get($v['key']);
            // Not an exact match: offer the closest label when it is nearly the same, else a new category.
            $near = $exact ? null : $byLabel->map(fn ($c, $label) => [similar_text($v['key'], $label, $percent), $percent, $c->first()->id])
                ->sortByDesc(fn ($m) => $m[1])->first(fn ($m) => $m[1] >= 85);

            return ['choice' => $exact && $exact->count() === 1 ? $exact->first()->id : ($near[2] ?? '__new'), 'new_name' => $v['value'], 'parent' => null];
        })->all();
        $this->data['brands'] = array_column($this->brandValues, 'value');
        $this->data['options'] = array_column($this->optionValues, 'value');
    }

    /** Run the import without saving, for the review step. */
    private function check(): void
    {
        try {
            $this->review = (new ProductImport)->run($this->file(), $this->mapping(), $this->valueMaps(), dryRun: true, update: (bool) ($this->data['update_existing'] ?? true));
        } catch (InvalidArgumentException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            throw new Halt;
        }
    }

    public function import(): void
    {
        $this->form->validate();
        $this->check();

        if (($this->review['created'] ?? 0) + ($this->review['updated'] ?? 0) === 0) {
            Notification::make()->warning()->title(__('admin.import.nothing'))->send();

            return;
        }

        $result = (new ProductImport)->run($this->file(), $this->mapping(), $this->valueMaps(), update: (bool) ($this->data['update_existing'] ?? true));
        $this->discardFile();

        $notes = collect([...$result['updated_rows'], ...$result['conflicts']])->map(fn ($message) => e($message))->take(15);
        Notification::make()->title(__('admin.import.done', ['created' => $result['created'], 'updated' => $result['updated']]))
            ->body($notes->isEmpty() ? null : new HtmlString($notes->implode('<br>').(count($result['updated_rows']) + count($result['conflicts']) > 15 ? '<br>…' : '')))
            ->{$result['conflicts'] ? 'warning' : 'success'}()->persistent()->send();
        $this->redirect(ProductResource::getUrl('index'));
    }

    /** @return array<string, int|null> */
    private function mapping(): array
    {
        return collect(ProductImport::FIELDS)->map(function ($field, $name) {
            $column = $this->data['map'][$name] ?? null;

            return $column === null || $column === '' ? null : (int) $column;
        })->all();
    }

    private function valueMaps(): array
    {
        $text = fn (string $group, array $values) => collect($values)->mapWithKeys(fn (array $v, int $i) => [$v['key'] => trim((string) ($this->data[$group][$i] ?? ''))])->all();

        return [
            'category' => collect($this->categoryValues)->mapWithKeys(function (array $v, int $i) {
                $answer = $this->data['categories'][$i] ?? [];
                $choice = $answer['choice'] ?? null;

                return [$v['key'] => match (true) {
                    $choice === '__skip' => ['skip' => true],
                    $choice === '__new' => ['new' => trim((string) ($answer['new_name'] ?? '')), 'parent' => ($answer['parent'] ?? null) ?: null],
                    default => ['id' => (int) $choice],
                }];
            })->all(),
            'brand' => $text('brands', $this->brandValues),
            'option' => $text('options', $this->optionValues),
        ];
    }

    private function file(): string
    {
        return Storage::disk('local')->path($this->path);
    }

    private function discardFile(): void
    {
        if ($this->path !== '') {
            Storage::disk('local')->delete($this->path);
            $this->path = '';
        }
    }
}
