<?php
/**
 * Berkas: proses_pengaturan_laporan.php
 * Fungsi: Menyimpan atau mengosongkan pengaturan kop surat (termasuk unggah/hapus logo),
 *         tempat, tanggal pengesahan, serta nama penandatangan laporan ke basis data.
 */
declare(strict_types=1);

define('APP_INIT', true);
require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/includes/laporan_helper.php';

/**
 * Membangun URL tujuan kembali ke halaman laporan dengan mempertahankan parameter filter aktif.
 */
function build_laporan_return_url(): string
{
    $jenis = (string) ($_POST['return_jenis'] ?? 'bulanan');
    if (!in_array($jenis, ['bulanan', 'tahunan', 'warga'], true)) {
        $jenis = 'bulanan';
    }

    $params = ['jenis' => $jenis];

    $bulan = filter_input(INPUT_POST, 'return_bulan', FILTER_VALIDATE_INT);
    if ($bulan !== false && $bulan !== null && $bulan >= 1 && $bulan <= 12) {
        $params['bulan'] = (int) $bulan;
    }

    $tahunRaw = trim((string) ($_POST['return_tahun'] ?? ''));
    if ($tahunRaw === '0' && $jenis === 'warga') {
        $params['tahun'] = 0;
    } elseif ($tahunRaw !== '' && ctype_digit($tahunRaw)) {
        $tahunInt = (int) $tahunRaw;
        if ($tahunInt >= 2000 && $tahunInt <= 2100) {
            $params['tahun'] = $tahunInt;
        }
    }

    $idWarga = filter_input(INPUT_POST, 'return_id_warga', FILTER_VALIDATE_INT);
    if ($idWarga !== false && $idWarga !== null && $idWarga > 0) {
        $params['id_warga'] = (int) $idWarga;
    }

    return 'laporan.php?' . http_build_query($params);
}

$returnUrl = build_laporan_return_url();

// Validasi metode permintaan dan token CSRF sebelum memproses berkas unggahan
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect_with_flash('laporan.php', 'error', 'Metode permintaan tidak valid.');
}

if (!verify_csrf($_POST['csrf_token'] ?? null)) {
    redirect_with_flash($returnUrl, 'error', 'Sesi formulir tidak valid atau telah kedaluwarsa. Silakan coba lagi.');
}

$action = (string) ($_POST['action'] ?? '');

try {
    // Ambil pengaturan tersimpan sebelumnya untuk mengetahui nama berkas logo lama
    $existing = ambil_pengaturan_laporan($conn);

    // Aksi 1: Simpan pembaruan kop surat, logo, dan daftar penandatangan
    if ($action === 'save') {
        $tanggalRaw = trim((string) ($_POST['tanggal'] ?? ''));
        if ($tanggalRaw !== '' && !is_valid_date_ymd($tanggalRaw)) {
            redirect_with_flash($returnUrl, 'error', 'Format tanggal pengesahan tidak valid.');
        }

        $logoFilename = (string) ($existing['kop_logo'] ?? '');
        $oldLogoToDelete = '';

        // Hapus referensi logo lama apabila kotak centang hapus logo dipilih
        if (isset($_POST['hapus_logo']) && $_POST['hapus_logo'] === '1') {
            $oldLogoToDelete = $logoFilename;
            $logoFilename = '';
        }

        // Validasi dan simpan berkas logo baru jika pengguna memilih gambar untuk diunggah
        if (isset($_FILES['kop_logo']) && is_array($_FILES['kop_logo'])) {
            $uploadErr = (int) ($_FILES['kop_logo']['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($uploadErr !== UPLOAD_ERR_NO_FILE) {
                $uploadResult = validate_and_save_logo_upload($_FILES['kop_logo']);
                if (!$uploadResult['ok']) {
                    redirect_with_flash($returnUrl, 'error', (string) ($uploadResult['error'] ?? 'Gagal mengunggah logo.'));
                }
                if ($logoFilename !== '') {
                    $oldLogoToDelete = $logoFilename;
                }
                $logoFilename = (string) $uploadResult['filename'];
            }
        }

        // Simpan seluruh bidang pengaturan secara atomik ke tabel pengaturan_laporan
        simpan_pengaturan_laporan($conn, [
            'tempat'              => $_POST['tempat'] ?? '',
            'tanggal'             => $tanggalRaw,
            'keterangan_pengurus' => $_POST['keterangan_pengurus'] ?? '',
            'nama_bendahara'      => $_POST['nama_bendahara'] ?? '',
            'nama_sekretaris'     => $_POST['nama_sekretaris'] ?? '',
            'nama_ketua_rt'       => $_POST['nama_ketua_rt'] ?? '',
            'kop_baris_1'         => $_POST['kop_baris_1'] ?? '',
            'kop_baris_2'         => $_POST['kop_baris_2'] ?? '',
            'kop_baris_3'         => $_POST['kop_baris_3'] ?? '',
            'kop_logo'            => $logoFilename,
        ]);

        // Bersihkan berkas logo lama dari cakram setelah penyimpanan basis data berhasil
        if ($oldLogoToDelete !== '' && $oldLogoToDelete !== $logoFilename) {
            delete_logo_file($oldLogoToDelete);
        }

        redirect_with_flash($returnUrl, 'success', 'Pengaturan kop surat, tempat, tanggal, dan penandatangan berhasil disimpan.');
    }

    // Aksi 2: Kosongkan seluruh pengaturan agar kembali ke mode pengisian manual
    if ($action === 'clear') {
        $oldLogo = (string) ($existing['kop_logo'] ?? '');
        simpan_pengaturan_laporan($conn, []);
        if ($oldLogo !== '') {
            delete_logo_file($oldLogo);
        }
        redirect_with_flash($returnUrl, 'success', 'Seluruh pengaturan kop surat dan penandatangan berhasil dikosongkan ke mode isi manual.');
    }

    redirect_with_flash($returnUrl, 'error', 'Aksi pengaturan laporan tidak dikenali.');
} catch (mysqli_sql_exception $ex) {
    error_log('[IuranWarga] Error proses_pengaturan_laporan: ' . $ex->getMessage());
    redirect_with_flash($returnUrl, 'error', 'Terjadi kesalahan saat menyimpan pengaturan laporan. Silakan coba lagi.');
}
