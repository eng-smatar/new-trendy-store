<?php

namespace App\Filament\Resources\Brands\Pages;

use App\Filament\Resources\Brands\BrandResource;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Artisan;

class ListBrands extends ListRecords
{
    protected static string $resource = BrandResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('fetch')->label(__('admin.brands_fetch'))->icon('heroicon-o-arrow-path')
                ->action(function () {
                    Artisan::queue('brands:sync');
                    Notification::make()->success()->title(__('admin.brands_fetch_queued'))->send();
                }),
        ];
    }
}
