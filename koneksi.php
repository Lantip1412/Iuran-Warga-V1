<?php
/**
 * Berkas: koneksi.php
 * Fungsi: Titik masuk inisialisasi aplikasi dan penyedia objek koneksi basis data ($conn).
 *         Memuat konfigurasi inti dari includes/bootstrap.php agar dapat digunakan oleh seluruh halaman.
 */
declare(strict_types=1);

// Cegah akses HTTP langsung ke berkas koneksi.php dari peramban
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Akses langsung tidak diizinkan.');
}

// Tandai bahwa permintaan masuk melalui titik inisialisasi resmi aplikasi
if (!defined('APP_INIT')) {
    define('APP_INIT', true);
}

// Muat konfigurasi keamanan, sesi, serta seluruh fungsi bantu inti aplikasi
require_once __DIR__ . '/includes/bootstrap.php';

// Ambil koneksi MySQLi tunggal (singleton) untuk digunakan sepanjang siklus permintaan
$conn = get_db_connection();
