<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Setting;
use App\Services\Mart\MartClient;
use App\Services\Mart\MartException;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class SyncOrders extends Command
{
    protected $signature = 'mart:sync-orders';

    protected $description = 'Keep local order statuses and earnings in step with Mart';

    public function handle(MartClient $mart): int
    {
        $since = Setting::get('orders_synced_at');
        $page = 1;
        $done = [];
        Log::channel('mart')->info('orders: started', ['since' => $since]);

        try {
            do {
                $response = $mart->getPatiently('orders', array_filter([
                    // Overlap so nothing falls between two runs.
                    'updated_since' => $since ? Carbon::parse($since)->subMinutes(10)->toIso8601String() : null,
                    'order' => 'asc',
                    'limit' => 100,
                    'page' => $page++,
                ]));

                Log::channel('mart')->info('orders: page read', ['page' => $page - 1, 'listed' => count($response['data']['orders'])]);

                foreach ($response['data']['orders'] as $summary) {
                    $reference = $summary['partner_reference'];
                    $order = Order::where('reference', $reference)->first();

                    // The overlap, and a cursor that waits for Mart, list the same change again: read it once.
                    $changedAt = $summary['updated_at'] ?? null;
                    $seen = "mart-order-seen:$reference";

                    if ($order && ! isset($done[$reference]) && ! ($changedAt && Cache::get($seen) === $changedAt)) {
                        $done[$reference] = true;
                        $this->update($mart, $order);
                        Cache::put($seen, $changedAt, now()->addDays(7));
                    }

                    // Remember how far we got, so a failed run resumes here instead of starting over.
                    if (isset($summary['updated_at'])) {
                        Setting::set('orders_synced_at', $summary['updated_at']);
                    }
                }
            } while ($response['meta']['pagination']['has_next'] ?? false);
        } catch (MartException $e) {
            $this->error($e->errorCode);
            Log::channel('mart')->error('orders: stopped, the next run resumes', [
                'code' => $e->errorCode, 'error' => $e->getMessage(), 'read' => count($done),
            ]);

            return self::FAILURE;
        }

        Log::channel('mart')->info('orders: finished', ['read' => count($done)]);
        $this->info('Updated '.count($done).' orders.');

        return self::SUCCESS;
    }

    private function update(MartClient $mart, Order $order): void
    {
        try {
            $detail = $mart->getPatiently('orders/'.$order->reference)['data']['order'];
        } catch (MartException $e) {
            // Only an order Mart no longer has may be skipped; anything else stops the run to try again.
            if ($e->errorCode !== 'order_not_found') {
                throw $e;
            }

            report($e);
            Log::channel('mart')->warning('orders: Mart no longer has this order', ['reference' => $order->reference]);

            return;
        }

        if (! in_array($order->status, [OrderStatus::Submitted, OrderStatus::Cancelled], true)) {
            $order->attention_reason = 'found_in_mart';
        }

        $before = $order->getOriginal('status');
        $order->applyMart($detail);
        Log::channel('mart')->info('orders: updated', [
            'reference' => $order->reference,
            'status' => $before?->value.' -> '.$order->status->value,
            'mart_status' => $order->mart_status_name,
            'attention' => $order->attention_reason,
        ]);
    }
}
