<?php
/**
 * Berkas: includes/bootstrap.php
 * Fungsi: Modul inti (bootstrap) yang memuat konfigurasi keamanan HTTP, pengaturan sesi,
 *         koneksi basis data MySQLi, proteksi CSRF, pesan kilat (flash message), pemformatan
 *         bahasa Indonesia, pengurutan alamat blok alami, serta kalkulasi pembayaran borongan.
 */
declare(strict_types=1);

// Tolak akses langsung apabila berkas tidak dimuat melalui titik masuk aplikasi
if (!defined('APP_INIT')) {
    http_response_code(403);
    exit('Akses langsung tidak diizinkan.');
}

// Tetapkan zona waktu default aplikasi ke Waktu Indonesia Barat (WIB)
date_default_timezone_set('Asia/Jakarta');

// Sembunyikan galat PHP dari tampilan peramban dan catat hanya ke log server
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// Aktifkan mode pengecualian (exception) pada MySQLi agar setiap kegagalan kueri tertangani seragam
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// Kirim tajuk (header) keamanan HTTP untuk mencegah clickjacking, MIME sniffing, dan XSS
if (!headers_sent()) {
    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; object-src 'none'; form-action 'self'; base-uri 'self'; frame-ancestors 'self'");
}

// Konfigurasi cookie sesi secara ketat agar aman dari pembajakan sesi (hanya dijalankan di mode web)
if (session_status() === PHP_SESSION_NONE && PHP_SAPI !== 'cli') {
    $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Peta referensi nomor bulan (1-12) ke nama bulan baku dalam bahasa Indonesia
const NAMA_BULAN = [
    1  => 'Januari',
    2  => 'Februari',
    3  => 'Maret',
    4  => 'April',
    5  => 'Mei',
    6  => 'Juni',
    7  => 'Juli',
    8  => 'Agustus',
    9  => 'September',
    10 => 'Oktober',
    11 => 'November',
    12 => 'Desember',
];

/**
 * Menyediakan koneksi basis data tunggal (singleton per permintaan) dengan set karakter utf8mb4.
 * Kredensial dibaca dari variabel lingkungan jika tersedia, atau memakai bawaan XAMPP lokal.
 */
function get_db_connection(): mysqli
{
    static $conn = null;
    if ($conn instanceof mysqli) {
        return $conn;
    }

    // Baca konfigurasi koneksi dari variabel lingkungan atau gunakan bawaan XAMPP
    $host = getenv('DB_HOST') ?: 'localhost';
    $user = getenv('DB_USER') ?: 'root';
    $pass = getenv('DB_PASS');
    if ($pass === false) {
        $pass = '';
    }
    $db   = getenv('DB_NAME') ?: 'db_iuran_warga';
    $port = (int) (getenv('DB_PORT') ?: 3306);

    try {
        $conn = mysqli_init();
        if (!$conn) {
            throw new RuntimeException('Gagal menginisialisasi koneksi MySQLi.');
        }
        // Batasi waktu tunggu koneksi 5 detik agar halaman tidak menggantung terlalu lama
        $conn->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
        $conn->real_connect($host, $user, $pass, $db, $port);
        $conn->set_charset('utf8mb4');
        return $conn;
    } catch (Throwable $ex) {
        // Catat detail teknis hanya di log server; tampilkan halaman galat ramah pengguna
        error_log('[IuranWarga] Database connection error: ' . $ex->getMessage());
        if (!headers_sent()) {
            http_response_code(503);
            header('Content-Type: text/html; charset=UTF-8');
        }
        exit('<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8"><title>Layanan Tidak Tersedia</title></head><body><h2>Koneksi Basis Data Gagal</h2><p>Aplikasi tidak dapat terhubung ke server basis data. Pastikan layanan MySQL pada XAMPP aktif dan database telah disiapkan.</p></body></html>');
    }
}

/**
 * Escape output HTML secara aman (proteksi XSS).
 */
function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Format angka ke format Rupiah Indonesia.
 */
function format_rupiah(int|float $nominal): string
{
    return 'Rp ' . number_format($nominal, 0, ',', '.');
}

/**
 * Ambil nama bulan Indonesia secara aman.
 */
function get_nama_bulan(int $bulan): string
{
    return NAMA_BULAN[$bulan] ?? ('Bulan ' . $bulan);
}

/**
 * Format daftar angka bulan menjadi string nama bulan Indonesia terurut.
 *
 * @param int[] $bulan_list
 */
function format_daftar_bulan(array $bulan_list): string
{
    $names = array_map(static fn(int $m): string => get_nama_bulan($m), $bulan_list);
    return implode(', ', $names);
}

/**
 * Hitung pembagian bulan pembayaran borongan:
 * - memisahkan bulan yang sudah lunas sebelumnya (dibatalkan) dan bulan yang belum dibayar (dilanjutkan)
 * - menghitung total pembayaran baru dan nominal uang kembalian.
 *
 * @param int[] $bulan_dipilih
 * @param int[] $bulan_sudah_lunas
 * @return array{
 *   status: 'all_new'|'partial'|'all_paid',
 *   bulan_dibayar: int[],
 *   bulan_sudah_lunas: int[],
 *   total_dibayar: int,
 *   uang_kembalian: int
 * }
 */
function hitung_pembayaran_borongan(array $bulan_dipilih, array $bulan_sudah_lunas, int $jumlah_per_bulan): array
{
    // Pastikan daftar bulan unik, bertipe integer, dan terurut naik (Januari -> Desember)
    $dipilih = array_values(array_unique(array_map('intval', $bulan_dipilih)));
    sort($dipilih);

    $lunas = array_values(array_unique(array_map('intval', $bulan_sudah_lunas)));
    sort($lunas);

    // Pisahkan bulan yang beririsan (sudah lunas) dengan bulan baru yang belum dibayar
    $sudah_lunas = array_values(array_intersect($dipilih, $lunas));
    $dibayar = array_values(array_diff($dipilih, $lunas));

    $total_dibayar = count($dibayar) * $jumlah_per_bulan;
    $uang_kembalian = count($sudah_lunas) * $jumlah_per_bulan;

    // Tentukan status hasil: semua sudah lunas, sebagian dibayar, atau seluruhnya baru
    if (count($dibayar) === 0) {
        $status = 'all_paid';
    } elseif (count($sudah_lunas) > 0) {
        $status = 'partial';
    } else {
        $status = 'all_new';
    }

    return [
        'status'            => $status,
        'bulan_dibayar'     => $dibayar,
        'bulan_sudah_lunas' => $sudah_lunas,
        'total_dibayar'     => $total_dibayar,
        'uang_kembalian'    => $uang_kembalian,
    ];
}

/**
 * Format tanggal YYYY-MM-DD menjadi dd/mm/YYYY.
 */
function format_tanggal_id(?string $date): string
{
    if ($date === null || $date === '') {
        return '-';
    }
    $dt = DateTime::createFromFormat('Y-m-d', $date);
    if ($dt instanceof DateTime && $dt->format('Y-m-d') === $date) {
        return $dt->format('d/m/Y');
    }
    $ts = strtotime($date);
    return $ts !== false ? date('d/m/Y', $ts) : e($date);
}

/**
 * Format tanggal YYYY-MM-DD menjadi format panjang Bahasa Indonesia (mis. 28 Desember 2026).
 */
function format_tanggal_panjang_id(?string $date): string
{
    if ($date === null || $date === '') {
        return '';
    }
    $dt = DateTime::createFromFormat('Y-m-d', $date);
    if (!($dt instanceof DateTime) || $dt->format('Y-m-d') !== $date) {
        return '';
    }
    $hari = (int) $dt->format('j');
    $bulan = get_nama_bulan((int) $dt->format('n'));
    $tahun = $dt->format('Y');
    return "{$hari} {$bulan} {$tahun}";
}

/**
 * Konversi angka Romawi blok (I..XXXIX) menjadi integer, atau null jika bukan Romawi.
 */
function parse_blok_roman(string $str): ?int
{
    $upper = strtoupper(trim($str));
    if ($upper === '' || !preg_match('/^X{0,3}(IX|IV|V?I{0,3})$/', $upper)) {
        return null;
    }

    $map = ['X' => 10, 'V' => 5, 'I' => 1];
    $total = 0;
    $prev = 0;
    for ($i = strlen($upper) - 1; $i >= 0; $i--) {
        $val = $map[$upper[$i]];
        if ($val < $prev) {
            $total -= $val;
        } else {
            $total += $val;
            $prev = $val;
        }
    }
    return $total > 0 ? $total : null;
}

/**
 * Mengekstrak kunci pengurutan alami berdasarkan blok (Romawi/angka/huruf) dan nomor rumah
 * agar urutan alamat menjadi Blok I/1, I/2, I/15, Blok II/1 (bukan urutan alfabetis biasa).
 *
 * @return array{0: int, 1: int, 2: string, 3: int, 4: string, 5: string}
 */
function build_alamat_sort_key(string $alamat): array
{
    $clean = preg_replace('/\s+/', ' ', trim($alamat)) ?? trim($alamat);

    // Tangkap pola "Blok <kode>/<nomor><akhiran>" atau "Blok <kode> No. <nomor>"
    if (preg_match('/^blok\s+([a-z0-9]+)(?:(?:\s*[\/\-]\s*|\s+(?:no\.?\s*)?)(\d+)(.*))?$/i', $clean, $m)) {
        $blokRaw = $m[1];
        $noRumah = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 0;
        $suffix = isset($m[3]) ? trim($m[3]) : '';

        // Grup 0: blok Romawi atau numerik; Grup 1: blok huruf; Grup 2: format alamat lain
        $roman = parse_blok_roman($blokRaw);
        if ($roman !== null) {
            return [0, $roman, '', $noRumah, $suffix, $clean];
        }
        if (ctype_digit($blokRaw)) {
            return [0, (int) $blokRaw, '', $noRumah, $suffix, $clean];
        }
        return [1, 0, strtolower($blokRaw), $noRumah, $suffix, $clean];
    }

    return [2, 0, '', 0, '', $clean];
}

/**
 * Pembanding dua baris data yang memiliki kolom 'alamat' dan 'nama'.
 */
function compare_alamat_rows(array $a, array $b): int
{
    $ka = build_alamat_sort_key((string) ($a['alamat'] ?? ''));
    $kb = build_alamat_sort_key((string) ($b['alamat'] ?? ''));

    foreach ([0, 1] as $idx) {
        $cmp = $ka[$idx] <=> $kb[$idx];
        if ($cmp !== 0) {
            return $cmp;
        }
    }
    $cmp = strnatcasecmp($ka[2], $kb[2]);
    if ($cmp !== 0) {
        return $cmp;
    }
    $cmp = $ka[3] <=> $kb[3];
    if ($cmp !== 0) {
        return $cmp;
    }
    $cmp = strnatcasecmp($ka[4], $kb[4]);
    if ($cmp !== 0) {
        return $cmp;
    }
    $cmp = strnatcasecmp($ka[5], $kb[5]);
    if ($cmp !== 0) {
        return $cmp;
    }
    return strcasecmp((string) ($a['nama'] ?? ''), (string) ($b['nama'] ?? ''));
}

/**
 * Validasi format tanggal strict YYYY-MM-DD.
 */
function is_valid_date_ymd(string $date): bool
{
    $dt = DateTime::createFromFormat('Y-m-d', $date);
    return $dt instanceof DateTime && $dt->format('Y-m-d') === $date;
}

/**
 * Generate atau ambil token CSRF untuk sesi aktif.
 */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Render input tersembunyi token CSRF untuk form HTML.
 */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

/**
 * Verifikasi token CSRF menggunakan perbandingan constant-time.
 */
function verify_csrf(?string $token): bool
{
    if (!is_string($token) || $token === '' || empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Simpan pesan notifikasi sekali pakai (flash message) di sesi.
 *
 * @param string[] $details
 */
function set_flash(string $type, string $message, array $details = [], bool $persistent = false): void
{
    $allowedTypes = ['success', 'error', 'info', 'warning'];
    $_SESSION['flash'] = [
        'type'       => in_array($type, $allowedTypes, true) ? $type : 'info',
        'message'    => $message,
        'details'    => array_values(array_map('strval', $details)),
        'persistent' => $persistent,
    ];
}

/**
 * Ambil sekaligus hapus pesan flash dari sesi.
 */
function consume_flash(): ?array
{
    if (empty($_SESSION['flash']) || !is_array($_SESSION['flash'])) {
        return null;
    }
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $flash;
}

/**
 * Render kontainer flash tersembunyi untuk dibaca oleh script.js.
 */
function render_flash_container(): string
{
    $flash = consume_flash();
    if ($flash === null) {
        return '';
    }

    $details = isset($flash['details']) && is_array($flash['details']) ? $flash['details'] : [];
    $detailsJson = json_encode($details, JSON_UNESCAPED_UNICODE) ?: '[]';
    $persistent = !empty($flash['persistent']) ? '1' : '0';

    return sprintf(
        '<div id="flash-data" data-status="%s" data-message="%s" data-details="%s" data-persistent="%s" hidden></div>',
        e((string) ($flash['type'] ?? 'info')),
        e((string) ($flash['message'] ?? '')),
        e($detailsJson),
        $persistent
    );
}

/**
 * Redirect aman ke halaman internal disertai flash message.
 *
 * @param string[] $details
 */
function redirect_with_flash(string $url, string $type, string $message, array $details = [], bool $persistent = false): never
{
    set_flash($type, $message, $details, $persistent);
    header('Location: ' . $url);
    exit;
}
