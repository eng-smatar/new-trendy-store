<?php

namespace App\Filament\Resources\Brands;

use App\Filament\Resources\Brands\Pages\ListBrands;
use App\Models\Brand;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class BrandResource extends Resource
{
    protected static ?string $model = Brand::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-storefront';

    public static function getModelLabel(): string
    {
        return __('admin.brand');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.brands');
    }

    /** Brands come with the products (Mart's, or the name typed on an own product). */
    public static function canCreate(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        // Raster only: SVG can carry script.
        return $schema->components([
            FileUpload::make('logo')->label(__('admin.logo'))->image()->disk('public')->directory('brands')->visibility('public')
                ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])->maxSize(2048),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('products_count', 'desc')
            ->paginationPageOptions([25, 50, 150])
            ->columns([
                ImageColumn::make('logo')->label(__('admin.logo'))->disk('public'),
                TextColumn::make('name')->label(__('admin.name'))->searchable()->sortable(),
                TextColumn::make('products_count')->label(__('admin.products'))->counts('products')->sortable(),
            ])
            ->filters([TernaryFilter::make('logo')->label(__('admin.logo'))->nullable()])
            ->recordActions([EditAction::make()->modalHeading(fn (Brand $record) => $record->name)]);
    }

    public static function getPages(): array
    {
        return ['index' => ListBrands::route('/')];
    }
}
