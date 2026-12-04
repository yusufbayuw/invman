# Manajemen Modul

Pengaturan → Manajemen Modul tersedia hanya bagi role super admin yang dikonfigurasi Filament Shield. Default seluruh modul baru ON; nilai Chat yang sudah ada dipertahankan. Modul inti tidak dapat dimatikan. Status konfigurasi dan status efektif berbeda jika induk atau prasyarat dinonaktifkan.

Hard Disable: status efektif hanya ON/OFF. Modul OFF tidak muncul pada menu, pencarian, dashboard dan histori serta menolak akses langsung dan tindakan server, termasuk Super Admin. Transaksi dan data tidak dihapus atau diubah otomatis karena toggle; aktifkan kembali modul untuk melanjutkan. Pengajuan campuran yang memuat jenis OFF tidak ditampilkan pada daftar kegiatan; jenis ON tetap dapat diproses pada daftar reservasi yang sesuai. Saat Work Order OFF, tiket advanced yang mempunyai kasus perawatan tidak dapat diakses atau diproses; tiket simple dan laporan non-perawatan tetap dapat berjalan selama modul tiket ON. Mode tiket tidak diubah. Tiket otomatis dari kerusakan pengembalian dan penguncian keselamatan/jadwal yang sudah tercatat tetap dilindungi sebagai invariansi keselamatan; tidak menjadi alasan membuka akses modul OFF. Scheduler peminjaman dan SLA melewati transaksi yang dinonaktifkan.

Pengaturan dicatat pada module_setting_audits. Perubahan berlaku global, bukan per unit atau per role, tanpa restart worker. Jalankan migrasi sebelum memakai halaman. Jangan ubah permission Shield hanya untuk menonaktifkan modul.

## Verifikasi sebelum rilis

- Jalankan php artisan test --no-ansi pada SQLite dan MySQL.
- Pastikan akses Resource, Page, Livewire, impor, aksi relasi, direct URL, QR, dashboard, favorit, notifikasi, dan scheduler sesuai konfigurasi.
- Uji peminjaman campuran, draf lama, pengembalian rusak, perawatan simple/advanced, safety hold, persetujuan, riwayat, reaktivasi dan perubahan konfigurasi bersamaan.
- UAT setiap role di staging; jangan merge jika ada jalur yang melewati pengaturan atau transaksi berubah saat dinonaktifkan. Pastikan reaktivasi memulihkan akses sesuai hak awal.
