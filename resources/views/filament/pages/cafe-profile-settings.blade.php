<x-filament-panels::page>
    @php
        $logoUrl = $this->previewUrl($this->data['logo_path'] ?? null);
        $heroUrl = $this->previewUrl($this->data['hero_path'] ?? null);
    @endphp

    <div class="grid grid-cols-1 gap-8 xl:grid-cols-2">
        <div>
            <h3 class="mb-4 text-lg font-medium text-gray-900 dark:text-gray-100">
                Identitas & Kontak
            </h3>

            {{ $this->form }}
        </div>

        <div class="space-y-6">
            <div class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <h3 class="mb-4 text-lg font-medium text-gray-900 dark:text-gray-100">
                    Pratinjau Logo
                </h3>

                @if ($logoUrl)
                    <img src="{{ $logoUrl }}" alt="Logo cafe" class="h-24 w-24 rounded-xl object-cover ring-1 ring-gray-200 dark:ring-gray-700">
                @else
                    <div class="flex h-24 w-24 items-center justify-center rounded-xl bg-gray-100 text-xs text-gray-500 dark:bg-gray-700 dark:text-gray-400">
                        Default
                    </div>
                @endif
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <h3 class="mb-4 text-lg font-medium text-gray-900 dark:text-gray-100">
                    Pratinjau Hero
                </h3>

                <div class="w-full overflow-hidden rounded-lg bg-gray-100 dark:bg-gray-700" style="aspect-ratio: 16 / 9;">
                    @if ($heroUrl)
                        <img src="{{ $heroUrl }}" alt="Gambar hero cafe" class="h-full w-full object-cover">
                    @else
                        <div class="flex h-full w-full items-center justify-center text-sm text-gray-500 dark:text-gray-400">
                            Belum ada gambar hero (16:9)
                        </div>
                    @endif
                </div>
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <h3 class="mb-4 text-lg font-medium text-gray-900 dark:text-gray-100">
                    Pratinjau Tampilan
                </h3>

                <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <div class="rounded-xl border border-gray-200 p-3 dark:border-gray-700" style="max-width: 320px;">
                        <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-gray-400">Mobile</p>
                        <div class="overflow-hidden rounded-lg">
                            @if ($heroUrl)
                                <img src="{{ $heroUrl }}" alt="" class="h-20 w-full object-cover">
                            @endif
                            <div class="flex items-center gap-2 bg-gray-50 p-2 dark:bg-gray-700">
                                @if ($logoUrl)
                                    <img src="{{ $logoUrl }}" alt="" class="h-8 w-8 rounded-lg object-cover">
                                @endif
                                <span class="truncate text-sm font-semibold text-gray-900 dark:text-gray-100">{{ $this->data['name'] ?: 'MinePOS' }}</span>
                            </div>
                        </div>
                    </div>

                    <div class="rounded-xl border border-gray-200 p-3 dark:border-gray-700">
                        <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-gray-400">Desktop</p>
                        <div class="overflow-hidden rounded-lg">
                            @if ($heroUrl)
                                <img src="{{ $heroUrl }}" alt="" class="h-24 w-full object-cover">
                            @endif
                            <div class="flex items-center gap-2 bg-gray-50 p-2 dark:bg-gray-700">
                                @if ($logoUrl)
                                    <img src="{{ $logoUrl }}" alt="" class="h-8 w-8 rounded-lg object-cover">
                                @endif
                                <span class="truncate text-sm font-semibold text-gray-900 dark:text-gray-100">{{ $this->data['name'] ?: 'MinePOS' }}</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <p class="text-xs text-gray-500 dark:text-gray-400">
                Gambar disimpan di disk <code>public</code> pada folder <code>cafe/</code> dengan nama ber-hash untuk cache busting. Reset akan menghapus file dan memakai tampilan default.
            </p>
        </div>
    </div>
</x-filament-panels::page>
