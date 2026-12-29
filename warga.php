<?php
/**
 * Berkas: warga.php
 * Fungsi: Halaman pengelolaan data induk warga (tambah baru, ubah data, hapus, dan tautan
 *         ke riwayat pembayaran) dengan pengurutan daftar warga alami berdasarkan blok dan nomor rumah.
 */
declare(strict_types=1);

define('APP_INIT', true);
require_once __DIR__ . '/koneksi.php';

// Periksa apakah halaman dibuka dalam mode ubah data (?edit=<id>) menggunakan prepared statement
$edit_data = null;
if (isset($_GET['edit'])) {
    $id = filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT);
    if ($id === false || $id === null || $id <= 0) {
        redirect_with_flash('warga.php', 'error', 'ID warga tidak valid.');
    }

    $stmt = $conn->prepare('SELECT id, nama, alamat, no_hp FROM warga WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $res = $stmt->get_result();
    $edit_data = $res->fetch_assoc() ?: null;
    $stmt->close();

    if ($edit_data === null) {
        redirect_with_flash('warga.php', 'error', 'Data warga yang ingin diubah tidak ditemukan.');
    }
}

// Ambil seluruh data warga lalu urutkan secara alami berdasarkan blok (Romawi/angka/huruf) dan nomor rumah
$res_warga = $conn->query('SELECT id, nama, alamat, no_hp FROM warga');
$daftar_warga = $res_warga->fetch_all(MYSQLI_ASSOC);

usort($daftar_warga, 'compare_alamat_rows');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kelola Warga - Iuran Warga</title>
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
    <?php include __DIR__ . '/navbar.php'; ?>

    <main id="main-content" class="container" tabindex="-1">
        <header class="page-header">
            <div class="page-header-text">
                <h1>Kelola Data Warga</h1>
            </div>
        </header>

        <div class="warga-layout">
            <!-- Kartu Formulir Input/Ubah -->
            <section class="card-form sticky-panel" aria-labelledby="form-warga-heading">
                <h2 id="form-warga-heading" class="section-title"><?= $edit_data ? 'Ubah Data Warga' : 'Tambah Warga Baru' ?></h2>

                <form action="proses_warga.php" method="POST" class="settings-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="<?= $edit_data ? 'update' : 'save' ?>">
                    <?php if ($edit_data): ?>
                        <input type="hidden" name="id" value="<?= (int) $edit_data['id'] ?>">
                    <?php endif; ?>

                    <div class="form-group">
                        <label for="nama">Nama Lengkap</label>
                        <input
                            type="text"
                            id="nama"
                            name="nama"
                            value="<?= e($edit_data['nama'] ?? '') ?>"
                            required
                            minlength="2"
                            maxlength="100"
                            autocomplete="name"
                            aria-describedby="nama-hint"
                            placeholder="Contoh: Budi Santoso"
                        >
                        <small id="nama-hint" class="form-hint field-requirement">Wajib diisi, 2 sampai 100 karakter.</small>
                    </div>

                    <div class="form-group">
                        <label for="alamat">Alamat</label>
                        <textarea
                            id="alamat"
                            name="alamat"
                            required
                            minlength="2"
                            maxlength="500"
                            autocomplete="street-address"
                            aria-describedby="alamat-hint"
                            placeholder="Contoh: Blok I/12"
                        ><?= e($edit_data['alamat'] ?? '') ?></textarea>
                        <small id="alamat-hint" class="form-hint field-requirement">Wajib diisi, 2 sampai 500 karakter (mis. Blok I/12).</small>
                    </div>

                    <div class="form-group">
                        <label for="no_hp">Nomor HP</label>
                        <input
                            type="text"
                            id="no_hp"
                            name="no_hp"
                            value="<?= e($edit_data['no_hp'] ?? '') ?>"
                            required
                            minlength="8"
                            maxlength="15"
                            pattern="[0-9]{8,15}"
                            inputmode="numeric"
                            autocomplete="tel"
                            aria-describedby="no-hp-hint"
                            data-numeric-only="true"
                            placeholder="081234567890"
                        >
                        <small id="no-hp-hint" class="form-hint field-requirement">Wajib 8 sampai 15 digit angka tanpa spasi.</small>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn btn-primary">
                            <?= $edit_data ? 'Simpan Perubahan' : 'Simpan Data' ?>
                        </button>
                        <?php if ($edit_data): ?>
                            <a href="warga.php" class="btn btn-outline">Batal</a>
                        <?php endif; ?>
                    </div>
                </form>
            </section>

            <!-- Kartu Tabel Daftar Warga -->
            <section class="table-container" aria-labelledby="daftar-warga-heading">
                <div class="section-header">
                    <h2 id="daftar-warga-heading">Daftar Warga</h2>
                    <span class="count-pill"><?= count($daftar_warga) ?> warga</span>
                </div>

                <div tabindex="0" role="region" aria-labelledby="daftar-warga-heading" class="table-wrapper">
                    <table>
                        <thead>
                            <tr>
                                <th scope="col">No.</th>
                                <th scope="col">Nama</th>
                                <th scope="col">Alamat</th>
                                <th scope="col">Nomor HP</th>
                                <th scope="col">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($daftar_warga) > 0): ?>
                                <?php $no = 1; ?>
                                <?php foreach ($daftar_warga as $row): ?>
                                    <tr>
                                        <td class="num-tabular"><?= $no++ ?></td>
                                        <td><strong><?= e($row['nama']) ?></strong></td>
                                        <td><?= e($row['alamat']) ?></td>
                                        <td class="num-tabular"><?= e($row['no_hp']) ?></td>
                                        <td>
                                            <div class="action-cell">
                                                <a href="detail_warga.php?id=<?= (int) $row['id'] ?>" class="btn btn-primary btn-sm" aria-label="Lihat riwayat <?= e($row['nama']) ?>">Riwayat</a>
                                                <a href="warga.php?edit=<?= (int) $row['id'] ?>" class="btn btn-warning btn-sm" aria-label="Ubah data <?= e($row['nama']) ?>">Ubah</a>
                                                <span class="action-divider" aria-hidden="true"></span>
                                                <form
                                                    action="proses_warga.php"
                                                    method="POST"
                                                    class="inline-form form-confirm-delete"
                                                    data-confirm-message="Apakah Anda yakin ingin menghapus data warga <?= e($row['nama']) ?> beserta seluruh riwayat pembayarannya?"
                                                >
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                                                    <button type="submit" class="btn btn-danger-outline btn-sm" aria-label="Hapus data <?= e($row['nama']) ?>">Hapus</button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="5" class="empty-state">Belum ada data warga terdaftar.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </main>

    <script src="assets/js/script.js"></script>
</body>
</html>
