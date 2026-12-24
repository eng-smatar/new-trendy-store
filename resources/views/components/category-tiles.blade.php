@props(['tiles'])
<ul class="grid grid-cols-2 gap-3 md:grid-cols-4 md:gap-6">
    @foreach ($tiles as $tile)
        <li>
            <a href="{{ url('/categories/'.$tile['category']->id) }}" class="lift block">
                <span class="block aspect-square overflow-hidden rounded-xl bg-white">
                    <img src="{{ $tile['image'] }}" alt="" loading="lazy" class="size-full object-contain p-4">
                </span>
                <span class="mt-3 flex items-baseline justify-between gap-2">
                    <span class="title-3" dir="auto">{{ $tile['category']->label() }}</span>
                    <span class="shrink-0 text-sm text-muted">{{ number_format($tile['products']) }}</span>
                </span>
            </a>
        </li>
    @endforeach
</ul>
