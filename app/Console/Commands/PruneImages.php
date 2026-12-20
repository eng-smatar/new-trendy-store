<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Support\ImageUrl;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PruneImages extends Command
{
    protected $signature = 'images:prune';

    protected $description = 'Delete uploaded product images that no product uses any more';

    public function handle(): int
    {
        $disk = Storage::disk('public');
        $used = Product::where('is_own', true)->pluck('images')->flatten()
            ->map(fn ($image) => ImageUrl::ownPath((string) $image) ?? (string) $image)->flip();
        $deleted = 0;

        foreach ($disk->files('own-products') as $path) {
            // A day's grace: an upload waits here until its product is saved, and a replaced image may still be on a page being edited.
            if (! $used->has($path) && $disk->lastModified($path) < now()->subDay()->getTimestamp()) {
                $disk->delete($path);
                $deleted++;
            }
        }

        $this->info("Deleted $deleted unused images.");

        return self::SUCCESS;
    }
}
