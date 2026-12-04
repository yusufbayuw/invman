<x-filament-panels::page>
    <x-filament::section heading="Sistem Inti — selalu aktif" description="Pengguna, unit, peran, izin, pengaturan dan lisensi tetap tersedia.">
        <p class="text-sm text-gray-600 dark:text-gray-400">
            Modul OFF disembunyikan dan tidak dapat diakses oleh siapa pun, termasuk Super Admin. Data, histori, dan transaksi tetap tersimpan; aktifkan kembali modul untuk melanjutkan. Penguncian keselamatan aset dan jadwal lama tetap berlaku.
            Status submodul mengikuti ketergantungannya. Simpan untuk menerapkan perubahan ke seluruh aplikasi.
        </p>
    </x-filament::section>

    @error('module')
        <div role="alert" class="space-y-1 rounded-lg bg-danger-50 p-4 text-sm text-danger-700 dark:bg-danger-950 dark:text-danger-300">
            <p>{{ $message }}</p>
            <a href="{{ $this->getUrl() }}" class="font-semibold underline">Muat ulang halaman</a>
        </div>
    @enderror

    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}
        <div class="flex justify-end">
            <x-filament::button type="submit" icon="heroicon-o-check">Simpan Pengaturan</x-filament::button>
        </div>
    </form>
</x-filament-panels::page>
