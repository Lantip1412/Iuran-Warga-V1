<?php
/**
 * Berkas: index.php
 * Fungsi: Halaman dasbor utama aplikasi yang menampilkan ringkasan total kas iuran,
 *         jumlah warga terdaftar, tombol aksi cepat, serta 10 transaksi pembayaran terbaru.
 */
declare(strict_types=1);

define('APP_INIT', true);
require_once __DIR__ . '/koneksi.php';

// Ambil ringkasan statistik (total nominal iuran dan jumlah warga) dalam satu kueri gabungan
$sql_stats = "SELECT
    (SELECT COALESCE(SUM(jumlah), 0) FROM pembayaran_iuran) AS total_iuran,
    (SELECT COUNT(*) FROM warga) AS total_warga";
$res_stats = $conn->query($sql_stats);
$stats = $res_stats->fetch_assoc() ?: ['total_iuran' => 0, 'total_warga' => 0];
$total_iuran = (int) $stats['total_iuran'];
$total_warga = (int) $stats['total_warga'];

// Ambil 10 riwayat pembayaran terbaru yang diurutkan secara deterministik (tanggal bayar, lalu ID)
$sql_history = "SELECT p.id, p.id_warga, p.bulan_bayar, p.tahun_bayar, p.jumlah, p.tgl_bayar, p.keterangan, w.nama
                FROM pembayaran_iuran p
                INNER JOIN warga w ON p.id_warga = w.id
                ORDER BY p.tgl_bayar DESC, p.id DESC
                LIMIT 10";
$res_history = $conn->query($sql_history);
$riwayat = $res_history->fetch_all(MYSQLI_ASSOC);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dasbor - Iuran Warga</title>
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
    <?php include __DIR__ . '/navbar.php'; ?>

    <main id="main-content" class="container" tabindex="-1">
        <header class="page-header">
            <div class="page-header-text">
                <h1>Dasbor Data Iuran</h1>
            </div>
        </header>

        <!-- Bento Grid Ringkasan & Aksi Cepat -->
        <section class="bento-stats card-stats" aria-label="Ringkasan statistik iuran">
            <div class="card kpi-card kpi-card-accent">
                <div class="kpi-top">
                    <h2 class="kpi-label">Total Iuran Terkumpul</h2>
                    <span class="kpi-icon-badge" aria-hidden="true">
                        <svg class="icon-lg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false">
                            <path d="M19 7V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"></path>
                            <path d="M21 12h-6a2 2 0 0 0 0 4h6v-4z"></path>
                        </svg>
                    </span>
                </div>
                <div class="value kpi-value"><?= e(format_rupiah($total_iuran)) ?></div>
                <a href="laporan.php" class="kpi-footer-link">Lihat rekap laporan &rarr;</a>
            </div>

            <div class="card kpi-card">
                <div class="kpi-top">
                    <h2 class="kpi-label">Total Warga Terdaftar</h2>
                    <span class="kpi-icon-badge" aria-hidden="true">
                        <svg class="icon-lg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false">
                            <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path>
                            <circle cx="9" cy="7" r="4"></circle>
                            <path d="M22 21v-2a4 4 0 0 0-3-3.87"></path>
                            <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
                        </svg>
                    </span>
                </div>
                <div class="value kpi-value"><?= e((string) $total_warga) ?> orang</div>
                <a href="warga.php" class="kpi-footer-link">Kelola daftar warga &rarr;</a>
            </div>

            <div class="card kpi-card kpi-card-quick">
                <div class="kpi-top">
                    <h2 class="kpi-label">Aksi Cepat</h2>
                </div>
                <div class="quick-actions-stack">
                    <a href="pembayaran.php" class="btn btn-success">+ Catat Pembayaran</a>
                    <a href="laporan.php" class="btn btn-outline">Cetak / Ekspor Laporan</a>
                </div>
            </div>
        </section>

        <!-- Tabel Riwayat Terbaru -->
        <section class="table-container" aria-labelledby="riwayat-terbaru-heading">
            <div class="section-header">
                <h2 id="riwayat-terbaru-heading">Riwayat Pembayaran Terbaru</h2>
                <a href="laporan.php" class="btn btn-outline btn-sm">Lihat Semua Laporan</a>
            </div>
            <div tabindex="0" role="region" aria-labelledby="riwayat-terbaru-heading" class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th scope="col">Nama Warga</th>
                            <th scope="col">Bulan/Tahun</th>
                            <th scope="col" class="text-right">Jumlah</th>
                            <th scope="col">Tanggal Bayar</th>
                            <th scope="col">Status</th>
                            <th scope="col">Keterangan</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($riwayat) > 0): ?>
                            <?php foreach ($riwayat as $row): ?>
                                <tr>
                                    <td>
                                        <a class="table-link" href="detail_warga.php?id=<?= (int) $row['id_warga'] ?>">
                                            <?= e($row['nama']) ?>
                                        </a>
                                    </td>
                                    <td><?= e(get_nama_bulan((int) $row['bulan_bayar'])) ?> <?= (int) $row['tahun_bayar'] ?></td>
                                    <td class="text-right num-tabular"><strong><?= e(format_rupiah((int) $row['jumlah'])) ?></strong></td>
                                    <td class="num-tabular"><?= e(format_tanggal_id($row['tgl_bayar'])) ?></td>
                                    <td><span class="badge-lunas">Lunas</span></td>
                                    <td><?= $row['keterangan'] !== null && $row['keterangan'] !== '' ? e($row['keterangan']) : '-' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="6" class="empty-state">Belum ada data pembayaran yang tercatat.</td>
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
