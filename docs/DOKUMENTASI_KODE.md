# Dokumentasi Kode Web — Iuran Warga v1

Dokumen ini menjelaskan secara terperinci arsitektur, alur kerja, skema basis data, fungsi inti, dan kontrol keamanan pada aplikasi web natif **Iuran Warga v1**.

---

## 1. Arsitektur Sistem & Alur Permintaan

Aplikasi dibangun dengan pendekatan **Multi-Page Application (MPA) PHP 8 Natif** menggunakan pola **PRG (*Post-Redirect-Get*)** untuk seluruh operasi penulisan data agar mencegah pengiriman ulang formulir (*double submit*) saat halaman dimuat ulang.

```mermaid
flowchart LR
    Browser["Browser Pengguna"] -->|GET Halaman| View["Halaman PHP (index, warga, pembayaran, laporan, detail_warga)"]
    Browser -->|POST + CSRF| Handler["Handler PHP (proses_warga, proses_pembayaran, proses_pengaturan_laporan)"]
    Browser -->|GET Ekspor| Export["export_laporan.php (Print A4 / PDF / XLSX)"]
    View --> Core["koneksi.php -> includes/bootstrap.php"]
    Handler --> Core
    Export --> Core
    Export --> Helper["includes/laporan_helper.php"]
    View --> Helper
    Handler --> Helper
    Core --> DB[("MySQL: db_iuran_warga")]
    Handler -->|Set Session Flash + 302 Redirect| View
```

### Prinsip Desain Utama
- **Single Bootstrap Entry (`includes/bootstrap.php`):** Seluruh halaman dan handler mendefinisikan konstanta `APP_INIT` lalu memuat `koneksi.php` yang menginisialisasi header keamanan HTTP, sesi, helper global, dan koneksi `mysqli` tunggal (*singleton*).
- **Zero Inline Script/Style:** Seluruh perilaku klien berada di `assets/js/script.js` dan seluruh gaya di `assets/css/style.css` sehingga mendukung header `Content-Security-Policy` ketat (`script-src 'self'; style-src 'self'`).
- **Zero External Dependencies:** Generator PDF 1.4 dan Excel `.xlsx` (OOXML + ZIP) ditulis murni dalam PHP memanfaatkan `zlib` bawaan sehingga berjalan 100% lokal tanpa Composer maupun layanan pihak ketiga.

---

## 2. Skema Basis Data (`db_iuran_warga`)

```mermaid
erDiagram
    WARGA ||--o{ PEMBAYARAN_IURAN : memiliki
    WARGA {
        int id PK
        varchar_100 nama
        text alamat
        varchar_20 no_hp
    }
    PEMBAYARAN_IURAN {
        int id PK
        int id_warga FK
        tinyint_unsigned bulan_bayar
        smallint_unsigned tahun_bayar
        int_unsigned jumlah
        date tgl_bayar
        text keterangan
    }
    PENGATURAN_LAPORAN {
        tinyint_unsigned id PK
        varchar_80 tempat
        date tanggal
        varchar_120 keterangan_pengurus
        varchar_80 nama_bendahara
        varchar_80 nama_sekretaris
        varchar_80 nama_ketua_rt
        varchar_120 kop_baris_1
        varchar_120 kop_baris_2
        varchar_160 kop_baris_3
        varchar_100 kop_logo
        timestamp updated_at
    }
```

### Indeks & Integritas Data
1. **`warga`**:
   - `PRIMARY KEY (id)`
   - `INDEX idx_warga_nama (nama)` dan `INDEX idx_warga_alamat (alamat(100))`
2. **`pembayaran_iuran`**:
   - `PRIMARY KEY (id)`
   - `UNIQUE KEY uq_warga_bulan_tahun (id_warga, bulan_bayar, tahun_bayar)` — mencegah pembayaran ganda untuk warga, bulan, dan tahun yang sama di level database.
   - `INDEX idx_tgl_bayar_id (tgl_bayar, id)` — mempercepat kueri riwayat terbaru pada Dasbor.
   - `FOREIGN KEY (id_warga) REFERENCES warga(id) ON DELETE CASCADE` — menjaga integritas referensial saat data warga dihapus.
3. **`pengaturan_laporan`**:
   - Menyimpan 1 baris konfigurasi (`id = 1`) untuk kop surat, nama file logo di `uploads/`, tempat, tanggal, keterangan pengurus/RT, dan nama penandatangan (**Bendahara**, **Sekretaris**, **Ketua RT**).

---

## 3. Inventaris File & Tanggung Jawab

| File | Peran Utama |
| :--- | :--- |
| `.htaccess` | Mematikan *directory listing* (`Options -Indexes`), memblokir akses langsung ke `koneksi.php`, `navbar.php`, `database.sql`, berkas sensitif (`.sql`, `.md`, `.xlsx`, `.env`, dll.), serta direktori `includes/`, `conductor/`, dan `docs/`. |
| `uploads/.htaccess` | Memblokir eksekusi atau akses file skrip/HTML/SVG pada direktori unggahan logo serta menambahkan header `X-Content-Type-Options: nosniff`. |
| `koneksi.php` | Pembungkus kompatibilitas yang memblokir akses HTTP langsung, memuat `includes/bootstrap.php`, dan menginisialisasi `$conn`. |
| `navbar.php` | Merender navigasi aktif (**Dasbor**, **Catat Pembayaran**, **Kelola Warga**, **Laporan**) serta kontainer tersembunyi *flash message* (`render_flash_container()`). |
| `index.php` | Menampilkan 2 statistik utama dalam 1 kueri gabungan dan 10 riwayat pembayaran terbaru. |
| `warga.php` | Formulir tambah/ubah warga (dengan token CSRF) dan tabel daftar warga yang diurutkan alami berdasarkan blok & nomor alamat (`compare_alamat_rows()`). |
| `proses_warga.php` | Handler `POST` + CSRF untuk aksi `save`, `update`, dan `delete` warga dengan validasi panjang nama/alamat dan nomor HP (8–15 digit angka). |
| `detail_warga.php` | Menampilkan profil warga, total pembayaran tercatat, pintasan ke laporan & catat pembayaran, serta tabel riwayat dengan tombol batal (`POST` + CSRF). |
| `pembayaran.php` | Formulir pembayaran multi-bulan dengan `<datalist>` warga (label unik otomatis), tombol *Pilih Semua* / *Bersihkan*, perhitungan total *real-time*, dan modal konfirmasi. |
| `proses_pembayaran.php` | Handler `POST` + CSRF untuk `bayar` (transaksi atomik + deteksi parsial + hitung uang kembalian) dan `delete` (verifikasi kepemilikan `id` & `id_warga`). |
| `laporan.php` | Antarmuka filter 3 mode laporan, panel lipat pengaturan kop surat & tanda tangan tersimpan, tombol ekspor, dan pratinjau dokumen. |
| `export_laporan.php` | Endpoint `GET` untuk menghasilkan keluaran `print` (halaman A4), `pdf` (`application/pdf`), dan `xlsx` (`.xlsx` OOXML). |
| `proses_pengaturan_laporan.php` | Handler `POST` + CSRF (`multipart/form-data`) untuk menyimpan/mengubah pengaturan kop surat, logo, dan penandatangan, menghapus logo, atau mengosongkan seluruh pengaturan. |
| `includes/bootstrap.php` | Inti keamanan, sesi, koneksi DB, konstanta bulan, format Rupiah/tanggal, perhitungan pembayaran borongan, dan pengurutan alamat alami. |
| `includes/laporan_helper.php` | Kueri laporan, CRUD `pengaturan_laporan`, validasi unggahan logo, sanitasi Excel, decoder PNG murni PHP, generator PDF 1.4, dan generator XLSX OOXML. |
| `assets/css/style.css` | Sistem desain **Bento Komunitas Cerah** (variabel CSS `:root`, kontras tinggi WCAG AA/AAA, input seragam `46px`, persyaratan `.field-requirement` tampil saat *hover*/fokus, komponen toast/modal/disclosure, kop surat, dan `@media print` A4 dengan 3 kolom tanda tangan horizontal). |
| `assets/js/script.js` | Sistem `Toast` aksesibel (5s/8s/60s + *pause* saat hover/fokus), `CustomModal`, sinkronisasi `<datalist>` warga, pembaruan kartu ringkasan pembayaran *real-time* & kelas `.is-checked` bulan, serta interaksi filter laporan. |

---

## 4. Referensi Fungsi Inti

### A. `includes/bootstrap.php`
| Fungsi | Tanggung Jawab |
| :--- | :--- |
| `get_db_connection(): mysqli` | Mengembalikan koneksi MySQLi tunggal dengan charset `utf8mb4`, timeout 5 detik, mode *strict exception*, dan penanganan gagal koneksi aman (`HTTP 503` tanpa membocorkan detail teknis). |
| `e(?string $value): string` | Escaping HTML aman (`ENT_QUOTES \| ENT_SUBSTITUTE`, `UTF-8`) untuk pencegahan XSS. |
| `format_rupiah(int\|float $nominal): string` | Memformat angka ke format Rupiah Indonesia (`Rp 50.000`). |
| `get_nama_bulan(int $bulan): string` | Mengambil nama bulan Indonesia baku (`1`–`12`) secara aman tanpa peringatan *undefined array key*. |
| `format_daftar_bulan(array $bulan_list): string` | Menggabungkan daftar angka bulan menjadi teks nama bulan terpisah koma. |
| `hitung_pembayaran_borongan(array $dipilih, array $lunas, int $nominal): array` | Fungsi murni pemisah pembayaran borongan menjadi `status` (`all_new` \| `partial` \| `all_paid`), `bulan_dibayar`, `bulan_sudah_lunas`, `total_dibayar`, dan `uang_kembalian`. |
| `format_tanggal_id(?string $date): string` | Memformat `YYYY-MM-DD` menjadi `dd/mm/YYYY`. |
| `format_tanggal_panjang_id(?string $date): string` | Memformat `YYYY-MM-DD` menjadi tanggal panjang Bahasa Indonesia (mis. `28 Desember 2026`). |
| `parse_blok_roman(string $str): ?int` | Mengonversi angka Romawi blok (`I`–`XXXIX`) ke integer untuk pengurutan blok numerik. |
| `build_alamat_sort_key(string $alamat): array` | Membangun kunci sortir alami untuk format blok Romawi, angka, huruf, nomor rumah, dan sufiks. |
| `compare_alamat_rows(array $a, array $b): int` | Pembanding *usort* berdasarkan blok/nomor alamat lalu nama warga. |
| `csrf_token()`, `csrf_field()`, `verify_csrf(?string $token)` | Pembangkitan dan verifikasi token CSRF sesi secara *constant-time* (`hash_equals()`). |
| `set_flash()`, `consume_flash()`, `render_flash_container()`, `redirect_with_flash()` | Pengelolaan pesan notifikasi sekali pakai berbasis sesi (termasuk dukungan rincian multi-baris dan penanda durasi panjang). |

### B. `includes/laporan_helper.php`
| Fungsi | Tanggung Jawab |
| :--- | :--- |
| `sanitize_excel_cell(string $value): string` | Mencegah *Excel Formula Injection* dengan menambahkan tanda kutip tunggal pada teks berawalan `=`, `+`, `-` (selain strip tunggal `"-"`), `@`, tab, atau CR. |
| `is_valid_logo_filename(string $name): bool` | Validasi regex ketat nama file logo (`kop_logo_<hex>.(png\|jpg\|jpeg)`) untuk mencegah *path traversal*. |
| `validate_and_save_logo_upload(array $file): array` | Validasi ukuran (≤ 2 MB), MIME nyata (`finfo`), dimensi (`16..1200 px`), *magic bytes*, dan dekode PNG sebelum menyimpan berkas logo ke `uploads/`. |
| `normalize_letterhead_options(array $input): array` | Menormalisasi 3 baris kop surat & path logo valid. |
| `normalize_signature_options(array $input, int $defaultYear): array` | Menormalisasi tempat, tanggal, keterangan pengurus, dan 3 penandatangan dengan fallback titik-titik/ruang manual otomatis. |
| `ambil_pengaturan_laporan(mysqli $conn)` & `simpan_pengaturan_laporan(mysqli $conn, array $input)` | Operasi baca/tulis tabel `pengaturan_laporan` dengan migrasi otomatis kolom yang belum ada. |
| `ambil_data_laporan(mysqli $conn, string $jenis, array $params): array` | Kueri *prepared statement* untuk laporan `bulanan`, `tahunan`, dan `warga`. |
| `render_letterhead_html(array $kop)` & `render_signature_block_html(array $sig)` | Renderer HTML bersama untuk Pratinjau Web dan halaman Cetak A4. |
| `build_zip_binary(array $files): string` | Pembuat arsip ZIP standar (RFC 1951) murni PHP menggunakan `gzdeflate()` dan `crc32()`. |
| `generate_xlsx_binary(array $report, array $sig, ?array $kop): string` | Generator `.xlsx` OOXML lengkap (kop surat + logo OOXML Drawing, ringkasan, rekap bulanan, tabel rincian, total, tanda tangan 3 kolom, *Fit to 1 Page Wide*). |
| `pdf_decode_png_to_rgb(string $bytes): ?array` | Decoder PNG 8-bit non-interlaced murni PHP (5 filter scanline + komposit alpha di atas latar putih + batas piksel anti *decompression bomb*). |
| `pdf_estimate_width(string $text, float $fontSize, bool $bold): float` | Perhitungan lebar teks berbasis metrik resmi Adobe AFM *Helvetica* & *Helvetica-Bold* untuk perataan tengah dan kanan presisi. |
| `generate_pdf_binary(array $report, array $sig, ?array $kop): string` | Generator PDF 1.4 A4 murni PHP (kop surat + XObject logo `/Im1`, judul di bawah garis kop, tabel multi-halaman dengan nomor halaman, dan 3 kolom tanda tangan). |

### C. `assets/js/script.js`
| Komponen / Fungsi | Tanggung Jawab |
| :--- | :--- |
| `Toast` | Mengelola notifikasi toast berbasis Popover API (`popover="manual"`) dengan fallback, `ariaNotify()` + `#sr-announcer`, durasi otomatis (`5000 ms` singkat, `8000 ms` error/warning, `60000 ms` pembayaran parsial/kembalian), tombol tutup `×`, dan jeda/lanjut sisa waktu saat hover atau fokus. |
| `CustomModal` | Dialog konfirmasi penghapusan/pengosongan data yang mendukung klik *backdrop* dan tombol `Escape`. |
| `initNumericInputs()` | Menyaring input `[data-numeric-only="true"]` agar hanya menerima angka. |
| `initDeleteForms()` | Mencegat pengiriman `form.form-confirm-delete` untuk meminta konfirmasi terlebih dahulu. |
| `initPembayaranForm()` | Menyinkronkan `<datalist>` warga ke `#id_warga`, memperbarui status `.is-checked` pada kotak 12 bulan, menghitung total & memperbarui kartu ringkasan pembayaran *real-time*, memvalidasi minimal 1 bulan, dan menampilkan ringkasan modal menggunakan DOM API aman. |
| `initLaporanForm()` | Mengatur tampil/sembunyi filter sesuai jenis laporan (`bulanan` / `tahunan` / `warga`), menyinkronkan `<datalist>` warga laporan, dan memicu `window.print()` pada tombol cetak. |

---

## 5. Alur Pembayaran Borongan Parsial

1. Pengguna mengirim `POST` ke `proses_pembayaran.php` berisi token CSRF, `id_warga`, `tgl_bayar`, `tahun`, array `bulan[]`, `jumlah`, dan `keterangan`.
2. Backend memvalidasi seluruh tipe, rentang tanggal (`Y-m-d`), rentang tahun (`2000..2100`), bulan unik (`1..12`), nominal (`> 0`), serta keberadaan warga.
3. Transaksi dimulai (`begin_transaction()`) lalu mengeksekusi **1 kueri terkunci**:
   `SELECT bulan_bayar FROM pembayaran_iuran WHERE id_warga = ? AND tahun_bayar = ? FOR UPDATE`.
4. `hitung_pembayaran_borongan()` membagi hasil menjadi:
   - **`all_new`:** seluruh bulan disimpan menggunakan 1 *prepared statement* `INSERT` di luar loop → commit → notifikasi sukses (5 detik).
   - **`partial`:** hanya `bulan_dibayar` yang disimpan → commit → notifikasi `warning` (60 detik, dapat ditutup instan via `×` & jeda saat hover/fokus) menampilkan bulan dibayar sekarang, bulan dibatalkan, dan nominal **Uang kembalian**.
   - **`all_paid`:** transaksi di-*rollback* → notifikasi `error` (60 detik) menampilkan seluruh bulan lunas dan total uang kembalian.

---

## 6. Matriks Pengendalian Keamanan

| Ancaman | Mekanisme Pengendalian |
| :--- | :--- |
| **SQL Injection** | 100% *Prepared Statements* (`prepare` + `bind_param`), `MYSQLI_REPORT_STRICT`, charset `utf8mb4`. |
| **Cross-Site Scripting (XSS)** | Escaping UTF-8 (`e()`) di semua output HTML; nol `innerHTML` pada JS; header CSP `script-src 'self'; style-src 'self'; object-src 'none'`. |
| **Cross-Site Request Forgery (CSRF)** | Metode `POST` wajib untuk seluruh mutasi data + token CSRF sesi (`random_bytes(32)` + `hash_equals()`). |
| **Clickjacking & MIME Sniffing** | Header `X-Frame-Options: SAMEORIGIN`, `frame-ancestors 'self'`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`. |
| **Kebocoran Informasi & File Internal** | `display_errors=0`, error teknis masuk `error_log()`, hapus `X-Powered-By`, blokir `.htaccess` untuk `includes/`, `docs/`, `koneksi.php`, `navbar.php`, dan `database.sql`. |
| **Unggahan File Berbahaya & DoS Gambar** | Cek MIME nyata (`finfo`), `getimagesizefromstring()`, *magic bytes*, batas 2 MB & maks. `1200×1200 px` (≤ 1,6 MP), nama file acak, serta `uploads/.htaccess` menonaktifkan eksekusi skrip. |
| **Excel Formula Injection** | `sanitize_excel_cell()` menambahkan prefix `'` pada sel teks berawalan `=`, `+`, `-` (dengan operand), `@`, `\t`, `\r`. |
| **Session Hijacking** | Cookie sesi `HttpOnly`, `SameSite=Lax`, `Secure` (saat HTTPS), `session.use_strict_mode=1`, `session.use_only_cookies=1`. |

---

## 7. Standar UI/UX & Aksesibilitas (*Bento Komunitas Cerah*)

1. **Palet & Kontras:** Mengandalkan token `:root` berkontras tinggi (`--color-primary: #1E3A5F`, `--color-accent: #0F766E`, `--color-text: #111827`, border tegas `1.5px solid #D8E0E8`) serta dukungan `forced-colors: active`.
2. **Tipografi & Target Sentuh:** Ukuran teks dasar `16px`, angka `tabular-nums`, tombol/tautan utama minimal `44px`, dan kotak input seragam `46px`.
3. **Navigasi & Landmark Semantik:** `<header class="site-header">` + *skip link* (`#main-content`), `<nav aria-label="Utama">` dengan `aria-current="page"`, satu `<main>` per halaman, hierarki heading berurutan, `<th scope="col">`, serta `aria-label` kontekstual untuk tombol aksi berulang.
4. **Persyaratan Formulir Kontekstual (`.field-requirement`):** Tersembunyi secara bawaan agar antarmuka tetap bersih, otomatis muncul saat kursor berada di atas grup input (`:hover`) atau saat pengguna fokus mengisi (`:focus-within`), dan tetap terhubung ke pembaca layar melalui `aria-describedby`.
5. **Tata Letak Cetak A4:** Aturan responsif layar kecil dibatasi pada `@media screen and (max-width: 820px)`, sedangkan `@media print` menyembunyikan navigasi/form dan mempertahankan kop surat, judul laporan rata kiri di bawah Kop Baris 3, serta 3 kolom tanda tangan horizontal (**Bendahara**, **Sekretaris**, **Ketua RT**).
