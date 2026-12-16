@php($review = $getLivewire()->review)
<div class="space-y-4">
    <p class="text-sm text-gray-500">{{ __('admin.import.review_help') }}</p>
    <dl class="grid grid-cols-2 gap-3 md:grid-cols-4">
        @foreach (['created' => 'review_created', 'updated' => 'review_updated', 'skipped' => 'review_skipped', 'categories' => 'review_categories'] as $key => $label)
            <div class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                <dt class="text-sm text-gray-500">{{ __("admin.import.$label") }}</dt>
                <dd class="text-2xl font-semibold">{{ $review[$key] ?? 0 }}</dd>
            </div>
        @endforeach
    </dl>
    @foreach (['conflicts' => ['review_conflicts', 'text-warning-600'], 'updated_rows' => ['review_updates', 'text-info-600']] as $key => [$label, $color])
        @if (! empty($review[$key]))
            <div>
                <p class="font-medium {{ $color }}">{{ __("admin.import.$label") }}: {{ count($review[$key]) }}</p>
                <ul class="mt-2 max-h-48 list-disc space-y-1 overflow-y-auto ps-5 text-sm">
                    @foreach (array_slice($review[$key], 0, 50, true) as $row => $message)
                        <li>{{ __('admin.import.row', ['row' => $row, 'message' => $message]) }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
    @endforeach
    @if (! empty($review['errors']))
        <div>
            <p class="font-medium text-danger-600">{{ __('admin.import.review_errors') }}: {{ count($review['errors']) }}</p>
            <ul class="mt-2 max-h-72 list-disc space-y-1 overflow-y-auto ps-5 text-sm">
                @foreach (array_slice($review['errors'], 0, 50, true) as $row => $message)
                    <li>{{ __('admin.import.row', ['row' => $row, 'message' => $message]) }}</li>
                @endforeach
            </ul>
        </div>
    @endif
</div>
