<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head><meta charset="utf-8"></head>
<body style="font-family: Tahoma, Arial, sans-serif; color: #1d1a22; line-height: 1.7">
    <h1 style="font-size: 20px">{{ __('admin.mail.heading') }}</h1>
    <p>{{ __('admin.reference') }}: <bdi dir="ltr"><strong>{{ $order->reference }}</strong></bdi></p>

    <h2 style="font-size: 16px">{{ __('admin.customer') }}</h2>
    <p>
        {{ __('admin.name') }}: {{ $order->first_name }} {{ $order->last_name }}<br>
        {{ __('admin.phone') }}: <bdi dir="ltr">{{ $order->phone }}</bdi><br>
        @if ($order->email)
            {{ __('admin.email') }}: <bdi dir="ltr">{{ $order->email }}</bdi><br>
        @endif
        {{ __('admin.gender') }}: {{ __("admin.$order->gender") }}
    </p>

    <h2 style="font-size: 16px">{{ __('admin.mail.shipment') }}</h2>
    <p>{{ __('admin.address') }}: {{ $order->fullAddress() }}</p>
    @if ($order->notes)
        <p style="white-space: pre-line">{{ __('admin.notes') }}: {{ $order->notes }}</p>
    @endif
    <ul>
        @foreach ($order->items as $item)
            <li>{{ $item->name }}@if ($item->options_label) ({{ $item->options_label }})@endif: <bdi dir="ltr">{{ $item->quantity }} × {{ number_format((float) $item->unit_price, 2) }} ₪</bdi></li>
        @endforeach
    </ul>
    <p>
        {{ __('admin.products_total') }}: <bdi dir="ltr">{{ number_format((float) $order->products_total, 2) }} ₪</bdi><br>
        {{ __('admin.shipping_fee') }}: <bdi dir="ltr">{{ number_format((float) $order->shipping_fee, 2) }} ₪</bdi><br>
        {{ __('admin.free_shipping') }}: {{ $order->free_shipping ? __('admin.yes') : __('admin.no') }}<br>
        <strong>{{ __('admin.customer_total') }}: <bdi dir="ltr">{{ number_format((float) $order->customer_total, 2) }} ₪</bdi></strong>
    </p>
    @unless ($order->quote_verified)
        <p>{{ __('admin.unverified') }}</p>
    @endunless
    <p><a href="{{ $url }}" style="display: inline-block; background: #3f2878; color: #fff; padding: 10px 20px; border-radius: 8px; text-decoration: none">{{ __('admin.mail.review') }}</a></p>
</body>
</html>
