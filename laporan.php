<?php
/**
 * Berkas: laporan.php
 * Fungsi: Halaman pratinjau laporan iuran (per bulan, per tahun, dan per warga),
 *         panel pengaturan kop surat/logo/penandatangan tersimpan, serta tombol ekspor
 *         ke format Cetak A4, PDF (.pdf), dan Excel (.xlsx).
 */
declare(strict_types=1);

define('APP_INIT', true);
require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/includes/laporan_helper.php';

// Normalisasi parameter filter laporan dari URL (jenis, bulan, tahun, dan ID warga)
$jenis = (string) ($_GET['jenis'] ?? 'bulanan');
if (!in_array($jenis, ['bulanan', 'tahunan', 'warga'], true)) {
    $jenis = 'bulanan';
}

$currentYear = (int) date('Y');
$currentMonth = (int) date('n');

$bulan = filter_input(INPUT_GET, 'bulan', FILTER_VALIDATE_INT);
if ($bulan === false || $bulan === null || $bulan < 1 || $bulan > 12) {
    $bulan = $currentMonth;
}

$tahunParam = isset($_GET['tahun']) ? trim((string) $_GET['tahun']) : '';
if ($jenis === 'warga' && $tahunParam === '0') {
    // Nilai 0 pada laporan per warga menandakan seluruh tahun
    $tahun = 0;
} else {
    $tahunVal = filter_var($tahunParam !== '' ? $tahunParam : $currentYear, FILTER_VALIDATE_INT);
    if ($tahunVal === false || $tahunVal < 2000 || $tahunVal > 2100) {
        $tahun = ($jenis === 'warga') ? 0 : $currentYear;
    } else {
        $tahun = (int) $tahunVal;
    }
}

$idWarga = filter_input(INPUT_GET, 'id_warga', FILTER_VALIDATE_INT);
$idWarga = ($idWarga !== false && $idWarga !== null && $idWarga > 0) ? (int) $idWarga : 0;

// Ambil daftar warga terurut alami untuk datalist filter laporan per warga
$resWarga = $conn->query('SELECT id, nama, alamat FROM warga');
$daftarWarga = $resWarga->fetch_all(MYSQLI_ASSOC);
usort($daftarWarga, 'compare_alamat_rows');

$labelCounts = [];
foreach ($daftarWarga as $w) {
    $baseLabel = $w['nama'] . ' - ' . $w['alamat'];
    $labelCounts[$baseLabel] = ($labelCounts[$baseLabel] ?? 0) + 1;
}

$wargaOptions = [];
$selectedWargaLabel = '';
foreach ($daftarWarga as $w) {
    $baseLabel = $w['nama'] . ' - ' . $w['alamat'];
    $label = $labelCounts[$baseLabel] > 1 ? $baseLabel . ' (#' . (int) $w['id'] . ')' : $baseLabel;
    $wargaOptions[] = ['id' => (int) $w['id'], 'label' => $label];
    if ((int) $w['id'] === $idWarga) {
        $selectedWargaLabel = $label;
    }
}

// Kumpulkan seluruh data laporan sesuai filter aktif melalui fungsi terpusat
$report = ambil_data_laporan($conn, $jenis, [
    'bulan'    => $bulan,
    'tahun'    => $tahun,
    'id_warga' => $idWarga,
]);

// Muat pengaturan kop surat, tempat, tanggal, dan penandatangan dari basis data
$savedSettings = ambil_pengaturan_laporan($conn);
$kop = normalize_letterhead_options($savedSettings);
$sig = normalize_signature_options($savedSettings, (int) $report['tahun_acuan']);
$hasSavedSettings = has_saved_signature_settings($savedSettings);

// Susun query string ekspor yang bersih (tanpa menempelkan data pribadi penandatangan di URL)
$exportBaseQuery = http_build_query([
    'jenis'    => $jenis,
    'bulan'    => $bulan,
    'tahun'    => $tahun,
    'id_warga' => $idWarga,
]);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Laporan Iuran - Iuran Warga</title>
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
    <?php include __DIR__ . '/navbar.php'; ?>

    <main id="main-content" class="container" tabindex="-1">
        <header class="page-header no-print">
            <div class="page-header-text">
                <h1>Laporan Iuran Warga</h1>
            </div>
        </header>

        <!-- Panel Filter Laporan -->
        <form id="form-laporan" action="laporan.php" method="GET" class="card-form report-filter-form no-print">
            <div class="report-filter-grid">
                <div class="form-group">
                    <label for="jenis_laporan">Jenis Laporan</label>
                    <select name="jenis" id="jenis_laporan" required>
                        <option value="bulanan" <?= $jenis === 'bulanan' ? 'selected' : '' ?>>Per Bulan</option>
                        <option value="tahunan" <?= $jenis === 'tahunan' ? 'selected' : '' ?>>Per Tahun</option>
                        <option value="warga" <?= $jenis === 'warga' ? 'selected' : '' ?>>Per Warga</option>
                    </select>
                </div>

                <div class="form-group" id="group-filter-bulan" <?= $jenis !== 'bulanan' ? 'hidden' : '' ?>>
                    <label for="filter_bulan">Bulan</label>
                    <select name="bulan" id="filter_bulan">
                        <?php foreach (NAMA_BULAN as $key => $namaBulan): ?>
                            <option value="<?= (int) $key ?>" <?= $bulan === (int) $key ? 'selected' : '' ?>><?= e($namaBulan) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group" id="group-filter-tahun">
                    <label for="filter_tahun">Tahun</label>
                    <input
                        type="number"
                        name="tahun"
                        id="filter_tahun"
                        value="<?= $tahun > 0 ? (int) $tahun : '' ?>"
                        min="2000"
                        max="2100"
                        aria-describedby="hint-tahun-warga"
                        placeholder="<?= $jenis === 'warga' ? 'Kosongkan untuk semua tahun' : e((string) $currentYear) ?>"
                        <?= $jenis !== 'warga' ? 'required' : '' ?>
                    >
                    <small class="form-hint field-requirement" id="hint-tahun-warga" <?= $jenis !== 'warga' ? 'hidden' : '' ?>>
                        Kosongkan tahun untuk menampilkan seluruh riwayat pembayaran warga.
                    </small>
                </div>

                <div class="form-group" id="group-filter-warga" <?= $jenis !== 'warga' ? 'hidden' : '' ?>>
                    <label for="laporan_warga_input">Pilih Warga</label>
                    <input
                        list="laporan-warga-list"
                        id="laporan_warga_input"
                        value="<?= e($selectedWargaLabel) ?>"
                        placeholder="Ketik nama atau alamat warga..."
                        aria-describedby="hint-laporan-warga"
                        autocomplete="off"
                    >
                    <small class="form-hint field-requirement" id="hint-laporan-warga">Pilih warga dari daftar saran yang muncul.</small>
                    <input type="hidden" name="id_warga" id="laporan_id_warga" value="<?= $idWarga > 0 ? (int) $idWarga : '' ?>">
                    <datalist id="laporan-warga-list">
                        <?php foreach ($wargaOptions as $opt): ?>
                            <option data-id="<?= $opt['id'] ?>" value="<?= e($opt['label']) ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                </div>
            </div>

            <div class="report-actions">
                <button type="submit" class="btn btn-primary">Tampilkan Laporan</button>
                <?php if ($report['error'] === null): ?>
                    <a href="export_laporan.php?format=print&amp;<?= e($exportBaseQuery) ?>" target="_blank" rel="noopener" class="btn btn-secondary">Cetak (A4)</a>
                    <a href="export_laporan.php?format=pdf&amp;<?= e($exportBaseQuery) ?>" class="btn btn-danger">Unduh PDF (.pdf)</a>
                    <a href="export_laporan.php?format=xlsx&amp;<?= e($exportBaseQuery) ?>" class="btn btn-success">Unduh Excel (.xlsx)</a>
                <?php endif; ?>
            </div>
        </form>

        <!-- Panel Lipat Pengaturan Kop Surat, Tempat, Tanggal, dan Penandatangan (Tersimpan di Database) -->
        <div class="settings-panel-wrapper no-print">
            <details class="disclosure-panel">
                <summary>
                    <span>Pengaturan Kop Surat, Tempat, Tanggal, dan Penandatangan</span>
                    <span class="settings-badge <?= $hasSavedSettings ? 'badge-saved' : 'badge-manual' ?>">
                        <?= $hasSavedSettings ? 'Tersimpan' : 'Mode Manual' ?>
                    </span>
                </summary>
                <div class="disclosure-body">
                    <form action="proses_pengaturan_laporan.php" method="POST" enctype="multipart/form-data" class="settings-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="save">
                        <input type="hidden" name="return_jenis" value="<?= e($jenis) ?>">
                        <input type="hidden" name="return_bulan" value="<?= (int) $bulan ?>">
                        <input type="hidden" name="return_tahun" value="<?= (int) $tahun ?>">
                        <input type="hidden" name="return_id_warga" value="<?= (int) $idWarga ?>">

                        <div class="settings-section-title">1. Kop Surat dan Logo</div>
                        <div class="report-sig-inputs">
                            <div class="form-group">
                                <label for="kop_logo">Logo Kop Surat</label>
                                <input type="file" id="kop_logo" name="kop_logo" accept="image/png,image/jpeg" aria-describedby="kop-logo-hint">
                                <small id="kop-logo-hint" class="form-hint field-requirement">Opsional. Format PNG/JPG, maks. 2 MB (maks. 1200x1200 px).</small>
                                <?php if ($kop['has_logo']): ?>
                                    <div class="logo-preview-box">
                                        <img src="<?= e($kop['logo_url']) ?>" alt="Pratinjau logo tersimpan">
                                        <label class="checkbox-inline">
                                            <input type="checkbox" name="hapus_logo" value="1">
                                            <span>Hapus logo saat disimpan</span>
                                        </label>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="form-group">
                                <label for="kop_baris_1">Kop Baris 1</label>
                                <input type="text" id="kop_baris_1" name="kop_baris_1" value="<?= e($savedSettings['kop_baris_1']) ?>" maxlength="120" aria-describedby="kop-1-hint" placeholder="Contoh: PENGURUS RT 01 / RW 02">
                                <small id="kop-1-hint" class="form-hint field-requirement">Opsional. Judul utama/lembaga, maks. 120 karakter.</small>
                            </div>
                            <div class="form-group">
                                <label for="kop_baris_2">Kop Baris 2</label>
                                <input type="text" id="kop_baris_2" name="kop_baris_2" value="<?= e($savedSettings['kop_baris_2']) ?>" maxlength="120" aria-describedby="kop-2-hint" placeholder="Contoh: PERUMAHAN CONTOH INDAH">
                                <small id="kop-2-hint" class="form-hint field-requirement">Opsional. Subjudul/lingkungan, maks. 120 karakter.</small>
                            </div>
                            <div class="form-group">
                                <label for="kop_baris_3">Kop Baris 3</label>
                                <input type="text" id="kop_baris_3" name="kop_baris_3" value="<?= e($savedSettings['kop_baris_3']) ?>" maxlength="160" aria-describedby="kop-3-hint" placeholder="Contoh: Jl. Melati No. 1, Kelurahan ..., Kota ...">
                                <small id="kop-3-hint" class="form-hint field-requirement">Opsional. Alamat atau kontak, maks. 160 karakter.</small>
                            </div>
                        </div>

                        <div class="settings-section-title">2. Tempat, Tanggal, dan Penandatangan</div>
                        <div class="report-sig-inputs">
                            <div class="form-group">
                                <label for="sig_tempat">Tempat</label>
                                <input type="text" id="sig_tempat" name="tempat" value="<?= e($savedSettings['tempat']) ?>" maxlength="80" aria-describedby="sig-tempat-hint" placeholder="Contoh: Kota Contoh">
                                <small id="sig-tempat-hint" class="form-hint field-requirement">Opsional, maks. 80 karakter. Kosongkan untuk diisi manual.</small>
                            </div>
                            <div class="form-group">
                                <label for="sig_tanggal">Tanggal Pengesahan</label>
                                <input type="date" id="sig_tanggal" name="tanggal" value="<?= e($savedSettings['tanggal']) ?>" aria-describedby="sig-tgl-hint">
                                <small id="sig-tgl-hint" class="form-hint field-requirement">Opsional. Kosongkan untuk diisi manual.</small>
                            </div>
                            <div class="form-group">
                                <label for="sig_keterangan">Keterangan Pengurus/RT</label>
                                <input type="text" id="sig_keterangan" name="keterangan_pengurus" value="<?= e($savedSettings['keterangan_pengurus']) ?>" maxlength="120" aria-describedby="sig-ket-hint" placeholder="Contoh: Pengurus RT 01 / RW 02">
                                <small id="sig-ket-hint" class="form-hint field-requirement">Opsional, maks. 120 karakter.</small>
                            </div>
                            <div class="form-group">
                                <label for="sig_bendahara">Nama Bendahara</label>
                                <input type="text" id="sig_bendahara" name="nama_bendahara" value="<?= e($savedSettings['nama_bendahara']) ?>" maxlength="80" aria-describedby="sig-ben-hint" placeholder="Kosongkan untuk diisi manual">
                                <small id="sig-ben-hint" class="form-hint field-requirement">Opsional, maks. 80 karakter. Kosongkan untuk diisi manual.</small>
                            </div>
                            <div class="form-group">
                                <label for="sig_sekretaris">Nama Sekretaris</label>
                                <input type="text" id="sig_sekretaris" name="nama_sekretaris" value="<?= e($savedSettings['nama_sekretaris']) ?>" maxlength="80" aria-describedby="sig-sek-hint" placeholder="Kosongkan untuk diisi manual">
                                <small id="sig-sek-hint" class="form-hint field-requirement">Opsional, maks. 80 karakter. Kosongkan untuk diisi manual.</small>
                            </div>
                            <div class="form-group">
                                <label for="sig_ketua_rt">Nama Ketua RT</label>
                                <input type="text" id="sig_ketua_rt" name="nama_ketua_rt" value="<?= e($savedSettings['nama_ketua_rt']) ?>" maxlength="80" aria-describedby="sig-rt-hint" placeholder="Kosongkan untuk diisi manual">
                                <small id="sig-rt-hint" class="form-hint field-requirement">Opsional, maks. 80 karakter. Kosongkan untuk diisi manual.</small>
                            </div>
                        </div>

                        <div class="settings-actions">
                            <button type="submit" class="btn btn-primary">Simpan Pengaturan</button>
                        </div>
                    </form>

                    <?php if ($hasSavedSettings): ?>
                        <form
                            action="proses_pengaturan_laporan.php"
                            method="POST"
                            class="inline-form form-confirm-delete"
                            data-confirm-message="Apakah Anda yakin ingin mengosongkan seluruh pengaturan kop surat, logo, tempat, tanggal, dan nama penandatangan?"
                        >
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="clear">
                            <input type="hidden" name="return_jenis" value="<?= e($jenis) ?>">
                            <input type="hidden" name="return_bulan" value="<?= (int) $bulan ?>">
                            <input type="hidden" name="return_tahun" value="<?= (int) $tahun ?>">
                            <input type="hidden" name="return_id_warga" value="<?= (int) $idWarga ?>">
                            <button type="submit" class="btn btn-warning btn-sm">Kosongkan Semua Pengaturan</button>
                        </form>
                    <?php endif; ?>
                </div>
            </details>
        </div>

        <!-- Area Pratinjau & Cetak Laporan -->
        <section class="report-sheet" aria-label="Pratinjau dokumen laporan">
            <?= render_letterhead_html($kop) ?>

            <div class="report-sheet-header <?= $kop['has_kop'] ? 'below-kop' : '' ?>">
                <h2><?= e((string) $report['judul']) ?></h2>
                <p><?= e((string) $report['subjudul']) ?></p>
            </div>

            <?php if ($report['error'] !== null): ?>
                <div class="empty-state"><?= e((string) $report['error']) ?></div>
            <?php else: ?>
                <div class="report-summary-grid">
                    <?php foreach ($report['ringkasan'] as $item): ?>
                        <div class="report-summary-item">
                            <span class="summary-label"><?= e((string) $item['label']) ?></span>
                            <strong class="summary-value"><?= e((string) $item['value']) ?></strong>
                        </div>
                    <?php endforeach; ?>
                </div>

                <?php if (!empty($report['rekap_bulanan'])): ?>
                    <h3 id="rekap-table-caption" class="report-subtitle">Rekapitulasi per Bulan</h3>
                    <div tabindex="0" role="region" aria-labelledby="rekap-table-caption" class="table-wrapper">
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
                                        <td class="num-tabular"><?= (int) $rek['transaksi'] ?> transaksi</td>
                                        <td class="text-right num-tabular"><?= e(format_rupiah((int) $rek['total'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

                <h3 id="detail-table-caption" class="report-subtitle">Rincian Pembayaran Iuran</h3>
                <div tabindex="0" role="region" aria-labelledby="detail-table-caption" class="table-wrapper">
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
                                            <td class="<?= $idx === (int) $report['amount_col_index'] ? 'text-right num-tabular' : ($idx === 0 ? 'num-tabular' : '') ?>">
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
                                <td class="text-right num-tabular"><strong><?= e(format_rupiah((int) $report['total_nominal'])) ?></strong></td>
                                <?php if (count($report['columns']) > ((int) $report['amount_col_index'] + 1)): ?>
                                    <td></td>
                                <?php endif; ?>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <?= render_signature_block_html($sig) ?>
            <?php endif; ?>
        </section>
    </main>

    <script src="assets/js/script.js"></script>
</body>
</html>
