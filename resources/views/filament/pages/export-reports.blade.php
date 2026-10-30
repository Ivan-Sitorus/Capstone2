<x-filament-panels::page>
    <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
        @php
            $cards = [
                'sales' => [
                    'title' => 'Penjualan',
                    'description' => 'Daftar pesanan beserta pelanggan, kasir, tipe pesanan, pembayaran, subtotal, diskon, dan total.',
                ],
                'profit' => [
                    'title' => 'Pendapatan & Laba',
                    'description' => 'Rekap harian pendapatan, HPP, dan laba kotor berdasarkan harga modal yang tersimpan pada item pesanan.',
                ],
                'ingredient_stock' => [
                    'title' => 'Data Bahan Baku',
                    'description' => 'Snapshot stok bahan baku saat ini, ambang stok rendah, jumlah batch, tanggal kedaluwarsa terdekat, dan supplier.',
                ],
                'ingredient_usage' => [
                    'title' => 'Pemakaian Bahan Baku',
                    'description' => 'Pemakaian bahan baku per tanggal, bahan, menu, jumlah, tipe pergerakan, dan referensi.',
                ],
            ];
        @endphp

        @foreach ($cards as $key => $card)
            <section
                wire:key="export-card-{{ $key }}"
                class="rounded-xl border border-gray-200 bg-white p-6 shadow-sm dark:border-white/10 dark:bg-gray-900"
            >
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">
                    {{ $card['title'] }}
                </h2>

                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                    {{ $card['description'] }}
                </p>

                <div class="mt-5 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <label
                            for="export-{{ $key }}-start"
                            class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300"
                        >
                            Dari
                        </label>

                        <input
                            id="export-{{ $key }}-start"
                            type="date"
                            wire:model="ranges.{{ $key }}.start"
                            class="block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-950 shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-white"
                        >

                        @error("ranges.{$key}.start")
                            <p class="mt-1 text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label
                            for="export-{{ $key }}-end"
                            class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300"
                        >
                            Sampai
                        </label>

                        <input
                            id="export-{{ $key }}-end"
                            type="date"
                            wire:model="ranges.{{ $key }}.end"
                            class="block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-950 shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-white"
                        >

                        @error("ranges.{$key}.end")
                            <p class="mt-1 text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <div class="mt-5">
                    <x-filament::button
                        wire:click="download('{{ $key }}')"
                        wire:loading.attr="disabled"
                        wire:target="download"
                    >
                        Download Excel
                    </x-filament::button>
                </div>
            </section>
        @endforeach
    </div>

    <section
        wire:poll.5s
        class="mt-8 rounded-xl border border-gray-200 bg-white p-6 shadow-sm dark:border-white/10 dark:bg-gray-900"
    >
        <h2 class="text-base font-semibold text-gray-950 dark:text-white">
            Riwayat Ekspor
        </h2>

        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
            Berkas diproses di latar belakang dan dihapus otomatis setelah {{ config('limits.export_retention_days') }} hari.
        </p>

        <div class="mt-4 divide-y divide-gray-100 dark:divide-white/10">
            @forelse ($exports as $export)
                <div wire:key="export-history-{{ $export['id'] }}" class="flex flex-col gap-2 py-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <div class="flex items-center gap-2">
                            <span class="text-sm font-medium text-gray-950 dark:text-white">{{ $export['report'] }}</span>
                            <x-filament::badge :color="$export['color']">{{ $export['status'] }}</x-filament::badge>
                        </div>

                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                            {{ $export['range'] }}
                            @if ($export['rows'] !== null)
                                &middot; {{ number_format($export['rows'], 0, ',', '.') }} baris
                            @endif
                        </p>

                        @if ($export['error'])
                            <p class="mt-1 text-xs text-danger-600 dark:text-danger-400">{{ $export['error'] }}</p>
                        @endif
                    </div>

                    @if ($export['downloadUrl'])
                        <a
                            href="{{ $export['downloadUrl'] }}"
                            class="text-sm font-medium text-primary-600 hover:underline dark:text-primary-400"
                        >
                            Unduh
                        </a>
                    @endif
                </div>
            @empty
                <p class="py-3 text-sm text-gray-500 dark:text-gray-400">
                    Belum ada ekspor.
                </p>
            @endforelse
        </div>
    </section>
</x-filament-panels::page>
