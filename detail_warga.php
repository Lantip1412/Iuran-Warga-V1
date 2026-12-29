<?php
/**
 * Berkas: detail_warga.php
 * Fungsi: Halaman profil dan riwayat pembayaran lengkap untuk satu warga berdasarkan ID,
 *         disertai total pembayaran tercatat, tombol ekspor laporan, serta pembatalan transaksi.
 */
declare(strict_types=1);

define('APP_INIT', true);
require_once __DIR__ . '/koneksi.php';

// Validasi parameter ID warga dari query string
$id_warga = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if ($id_warga === false || $id_warga === null || $id_warga <= 0) {
    redirect_with_flash('warga.php', 'error', 'ID warga tidak valid.');
}

// Ambil detail informasi warga menggunakan prepared statement
$stmt_w = $conn->prepare('SELECT id, nama, alamat, no_hp FROM warga WHERE id = ?');
$stmt_w->bind_param('i', $id_warga);
$stmt_w->execute();
$warga = $stmt_w->get_result()->fetch_assoc() ?: null;
$stmt_w->close();

if ($warga === null) {
    redirect_with_flash('warga.php', 'error', 'Data warga tidak ditemukan.');
}

// Ambil seluruh riwayat pembayaran milik warga, diurutkan dari periode terbaru ke terlama
$stmt_hist = $conn->prepare(
    'SELECT id, bulan_bayar, tahun_bayar, jumlah, tgl_bayar, keterangan
     FROM pembayaran_iuran
     WHERE id_warga = ?
     ORDER BY tahun_bayar DESC, bulan_bayar DESC, id DESC'
);
$stmt_hist->bind_param('i', $id_warga);
$stmt_hist->execute();
$riwayat = $stmt_hist->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt_hist->close();

// Hitung akumulasi total pembayaran warga untuk ditampilkan pada kartu ringkasan
$total_bayar_warga = 0;
foreach ($riwayat as $item) {
    $total_bayar_warga += (int) $item['jumlah'];
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Profil Warga - Iuran Warga</title>
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
    <?php include __DIR__ . '/navbar.php'; ?>

    <main id="main-content" class="container" tabindex="-1">
        <div class="top-actions">
            <a href="warga.php" class="btn btn-outline">&laquo; Kembali ke Daftar Warga</a>
            <div class="btn-group">
                <a href="laporan.php?jenis=warga&amp;id_warga=<?= (int) $warga['id'] ?>&amp;tahun=0" class="btn btn-primary">Cetak / Ekspor Laporan</a>
                <a href="pembayaran.php?id_warga=<?= (int) $warga['id'] ?>" class="btn btn-success">+ Catat Pembayaran Warga Ini</a>
            </div>
        </div>

        <header class="page-header">
            <div class="page-header-text">
                <h1>Profil Warga: <?= e($warga['nama']) ?></h1>
            </div>
        </header>

        <!-- Bento Profil & Ringkasan Pembayaran -->
        <section class="profile-bento" aria-label="Ringkasan profil warga">
            <div class="card profile-card">
                <h2 class="section-title">Informasi Warga</h2>
                <div class="profile-meta-list">
                    <div class="profile-meta-row">
                        <strong>Alamat:</strong>
                        <span><?= e($warga['alamat']) ?></span>
                    </div>
                    <div class="profile-meta-row">
                        <strong>Nomor HP:</strong>
                        <span class="num-tabular"><?= e($warga['no_hp']) ?></span>
                    </div>
                </div>
            </div>

            <div class="card kpi-card kpi-card-accent">
                <div class="kpi-top">
                    <h2 class="kpi-label">Total Pembayaran Tercatat</h2>
                    <span class="count-pill"><?= count($riwayat) ?> bulan</span>
                </div>
                <div class="kpi-value"><?= e(format_rupiah($total_bayar_warga)) ?></div>
            </div>
        </section>

        <section class="table-container" aria-labelledby="riwayat-warga-heading">
            <div class="section-header">
                <h2 id="riwayat-warga-heading">Riwayat Pembayaran</h2>
            </div>

            <div tabindex="0" role="region" aria-labelledby="riwayat-warga-heading" class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th scope="col">Bulan/Tahun</th>
                            <th scope="col" class="text-right">Jumlah</th>
                            <th scope="col">Tanggal Bayar</th>
                            <th scope="col">Keterangan</th>
                            <th scope="col">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($riwayat) > 0): ?>
                            <?php foreach ($riwayat as $row): ?>
                                <?php $bulanLabel = get_nama_bulan((int) $row['bulan_bayar']) . ' ' . (int) $row['tahun_bayar']; ?>
                                <tr>
                                    <td><strong><?= e($bulanLabel) ?></strong></td>
                                    <td class="text-right num-tabular"><strong><?= e(format_rupiah((int) $row['jumlah'])) ?></strong></td>
                                    <td class="num-tabular"><?= e(format_tanggal_id($row['tgl_bayar'])) ?></td>
                                    <td><?= $row['keterangan'] !== null && $row['keterangan'] !== '' ? e($row['keterangan']) : '-' ?></td>
                                    <td>
                                        <form
                                            action="proses_pembayaran.php"
                                            method="POST"
                                            class="inline-form form-confirm-delete"
                                            data-confirm-message="Apakah Anda yakin ingin membatalkan catatan pembayaran bulan <?= e($bulanLabel) ?>?"
                                        >
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                                            <input type="hidden" name="id_warga" value="<?= (int) $id_warga ?>">
                                            <button type="submit" class="btn btn-danger-outline btn-sm" aria-label="Hapus pembayaran bulan <?= e($bulanLabel) ?>">Hapus</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="5" class="empty-state">Belum ada riwayat pembayaran untuk warga ini.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>

    <script src="assets/js/script.js"></script>
</body>
</html>
