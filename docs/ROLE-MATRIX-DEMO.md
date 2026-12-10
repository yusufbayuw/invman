# Demo matriks peran InvMan: TK, SD, SMP, SMA, Universitas

**Instalasi baru yang direkomendasikan:** jalankan php artisan invman:install lalu pilih demo. Seluruh tiga seeder organisasi dan RoleSeeder dijalankan otomatis. Tidak perlu mengaktifkan SEED_DEMO_USERS di .env. Sandi demo ditentukan saat instalasi (minimal 6 karakter bebas). Penjelasan seeder individual di bawah adalah referensi developer untuk QA terisolasi.

## Tujuan dan cakupan

Bertujuan mengeksplorasi alur lintas unit, jabatan dinamis Work Order, dan pengelola barang berbasis kelompok. **Bukan konfigurasi operasional final.**

- Lima unit contoh terisolasi: `[DEMO-ORG] TK`, SD, SMP, SMA, Universitas.
- **Akun `admin`** dengan sandi pilihan operator pada installer (fallback legacy untuk pemanggilan seeder langsung), menggunakan **role existing `admin`** (super-admin Filament Shield) untuk mengakses seluruh menu dan kewenangan yang diizinkan sistem. Akun ini dibuat hanya untuk demo local/testing; tidak mengubah akun admin yang sudah ada.
- Lima akun `sarpras.tk`, `sarpras.sd`, `sarpras.smp`, `sarpras.sma`, dan `sarpras.univ` dengan role existing `sarpras`, masing-masing tepat satu unit.
- Tiga akun `staf.fas`, `spv.fas`, dan `man.fas` dengan role existing `fasilitas` dan penugasan jabatan global.
- Satu akun `teknisi` **tanpa role fasilitas global**, dengan jabatan Teknisi. Atasan langsung adalah Staf Fasilitas; staf merupakan lead tim lapangan `[DEMO-ORG] Tim Teknis Fasilitas`. Hierarki: Manager → Supervisor → Staf → Teknisi.
- Dua akun `it` dan `perpus`, terhubung ke pengelola barang `[DEMO-ORG] IT` dan `[DEMO-ORG] Perpustakaan`, tanpa role fasilitas.
- Akun **`driver`** dengan data SIM A demonstrasi dan kendaraan contoh, tanpa role `fasilitas` global. Akun ini adalah identitas pengemudi, bukan admin peminjaman.
- Tiap unit memiliki kursi lipat (4), laptop (2), buku referensi (3), ditambah **11 master barang struktur** untuk bulk, komposit, contained, installed, dan bundle. Total 70 master barang, 95 Barang Satuan, 30 relasi pada lima unit; stok bulk 80 per unit tidak membuat Barang Satuan.
- Hubungan dibuat melalui `AssetRelationService` dan tidak memintas pemeriksaan akses, kepemilikan unit, kelompok pengelola, atau larangan siklus. SSD/RAM komposit dan switch terpasang tidak bisa dipinjam terpisah; bundle kamera/lampu adalah **definisi inventaris, bukan paket yang dapat otomatis dipinjam**. Cari dengan kode `INVMAN-ORG-<UNIT>-STRUCT-` di menu Barang/Barang Satuan.
- Satu draf peminjaman campuran laptop + buku di tiap unit (5 draf); semua masih `draft` dan **belum memblokir stok**.
- Lima workflow Work Order per unit, semuanya `draft`, dengan jabatan **Teknisi** sebagai target dispatch. TK: staf + pengesahan manager. SD/SMP/SMA: staf + supervisor + pengesahan manager. Universitas: sama dengan tambahan checkpoint estimasi pada supervisor. Teknisi bukan approver final.
- Jabatan `[DEMO-ORG]` terpisah; penugasan pengelola IT dan perpustakaan juga scoped berdasarkan kelompok inventaris.

## Pengamanan

**Gunakan hanya pada lingkungan local/testing terisolasi.** Seeder menolak production maupun staging dan mengharuskan `SEED_DEMO_USERS=true`. Semua akun menggunakan sandi demo yang sama (disimpan sebagai hash). Installer meminta minimal 6 karakter bebas; pemanggilan seeder langsung memakai SEEDED_USER_PASSWORD jika tersedia, atau fallback legacy password. Jangan menjalankan seeder di server yang dapat diakses publik, termasuk staging. Tidak ada perintah otomatis untuk membersihkan data atau mengubah data asli.

Khusus developer yang ingin menguji kelas seeder individual, jalankan dari root aplikasi setelah migrasi:

```bash
# .env pada lingkungan LOCAL atau TESTING terisolasi saja:
# APP_ENV=local (atau testing)
# SEED_DEMO_USERS=true
# Fallback legacy jika SEEDED_USER_PASSWORD tidak diatur: password

php artisan db:seed --class=RoleSeeder
php artisan db:seed --class=InvManRoleMatrixDemoSeeder
php artisan test --filter=InvManRoleMatrixDemoSeederTest
```

Username dibuat singkat agar mudah login untuk UAT lokal. Password `password` **hanya layak untuk database disposable yang tidak dapat diakses publik**. Akun yang sudah ada tidak di-reset. Identitas yang bertabrakan menyebabkan seeding ditolak. Pemanggilan ulang tidak menambah duplikasi. Seeder tidak mempublikasikan approval workflow, mengirim pinjaman, atau menjalankan transaksi riil. Karena PHP observer bisa membuat data turunan, gunakan hanya database disposable.

**Perhatian:** akun `admin` menggunakan role super-admin yang memiliki kewenangan lintas modul; password `password` tidak boleh digunakan di production atau sistem yang dapat diakses publik. Bila username `admin` telah dimiliki akun asli, seeder berhenti dan tidak mengubah sandi/role akun tersebut. Semua pengguna dengan role existing `fasilitas` saat ini memiliki akses fasilitas global melalui `User::isFacility()`. Jabatan `Staf Fasilitas`, `Supervisor Fasilitas`, dan `Manager Fasilitas` membedakan Work Order, **bukan** memisahkan akses ke seluruh modul. Jika diperlukan hierarki RBAC ketat, lakukan redesign policy + test terpisah. Jangan menganggap role `fasilitas` saat ini least-privilege.

## Skenario operasional tambahan (otomatis pada mode demo installer)

Seeder `InvManBusinessScenarioSeeder` adalah pendamping `InvManRoleMatrixDemoSeeder`, dan berjalan otomatis melalui installer. Untuk pengujian kelas individual, setelah seeder utama:

```bash
php artisan db:seed --class=InvManBusinessScenarioSeeder
php artisan test --filter=InvManBusinessScenarioSeederTest
```

Seeder pendamping menambah 5 kendaraan (termasuk bus yang disetujui dengan pengemudi dan kenek), 12 ruangan pada 5 gedung/lantai, 10 draf peminjaman ruangan/kendaraan, serta 12 pengajuan yang mencakup `submitted`, `approved`, `rejected`, `partially_approved`, `cancelled`, `checked_out`, `return_requested`, dan `returned`. Persetujuan dilakukan melalui `LoanRequestService`; serah-terima awal melalui `LoanCheckoutService` oleh pengelola dan dikonfirmasi peminjam; pengembalian juga memerlukan konfirmasi pihak kedua.

Selain tujuh tiket skenario manual, pengembalian rusak menghasilkan tiket otomatis melalui service peminjaman. Terdapat tujuh tiket laporan kerusakan manual melalui `TicketService` dan `TicketMaintenanceService`: `open`, `triaged`, `in_progress`, `waiting_parts`, `resolved`, `closed`, dan `cancelled`. Semua contoh menggunakan identitas `[DEMO-ORG]` dan `source_key` tersendiri untuk idempotensi. Workflow yang dikonfigurasi seeder utama tetap DRAFT, sehingga tiket menggunakan fallback kewenangan fasilitas existing; **ini belum memverifikasi approval Work Order bertingkat yang dipublikasikan**.

**Tambahan skenario:** satu ruangan masih dipakai melewati tenggat, satu ruangan telah dikembalikan dengan checklist rusak (otomatis diblokir dan dibuatkan tiket); keduanya memakai jam simulasi historis hanya selama pembuatan transaksi. Stok bulk kursi memiliki dua mutasi (20 + 5 - 2 = 23), dan aula universitas memiliki jadwal rutin Senin/Rabu/Jumat pukul 07–08. Tidak ada perubahan stok atau jadwal aset asli.

**Batas cakupan:** konflik stok/overbooking, pergantian pengemudi, koreksi administratif legacy tanpa bukti, dan penolakan otorisasi tetap diuji melalui automated test, bukan dengan menyisipkan keadaan database yang melanggar invariant. Tidak ada pembayaran sungguhan atau tarif baru.

Seeder pendamping hanya dapat dijalankan di local/testing terisolasi (`SEED_DEMO_USERS=true`). Transaksi terkirim memicu hold dan notifikasi aplikasi sebagaimana proses normal. Menjalankannya di production tidak diizinkan karena risiko transaksi demo dan akun berkredensial publik; untuk UAT dengan konfigurasi production, gunakan salinan database terisolasi tanpa data pengguna asli.

## Skenario Maintenance V4 (otomatis pada mode demo installer)

Installer menjalankan tahap ini otomatis. Untuk pengujian kelas individual:

```bash
php artisan db:seed --class=InvManAdvancedScenarioSeeder
php artisan test --filter=InvManAdvancedScenarioSeederTest
```

Seeder ini mensyaratkan PHP GD untuk membuat lampiran simulasi PNG. Tidak diikutsertakan pada DatabaseSeeder maupun seeder Full Demo yang dapat diotorisasi untuk production. Tetap membutuhkan local/testing terisolasi, semua modul terkait aktif, dan SEED_DEMO_USERS=true.

- Publikasikan **hanya** workflow SD demo versi 2 dengan pengadaan, kas, QC hasil, dan backlog RKA V4; lima draft lama dan snapshot tiket lama dipertahankan. Jika workflow SD sudah diubah operator, seeder menolak menimpanya.
- Akun tambahan **qc.fas** (mengikuti sandi seluruh akun demo) adalah pemeriksa penerimaan material terpisah dari penerima barang, dengan penugasan jabatan Staf Fasilitas scoped SD, tanpa role fasilitas global.
- Sembilan tiket baru memakai ruang demo yang terpisah: vendor menunggu supervisor, hybrid menunggu manager, stok tersedia sedang dikerjakan, pembelian menunggu manajer, uang muka menunggu penerimaan teknisi, hasil menunggu QC staf, pembelian dengan kas lunas dan pengerjaan ulang QC, penggantian aset dengan usulan RKA terbuka, dan hasil sementara dengan backlog RKA serta safety hold tetap aktif.
- Semua transisi melalui service aplikasi dan menyimpan histori asli dari skenario simulasi. Lampiran nota/hasil bertanda jelas DEMO - BUKAN BUKTI OPERASIONAL, tersimpan melalui mekanisme private existing.
- Pemanggilan ulang tidak mengulang keputusan, mengubah password, membuat lampiran duplikat, atau mereset tiket yang sudah dikerjakan pengguna.

Untuk UAT: login sarpras.sd untuk laporan/konfirmasi hasil; staf.fas untuk rencana dan pengadaan/QC; spv.fas dan man.fas untuk inbox persetujuan; teknisi untuk pekerjaan dan kas; qc.fas untuk pemeriksaan barang terpisah. Gunakan admin untuk melihat konfigurasi dan laporan. Skenario vendor/hybrid tersedia pada tahap persetujuan, bukan histori vendor selesai. Tidak menyisipkan koreksi transaksi palsu untuk melewati larangan membuka kembali pengembalian fisik.

## Eksplorasi yang disarankan

1. **Isolasi unit**: login Sarpras TK dan pastikan tidak bisa melihat/mengubah pengajuan SD, SMP, SMA, dan Universitas; coba URL langsung dan payload Livewire yang dimodifikasi.
2. **Kelompok pengelola**: login pengelola IT, periksa hanya kebutuhan/jenis barang IT yang dapat dikelola; pengelola perpustakaan hanya buku; kebutuhan lain dalam kegiatan campuran tidak boleh bisa diputuskan olehnya.
3. **Stok dan jadwal**: ajukan 2 unit laptop pada jam yang sama, lalu pengajuan kedua; pastikan tidak ada overbooking. Uji peminjaman multi-unit, partial return, pengembalian terlambat dan checklist dua pihak.
4. **Workflow Kerusakan**: tinjau alur TK dua checkpoint vs universitas yang mensyaratkan estimasi. Untuk UAT advanced, jalankan seeder V4 eksplisit di atas; workflow draft lainnya tetap harus dipublikasikan secara sadar oleh administrator.
5. **Hierarki**: cabut penugasan, nonaktifkan akun, ganti supervisor, coba self-approval dan approval out-of-order; sistem harus memblokir. Periksa distribusi pekerjaan dari Staf ke Teknisi, kemampuan teknisi menerima/menyelesaikan tugas, dan visibilitas tiket tim.
6. **Global vs scoped**: audit khusus apakah akun staf, supervisor dan manager fasilitas perlu menu/aksi berbeda. Seeder sengaja tidak menyamarkan akses global existing.
7. **Audit trail**: inspeksi histori approval, serah-terima, perubahan status, alasan override, sumber notifikasi, dan akses ke dokumen.

## Kriteria pengujian

`InvManRoleMatrixDemoSeederTest` dan `InvManBusinessScenarioSeederTest` memeriksa guard opt-in/production, jumlah 5 unit/13 pengguna/inventaris/draf, hubungan atasan langsung dan keanggotaan tim teknisi, scoped membership IT vs Perpustakaan, idempotensi, akun existing tidak diubah, serta penolakan collision. Ini belum menggantikan integrasi penuh CI MySQL dan browser UAT.

Demo ini ditujukan untuk UAT lokal, bukan data awal production.

## Catatan teknisi

Akun teknisi tidak mendapat akses `fasilitas` global. Work Order assignment berjabatan `Teknisi` bersifat global untuk keperluan demo lintas lima unit. Keanggotaan `TicketTeamMember` bersifat tim lapangan dengan Staf Fasilitas sebagai lead dan Teknisi sebagai bawahannya. Workflow tetap DRAFT; setelah dipublikasikan oleh admin yang berhak, lakukan uji dispatch, akses tiket, dan kewenangan teknisi sesuai kondisi sesungguhnya.
