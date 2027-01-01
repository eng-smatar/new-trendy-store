<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Services\ArabicText;
use App\Services\Mart\MartClient;
use App\Services\Pricing;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class SyncCatalog extends Command
{
    protected $signature = 'mart:sync-catalog {--quick : Stock and prices only, without categories or descriptions}
        {--changed : Categories, and products edited since the last full or changed pass}';

    protected $description = 'Full sync of Mart categories and products';

    public function handle(MartClient $mart): int
    {
        ini_set('memory_limit', '256M'); // 1,000 products with descriptions per page

        // One catalogue pass at a time, whether quick, full or started from the admin.
        $lock = Cache::lock('mart-sync-catalog', 600);

        if (! $lock->get()) {
            $this->info('Another catalogue sync is running.');
            Log::channel('mart')->warning('catalog: skipped, another pass holds the lock', $this->options());

            return self::SUCCESS;
        }

        $mode = $this->option('quick') ? 'quick' : ($this->option('changed') ? 'changed' : 'full');
        $started = microtime(true);
        Log::channel('mart')->info('catalog: started', ['mode' => $mode]);

        try {
            $count = $this->sync($mart, (bool) $this->option('quick'), (bool) $this->option('changed'));
        } catch (Throwable $e) {
            Setting::set('sync_last_error', ['at' => now()->toIso8601String(), 'message' => $e->getMessage()]);
            report($e);
            // Cut short: a database error carries its whole query.
            Log::channel('mart')->error('catalog: failed', [
                'mode' => $mode, 'seconds' => round(microtime(true) - $started, 1), 'error' => Str::limit($e->getMessage(), 500),
            ]);
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }

        Setting::set('sync_last_success', now()->toIso8601String());
        Log::channel('mart')->info('catalog: finished', [
            'mode' => $mode,
            'read' => $count,
            'seconds' => round(microtime(true) - $started, 1),
            'peak_mb' => (int) round(memory_get_peak_usage(true) / 1048576),
            'products' => Product::count(),
            'shown_in_store' => Product::visible()->count(),
        ]);
        $this->info("Synced $count products.");

        return self::SUCCESS;
    }

    private function sync(MartClient $mart, bool $quick, bool $changed): int
    {
        // Mart's own latest updated_at, echoed back as sent. Without one, a changed pass is a full one.
        $since = $changed ? Setting::get('products_updated_cursor') : null;
        $latest = $since;

        if (! $quick) {
            $this->syncCategories($mart);
        }

        $overrides = Product::whereNotNull('price_override')->pluck('price_override', 'id');
        $now = now();
        $count = 0;
        $page = 1;

        do {
            $response = $mart->getPatiently('products', ['page' => $page++, 'limit' => 1000]
                + ($quick ? [] : ['include' => 'description'])
                + ($since ? ['updated_after' => $since] : []));
            Log::channel('mart')->info('catalog: page read', [
                'page' => $page - 1,
                'of' => $response['meta']['pagination']['total_pages'] ?? null,
                'rows' => count($response['data']['products']),
            ]);

            // Rows come in no promised order: keep the newest.
            foreach ($response['data']['products'] as $p) {
                if (isset($p['updated_at']) && (! $latest || Carbon::parse($p['updated_at'])->gt(Carbon::parse($latest)))) {
                    $latest = $p['updated_at'];
                }
            }

            $rows = array_map(function (array $p) use ($overrides, $now) {
                $cost = (float) $p['price']['group_price'];
                $public = (float) ($p['price']['public_price'] ?? $cost);
                $override = isset($overrides[$p['product_id']]) ? (float) $overrides[$p['product_id']] : null;

                return [
                    'id' => $p['product_id'],
                    'reference' => $p['reference'] ?? null,
                    'name' => $p['name'],
                    'description' => $p['description'] ?? null,
                    'description_short' => $p['description_short'] ?? null,
                    'category_id' => $p['category']['category_id'] ?? null,
                    'brand_name' => $p['brand']['name'] ?? null,
                    'cost_price' => $cost,
                    'public_price' => $public,
                    'selling_price' => Pricing::selling($cost, $public, $override),
                    'images' => json_encode($p['images'] ?? []),
                    'cover_image' => $p['cover_image'] ?? null,
                    'combinations' => json_encode($p['combinations'] ?? [], JSON_UNESCAPED_UNICODE),
                    'total_quantity' => ($p['in_stock'] ?? false) ? (int) $p['total_quantity'] : 0,
                    'search_text' => ArabicText::normalize(implode(' ', [
                        $p['name'], $p['reference'] ?? '', $p['brand']['name'] ?? '', $p['category']['category_name'] ?? '',
                    ])),
                    'mart_active' => ($p['status'] ?? null) === 'active',
                    'removed_at' => null,
                    'synced_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }, $response['data']['products']);

            // price_override, hidden, featured and created_at are never overwritten;
            // a quick pass has no descriptions, so it leaves those alone too.
            if ($rows) {
                $keep = ['id', 'created_at', ...($quick ? ['description', 'description_short'] : [])];
                $ids = array_column($rows, 'id');
                $new = array_diff($ids, Product::whereIn('id', $ids)->pluck('id')->all());
                Product::upsert($rows, ['id'], array_values(array_diff(array_keys($rows[0]), $keep)));
                // A product's first price becomes its special price: it stays until the admin changes it.
                Product::whereIn('id', $new)->where('selling_price', '>', 0)->update(['price_override' => DB::raw('selling_price')]);
            }
            $count += count($rows);
        } while ($response['meta']['pagination']['has_next'] ?? false);

        // Only reached when every page succeeded. An empty answer, or a partial read, removes nothing.
        if ($count && ! $since) {
            // Every row read was stamped $now. A list of their ids would exceed MySQL's 65,535 placeholders.
            $removed = Product::whereNull('removed_at')->where('is_own', false)
                ->where(fn ($q) => $q->whereNull('synced_at')->orWhere('synced_at', '!=', $now))
                ->update(['removed_at' => $now]);
            Log::channel('mart')->info('catalog: marked products Mart no longer lists', ['removed' => $removed]);
        }

        // A price override saved while pages were loading must win.
        Pricing::recalculate();

        if (! $quick && $latest) {
            Setting::set('products_updated_cursor', $latest);
            Log::channel('mart')->info('catalog: next changed pass starts from', ['updated_after' => $latest]);
        }

        return $count;
    }

    private function syncCategories(MartClient $mart): void
    {
        $categories = collect($mart->getPatiently('categories')['data']['categories'])->map(function (array $c) {
            $parts = array_map('trim', explode('>', $c['category_name']));

            return [
                'id' => $c['category_id'],
                'name' => implode(' > ', $parts),
                'parent_path' => count($parts) > 1 ? implode(' > ', array_slice($parts, 0, -1)) : null,
                'gender' => $c['gender'] ?? null,
            ];
        });
        $categories->chunk(500)->each(fn ($chunk) => Category::upsert($chunk->values()->all(), ['id']));
        Log::channel('mart')->info('catalog: categories saved', ['categories' => $categories->count()]);
    }
}
