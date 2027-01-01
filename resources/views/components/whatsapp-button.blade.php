{{-- Floating chat button: opens WhatsApp with the admin's number and a ready first message. Hidden while no number is set. --}}
@props(['text'])
@if ($number = ltrim((string) \App\Models\Setting::get('whatsapp'), '+'))
    <a href="https://wa.me/{{ $number }}?text={{ rawurlencode($text) }}" target="_blank" rel="noopener"
       aria-label="{{ __('store.whatsapp_chat') }}" title="{{ __('store.whatsapp_chat') }}"
       class="whatsapp-float fixed start-4 bottom-4 z-30 grid size-14 place-items-center rounded-full bg-[#1fa855] text-white shadow-lg transition hover:scale-105 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ink">
        <svg viewBox="0 0 24 24" class="size-8" fill="currentColor" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2Zm0 18.2a8.200 8.200 0 0 1-4.200-1.150l-.3-.18-3 .78.8-2.900-.2-.3A8.200 8.200 0 1 1 12 20.200Zm4.500-6.100c-.250-.120-1.460-.720-1.690-.800-.230-.080-.390-.120-.560.120-.160.250-.640.800-.780.970-.140.160-.290.180-.540.060a6.700 6.700 0 0 1-1.980-1.220 7.400 7.400 0 0 1-1.370-1.700c-.140-.250 0-.380.110-.500.110-.110.250-.290.370-.430.120-.140.160-.250.250-.410.080-.160.040-.310-.020-.430-.060-.120-.560-1.340-.760-1.840-.200-.480-.400-.420-.560-.420h-.470a.900.900 0 0 0-.660.310c-.230.250-.860.840-.860 2.050s.880 2.380 1 2.540c.120.160 1.740 2.650 4.200 3.720.590.250 1.050.400 1.400.520.590.190 1.130.160 1.550.100.470-.070 1.460-.600 1.660-1.170.200-.580.200-1.070.140-1.170-.060-.100-.220-.160-.470-.290Z"/></svg>
    </a>
@endif
