<x-filament-panels::page>
    <div class="grid grid-cols-1 gap-8 lg:grid-cols-2">
        <div>
            <h3 class="mb-4 text-lg font-medium text-gray-900 dark:text-gray-100">
                Deskripsi
            </h3>

            {{ $this->form }}
        </div>

        <div class="space-y-6">
            <div class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <h3 class="mb-4 text-lg font-medium text-gray-900 dark:text-gray-100">
                    Pratinjau
                </h3>

                <p class="whitespace-pre-line text-sm leading-relaxed text-gray-700 dark:text-gray-200">{{ $about['description'] ?? '' }}</p>
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <h3 class="mb-4 text-lg font-medium text-gray-900 dark:text-gray-100">
                    Informasi Aplikasi
                </h3>

                <dl class="space-y-2 text-sm">
                    <div class="flex justify-between gap-4">
                        <dt class="text-gray-500 dark:text-gray-400">Nama Aplikasi</dt>
                        <dd class="text-right font-medium text-gray-900 dark:text-gray-100">{{ $about['app_name'] ?? '' }}</dd>
                    </div>
                    <div class="flex justify-between gap-4">
                        <dt class="text-gray-500 dark:text-gray-400">Versi</dt>
                        <dd class="text-right font-medium text-gray-900 dark:text-gray-100">{{ $about['version'] ?? '' }}</dd>
                    </div>
                    <div class="flex justify-between gap-4">
                        <dt class="text-gray-500 dark:text-gray-400">Pengembang</dt>
                        <dd class="text-right font-medium text-gray-900 dark:text-gray-100">{{ $about['developer'] ?? '' }}</dd>
                    </div>
                    @foreach (($about['contacts'] ?? []) as $contact)
                        <div class="flex justify-between gap-4">
                            <dt class="text-gray-500 dark:text-gray-400">{{ $contact['label'] }}</dt>
                            <dd class="text-right font-medium text-gray-900 dark:text-gray-100">{{ $contact['value'] }}</dd>
                        </div>
                    @endforeach
                </dl>

                <p class="mt-4 text-xs text-gray-500 dark:text-gray-400">
                    Versi, pengembang, dan kontak bersifat hanya-baca (diatur lewat konfigurasi aplikasi).
                </p>
            </div>
        </div>
    </div>
</x-filament-panels::page>
