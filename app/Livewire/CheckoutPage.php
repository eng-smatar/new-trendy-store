<?php

namespace App\Livewire;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Town;
use App\Models\User;
use App\Notifications\NewOrderReceived;
use App\Services\ArabicText;
use App\Services\Cart;
use App\Services\Checkout;
use App\Services\CheckoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('components.layouts.store')]
class CheckoutPage extends Component
{
    public string $first_name = '';

    public string $last_name = '';

    public string $phone = '';

    public string $email = '';

    public string $gender = '';

    public string $district_id = '';

    public string $town_id = '';

    public string $address_line1 = '';

    public string $notes = '';

    /** The total the customer is looking at; confirming only goes through if it still holds. */
    #[Locked]
    public ?float $shownTotal = null;

    /** Mart's figures when they differ from the local ones. */
    #[Locked]
    public ?array $confirmed = null;

    public string $notice = '';

    public function updatedDistrictId(): void
    {
        $this->town_id = '';
        $this->confirmed = null;
        $this->notice = '';
    }

    public function updatedTownId(): void
    {
        $this->confirmed = null;
        $this->notice = '';
    }

    protected function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', 'max:40', 'regex:/^\+?(?:[\s\-()]*[0-9]){7,}[\s\-()]*$/'],
            'email' => ['nullable', 'email', 'max:255'],
            'gender' => ['required', Rule::in(['male', 'female'])],
            'district_id' => ['required', Rule::exists('towns', 'district_id')],
            'town_id' => ['required', Rule::exists('towns', 'id')->where('district_id', $this->district_id)->where('available', true)],
            'address_line1' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function place(Cart $cart, Checkout $checkout)
    {
        $this->notice = '';

        $this->phone = trim(ArabicText::digits($this->phone));

        $data = $this->validate();

        if (! Setting::get('ordering_enabled')) {
            return $this->notice = Setting::get('closed_message');
        }

        $phoneKey = 'order-phone:'.preg_replace('/\D/', '', $data['phone']);
        // Mobile networks put many shoppers behind one address, so its limit is loose; the phone's is tight.
        $ipKey = 'order-ip:'.request()->ip();

        if (RateLimiter::tooManyAttempts($phoneKey, 3) || RateLimiter::tooManyAttempts($ipKey, 30)
            || ! RateLimiter::attempt('order-try:'.request()->ip(), 30, fn () => true)) {
            return $this->notice = __('store.too_many');
        }

        $lock = Cache::lock('checkout:'.session()->getId(), 60);

        if (! $lock->get()) {
            return null;
        }

        try {
            $lines = $cart->lines();

            if ($lines->isEmpty() || $lines->contains('available', false)) {
                return $this->redirect(url('/cart'));
            }

            if (Cart::total($lines) < (float) Setting::get('min_order_amount')) {
                return $this->notice = __('store.min_order', ['amount' => Setting::get('min_order_amount')]);
            }

            $town = Town::findOrFail($data['town_id']);
            $details = collect($data)->except(['district_id', 'town_id'])->map(fn ($v) => $v === '' ? null : $v)->all();
            $orders = $this->drafts($lines, $town)->each->fill($details);

            try {
                $figures = $orders->map(fn (Order $order) => $checkout->quoteAny($order, $town));
            } catch (CheckoutException $e) {
                $this->confirmed = null;

                return $this->notice = $e->getMessage();
            }

            $combined = self::combine($figures);

            if (abs($combined['customer_total'] - (float) $this->shownTotal) >= 0.01) {
                // Public properties reach the browser: combine() leaves out our margin (expected_net).
                $this->confirmed = $combined;

                return $this->notice = __('store.totals_changed');
            }

            try {
                DB::transaction(function () use ($orders, $figures) {
                    foreach ($orders as $i => $order) {
                        $order->fill($figures[$i])->save();
                        $order->items()->saveMany($order->items);

                        foreach ($order->is_own ? $order->items : [] as $item) {
                            Product::takeStock($item->product_id, $item->combination_id, $item->quantity);
                        }
                    }
                });
            } catch (CheckoutException $e) {
                return $this->notice = $e->getMessage();
            }

            // The orders are saved: a queue that is down must not turn them into an error for the customer.
            $orders->each(fn (Order $order) => rescue(fn () => Notification::send(User::all(), new NewOrderReceived($order))));

            RateLimiter::hit($phoneKey, 3600);
            RateLimiter::hit($ipKey, 3600);
            $cart->clear();

            foreach ($orders as $order) {
                session()->push('placed_orders', $order->reference);
            }

            return $this->redirect(url("/orders/{$orders[0]->reference}/done").'?'.http_build_query(['with' => $orders->skip(1)->pluck('reference')->all()]));
        } finally {
            $lock->release();
        }
    }

    /** One unsaved order for Mart's products and one for the admin's own: Mart can only deliver its own. */
    private function drafts($lines, Town $town)
    {
        return $lines->groupBy(fn (array $l) => (int) $l['product']->is_own)->sortKeys()
            ->map(fn ($group, $own) => $this->draft($group, $town, (bool) $own))->values();
    }

    /** One set of figures for what the customer sees: delivery is charged per order. */
    private static function combine($figures): array
    {
        $charged = $figures->reject(fn (array $f) => $f['free_shipping']);

        return [
            'products_total' => round($figures->sum('products_total'), 2),
            'shipping_fee' => round($charged->sum('shipping_fee'), 2),
            'free_shipping' => $charged->isEmpty(),
            'customer_total' => round($figures->sum('customer_total'), 2),
        ];
    }

    /** An unsaved order built from some cart lines at current prices. */
    private function draft($lines, Town $town, bool $own): Order
    {
        $order = new Order([
            'reference' => Order::newReference(),
            'is_own' => $own,
            'status' => OrderStatus::PendingReview,
            'town_id' => $town->id,
            'town_name' => $town->name,
            'district_name' => $town->district_name,
        ]);

        return $order->setRelation('items', $lines->values()->map(fn (array $line) => new OrderItem([
            'product_id' => $line['product']->id,
            'combination_id' => $line['combination_id'],
            'name' => $line['product']->name,
            'options_label' => $line['options'],
            'quantity' => $line['quantity'],
            'unit_price' => $line['unit_price'],
            'unit_cost' => $line['product']->cost_price,
        ])));
    }

    public function render(Cart $cart, Checkout $checkout)
    {
        $lines = $cart->lines()->filter(fn ($l) => $l['available']);
        $town = $this->town_id !== '' ? Town::where('available', true)->find($this->town_id) : null;

        $figures = $this->confirmed;

        $orders = $town && $lines->isNotEmpty() ? $this->drafts($lines, $town) : collect();

        if (! $figures && $orders->isNotEmpty()) {
            $local = $orders->map(fn (Order $order) => $checkout->localFigures($order, $town, $checkout->freeShippingAllowed()));
            $figures = $local->contains(null) ? null : self::combine($local);
        }

        $this->shownTotal = $figures['customer_total'] ?? null;

        return view('livewire.checkout-page', [
            'lines' => $lines,
            'subtotal' => Cart::total($lines),
            'figures' => $figures,
            'split' => $orders->count() > 1,
            'districts' => Town::where('available', true)->orderBy('district_id')->get(['district_id', 'district_name'])->unique('district_id'),
            'towns' => $this->district_id !== ''
                ? Town::where('available', true)->where('district_id', $this->district_id)->orderBy('name')->get(['id', 'name'])
                : collect(),
        ])->title(__('store.checkout'))
            ->layoutData(['robots' => 'noindex, nofollow']);
    }
}
