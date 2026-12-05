<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Jobs\SubmitOrderToMart;
use App\Models\Order;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ResendOrders extends Command
{
    protected $signature = 'mart:resend-orders';

    protected $description = 'Retry approved orders that Mart has not confirmed';

    public function handle(): int
    {
        Order::where('status', OrderStatus::Approved)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->where('approved_at', '<=', now()->subMinute())
            ->pluck('id', 'reference')
            ->each(function (int $id, string $reference) {
                SubmitOrderToMart::dispatch($id);
                // Only runs with work are logged: this command runs every minute.
                Log::channel('mart')->info('resend: queued', ['reference' => $reference]);
            });

        return self::SUCCESS;
    }
}
