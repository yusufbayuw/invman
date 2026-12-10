# File viewer LIST

Klik nama lampiran atau thumbnail pada halaman yang berwenang. PDF, gambar dan format
media yang didukung browser dapat dipratinjau, teks/CSV/JSON/XML dirender sebagai teks
biasa, dan dokumen Office/format lain tetap dapat diunduh. Pratinjau dibatasi 20 MiB
agar file besar tidak membebani browser; unduhan asli tidak terkena batas pratinjau.
Tidak ada viewer pihak ketiga, package baru, migration, atau menu baru.

- Satu dialog pada panel admin/publik dan halaman chat standalone; PDF existing
  memakai route preview yang sama. Tombol unduh memakai route existing untuk PDF,
  atau parameter download=1 pada route file. Dialog tertutup secara default.
- Lampiran laporan/komentar/hasil WO menggunakan TicketAttachmentController
  (visibilitas dan audit existing). Nota kas melalui readable revision, validasi
  lampiran, SHA-256 dan audit WorkOrderCashService; tidak membuka path nota ke UI.
- Lampiran kegiatan, bukti/ceklist serah-terima, foto/denah master dan riwayat
  memakai ID record serta otorisasi resource atau LoanHandoverQrService. Tidak
  menerima path bebas; path dibatasi folder yang dikenal. Root legacy menggunakan
  nama file hasil upload ULID/UUID/hash 40 karakter, termasuk foto checklist barang
  lama yang disimpan di root storage. Disk selain local/public tidak didukung oleh endpoint baru.
- Chat message card memakai route berbasis ID pesan, dibatasi pengirim/penerima,
  akun aktif dan chat enabled. Gallery/upload Chatify yang lama tidak dirombak.
- File yang sudah berada di disk publik tidak dimigrasikan oleh perubahan viewer.
  Endpoint baru melakukan otorisasi, tetapi URL storage publik lama tetap tunduk
  pada konfigurasi penyimpanan existing. Migrasi ke private storage adalah pekerjaan
  terpisah; jangan menganggap semua file legacy kini privat.
- Pratinjau memakai MIME respons dari server, same-origin, cache no-store, dan
  tidak menjalankan HTML/SVG. Data teks memakai textContent. URL blob dicabut
  ketika viewer ditutup. Ekspor Excel/CSV dan tautan unduh yang disengaja tetap
  berfungsi sebagai unduhan, tidak diintersep sebagai preview.
- Form edit menyediakan Lihat file tersimpan untuk lampiran yang sudah disimpan;
  rincian gedung, lantai, dan checklist barang mempunyai tautan viewer langsung.
  Jika browser tidak mendukung PDF tertanam, Buka di Tab Baru membuka endpoint
  yang sama tanpa layanan eksternal.

Uji lokal: feature tests GlobalFileViewerTest, LoanHandoverPdfTest,
TicketingCoreTest, TicketMaintenanceV3Test, WorkOrderProcurementV4Test.
Browser UAT existing juga memeriksa pembukaan PDF terautentikasi tanpa navigasi.
