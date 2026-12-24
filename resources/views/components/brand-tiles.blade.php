@props(['tiles'])
<ul class="grid grid-cols-3 gap-3 md:grid-cols-6 md:gap-6">
    @foreach ($tiles as $tile)
        <li>
            <a href="{{ url('/brands/'.$tile['brand']->id) }}" class="lift block text-center">
                <span class="grid aspect-square place-items-center overflow-hidden rounded-xl border border-line bg-white p-3">
                    @if ($logo = $tile['brand']->logoUrl())
                        <img src="{{ $logo }}" alt="" loading="lazy" class="size-full object-contain">
                    @else
                        <span class="font-bold" dir="auto" aria-hidden="true">{{ $tile['brand']->name }}</span>
                    @endif
                </span>
                <span class="mt-2 block text-sm font-medium" dir="auto">{{ $tile['brand']->name }}</span>
                <span class="block text-sm text-muted">{{ number_format($tile['products']) }}</span>
            </a>
        </li>
    @endforeach
</ul>
