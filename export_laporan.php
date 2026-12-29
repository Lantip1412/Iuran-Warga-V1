<?php
/**
 * Berkas: export_laporan.php
 * Fungsi: Titik akhir (endpoint) ekspor dan cetak laporan iuran dalam tiga format keluaran:
 *         lembar cetak HTML A4 (print), berkas PDF murni (pdf), dan berkas Excel OOXML (xlsx).
 */
declare(strict_types=1);

define('APP_INIT', true);
require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/includes/laporan_helper.php';

// Validasi format keluaran dan jenis laporan dari parameter URL
$format = strtolower(trim((string) ($_GET['format'] ?? 'print')));
if (!in_array($format, ['print', 'pdf', 'xlsx'], true)) {
    redirect_with_flash('laporan.php', 'error', 'Format ekspor laporan tidak valid.');
}

$jenis = strtolower(trim((string) ($_GET['jenis'] ?? 'bulanan')));
if (!in_array($jenis, ['bulanan', 'tahunan', 'warga'], true)) {
    redirect_with_flash('laporan.php', 'error', 'Jenis laporan tidak valid.');
}

$bulan = filter_input(INPUT_GET, 'bulan', FILTER_VALIDATE_INT);
$tahunRaw = isset($_GET['tahun']) ? trim((string) $_GET['tahun']) : '';
$tahun = ($tahunRaw === '' || $tahunRaw === '0') ? 0 : (int) $tahunRaw;
$idWarga = filter_input(INPUT_GET, 'id_warga', FILTER_VALIDATE_INT);

// Ambil data laporan terstruktur sesuai filter yang dipilih pengguna
$report = ambil_data_laporan($conn, $jenis, [
    'bulan'    => ($bulan !== false && $bulan !== null) ? (int) $bulan : (int) date('n'),
    'tahun'    => $tahun,
    'id_warga' => ($idWarga !== false && $idWarga !== null) ? (int) $idWarga : 0,
]);

if ($report['error'] !== null) {
    redirect_with_flash('laporan.php?jenis=' . urlencode($jenis), 'error', (string) $report['error']);
}

// Muat pengaturan kop surat dan penandatangan tersimpan, serta bersihkan nama berkas unduhan
$savedSettings = ambil_pengaturan_laporan($conn);
$kop = normalize_letterhead_options($savedSettings);
$sig = normalize_signature_options($savedSettings, (int) $report['tahun_acuan']);
$safeFilename = preg_replace('/[^a-zA-Z0-9._-]/', '-', (string) $report['filename_base']) ?? 'laporan-iuran';
$backQuery = http_build_query([
    'jenis'    => $jenis,
    'bulan'    => ($bulan !== false && $bulan !== null) ? (int) $bulan : (int) date('n'),
    'tahun'    => $tahun,
    'id_warga' => ($idWarga !== false && $idWarga !== null) ? (int) $idWarga : 0,
]);

// Mode 1: Unduh berkas Microsoft Excel (.xlsx) hasil penyusunan OOXML murni PHP
if ($format === 'xlsx') {
    try {
        $binary = generate_xlsx_binary($report, $sig, $kop);
    } catch (Throwable $ex) {
        error_log('[IuranWarga] Error generate XLSX: ' . $ex->getMessage());
        redirect_with_flash('laporan.php', 'error', 'Gagal membuat file Excel. Silakan coba lagi.');
    }

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $safeFilename . '.xlsx"');
    header('Content-Length: ' . strlen($binary));
    header('Cache-Control: no-store, no-cache, must-revalidate, private');
    echo $binary;
    exit;
}

// Mode 2: Unduh berkas PDF ukuran A4 (.pdf) hasil penyusunan PDF 1.4 murni PHP
if ($format === 'pdf') {
    try {
        $binary = generate_pdf_binary($report, $sig, $kop);
    } catch (Throwable $ex) {
        error_log('[IuranWarga] Error generate PDF: ' . $ex->getMessage());
        redirect_with_flash('laporan.php', 'error', 'Gagal membuat file PDF. Silakan coba lagi.');
    }

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $safeFilename . '.pdf"');
    header('Content-Length: ' . strlen($binary));
    header('Cache-Control: no-store, no-cache, must-revalidate, private');
    echo $binary;
    exit;
}

// Mode 3: Tampilkan lembar cetak HTML ukuran A4 siap cetak dari peramban
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cetak - <?= e((string) $report['judul']) ?></title>
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body class="print-page">
        <div class="print-toolbar no-print">
            <a href="laporan.php?<?= e($backQuery) ?>" class="btn btn-outline">&laquo; Kembali ke Laporan</a>
            <div class="btn-group">
                <button type="button" id="btn-print-now" class="btn btn-primary">Cetak Sekarang / Simpan PDF</button>
            </div>
        </div>

    <main class="report-sheet print-sheet">
        <?= render_letterhead_html($kop) ?>

        <div class="report-sheet-header <?= $kop['has_kop'] ? 'below-kop' : '' ?>">
            <h1><?= e((string) $report['judul']) ?></h1>
            <p><?= e((string) $report['subjudul']) ?></p>
        </div>

        <div class="report-summary-grid">
            <?php foreach ($report['ringkasan'] as $item): ?>
                <div class="report-summary-item">
                    <span class="summary-label"><?= e((string) $item['label']) ?></span>
                    <strong class="summary-value"><?= e((string) $item['value']) ?></strong>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if (!empty($report['rekap_bulanan'])): ?>
            <h2 class="report-subtitle">Rekapitulasi per Bulan</h2>
            <table>
                <thead>
                    <tr>
                        <th scope="col">Bulan</th>
                        <th scope="col">Jumlah Transaksi</th>
                        <th scope="col" class="text-right">Total Nominal</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($report['rekap_bulanan'] as $rek): ?>
                        <tr>
                            <td><?= e((string) $rek['bulan']) ?></td>
                            <td><?= (int) $rek['transaksi'] ?> transaksi</td>
                            <td class="text-right"><?= e(format_rupiah((int) $rek['total'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <h2 class="report-subtitle">Rincian Pembayaran Iuran</h2>
        <table>
            <thead>
                <tr>
                    <?php foreach ($report['columns'] as $idx => $colName): ?>
                        <th scope="col" class="<?= $idx === (int) $report['amount_col_index'] ? 'text-right' : '' ?>">
                            <?= e((string) $colName) ?>
                        </th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php if (count($report['rows']) > 0): ?>
                    <?php foreach ($report['rows'] as $row): ?>
                        <tr>
                            <?php foreach ($row as $idx => $val): ?>
                                <td class="<?= $idx === (int) $report['amount_col_index'] ? 'text-right' : '' ?>">
                                    <?= $idx === (int) $report['amount_col_index'] && is_int($val) ? e(format_rupiah($val)) : e((string) $val) ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="<?= count($report['columns']) ?>" class="empty-state">
                            Tidak ada data pembayaran untuk periode ini.
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
            <tfoot>
                <tr class="table-total-row">
                    <td colspan="<?= (int) $report['amount_col_index'] ?>"><strong>TOTAL</strong></td>
                    <td class="text-right"><strong><?= e(format_rupiah((int) $report['total_nominal'])) ?></strong></td>
                    <?php if (count($report['columns']) > ((int) $report['amount_col_index'] + 1)): ?>
                        <td></td>
                    <?php endif; ?>
                </tr>
            </tfoot>
        </table>

        <?= render_signature_block_html($sig) ?>
    </main>

    <script src="assets/js/script.js"></script>
</body>
</html>
