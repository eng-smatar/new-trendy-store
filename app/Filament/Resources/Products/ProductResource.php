<?php

namespace App\Filament\Resources\Products;

use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ImportProducts;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Category;
use App\Models\Product;
use App\Services\ArabicText;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cube';

    public static function getModelLabel(): string
    {
        return __('admin.product');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.products');
    }

    /** Only the admin's own products are edited here: Mart's come from the sync. */
    public static function canEdit(Model $record): bool
    {
        return $record->is_own;
    }

    public static function canDelete(Model $record): bool
    {
        return $record->is_own;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(2)->columnSpanFull()->schema([
                TextInput::make('name')->label(__('admin.name'))->required()->maxLength(500)->columnSpanFull(),
                TextInput::make('reference')->label(__('admin.product_reference'))->maxLength(255),
                TextInput::make('brand_name')->label(__('admin.filters.brand'))->maxLength(255),
                // A product without a category never shows: listing filters work on categories.
                Select::make('category_id')->label(__('admin.filters.category'))->required()->searchable()
                    ->options(fn () => ManageSettings::categoryOptions())->columnSpanFull(),
                TextInput::make('cost_price')->label(__('admin.unit_cost'))->numeric()->required()->minValue(0)->maxValue(1000000),
                TextInput::make('public_price')->label(__('admin.selling_price'))->numeric()->required()->gte('cost_price')->maxValue(1000000),
                Textarea::make('description_short')->label(__('admin.description_short'))->maxLength(1000)->columnSpanFull(),
                RichEditor::make('description')->label(__('admin.description'))->columnSpanFull(),
                FileUpload::make('images')->label(__('admin.images'))->multiple()->reorderable()->maxFiles(8)->image()
                    ->disk('public')->directory('own-products')->visibility('public')
                    // Raster only: SVG can carry script.
                    ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])->maxSize(2048)->columnSpanFull(),
                // Options such as colour or size. Without any, one stock figure covers the product.
                Repeater::make('combinations')->label(__('admin.options'))->columns(3)->columnSpanFull()->defaultItems(0)->live()->schema([
                    Hidden::make('id'),
                    TextInput::make('attributes.0.group')->label(__('admin.option_group'))->required()->maxLength(100),
                    TextInput::make('attributes.0.name')->label(__('admin.option_value'))->required()->maxLength(100),
                    TextInput::make('available_quantity')->label(__('admin.stock'))->numeric()->integer()->required()->minValue(0)->maxValue(100000),
                ]),
                TextInput::make('total_quantity')->label(__('admin.stock'))->numeric()->integer()->required()->default(0)->minValue(0)->maxValue(100000)
                    ->hidden(fn (Get $get) => filled($get('combinations'))),
                Toggle::make('hidden')->label(__('admin.hidden')),
                Toggle::make('featured')->label(__('admin.featured')),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('removed_at'))
            ->columns([
                // disabledClick: the row's own link would swallow the link to the store.
                ViewColumn::make('cover_image')->label('')->view('filament.columns.product-thumbnail')->disabledClick(),
                TextColumn::make('name')->label(__('admin.name'))->wrap()->searchable(query: function (Builder $query, string $search) {
                    $query->where('search_text', 'like', '%'.addcslashes(ArabicText::normalize($search), '%_\\').'%');
                }),
                // Searched through the name column: search_text holds the reference too.
                TextColumn::make('reference')->label(__('admin.product_reference'))->placeholder('—')->copyable()->sortable()
                    ->description(fn (Product $record) => $record->is_own ? __('admin.own_product') : null),
                TextColumn::make('cost_price')->label(__('admin.unit_cost'))->money('ILS')->sortable(),
                TextColumn::make('selling_price')->label(__('admin.selling_price'))->money('ILS')->sortable(),
                TextColumn::make('profit')->label(__('admin.profit'))->money('ILS')
                    ->state(fn (Product $record) => round($record->selling_price - $record->cost_price, 2))
                    // Percentage is the share of the selling price that is profit.
                    ->description(fn (Product $record) => $record->selling_price > 0
                        ? round(($record->selling_price - $record->cost_price) / $record->selling_price * 100, 1).'%'
                        : null)
                    ->color(fn (Product $record) => $record->selling_price > $record->cost_price ? 'success' : 'danger')
                    ->sortable(query: fn (Builder $query, string $direction) => $query->orderByRaw(
                        'selling_price - cost_price '.($direction === 'desc' ? 'desc' : 'asc'),
                    )),
                TextColumn::make('price_override')->label(__('admin.price_override'))->money('ILS')->placeholder('—'),
                TextColumn::make('total_quantity')->label(__('admin.stock'))->sortable(),
                ToggleColumn::make('hidden')->label(__('admin.hidden')),
                ToggleColumn::make('featured')->label(__('admin.featured')),
                ToggleColumn::make('facebook')->label(__('admin.facebook')),
            ])
            ->filters([
                TernaryFilter::make('in_store')->label(__('admin.filters.in_store'))->queries(
                    true: fn (Builder $query) => $query->whereIn('id', Product::visible()->select('id')),
                    false: fn (Builder $query) => $query->whereNotIn('id', Product::visible()->select('id')),
                ),
                TernaryFilter::make('in_stock')->label(__('admin.filters.in_stock'))->queries(
                    true: fn (Builder $query) => $query->where('total_quantity', '>', 0),
                    false: fn (Builder $query) => $query->where('total_quantity', '<=', 0),
                ),
                TernaryFilter::make('has_profit')->label(__('admin.filters.has_profit'))->queries(
                    true: fn (Builder $query) => $query->whereColumn('selling_price', '>', 'cost_price'),
                    false: fn (Builder $query) => $query->whereColumn('selling_price', '<=', 'cost_price'),
                ),
                TernaryFilter::make('price_override')->label(__('admin.filters.own_price'))->nullable(),
                SelectFilter::make('category')->label(__('admin.filters.category'))->searchable()
                    ->options(fn () => ManageSettings::categoryOptions())
                    // A category includes its subcategories.
                    ->query(fn (Builder $query, array $data) => $query->when(
                        $data['value'],
                        fn (Builder $query, $id) => $query->whereIn('category_id', Category::findOrFail($id)->branchIds()),
                    )),
                SelectFilter::make('brand_name')->label(__('admin.filters.brand'))->searchable()
                    ->options(fn () => Product::whereNotNull('brand_name')->distinct()->orderBy('brand_name')->pluck('brand_name', 'brand_name')->all()),
                self::rangeFilter('selling_price', __('admin.selling_price')),
                self::rangeFilter('profit', __('admin.profit'), 'ROUND(selling_price - cost_price, 2)'),
                TernaryFilter::make('featured')->label(__('admin.featured')),
                TernaryFilter::make('hidden')->label(__('admin.hidden')),
                TernaryFilter::make('facebook')->label(__('admin.facebook')),
                TernaryFilter::make('is_own')->label(__('admin.own_product')),
                TernaryFilter::make('mart_active')->label(__('admin.mart_active')),
            ])
            ->filtersFormColumns(2)
            ->toolbarActions([
                BulkAction::make('facebook_on')->label(__('admin.facebook_add'))->icon('heroicon-o-plus')->deselectRecordsAfterCompletion()
                    ->action(fn (Collection $records) => Product::whereKey($records->modelKeys())->update(['facebook' => true])),
                BulkAction::make('facebook_off')->label(__('admin.facebook_remove'))->icon('heroicon-o-minus')->deselectRecordsAfterCompletion()
                    ->action(fn (Collection $records) => Product::whereKey($records->modelKeys())->update(['facebook' => false])),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
                Action::make('price')->label(__('admin.set_price'))->icon('heroicon-o-pencil')
                    ->schema(fn (Product $record) => [
                        TextInput::make('price_override')->label(__('admin.price_override'))
                            ->helperText(__('admin.price_help', ['cost' => $record->cost_price, 'public' => $record->public_price ?? '—']))
                            ->numeric()->minValue((float) $record->cost_price)->maxValue(99999999)
                            ->validationMessages(['min' => __('admin.errors.override_below_cost', ['cost' => $record->cost_price])]),
                    ])
                    ->fillForm(fn (Product $record) => ['price_override' => $record->price_override])
                    ->action(fn (Product $record, array $data) => $record->update([
                        'price_override' => filled($data['price_override']) ? $data['price_override'] : null,
                    ])),
            ]);
    }

    private static function rangeFilter(string $name, string $label, ?string $expression = null): Filter
    {
        $column = $expression ?? $name;

        return Filter::make($name.'_range')
            ->schema([
                TextInput::make('from')->label($label.' — '.__('admin.filters.from'))->numeric(),
                TextInput::make('to')->label($label.' — '.__('admin.filters.to'))->numeric(),
            ])
            // CAST: bound decimals arrive as text, which SQLite would not compare as numbers.
            ->query(fn (Builder $query, array $data) => $query
                ->when(is_numeric($data['from'] ?? null), fn (Builder $q) => $q->whereRaw("$column >= CAST(? AS DECIMAL(10,2))", [$data['from']]))
                ->when(is_numeric($data['to'] ?? null), fn (Builder $q) => $q->whereRaw("$column <= CAST(? AS DECIMAL(10,2))", [$data['to']])))
            ->indicateUsing(fn (array $data) => is_numeric($data['from'] ?? null) || is_numeric($data['to'] ?? null)
                ? $label.': '.($data['from'] ?? '…').' - '.($data['to'] ?? '…')
                : null);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProducts::route('/'),
            'create' => CreateProduct::route('/create'),
            'import' => ImportProducts::route('/import'),
            'edit' => EditProduct::route('/{record}/edit'),
        ];
    }
}
