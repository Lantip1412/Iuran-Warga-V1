# Iuran Warga v1

Aplikasi web natif berbasis **PHP 8** dan **MySQL** (tanpa framework dan tanpa dependensi eksternal/CDN) untuk mengelola pencatatan iuran warga tingkat RT/RW secara aman, efisien, dan 100% lokal di lingkungan **XAMPP**.

---

## Fitur Utama

1. **Dasbor Data Iuran (`index.php`)**
   - Grid **Bento Komunitas Cerah** menampilkan ringkasan total iuran terkumpul, total warga terdaftar, kartu **Aksi Cepat** (*Catat Pembayaran* & *Cetak / Ekspor Laporan*), dan 10 riwayat pembayaran terbaru.
   - Tautan cepat langsung menuju halaman catat pembayaran, kelola warga, laporan, dan profil detail warga.
2. **Kelola Data Warga (`warga.php` & `detail_warga.php`)**
   - Layout Bento 2 kolom (*sticky* formulir di kiri dan tabel daftar warga di kanan) untuk tambah, ubah, dan hapus data warga (beserta *cascade* riwayat pembayaran secara aman melalui `POST` + CSRF).
   - Pengurutan alami (*natural sorting*) berdasarkan **Blok** (mendukung angka Romawi `I`–`XXXIX`, angka biasa, maupun huruf) dan **Nomor Alamat** (mis. `Blok I/1`, `Blok I/2`, `Blok I/15`, `Blok II/1`).
   - Halaman profil warga menampilkan Bento 2 kolom (*Informasi Warga* + KPI *Total Pembayaran Tercatat*), riwayat lengkap, pintasan catat pembayaran, dan pintasan cetak/ekspor laporan warga tersebut.
3. **Catat Pembayaran Multi-Bulan / Borongan Parsial (`pembayaran.php` & `proses_pembayaran.php`)**
   - Layout Bento 2 kolom: formulir bernomor langkah dengan pencarian warga (`<datalist>`), kotak pilihan 12 bulan *tactile* (`>= 44px`), berdampingan dengan **Kartu Ringkasan Pembayaran Live (*sticky*)** dan modal konfirmasi sebelum simpan.
   - **Penanganan Pembayaran Borongan Parsial:** apabila pada pembayaran banyak bulan sekaligus terdapat sebagian bulan yang sudah dibayar sebelumnya dan sebagian belum, sistem secara otomatis **membatalkan hanya bulan yang sudah lunas** dan **tetap memproses bulan yang belum dibayar** dalam satu transaksi atomik (`FOR UPDATE`), lalu menampilkan notifikasi rincian berisi:
     - Daftar bulan yang dibayar saat ini beserta total nominalnya,
     - Daftar bulan yang sudah dibayar sebelumnya (dibatalkan),
     - Nominal **uang kembalian**.
4. **Laporan & Ekspor Multi-Format (`laporan.php` & `export_laporan.php`)**
   - 3 jenis filter laporan: **Per Bulan**, **Per Tahun** (dilengkapi tabel *Rekapitulasi per Bulan*), dan **Per Warga** (semua tahun atau tahun tertentu).
   - 3 format keluaran murni PHP (tanpa Composer/CDN):
     - **Cetak (A4):** tampilan cetak rapi `@media print` dengan 3 kolom tanda tangan horizontal.
     - **Unduh PDF (`.pdf`):** generator biner PDF 1.4 A4 natif PHP (mendukung multi-halaman, nomor halaman, metrik lebar font Helvetica AFM presisi, serta penyematan logo PNG/JPG).
     - **Unduh Excel (`.xlsx`):** generator arsip OOXML `.xlsx` natif PHP menggunakan `zlib` bawaan (mendukung format Rupiah, border penuh, *Fit to 1 Page Wide*, serta penyematan logo OOXML Drawing).
   - **Kop Surat, Logo, Tempat, Tanggal, & Penandatangan Tersimpan:** disimpan permanen di tabel `pengaturan_laporan` (mode hibrida: kosongkan bila ingin ditulis tangan, atau isi sekali agar otomatis muncul pada setiap laporan berikutnya).
5. **Antarmuka Aksesibel & Sistem Notifikasi Toast**
   - Mengusung konsep **Bento Komunitas Cerah**: palet kontras tinggi WCAG AA/AAA (`#1E3A5F` & `#0F766E`), tipografi dasar `16px` dengan angka `tabular-nums`, kotak input seragam `46px`, persyaratan input (`.field-requirement`) yang hanya muncul saat *hover* atau fokus di form, *skip-to-content link*, `aria-current="page"`, serta `<th scope="col">`.
   - Notifikasi toast menggunakan Popover API (`popover="manual"`) dengan fallback otomatis, pengumuman pembaca layar (`ariaNotify()` + *live region*), tombol tutup instan `×`, jeda otomatis saat *hover*/fokus, serta durasi adaptif (**5 detik** konfirmasi singkat, **8 detik** peringatan/error singkat, **60 detik** notifikasi pembayaran parsial/uang kembalian).

---

## Struktur Direktori

```text
iuran-warga-v1/
├── .htaccess                       # Proteksi directory listing & blokir file internal
├── .gitignore                      # Pengecualian berkas sensitif/lokal dari Git
├── README.md                       # Panduan umum & instalasi proyek
├── database.sql                    # Skema basis data + data contoh sintetis (10 warga, 100 transaksi)
├── koneksi.php                     # Pembungkus koneksi database tunggal (singleton)
├── navbar.php                      # Bilah navigasi utama & kontainer flash message
├── index.php                       # Halaman Dasbor Data Iuran
├── warga.php                       # Halaman Kelola Data Warga
├── proses_warga.php                # Handler POST CRUD warga
├── detail_warga.php                # Halaman Profil & Riwayat Pembayaran Warga
├── pembayaran.php                  # Halaman Catat Pembayaran Multi-Bulan
├── proses_pembayaran.php           # Handler POST pembayaran (termasuk parsial) & pembatalan
├── laporan.php                     # Halaman Laporan & Pengaturan Kop/Penandatangan
├── export_laporan.php              # Endpoint keluaran Cetak A4, Unduh PDF, & Unduh Excel
├── proses_pengaturan_laporan.php   # Handler POST simpan/kosongkan pengaturan kop & tanda tangan
├── includes/
│   ├── bootstrap.php               # Keamanan HTTP, sesi, CSRF, flash, helper, & koneksi DB
│   └── laporan_helper.php          # Kueri laporan, sanitasi Excel, generator PDF & XLSX natif
├── assets/
│   ├── css/style.css               # Tata letak responsif, toast, modal, & @media print A4
│   └── js/script.js                # Toast aksesibel, modal konfirmasi, interaksi form
├── uploads/
│   └── .htaccess                   # Proteksi folder unggahan logo kop surat
└── docs/
    └── DOKUMENTASI_KODE.md         # Dokumentasi teknis arsitektur, fungsi, DB, & keamanan
```

---

## Persyaratan Sistem

- **XAMPP** (atau stack Apache 2.4 + PHP 8.1+ + MySQL/MariaDB).
- Ekstensi PHP bawaan yang digunakan: `mysqli`, `zlib`, `mbstring`, `fileinfo` (tidak memerlukan `ext-gd`, `ext-zip`, maupun Composer).

---

## Cara Instalasi & Menjalankan di XAMPP

1. **Salin proyek ke `htdocs` XAMPP** (misalnya ke `C:\xampp\htdocs\iuran-warga-v1` atau `D:\xampp\htdocs\iuran-warga-v1`).
2. **Aktifkan Apache dan MySQL** melalui XAMPP Control Panel.
3. **Impor skema & data contoh basis data:**
   - Buka `http://localhost/phpmyadmin`, pilih menu **Import**, lalu pilih berkas `database.sql`.
   - File `database.sql` otomatis membuat basis data `db_iuran_warga`, tabel `warga`, `pembayaran_iuran`, `pengaturan_laporan`, serta 10 data warga sintetis dan 100 transaksi contoh acak.
4. **Sesuaikan konfigurasi koneksi (opsional):**
   - Secara bawaan, aplikasi menggunakan pengaturan lokal XAMPP (`host=localhost`, `user=root`, `pass=""`, `db=db_iuran_warga`) dan mendukung variabel lingkungan `DB_HOST`, `DB_USER`, `DB_PASS`, `DB_NAME`, `DB_PORT`.
5. **Buka aplikasi di browser:**
   - `http://localhost/iuran-warga-v1/`

---

## Ringkasan Keamanan

- **Anti SQL Injection:** 100% kueri berparameter menggunakan *Prepared Statements* (`mysqli::prepare` + `bind_param`).
- **Anti XSS & CSP Ketat:** Seluruh output HTML di-*escape* via `e()` (`UTF-8`, `ENT_QUOTES | ENT_SUBSTITUTE`), DOM JavaScript memakai `textContent` (nol `innerHTML`), dan header `Content-Security-Policy` memblokir skrip/gaya *inline* maupun sumber eksternal.
- **Anti CSRF:** Seluruh operasi ubah/hapus/simpan menggunakan metode `POST` dan token CSRF per sesi (`random_bytes(32)` + `hash_equals()`).
- **Keamanan Unggahan & Spreadsheet:** Validasi MIME/magic bytes/dimensi/batas piksel anti *decompression bomb* untuk logo kop surat, proteksi `.htaccess` pada `uploads/` & `includes/`, serta sanitasi anti *Excel Formula Injection*.

---

## Dokumentasi Teknis Lengkap

Untuk detail arsitektur, diagram alur, referensi fungsi, skema basis data, dan matriks keamanan, lihat [docs/DOKUMENTASI_KODE.md](docs/DOKUMENTASI_KODE.md).
