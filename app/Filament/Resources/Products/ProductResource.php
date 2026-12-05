<?php

namespace App\Filament\Resources\Products;

use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Category;
use App\Models\Product;
use App\Services\ArabicText;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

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

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('removed_at'))
            ->columns([
                ImageColumn::make('cover_image')->label(''),
                TextColumn::make('name')->label(__('admin.name'))->wrap()->searchable(query: function (Builder $query, string $search) {
                    $query->where('search_text', 'like', '%'.addcslashes(ArabicText::normalize($search), '%_\\').'%');
                }),
                // Searched through the name column: search_text holds the reference too.
                TextColumn::make('reference')->label(__('admin.product_reference'))->placeholder('—')->copyable()->sortable(),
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
                TernaryFilter::make('mart_active')->label(__('admin.mart_active')),
            ])
            ->filtersFormColumns(2)
            ->recordActions([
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
        return ['index' => ListProducts::route('/')];
    }
}
