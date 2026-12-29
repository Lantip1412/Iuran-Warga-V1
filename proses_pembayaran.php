<?php
/**
 * Berkas: proses_pembayaran.php
 * Fungsi: Pemroses transaksi iuran warga (pencatatan pembayaran satu atau banyak bulan
 *         sekaligus dengan mekanisme pembayaran parsial dan perhitungan uang kembalian,
 *         serta pembatalan/penghapusan riwayat pembayaran).
 */
declare(strict_types=1);

define('APP_INIT', true);
require_once __DIR__ . '/koneksi.php';

// Tolak permintaan selain POST untuk mencegah mutasi data melalui tautan GET
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect_with_flash('pembayaran.php', 'error', 'Metode permintaan tidak valid.');
}

// Verifikasi token CSRF sesi aktif
if (!verify_csrf($_POST['csrf_token'] ?? null)) {
    redirect_with_flash('pembayaran.php', 'error', 'Sesi formulir tidak valid atau telah kedaluwarsa. Silakan coba lagi.');
}

$action = (string) ($_POST['action'] ?? '');

// Aksi 1: Hapus / batalkan satu catatan pembayaran (disertai validasi kepemilikan id_warga)
if ($action === 'delete') {
    $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
    $id_warga = filter_input(INPUT_POST, 'id_warga', FILTER_VALIDATE_INT);

    if ($id_warga === false || $id_warga === null || $id_warga <= 0) {
        redirect_with_flash('warga.php', 'error', 'ID warga tidak valid.');
    }

    if ($id === false || $id === null || $id <= 0) {
        redirect_with_flash('detail_warga.php?id=' . $id_warga, 'error', 'ID pembayaran tidak valid.');
    }

    try {
        $stmt = $conn->prepare('DELETE FROM pembayaran_iuran WHERE id = ? AND id_warga = ?');
        $stmt->bind_param('ii', $id, $id_warga);
        $stmt->execute();
        $affected = $stmt->affected_rows;
        $stmt->close();

        if ($affected > 0) {
            redirect_with_flash('detail_warga.php?id=' . $id_warga, 'success', 'Catatan pembayaran berhasil dibatalkan.');
        }
        redirect_with_flash('detail_warga.php?id=' . $id_warga, 'error', 'Catatan pembayaran tidak ditemukan.');
    } catch (mysqli_sql_exception $ex) {
        error_log('[IuranWarga] Error hapus pembayaran: ' . $ex->getMessage());
        redirect_with_flash('detail_warga.php?id=' . $id_warga, 'error', 'Gagal membatalkan catatan pembayaran.');
    }
}

// Aksi 2: Catat pembayaran iuran (mendukung pembayaran borongan multi-bulan secara parsial)
if ($action === 'bayar') {
    // Ambil dan saring seluruh masukan formulir
    $id_warga = filter_input(INPUT_POST, 'id_warga', FILTER_VALIDATE_INT);
    $tgl_bayar = trim((string) ($_POST['tgl_bayar'] ?? ''));
    $tahun = filter_input(INPUT_POST, 'tahun', FILTER_VALIDATE_INT);
    $jumlah = filter_input(INPUT_POST, 'jumlah', FILTER_VALIDATE_INT);
    $keterangan = trim((string) ($_POST['keterangan'] ?? ''));
    $bulan_raw = $_POST['bulan'] ?? [];

    // Validasi ketat seluruh bidang sebelum menyentuh basis data

    if ($id_warga === false || $id_warga === null || $id_warga <= 0) {
        redirect_with_flash('pembayaran.php', 'error', 'Warga harus dipilih dari daftar pencarian yang tersedia.');
    }

    if (!is_valid_date_ymd($tgl_bayar)) {
        redirect_with_flash('pembayaran.php?id_warga=' . $id_warga, 'error', 'Format tanggal pembayaran tidak valid.');
    }

    if ($tahun === false || $tahun === null || $tahun < 2000 || $tahun > 2100) {
        redirect_with_flash('pembayaran.php?id_warga=' . $id_warga, 'error', 'Tahun iuran harus berada di antara 2000 sampai 2100.');
    }

    if ($jumlah === false || $jumlah === null || $jumlah <= 0 || $jumlah > 1000000000) {
        redirect_with_flash('pembayaran.php?id_warga=' . $id_warga, 'error', 'Jumlah iuran per bulan harus lebih dari Rp 0.');
    }

    if (mb_strlen($keterangan, 'UTF-8') > 500) {
        redirect_with_flash('pembayaran.php?id_warga=' . $id_warga, 'error', 'Keterangan maksimal 500 karakter.');
    }

    if (!is_array($bulan_raw) || count($bulan_raw) === 0) {
        redirect_with_flash('pembayaran.php?id_warga=' . $id_warga, 'error', 'Pilih minimal satu bulan yang akan dibayar.');
    }

    // Validasi, normalisasi, dan deduplikasi daftar bulan (1..12)
    $bulan_list = [];
    foreach ($bulan_raw as $item) {
        $b = filter_var($item, FILTER_VALIDATE_INT);
        if ($b === false || $b < 1 || $b > 12) {
            redirect_with_flash('pembayaran.php?id_warga=' . $id_warga, 'error', 'Pilihan bulan tidak valid.');
        }
        $bulan_list[$b] = $b;
    }
    ksort($bulan_list);
    $bulan_list = array_values($bulan_list);

    $in_transaction = false;

    try {
        // Pastikan warga benar-benar terdaftar
        $stmt_warga = $conn->prepare('SELECT id FROM warga WHERE id = ?');
        $stmt_warga->bind_param('i', $id_warga);
        $stmt_warga->execute();
        $warga_exists = $stmt_warga->get_result()->num_rows > 0;
        $stmt_warga->close();

        if (!$warga_exists) {
            redirect_with_flash('pembayaran.php', 'error', 'Data warga tidak ditemukan. Silakan pilih warga yang terdaftar.');
        }

        // Mulai transaksi atomik
        $conn->begin_transaction();
        $in_transaction = true;

        // Cek seluruh bulan yang sudah lunas untuk warga & tahun ini dalam 1 kueri (anti race-condition dengan FOR UPDATE)
        $stmt_check = $conn->prepare(
            'SELECT bulan_bayar FROM pembayaran_iuran WHERE id_warga = ? AND tahun_bayar = ? FOR UPDATE'
        );
        $stmt_check->bind_param('ii', $id_warga, $tahun);
        $stmt_check->execute();
        $existing_rows = $stmt_check->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt_check->close();

        $paid_months = array_map(static fn(array $r): int => (int) $r['bulan_bayar'], $existing_rows);
        $hasil = hitung_pembayaran_borongan($bulan_list, $paid_months, $jumlah);

        // Skenario 1: Semua bulan yang dipilih sudah terbayar sebelumnya
        if ($hasil['status'] === 'all_paid') {
            $conn->rollback();
            $in_transaction = false;

            $daftar_lunas = format_daftar_bulan($hasil['bulan_sudah_lunas']);
            redirect_with_flash(
                'pembayaran.php?id_warga=' . $id_warga,
                'error',
                'Semua bulan yang dipilih sudah dibayar sebelumnya. Tidak ada pembayaran baru yang dicatat.',
                [
                    'Sudah dibayar sebelumnya (dibatalkan): ' . $daftar_lunas . ' ' . $tahun,
                    'Uang kembalian: ' . format_rupiah($hasil['uang_kembalian']),
                ],
                true
            );
        }

        // Siapkan 1 prepared statement INSERT untuk bulan-bulan yang belum dibayar (efisien)
        $stmt_insert = $conn->prepare(
            'INSERT INTO pembayaran_iuran (id_warga, bulan_bayar, tahun_bayar, jumlah, tgl_bayar, keterangan)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $bulan_param = 0;
        $stmt_insert->bind_param('iiiiss', $id_warga, $bulan_param, $tahun, $jumlah, $tgl_bayar, $keterangan);

        foreach ($hasil['bulan_dibayar'] as $bulan_item) {
            $bulan_param = $bulan_item;
            $stmt_insert->execute();
        }
        $stmt_insert->close();

        $conn->commit();
        $in_transaction = false;

        $daftar_dibayar = format_daftar_bulan($hasil['bulan_dibayar']);
        $count_dibayar = count($hasil['bulan_dibayar']);

        // Skenario 2: Pembayaran parsial (ada bulan sudah lunas sebelumnya & ada bulan yang dibayar sekarang)
        if ($hasil['status'] === 'partial') {
            $daftar_lunas = format_daftar_bulan($hasil['bulan_sudah_lunas']);
            redirect_with_flash(
                'index.php',
                'warning',
                'Pembayaran sebagian berhasil diproses. Bulan yang sudah lunas dibatalkan otomatis.',
                [
                    'Dibayar saat ini (' . $count_dibayar . ' bulan): ' . $daftar_dibayar . ' ' . $tahun . ' (' . format_rupiah($hasil['total_dibayar']) . ')',
                    'Sudah dibayar sebelumnya (dibatalkan): ' . $daftar_lunas . ' ' . $tahun,
                    'Uang kembalian: ' . format_rupiah($hasil['uang_kembalian']),
                ],
                true
            );
        }

        // Skenario 3: Semua bulan yang dipilih belum dibayar sebelumnya (normal)
        redirect_with_flash(
            'index.php',
            'success',
            'Berhasil mencatat pembayaran iuran untuk ' . $count_dibayar . ' bulan (' . $daftar_dibayar . ' ' . $tahun . ') sebesar ' . format_rupiah($hasil['total_dibayar']) . '.'
        );
    } catch (mysqli_sql_exception $ex) {
        if ($in_transaction) {
            try {
                $conn->rollback();
            } catch (Throwable) {
                // Abaikan jika koneksi terputus
            }
        }
        error_log('[IuranWarga] Error proses_pembayaran: ' . $ex->getMessage());

        if ($ex->getCode() === 1062) {
            redirect_with_flash(
                'pembayaran.php?id_warga=' . $id_warga,
                'error',
                'Gagal memproses. Terdapat bulan pembayaran yang sudah tercatat lunas.'
            );
        }

        redirect_with_flash(
            'pembayaran.php?id_warga=' . $id_warga,
            'error',
            'Terjadi kesalahan saat menyimpan pembayaran iuran. Silakan coba lagi.'
        );
    }
}

redirect_with_flash('pembayaran.php', 'error', 'Aksi tidak dikenali.');
