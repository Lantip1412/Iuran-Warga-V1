<?php
/**
 * Berkas: proses_warga.php
 * Fungsi: Pemroses backend (CRUD) untuk data warga: tambah (save), ubah (update),
 *         dan hapus (delete) dengan validasi masukan, metode POST wajib, serta proteksi CSRF.
 */
declare(strict_types=1);

define('APP_INIT', true);
require_once __DIR__ . '/koneksi.php';

// Hanya izinkan permintaan mutasi data melalui metode POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect_with_flash('warga.php', 'error', 'Metode permintaan tidak valid.');
}

// Verifikasi token CSRF sebelum memproses perubahan pada basis data
if (!verify_csrf($_POST['csrf_token'] ?? null)) {
    redirect_with_flash('warga.php', 'error', 'Sesi formulir tidak valid atau telah kedaluwarsa. Silakan coba lagi.');
}

$action = (string) ($_POST['action'] ?? '');

/**
 * Memvalidasi masukan formulir warga (nama, alamat, dan nomor HP).
 * Mengarahkan kembali dengan pesan galat apabila ada bidang yang tidak memenuhi syarat.
 *
 * @return array{0: string, 1: string, 2: string}
 */
function validate_warga_input(string $redirectUrl): array
{
    $nama = trim((string) ($_POST['nama'] ?? ''));
    $alamat = trim((string) ($_POST['alamat'] ?? ''));
    $no_hp = trim((string) ($_POST['no_hp'] ?? ''));

    $namaLen = mb_strlen($nama, 'UTF-8');
    if ($namaLen < 2 || $namaLen > 100) {
        redirect_with_flash($redirectUrl, 'error', 'Nama lengkap harus diisi antara 2 hingga 100 karakter.');
    }

    $alamatLen = mb_strlen($alamat, 'UTF-8');
    if ($alamatLen < 2 || $alamatLen > 500) {
        redirect_with_flash($redirectUrl, 'error', 'Alamat harus diisi antara 2 hingga 500 karakter.');
    }

    if (!ctype_digit($no_hp) || strlen($no_hp) < 8 || strlen($no_hp) > 15) {
        redirect_with_flash($redirectUrl, 'error', 'Nomor HP wajib berupa angka dengan panjang 8 sampai 15 digit.');
    }

    return [$nama, $alamat, $no_hp];
}

try {
    // Aksi 1: Tambah data warga baru
    if ($action === 'save') {
        [$nama, $alamat, $no_hp] = validate_warga_input('warga.php');

        $stmt = $conn->prepare('INSERT INTO warga (nama, alamat, no_hp) VALUES (?, ?, ?)');
        $stmt->bind_param('sss', $nama, $alamat, $no_hp);
        $stmt->execute();
        $stmt->close();

        redirect_with_flash('warga.php', 'success', 'Data warga berhasil disimpan!');
    }

    // Aksi 2: Perbarui data warga berdasarkan ID
    if ($action === 'update') {
        $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
        if ($id === false || $id === null || $id <= 0) {
            redirect_with_flash('warga.php', 'error', 'ID warga tidak valid.');
        }

        [$nama, $alamat, $no_hp] = validate_warga_input('warga.php?edit=' . $id);

        // Pastikan data warga yang hendak diubah masih tersedia di basis data
        $check = $conn->prepare('SELECT id FROM warga WHERE id = ?');
        $check->bind_param('i', $id);
        $check->execute();
        $exists = $check->get_result()->num_rows > 0;
        $check->close();

        if (!$exists) {
            redirect_with_flash('warga.php', 'error', 'Data warga tidak ditemukan.');
        }

        $stmt = $conn->prepare('UPDATE warga SET nama = ?, alamat = ?, no_hp = ? WHERE id = ?');
        $stmt->bind_param('sssi', $nama, $alamat, $no_hp, $id);
        $stmt->execute();
        $stmt->close();

        redirect_with_flash('warga.php', 'success', 'Data warga berhasil diperbarui!');
    }

    // Aksi 3: Hapus data warga (riwayat iuran terkait ikut terhapus melalui ON DELETE CASCADE)
    if ($action === 'delete') {
        $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
        if ($id === false || $id === null || $id <= 0) {
            redirect_with_flash('warga.php', 'error', 'ID warga tidak valid.');
        }

        $stmt = $conn->prepare('DELETE FROM warga WHERE id = ?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $affected = $stmt->affected_rows;
        $stmt->close();

        if ($affected > 0) {
            redirect_with_flash('warga.php', 'success', 'Data warga berhasil dihapus!');
        }
        redirect_with_flash('warga.php', 'error', 'Data warga tidak ditemukan atau sudah dihapus.');
    }

    redirect_with_flash('warga.php', 'error', 'Aksi tidak dikenali.');
} catch (mysqli_sql_exception $ex) {
    error_log('[IuranWarga] Error proses_warga (' . $action . '): ' . $ex->getMessage());
    redirect_with_flash('warga.php', 'error', 'Terjadi kesalahan saat memproses data warga. Silakan coba lagi.');
}
