{{-- Same-origin preview; each route re-authorizes the document. --}}
<div class="space-y-3">
    <p class="text-sm text-gray-600 dark:text-gray-400">
        Periksa isi dokumen sebelum mengunduh. Jika browser tidak dapat menampilkan pratinjau, gunakan tombol Unduh PDF.
    </p>

    <div class="overflow-hidden rounded-lg border border-gray-200 bg-white dark:border-white/10">
        <iframe
            title="{{ $title ?? 'Pratinjau dokumen PDF' }}"
            src="{{ $previewUrl }}"
            class="block w-full"
            style="height: clamp(220px, 55vh, 720px);"
            loading="eager"
            referrerpolicy="no-referrer"
        >
            Browser tidak mendukung pratinjau PDF.
        </iframe>
    </div>

    <div class="flex flex-wrap items-center justify-end gap-2">
        <x-filament::button
            tag="a"
            :href="$downloadUrl"
            target="_blank"
            rel="noopener noreferrer"
            icon="heroicon-o-arrow-down-tray"
        >
            Unduh PDF
        </x-filament::button>
    </div>
</div>
