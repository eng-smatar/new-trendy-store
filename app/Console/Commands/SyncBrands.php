<?php

namespace App\Console\Commands;

use App\Models\Brand;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class SyncBrands extends Command
{
    /** Mart's public page of brands: the only place their logos are published (the API has names only). */
    private const SOURCE = 'https://mart.ps/manufacturers';

    protected $signature = 'brands:sync';

    protected $description = 'List the brands the products use and fetch missing logos from Mart';

    public function handle(): int
    {
        Brand::sync();

        $key = fn (string $name) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
        $http = fn () => Http::timeout(60)->withUserAgent('Mozilla/5.0 (compatible; store-brand-logos)');
        $page = $http()->get(self::SOURCE);

        if (! $page->ok()) {
            $this->error('Mart\'s brands page did not load: '.$page->status());

            return self::FAILURE;
        }

        preg_match_all('/data-name="([^"]*)" data-names="([^"]*)" data-id_manufacturer="\d+".*?manufacturer_logo">\s*<img src="([^"]*)"/s', $page->body(), $boxes, PREG_SET_ORDER);
        $logos = [];

        foreach ($boxes as [, $name, $names, $src]) {
            foreach ([$name, ...explode(',', $names)] as $spelling) {
                $logos[$key($spelling)] = html_entity_decode($src);
            }
        }

        $found = [];

        // Only brands without a logo: one the admin uploaded, or an earlier fetch, is never replaced.
        foreach (Brand::whereNull('logo')->get() as $brand) {
            $url = $logos[$key($brand->name)] ?? '';

            if (str_starts_with($url, 'https://') && ($image = $http()->get($url))->ok()
                && in_array(@getimagesizefromstring($image->body())[2] ?? null, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
                $found[$brand->id] = $image->body();
            }
        }

        // A brand without a logo gets Mart's stock picture: a file several brands share is not a logo.
        $copies = array_count_values(array_map('md5', $found));
        $saved = 0;

        foreach ($found as $id => $body) {
            if ($copies[md5($body)] === 1) {
                $path = "brands/$id".image_type_to_extension(getimagesizefromstring($body)[2]);
                Storage::disk('public')->put($path, $body);
                Brand::whereKey($id)->update(['logo' => $path]);
                $saved++;
            }
        }

        $this->info('Brands: '.Brand::count().", new logos: $saved, still without a logo: ".Brand::whereNull('logo')->count().'.');

        return self::SUCCESS;
    }
}
