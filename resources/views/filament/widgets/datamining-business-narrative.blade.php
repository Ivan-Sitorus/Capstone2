<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot name="heading">
            {{ $summary['title'] }}
        </x-slot>

        <div class="space-y-5 text-sm text-gray-700 dark:text-gray-200">
            <p class="text-base font-semibold text-gray-950 dark:text-white">
                {{ $summary['headline'] }}
            </p>

            @if (! empty($summary['meaning']))
                <div class="space-y-2">
                    <p class="font-semibold text-gray-950 dark:text-white">Apa artinya?</p>
                    <ul class="list-disc space-y-1 pl-5">
                        @foreach ($summary['meaning'] as $sentence)
                            <li>{{ $sentence }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if (! empty($summary['confidence']['level']))
                <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                    <p class="font-semibold text-gray-950 dark:text-white">
                        Tingkat keyakinan: {{ $summary['confidence']['level'] }}
                    </p>
                    <p class="mt-1 text-gray-600 dark:text-gray-300">
                        {{ $summary['confidence']['note'] }}
                    </p>
                </div>
            @endif

            @if (! empty($summary['caveats']))
                <div class="space-y-2">
                    <p class="font-semibold text-gray-950 dark:text-white">Perlu diingat</p>
                    <ul class="list-disc space-y-1 pl-5 text-gray-600 dark:text-gray-300">
                        @foreach ($summary['caveats'] as $caveat)
                            <li>{{ $caveat }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @foreach ($summary['details'] as $detail)
                @if (! empty($detail['rows']))
                    <div class="space-y-2">
                        <p class="font-semibold text-gray-950 dark:text-white">{{ $detail['title'] }}</p>
                        <dl class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach ($detail['rows'] as $row)
                                <div class="flex items-start justify-between gap-4 py-2">
                                    <dt class="text-gray-700 dark:text-gray-200">{{ $row['label'] }}</dt>
                                    <dd class="text-right font-medium text-gray-950 dark:text-white">{{ $row['value'] }}</dd>
                                </div>
                            @endforeach
                        </dl>
                    </div>
                @endif
            @endforeach
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
