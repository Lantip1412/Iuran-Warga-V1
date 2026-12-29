<?php
/**
 * Berkas: pembayaran.php
 * Fungsi: Halaman formulir pencatatan pembayaran iuran (satuan maupun borongan multi-bulan),
 *         dilengkapi pencarian warga berbasis datalist, kartu ringkasan tagihan langsung,
 *         serta modal konfirmasi sebelum data dikirim ke proses_pembayaran.php.
 */
declare(strict_types=1);

define('APP_INIT', true);
require_once __DIR__ . '/koneksi.php';

// Ambil daftar warga untuk mengisi opsi pencarian otomatis (datalist)
$res_warga = $conn->query('SELECT id, nama, alamat FROM warga ORDER BY nama ASC, alamat ASC');
$daftar_warga = $res_warga->fetch_all(MYSQLI_ASSOC);

// Hitung duplikasi label "Nama - Alamat" agar setiap opsi datalist tetap dapat dibedakan secara unik
$label_counts = [];
foreach ($daftar_warga as $w) {
    $baseLabel = $w['nama'] . ' - ' . $w['alamat'];
    $label_counts[$baseLabel] = ($label_counts[$baseLabel] ?? 0) + 1;
}

// Dukung pra-pilih warga otomatis saat halaman dibuka melalui tautan (?id_warga=<id>)
$preselect_id = filter_input(INPUT_GET, 'id_warga', FILTER_VALIDATE_INT);
$selected_warga_id = '';
$selected_warga_label = '';

$warga_options = [];
foreach ($daftar_warga as $w) {
    $baseLabel = $w['nama'] . ' - ' . $w['alamat'];
    $label = $label_counts[$baseLabel] > 1
        ? $baseLabel . ' (#' . (int) $w['id'] . ')'
        : $baseLabel;

    $warga_options[] = [
        'id'    => (int) $w['id'],
        'label' => $label,
    ];

    if ($preselect_id !== false && $preselect_id !== null && (int) $w['id'] === $preselect_id) {
        $selected_warga_id = (string) (int) $w['id'];
        $selected_warga_label = $label;
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Catat Pembayaran - Iuran Warga</title>
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
    <?php include __DIR__ . '/navbar.php'; ?>

    <main id="main-content" class="container" tabindex="-1">
        <header class="page-header">
            <div class="page-header-text">
                <h1>Catat Pembayaran Iuran</h1>
            </div>
        </header>

        <form id="form-pembayaran" action="proses_pembayaran.php" method="POST" class="payment-bento-layout">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="bayar">

            <!-- Kartu Kiri: Formulir Input -->
            <div class="card-form">
                <div class="form-group">
                    <label for="warga_input">1. Pilih Warga</label>
                    <input
                        list="warga-list"
                        id="warga_input"
                        value="<?= e($selected_warga_label) ?>"
                        placeholder="Ketik nama atau alamat warga..."
                        aria-describedby="warga-hint"
                        required
                        autocomplete="off"
                    >
                    <small id="warga-hint" class="form-hint field-requirement">Wajib dipilih dari daftar saran warga yang terdaftar.</small>
                    <input type="hidden" name="id_warga" id="id_warga" value="<?= e($selected_warga_id) ?>">
                    <datalist id="warga-list">
                        <?php foreach ($warga_options as $opt): ?>
                            <option data-id="<?= $opt['id'] ?>" value="<?= e($opt['label']) ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                </div>

                <div class="form-grid-2">
                    <div class="form-group">
                        <label for="tgl_bayar">2. Tanggal Pembayaran</label>
                        <input type="date" name="tgl_bayar" id="tgl_bayar" value="<?= e(date('Y-m-d')) ?>" aria-describedby="tgl-bayar-hint" required>
                        <small id="tgl-bayar-hint" class="form-hint field-requirement">Wajib diisi sesuai tanggal pembayaran.</small>
                    </div>

                    <div class="form-group">
                        <label for="tahun_iuran">3. Tahun Iuran</label>
                        <input type="number" name="tahun" id="tahun_iuran" value="<?= e(date('Y')) ?>" min="2000" max="2100" aria-describedby="tahun-iuran-hint" required>
                        <small id="tahun-iuran-hint" class="form-hint field-requirement">Rentang tahun antara 2000 sampai 2100.</small>
                    </div>
                </div>

                <div class="form-group">
                    <div class="label-row">
                        <label>4. Pilih Bulan Iuran</label>
                        <div class="btn-group">
                            <button type="button" id="btn-select-all-months" class="btn btn-outline btn-xs">Pilih Semua</button>
                            <button type="button" id="btn-clear-all-months" class="btn btn-outline btn-xs">Bersihkan</button>
                        </div>
                    </div>
                    <div class="checkbox-grid" id="checkbox-bulan">
                        <?php foreach (NAMA_BULAN as $key => $val): ?>
                            <label>
                                <input type="checkbox" name="bulan[]" value="<?= (int) $key ?>" data-nama="<?= e($val) ?>">
                                <span><?= e($val) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <small class="form-hint field-requirement">Pilih minimal 1 bulan. Bulan yang sudah lunas dibatalkan otomatis dengan rincian uang kembalian.</small>
                </div>

                <div class="form-group">
                    <label for="jumlah_per_bulan">5. Jumlah per Bulan (Rp)</label>
                    <input type="number" name="jumlah" id="jumlah_per_bulan" value="50000" min="1" max="1000000000" step="1" aria-describedby="jumlah-hint" required>
                    <small id="jumlah-hint" class="form-hint field-requirement">Wajib lebih dari Rp 0.</small>
                </div>

                <div class="form-group">
                    <label for="keterangan">6. Keterangan</label>
                    <textarea name="keterangan" id="keterangan" maxlength="500" aria-describedby="ket-hint" placeholder="Catatan tambahan..."></textarea>
                    <small id="ket-hint" class="form-hint field-requirement">Opsional, maksimal 500 karakter.</small>
                </div>
            </div>

            <!-- Kartu Kanan: Ringkasan Tagihan Live (Sticky) -->
            <aside class="payment-summary-card sticky-panel" aria-label="Ringkasan pembayaran sementara">
                <h2>Ringkasan Pembayaran</h2>

                <div class="payment-summary-rows">
                    <div class="payment-summary-row">
                        <span>Warga terpilih</span>
                        <strong id="summary-warga-text"><?= $selected_warga_label !== '' ? e($selected_warga_label) : 'Belum dipilih' ?></strong>
                    </div>
                    <div class="payment-summary-row">
                        <span>Jumlah bulan</span>
                        <strong id="summary-bulan-count" class="num-tabular">0 bulan</strong>
                    </div>
                    <div class="payment-summary-row">
                        <span>Iuran per bulan</span>
                        <strong id="summary-nominal-text" class="num-tabular">Rp 50.000</strong>
                    </div>
                </div>

                <div class="payment-total-box">
                    <label for="total_bayar_display">Total Pembayaran</label>
                    <input type="text" id="total_bayar_display" value="Rp 0" readonly class="payment-total-input">
                </div>

                <button type="submit" id="btn-submit" class="btn btn-success">Simpan Pembayaran</button>
            </aside>
        </form>
    </main>

    <!-- Modal Konfirmasi Pembayaran -->
    <div id="modal-confirm-submit" class="modal-overlay" role="dialog" aria-modal="true" aria-labelledby="modal-submit-title">
        <div class="modal-content">
            <h3 id="modal-submit-title">Konfirmasi Pembayaran</h3>
            <div id="modal-summary" class="modal-summary"></div>
            <div class="modal-footer">
                <button type="button" id="btn-cancel-submit" class="btn btn-outline">Batal</button>
                <button type="button" id="btn-confirm-submit" class="btn btn-success">Ya, Data Benar</button>
            </div>
        </div>
    </div>

    <script src="assets/js/script.js"></script>
</body>
</html>
