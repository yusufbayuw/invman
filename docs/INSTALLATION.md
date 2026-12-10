# Instalasi awal LIST

Siapkan PHP dan ekstensi sesuai README, Composer dependencies, frontend build, .env,
APP_URL/lisensi yang valid, dan database khusus aplikasi. MySQL/MariaDB database
perlu dibuat terlebih dahulu; untuk SQLite, file yang belum ada dibuat oleh migrasi.

Jalankan dari root aplikasi:

    php artisan invman:install

Pilih salah satu profil interaktif:

| Profil | Environment | Data awal |
| --- | --- | --- |
| production | production | Role/permission, kategori tiket bawaan migrasi, referensi jabatan WO, satu administrator asli |
| clean | non-production | Referensi yang sama dan satu administrator, tanpa data contoh |
| demo | local/testing terisolasi | Role/permission, lima unit organisasi, 14 akun, enam struktur aset, 27 kegiatan, histori serah-terima, checklist, tiket, Maintenance V4, material/kas/QC/backlog |

Mode production wajib mengikuti konfigurasi keamanan yang sudah berlaku: HTTPS,
APP_DEBUG=false, cookie secure, konfigurasi proxy yang tepat, dan tanpa konfigurasi
password/akun demo. Installer tidak mengubah APP_ENV untuk meloloskan pilihan.

Username/email admin diminta pada production/clean. Pada demo, akun admin memakai
username admin; daftar akun lain muncul setelah instalasi. Password diminta
tersembunyi dan dikonfirmasi. Production/clean wajib minimal 16 karakter dengan
huruf besar/kecil, angka dan simbol. Mode demo (local/testing terisolasi saja)
minimal 6 karakter bebas, tanpa syarat kombinasi karakter. Sandi tidak dicetak
atau ditulis ke .env. Semua akun demo menggunakan sandi yang Anda pilih.

Installer memeriksa database dan lisensi sebelum menulis data, membuat APP_KEY
hanya jika kosong, memigrasikan schema, menyiapkan storage link bila belum ada,
dan menjalankan bootstrap dalam transaksi. Database yang sudah berisi data
operasional, master, atau akun ditolak tanpa reset. Jika migrasi gagal, periksa
koneksi dan migrate:status; migrasi schema/berkas bukan bagian dari rollback transaksi
seed. Jangan gunakan installer untuk update produksi. Jangan menjalankan
migrate:fresh/db:wipe atau menghapus data untuk memaksa installer.

Installer adalah titik masuk baru untuk instalasi awal. Seeder legacy dan command
provisioning terpisah dipertahankan untuk kompatibilitas, pengujian dan pemeliharaan
yang disengaja; tidak dicampurkan dengan dataset baru. Installer tidak memasang
Composer/npm, web server, database server, atau mengaktifkan cron/worker sendiri.
Siapkan infrastruktur sesuai README. Jangan expose mode demo ke internet.

Pengujian: php artisan test --filter=InstallInvManTest.
