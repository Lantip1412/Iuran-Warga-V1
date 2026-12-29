<?php
/**
 * Berkas: includes/laporan_helper.php
 * Fungsi: Pustaka terpusat untuk sistem pelaporan iuran warga, mencakup:
 *         1. Pengaturan dan validasi unggahan logo/kop surat serta blok penandatangan
 *         2. Pengambilan data laporan terstruktur (per bulan, per tahun, dan per warga)
 *         3. Perenderan HTML kop surat dan tanda tangan 3 kolom (pratinjau dan cetak A4)
 *         4. Generator Excel (.xlsx) OOXML + arsip ZIP murni PHP (tanpa ekstensi zip)
 *         5. Dekoder PNG murni PHP, metrik font Adobe AFM Helvetica, dan generator PDF 1.4 A4
 */
declare(strict_types=1);

// Cegah akses HTTP langsung ke modul pustaka internal
if (!defined('APP_INIT')) {
    http_response_code(403);
    exit('Akses langsung tidak diizinkan.');
}

// ============================================================================
// BAGIAN 1: SANITASI EXCEL, KOP SURAT, UNGGAHAN LOGO, DAN PENANDATANGAN
// ============================================================================

/**
 * Sanitasi teks sel spreadsheet untuk mencegah Excel/CSV Formula Injection.
 * Tanda strip tunggal ("-") sebagai penanda kosong dibiarkan bersih karena bukan rumus.
 */
function sanitize_excel_cell(string $value): string
{
    if (trim($value) === '-') {
        return '-';
    }
    $trimmedLeft = ltrim($value, ' ');
    if ($trimmedLeft !== '' && in_array($trimmedLeft[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $value;
    }
    return $value;
}

/**
 * Lokasi direktori lokal penyimpanan unggahan logo kop surat.
 */
function get_uploads_dir(): string
{
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads';
}

/**
 * Validasi ketat nama file logo kop surat (anti path-traversal).
 */
function is_valid_logo_filename(string $name): bool
{
    return preg_match('/^kop_logo_[a-zA-Z0-9_-]{1,64}\.(png|jpg|jpeg)$/', $name) === 1;
}

/**
 * Hapus file logo lama secara aman di dalam direktori uploads/.
 */
function delete_logo_file(string $filename): void
{
    if (!is_valid_logo_filename($filename)) {
        return;
    }
    $path = get_uploads_dir() . DIRECTORY_SEPARATOR . $filename;
    if (is_file($path)) {
        @unlink($path);
    }
}

/**
 * Normalisasi opsi kop surat & logo (opsional, tersimpan di database).
 *
 * @return array{
 *   kop_baris_1: string,
 *   kop_baris_2: string,
 *   kop_baris_3: string,
 *   kop_logo: string,
 *   logo_path: string,
 *   logo_url: string,
 *   has_logo: bool,
 *   has_kop: bool
 * }
 */
function normalize_letterhead_options(array $input): array
{
    $clip = static function (mixed $val, int $max): string {
        $s = trim((string) ($val ?? ''));
        $s = preg_replace('/[\r\n\t]+/', ' ', $s) ?? $s;
        return mb_substr($s, 0, $max, 'UTF-8');
    };

    $baris1 = $clip($input['kop_baris_1'] ?? '', 120);
    $baris2 = $clip($input['kop_baris_2'] ?? '', 120);
    $baris3 = $clip($input['kop_baris_3'] ?? '', 160);
    $logoRaw = trim((string) ($input['kop_logo'] ?? ''));

    $logoName = '';
    $logoPath = '';
    $logoUrl = '';
    $hasLogo = false;

    if ($logoRaw !== '' && is_valid_logo_filename($logoRaw)) {
        $candidate = get_uploads_dir() . DIRECTORY_SEPARATOR . $logoRaw;
        if (is_file($candidate)) {
            $logoName = $logoRaw;
            $logoPath = $candidate;
            $logoUrl = 'uploads/' . $logoRaw;
            $hasLogo = true;
        }
    }

    $hasKop = $hasLogo || $baris1 !== '' || $baris2 !== '' || $baris3 !== '';

    return [
        'kop_baris_1' => $baris1,
        'kop_baris_2' => $baris2,
        'kop_baris_3' => $baris3,
        'kop_logo'    => $logoName,
        'logo_path'   => $logoPath,
        'logo_url'    => $logoUrl,
        'has_logo'    => $hasLogo,
        'has_kop'     => $hasKop,
    ];
}

/**
 * Validasi dan simpan file logo kop surat yang diunggah (PNG atau JPG, maks. 2 MB).
 *
 * @return array{ok: bool, filename?: string, error?: string}
 */
function validate_and_save_logo_upload(array $file): array
{
    $errCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errCode !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Gagal mengunggah file logo. Pastikan ukuran file maksimal 2 MB.'];
    }

    $tmpPath = (string) ($file['tmp_name'] ?? '');
    $size = (int) ($file['size'] ?? 0);
    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        return ['ok' => false, 'error' => 'Berkas unggahan logo tidak valid.'];
    }
    if ($size <= 0 || $size > 2 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'Ukuran file logo maksimal 2 MB.'];
    }

    $bytes = @file_get_contents($tmpPath);
    if ($bytes === false || strlen($bytes) < 16) {
        return ['ok' => false, 'error' => 'File logo tidak dapat dibaca atau rusak.'];
    }

    // Validasi MIME nyata dengan finfo
    $mime = '';
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $mime = (string) finfo_buffer($finfo, $bytes);
            finfo_close($finfo);
        }
    }

    $imgInfo = @getimagesizefromstring($bytes);
    if ($imgInfo === false) {
        return ['ok' => false, 'error' => 'File yang diunggah bukan gambar PNG atau JPG yang valid.'];
    }

    $w = (int) $imgInfo[0];
    $h = (int) $imgInfo[1];
    $imgType = (int) $imgInfo[2];

    if ($w < 16 || $h < 16 || $w > 1200 || $h > 1200) {
        return ['ok' => false, 'error' => 'Dimensi gambar logo harus antara 16x16 sampai 1200x1200 piksel.'];
    }

    $ext = '';
    if ($imgType === IMAGETYPE_PNG && ($mime === '' || $mime === 'image/png') && str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
        // Pastikan PNG valid & kompatibel dengan penyematan PDF (8-bit non-interlaced)
        if (pdf_decode_png_to_rgb($bytes) === null) {
            return ['ok' => false, 'error' => 'Format PNG tidak didukung (misalnya PNG interlaced atau 16-bit). Simpan ulang sebagai PNG standar atau JPG.'];
        }
        $ext = 'png';
    } elseif ($imgType === IMAGETYPE_JPEG && ($mime === '' || $mime === 'image/jpeg') && str_starts_with($bytes, "\xFF\xD8\xFF")) {
        $ext = 'jpg';
    } else {
        return ['ok' => false, 'error' => 'Format logo hanya mendukung file PNG (.png) atau JPEG (.jpg/.jpeg).'];
    }

    $uploadDir = get_uploads_dir();
    if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0755, true)) {
        return ['ok' => false, 'error' => 'Folder penyimpanan logo tidak dapat dibuat.'];
    }

    $newName = 'kop_logo_' . bin2hex(random_bytes(8)) . '.' . $ext;
    $destPath = $uploadDir . DIRECTORY_SEPARATOR . $newName;
    if (@file_put_contents($destPath, $bytes) === false) {
        return ['ok' => false, 'error' => 'Gagal menyimpan file logo ke server lokal.'];
    }

    return ['ok' => true, 'filename' => $newName];
}

/**
 * Normalisasi opsi tempat, tanggal, keterangan pengurus, dan penandatangan (mode hibrida).
 * Jika dibiarkan kosong, otomatis menghasilkan ruang/titik-titik siap tulis manual.
 *
 * @return array{
 *   tempat: string,
 *   tanggal: string,
 *   keterangan_pengurus: string,
 *   nama_bendahara: string,
 *   nama_sekretaris: string,
 *   nama_ketua_rt: string,
 *   tempat_tanggal: string,
 *   nama_bendahara_display: string,
 *   nama_sekretaris_display: string,
 *   nama_ketua_rt_display: string
 * }
 */
function normalize_signature_options(array $input, int $defaultYear): array
{
    $clip = static function (mixed $val, int $max = 100): string {
        $s = trim((string) ($val ?? ''));
        $s = preg_replace('/[\r\n\t]+/', ' ', $s) ?? $s;
        return mb_substr($s, 0, $max, 'UTF-8');
    };

    $tempat = $clip($input['tempat'] ?? '', 80);
    $tanggal = $clip($input['tanggal'] ?? '', 10);
    $keteranganPengurus = $clip($input['keterangan_pengurus'] ?? '', 120);
    $namaBendahara = $clip($input['nama_bendahara'] ?? '', 80);
    $namaSekretaris = $clip($input['nama_sekretaris'] ?? '', 80);
    $namaKetuaRt = $clip($input['nama_ketua_rt'] ?? '', 80);

    if ($tanggal !== '' && !is_valid_date_ymd($tanggal)) {
        $tanggal = '';
    }

    $tempatDisplay = $tempat !== '' ? $tempat : '....................';
    $tanggalDisplay = $tanggal !== ''
        ? format_tanggal_panjang_id($tanggal)
        : '......................... ' . $defaultYear;

    $placeholderNama = '( ........................... )';

    return [
        'tempat'                  => $tempat,
        'tanggal'                 => $tanggal,
        'keterangan_pengurus'     => $keteranganPengurus,
        'nama_bendahara'          => $namaBendahara,
        'nama_sekretaris'         => $namaSekretaris,
        'nama_ketua_rt'           => $namaKetuaRt,
        'tempat_tanggal'          => $tempatDisplay . ', ' . $tanggalDisplay,
        'nama_bendahara_display'  => $namaBendahara !== '' ? $namaBendahara : $placeholderNama,
        'nama_sekretaris_display' => $namaSekretaris !== '' ? $namaSekretaris : $placeholderNama,
        'nama_ketua_rt_display'   => $namaKetuaRt !== '' ? $namaKetuaRt : $placeholderNama,
    ];
}

/**
 * Pastikan tabel pengaturan_laporan beserta kolom kop surat tersedia pada database lokal.
 */
function ensure_pengaturan_laporan_table(mysqli $conn): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $conn->query(
        "CREATE TABLE IF NOT EXISTS pengaturan_laporan (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            tempat VARCHAR(80) NOT NULL DEFAULT '',
            tanggal DATE NULL DEFAULT NULL,
            keterangan_pengurus VARCHAR(120) NOT NULL DEFAULT '',
            nama_bendahara VARCHAR(80) NOT NULL DEFAULT '',
            nama_sekretaris VARCHAR(80) NOT NULL DEFAULT '',
            nama_ketua_rt VARCHAR(80) NOT NULL DEFAULT '',
            kop_baris_1 VARCHAR(120) NOT NULL DEFAULT '',
            kop_baris_2 VARCHAR(120) NOT NULL DEFAULT '',
            kop_baris_3 VARCHAR(160) NOT NULL DEFAULT '',
            kop_logo VARCHAR(100) NOT NULL DEFAULT '',
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    // Migrasi otomatis kolom kop surat untuk tabel eksisting yang belum memilikinya
    $colsRes = $conn->query('SHOW COLUMNS FROM pengaturan_laporan');
    $existingCols = [];
    while ($colRow = $colsRes->fetch_assoc()) {
        $existingCols[(string) $colRow['Field']] = true;
    }

    $requiredCols = [
        'kop_baris_1' => "VARCHAR(120) NOT NULL DEFAULT ''",
        'kop_baris_2' => "VARCHAR(120) NOT NULL DEFAULT ''",
        'kop_baris_3' => "VARCHAR(160) NOT NULL DEFAULT ''",
        'kop_logo'    => "VARCHAR(100) NOT NULL DEFAULT ''",
    ];
    foreach ($requiredCols as $colName => $colDef) {
        if (!isset($existingCols[$colName])) {
            $conn->query("ALTER TABLE pengaturan_laporan ADD COLUMN {$colName} {$colDef}");
        }
    }

    $ensured = true;
}

/**
 * Ambil pengaturan kop surat, tempat, tanggal, dan penandatangan laporan yang tersimpan di database.
 */
function ambil_pengaturan_laporan(mysqli $conn): array
{
    ensure_pengaturan_laporan_table($conn);

    $stmt = $conn->prepare(
        'SELECT tempat, tanggal, keterangan_pengurus, nama_bendahara, nama_sekretaris, nama_ketua_rt,
                kop_baris_1, kop_baris_2, kop_baris_3, kop_logo
         FROM pengaturan_laporan
         WHERE id = 1'
    );
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();

    return [
        'tempat'              => (string) ($row['tempat'] ?? ''),
        'tanggal'             => (string) ($row['tanggal'] ?? ''),
        'keterangan_pengurus' => (string) ($row['keterangan_pengurus'] ?? ''),
        'nama_bendahara'      => (string) ($row['nama_bendahara'] ?? ''),
        'nama_sekretaris'     => (string) ($row['nama_sekretaris'] ?? ''),
        'nama_ketua_rt'       => (string) ($row['nama_ketua_rt'] ?? ''),
        'kop_baris_1'         => (string) ($row['kop_baris_1'] ?? ''),
        'kop_baris_2'         => (string) ($row['kop_baris_2'] ?? ''),
        'kop_baris_3'         => (string) ($row['kop_baris_3'] ?? ''),
        'kop_logo'            => (string) ($row['kop_logo'] ?? ''),
    ];
}

/**
 * Simpan atau perbarui pengaturan kop surat, tempat, tanggal, dan penandatangan laporan ke database.
 */
function simpan_pengaturan_laporan(mysqli $conn, array $input): array
{
    ensure_pengaturan_laporan_table($conn);

    $normSig = normalize_signature_options($input, (int) date('Y'));
    $normKop = normalize_letterhead_options($input);
    $tanggalDb = $normSig['tanggal'] !== '' ? $normSig['tanggal'] : null;

    $stmt = $conn->prepare(
        'INSERT INTO pengaturan_laporan
            (id, tempat, tanggal, keterangan_pengurus, nama_bendahara, nama_sekretaris, nama_ketua_rt,
             kop_baris_1, kop_baris_2, kop_baris_3, kop_logo)
         VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            tempat = VALUES(tempat),
            tanggal = VALUES(tanggal),
            keterangan_pengurus = VALUES(keterangan_pengurus),
            nama_bendahara = VALUES(nama_bendahara),
            nama_sekretaris = VALUES(nama_sekretaris),
            nama_ketua_rt = VALUES(nama_ketua_rt),
            kop_baris_1 = VALUES(kop_baris_1),
            kop_baris_2 = VALUES(kop_baris_2),
            kop_baris_3 = VALUES(kop_baris_3),
            kop_logo = VALUES(kop_logo)'
    );
    $stmt->bind_param(
        'ssssssssss',
        $normSig['tempat'],
        $tanggalDb,
        $normSig['keterangan_pengurus'],
        $normSig['nama_bendahara'],
        $normSig['nama_sekretaris'],
        $normSig['nama_ketua_rt'],
        $normKop['kop_baris_1'],
        $normKop['kop_baris_2'],
        $normKop['kop_baris_3'],
        $normKop['kop_logo']
    );
    $stmt->execute();
    $stmt->close();

    return [
        'tempat'              => $normSig['tempat'],
        'tanggal'             => $normSig['tanggal'],
        'keterangan_pengurus' => $normSig['keterangan_pengurus'],
        'nama_bendahara'      => $normSig['nama_bendahara'],
        'nama_sekretaris'     => $normSig['nama_sekretaris'],
        'nama_ketua_rt'       => $normSig['nama_ketua_rt'],
        'kop_baris_1'         => $normKop['kop_baris_1'],
        'kop_baris_2'         => $normKop['kop_baris_2'],
        'kop_baris_3'         => $normKop['kop_baris_3'],
        'kop_logo'            => $normKop['kop_logo'],
    ];
}

/**
 * Cek apakah minimal satu kolom pengaturan kop surat atau penandatangan sudah diisi.
 */
function has_saved_signature_settings(array $saved): bool
{
    return ($saved['tempat'] ?? '') !== ''
        || ($saved['tanggal'] ?? '') !== ''
        || ($saved['keterangan_pengurus'] ?? '') !== ''
        || ($saved['nama_bendahara'] ?? '') !== ''
        || ($saved['nama_sekretaris'] ?? '') !== ''
        || ($saved['nama_ketua_rt'] ?? '') !== ''
        || ($saved['kop_baris_1'] ?? '') !== ''
        || ($saved['kop_baris_2'] ?? '') !== ''
        || ($saved['kop_baris_3'] ?? '') !== ''
        || ($saved['kop_logo'] ?? '') !== '';
}

// ============================================================================
// BAGIAN 2: PENGAMBILAN DATA LAPORAN (PER BULAN, PER TAHUN, DAN PER WARGA)
// ============================================================================

/**
 * Ambil data laporan iuran secara aman (prepared statements) untuk 3 mode:
 * - bulanan (bulan 1..12, tahun 2000..2100)
 * - tahunan (tahun 2000..2100)
 * - warga   (id_warga > 0, opsional tahun 0 = Semua Tahun atau 2000..2100)
 */
function ambil_data_laporan(mysqli $conn, string $jenis, array $params): array
{
    $allowedJenis = ['bulanan', 'tahunan', 'warga'];
    if (!in_array($jenis, $allowedJenis, true)) {
        $jenis = 'bulanan';
    }

    $currentYear = (int) date('Y');
    $currentMonth = (int) date('n');

    $tahun = isset($params['tahun']) ? (int) $params['tahun'] : $currentYear;
    if ($jenis !== 'warga' && ($tahun < 2000 || $tahun > 2100)) {
        $tahun = $currentYear;
    }
    if ($jenis === 'warga' && $tahun !== 0 && ($tahun < 2000 || $tahun > 2100)) {
        $tahun = 0;
    }

    if ($jenis === 'bulanan') {
        $bulan = isset($params['bulan']) ? (int) $params['bulan'] : $currentMonth;
        if ($bulan < 1 || $bulan > 12) {
            $bulan = $currentMonth;
        }

        $stmt = $conn->prepare(
            'SELECT p.id, p.id_warga, p.bulan_bayar, p.tahun_bayar, p.jumlah, p.tgl_bayar, p.keterangan,
                    w.nama, w.alamat
             FROM pembayaran_iuran p
             INNER JOIN warga w ON p.id_warga = w.id
             WHERE p.bulan_bayar = ? AND p.tahun_bayar = ?'
        );
        $stmt->bind_param('ii', $bulan, $tahun);
        $stmt->execute();
        $records = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        usort($records, 'compare_alamat_rows');

        $totalWargaRow = $conn->query('SELECT COUNT(*) AS total FROM warga')->fetch_assoc();
        $totalWarga = (int) ($totalWargaRow['total'] ?? 0);

        $rows = [];
        $totalNominal = 0;
        $uniqueWarga = [];
        $no = 1;
        foreach ($records as $r) {
            $jml = (int) $r['jumlah'];
            $totalNominal += $jml;
            $uniqueWarga[(int) $r['id_warga']] = true;
            $rows[] = [
                $no++,
                (string) $r['nama'],
                (string) $r['alamat'],
                get_nama_bulan((int) $r['bulan_bayar']) . ' ' . (int) $r['tahun_bayar'],
                format_tanggal_id((string) $r['tgl_bayar']),
                $jml,
                ($r['keterangan'] !== null && $r['keterangan'] !== '') ? (string) $r['keterangan'] : '-',
            ];
        }

        $wargaLunas = count($uniqueWarga);
        $wargaBelum = max(0, $totalWarga - $wargaLunas);

        return [
            'jenis'            => 'bulanan',
            'judul'            => 'Laporan Iuran Warga per Bulan',
            'subjudul'         => 'Periode: ' . get_nama_bulan($bulan) . ' ' . $tahun,
            'tahun_acuan'      => $tahun,
            'ringkasan'        => [
                ['label' => 'Total Iuran Terkumpul', 'value' => format_rupiah($totalNominal)],
                ['label' => 'Warga Lunas / Terdaftar', 'value' => "{$wargaLunas} / {$totalWarga} orang"],
                ['label' => 'Warga Belum Lunas', 'value' => "{$wargaBelum} orang"],
            ],
            'rekap_bulanan'    => [],
            'columns'          => ['No.', 'Nama Warga', 'Alamat', 'Bulan/Tahun', 'Tanggal Bayar', 'Jumlah', 'Keterangan'],
            'rows'             => $rows,
            'amount_col_index' => 5,
            'total_nominal'    => $totalNominal,
            'filename_base'    => sprintf('laporan-iuran-bulanan-%04d-%02d', $tahun, $bulan),
            'error'            => null,
        ];
    }

    if ($jenis === 'tahunan') {
        $stmt = $conn->prepare(
            'SELECT p.id, p.id_warga, p.bulan_bayar, p.tahun_bayar, p.jumlah, p.tgl_bayar, p.keterangan,
                    w.nama, w.alamat
             FROM pembayaran_iuran p
             INNER JOIN warga w ON p.id_warga = w.id
             WHERE p.tahun_bayar = ?
             ORDER BY p.bulan_bayar ASC, p.tgl_bayar ASC, p.id ASC'
        );
        $stmt->bind_param('i', $tahun);
        $stmt->execute();
        $records = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        usort($records, static function (array $a, array $b): int {
            $cmp = ((int) $a['bulan_bayar']) <=> ((int) $b['bulan_bayar']);
            if ($cmp !== 0) {
                return $cmp;
            }
            return compare_alamat_rows($a, $b);
        });

        $rekapMap = [];
        for ($m = 1; $m <= 12; $m++) {
            $rekapMap[$m] = ['bulan' => get_nama_bulan($m), 'transaksi' => 0, 'total' => 0];
        }

        $rows = [];
        $totalNominal = 0;
        $uniqueWarga = [];
        $no = 1;
        foreach ($records as $r) {
            $b = (int) $r['bulan_bayar'];
            $jml = (int) $r['jumlah'];
            $totalNominal += $jml;
            $uniqueWarga[(int) $r['id_warga']] = true;
            if (isset($rekapMap[$b])) {
                $rekapMap[$b]['transaksi']++;
                $rekapMap[$b]['total'] += $jml;
            }
            $rows[] = [
                $no++,
                (string) $r['nama'],
                (string) $r['alamat'],
                get_nama_bulan($b) . ' ' . (int) $r['tahun_bayar'],
                format_tanggal_id((string) $r['tgl_bayar']),
                $jml,
                ($r['keterangan'] !== null && $r['keterangan'] !== '') ? (string) $r['keterangan'] : '-',
            ];
        }

        return [
            'jenis'            => 'tahunan',
            'judul'            => 'Laporan Iuran Warga per Tahun',
            'subjudul'         => 'Periode: Tahun ' . $tahun,
            'tahun_acuan'      => $tahun,
            'ringkasan'        => [
                ['label' => 'Total Iuran Tahunan', 'value' => format_rupiah($totalNominal)],
                ['label' => 'Total Transaksi', 'value' => count($rows) . ' transaksi'],
                ['label' => 'Warga yang Membayar', 'value' => count($uniqueWarga) . ' orang'],
            ],
            'rekap_bulanan'    => array_values($rekapMap),
            'columns'          => ['No.', 'Nama Warga', 'Alamat', 'Bulan/Tahun', 'Tanggal Bayar', 'Jumlah', 'Keterangan'],
            'rows'             => $rows,
            'amount_col_index' => 5,
            'total_nominal'    => $totalNominal,
            'filename_base'    => sprintf('laporan-iuran-tahunan-%04d', $tahun),
            'error'            => null,
        ];
    }

    // Mode: warga
    $idWarga = isset($params['id_warga']) ? (int) $params['id_warga'] : 0;
    if ($idWarga <= 0) {
        return [
            'jenis'            => 'warga',
            'judul'            => 'Laporan Iuran per Warga',
            'subjudul'         => 'Silakan pilih warga terlebih dahulu',
            'tahun_acuan'      => $currentYear,
            'ringkasan'        => [],
            'rekap_bulanan'    => [],
            'columns'          => ['No.', 'Bulan/Tahun', 'Tanggal Bayar', 'Jumlah', 'Keterangan'],
            'rows'             => [],
            'amount_col_index' => 3,
            'total_nominal'    => 0,
            'filename_base'    => 'laporan-iuran-warga',
            'error'            => 'Silakan pilih warga terlebih dahulu untuk menampilkan laporan.',
        ];
    }

    $stmtW = $conn->prepare('SELECT id, nama, alamat, no_hp FROM warga WHERE id = ?');
    $stmtW->bind_param('i', $idWarga);
    $stmtW->execute();
    $warga = $stmtW->get_result()->fetch_assoc() ?: null;
    $stmtW->close();

    if ($warga === null) {
        return [
            'jenis'            => 'warga',
            'judul'            => 'Laporan Iuran per Warga',
            'subjudul'         => 'Data warga tidak ditemukan',
            'tahun_acuan'      => $currentYear,
            'ringkasan'        => [],
            'rekap_bulanan'    => [],
            'columns'          => ['No.', 'Bulan/Tahun', 'Tanggal Bayar', 'Jumlah', 'Keterangan'],
            'rows'             => [],
            'amount_col_index' => 3,
            'total_nominal'    => 0,
            'filename_base'    => 'laporan-iuran-warga',
            'error'            => 'Data warga tidak ditemukan.',
        ];
    }

    if ($tahun > 0) {
        $stmtP = $conn->prepare(
            'SELECT bulan_bayar, tahun_bayar, jumlah, tgl_bayar, keterangan
             FROM pembayaran_iuran
             WHERE id_warga = ? AND tahun_bayar = ?
             ORDER BY tahun_bayar ASC, bulan_bayar ASC, id ASC'
        );
        $stmtP->bind_param('ii', $idWarga, $tahun);
    } else {
        $stmtP = $conn->prepare(
            'SELECT bulan_bayar, tahun_bayar, jumlah, tgl_bayar, keterangan
             FROM pembayaran_iuran
             WHERE id_warga = ?
             ORDER BY tahun_bayar ASC, bulan_bayar ASC, id ASC'
        );
        $stmtP->bind_param('i', $idWarga);
    }
    $stmtP->execute();
    $records = $stmtP->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmtP->close();

    $rows = [];
    $totalNominal = 0;
    $no = 1;
    foreach ($records as $r) {
        $jml = (int) $r['jumlah'];
        $totalNominal += $jml;
        $rows[] = [
            $no++,
            get_nama_bulan((int) $r['bulan_bayar']) . ' ' . (int) $r['tahun_bayar'],
            format_tanggal_id((string) $r['tgl_bayar']),
            $jml,
            ($r['keterangan'] !== null && $r['keterangan'] !== '') ? (string) $r['keterangan'] : '-',
        ];
    }

    $slugNama = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', (string) $warga['nama']) ?? 'warga');
    $slugNama = trim($slugNama, '-') ?: 'warga';
    $periodeLabel = $tahun > 0 ? 'Tahun ' . $tahun : 'Semua Tahun';

    return [
        'jenis'            => 'warga',
        'judul'            => 'Laporan Iuran per Warga',
        'subjudul'         => 'Warga: ' . (string) $warga['nama'] . ' (' . (string) $warga['alamat'] . ') — ' . $periodeLabel,
        'tahun_acuan'      => $tahun > 0 ? $tahun : $currentYear,
        'ringkasan'        => [
            ['label' => 'Nama Warga', 'value' => (string) $warga['nama']],
            ['label' => 'Alamat', 'value' => (string) $warga['alamat']],
            ['label' => 'Nomor HP', 'value' => (string) $warga['no_hp']],
            ['label' => 'Total Pembayaran', 'value' => format_rupiah($totalNominal) . ' (' . count($rows) . ' bulan)'],
        ],
        'rekap_bulanan'    => [],
        'columns'          => ['No.', 'Bulan/Tahun', 'Tanggal Bayar', 'Jumlah', 'Keterangan'],
        'rows'             => $rows,
        'amount_col_index' => 3,
        'total_nominal'    => $totalNominal,
        'filename_base'    => 'laporan-iuran-warga-' . $slugNama . ($tahun > 0 ? '-' . $tahun : '-semua-tahun'),
        'error'            => null,
    ];
}

// ============================================================================
// BAGIAN 3: PERENDERAN HTML KOP SURAT & BLOK TANDA TANGAN (PRATINJAU / A4)
// ============================================================================

/**
 * Render HTML Kop Surat (Logo kiri + teks kop kanan + garis pemisah ganda) untuk Pratinjau & Cetak A4.
 */
function render_letterhead_html(array $kop): string
{
    if (empty($kop['has_kop'])) {
        return '';
    }

    $hasLogo = !empty($kop['has_logo']) && ($kop['logo_url'] ?? '') !== '';
    $logoHtml = '';
    if ($hasLogo) {
        $logoHtml = '<div class="letterhead-logo">'
            . '<img src="' . e((string) $kop['logo_url']) . '" alt="Logo kop surat">'
            . '</div>';
    }

    $textHtml = '<div class="letterhead-text">';
    if (($kop['kop_baris_1'] ?? '') !== '') {
        $textHtml .= '<div class="letterhead-line-1">' . e((string) $kop['kop_baris_1']) . '</div>';
    }
    if (($kop['kop_baris_2'] ?? '') !== '') {
        $textHtml .= '<div class="letterhead-line-2">' . e((string) $kop['kop_baris_2']) . '</div>';
    }
    if (($kop['kop_baris_3'] ?? '') !== '') {
        $textHtml .= '<div class="letterhead-line-3">' . e((string) $kop['kop_baris_3']) . '</div>';
    }
    $textHtml .= '</div>';

    $cls = $hasLogo ? 'letterhead has-logo' : 'letterhead';
    return '<div class="' . $cls . '">' . $logoHtml . $textHtml . '</div>';
}

/**
 * Render HTML blok tempat, tanggal, dan tanda tangan 3 kolom sejajar
 * (Bendahara, Sekretaris, Ketua RT) untuk pratinjau maupun cetak A4.
 */
function render_signature_block_html(array $sig): string
{
    $ketHtml = '';
    if (($sig['keterangan_pengurus'] ?? '') !== '') {
        $ketHtml = '<p class="sig-org">' . e((string) $sig['keterangan_pengurus']) . '</p>';
    }

    return '<section class="signature-block" aria-label="Pengesahan laporan">'
        . '<div class="sig-header">'
        . '<p class="sig-place-date">' . e((string) $sig['tempat_tanggal']) . '</p>'
        . $ketHtml
        . '</div>'
        . '<div class="sig-grid">'
        . '<div class="sig-col">'
        . '<div class="sig-space" aria-hidden="true"></div>'
        . '<p class="sig-name">' . e((string) $sig['nama_bendahara_display']) . '</p>'
        . '<p class="sig-role">Bendahara</p>'
        . '</div>'
        . '<div class="sig-col">'
        . '<div class="sig-space" aria-hidden="true"></div>'
        . '<p class="sig-name">' . e((string) $sig['nama_sekretaris_display']) . '</p>'
        . '<p class="sig-role">Sekretaris</p>'
        . '</div>'
        . '<div class="sig-col">'
        . '<div class="sig-space" aria-hidden="true"></div>'
        . '<p class="sig-name">' . e((string) $sig['nama_ketua_rt_display']) . '</p>'
        . '<p class="sig-role">Ketua RT</p>'
        . '</div>'
        . '</div>'
        . '</section>';
}

// ============================================================================
// BAGIAN 4: GENERATOR ARSIP ZIP & MICROSOFT EXCEL (.XLSX) OOXML MURNI PHP
// ============================================================================

/**
 * Bangun arsip ZIP standar (RFC 1951) murni dalam PHP menggunakan zlib (tanpa ext-zip).
 *
 * @param array<string, string> $files Peta path-dalam-zip => konten biner
 */
function build_zip_binary(array $files): string
{
    $localData = '';
    $centralDirectory = '';
    $offset = 0;
    $entryCount = 0;

    foreach ($files as $name => $content) {
        $nameBytes = str_replace('\\', '/', $name);
        $nameLen = strlen($nameBytes);
        $uncompressedLen = strlen($content);
        $crc = (int) sprintf('%u', crc32($content));
        $compressed = gzdeflate($content, 6);
        if ($compressed === false) {
            throw new RuntimeException('Gagal mengompresi data XLSX.');
        }
        $compressedLen = strlen($compressed);

        $localHeader = pack(
            'VvvvvvVVVvv',
            0x04034b50,
            20,
            0,
            8,
            0,
            0,
            $crc,
            $compressedLen,
            $uncompressedLen,
            $nameLen,
            0
        );

        $localData .= $localHeader . $nameBytes . $compressed;

        $centralHeader = pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50,
            20,
            20,
            0,
            8,
            0,
            0,
            $crc,
            $compressedLen,
            $uncompressedLen,
            $nameLen,
            0,
            0,
            0,
            0,
            0,
            $offset
        );

        $centralDirectory .= $centralHeader . $nameBytes;
        $offset = strlen($localData);
        $entryCount++;
    }

    $centralDirSize = strlen($centralDirectory);
    $endOfCentralDir = pack(
        'VvvvvVVv',
        0x06054b50,
        0,
        0,
        $entryCount,
        $entryCount,
        $centralDirSize,
        $offset,
        0
    );

    return $localData . $centralDirectory . $endOfCentralDir;
}

/**
 * Konversi indeks kolom 0-based menjadi huruf kolom Excel (0 -> A, 25 -> Z, 26 -> AA).
 */
function xlsx_col_letter(int $index): string
{
    $letter = '';
    $n = $index + 1;
    while ($n > 0) {
        $rem = ($n - 1) % 26;
        $letter = chr(65 + $rem) . $letter;
        $n = intdiv($n - 1, 26);
    }
    return $letter;
}

/**
 * Escape teks XML untuk sel inlineStr OOXML.
 */
function xlsx_escape(string $text): string
{
    $safe = sanitize_excel_cell($text);
    $safe = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $safe) ?? $safe;
    return htmlspecialchars($safe, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/**
 * Bangun file Excel (.xlsx) OOXML asli murni dari PHP dengan kop surat + logo (OOXML Drawing),
 * judul & periode laporan di bawah garis kop, tata letak terstruktur, dan blok tanda tangan 3 kolom.
 */
function generate_xlsx_binary(array $report, array $sig, ?array $kop = null): string
{
    $kopData = $kop ?? normalize_letterhead_options([]);
    $columns = $report['columns'];
    $colCount = max(5, count($columns));
    $lastColIdx = $colCount - 1;
    $lastCol = xlsx_col_letter($lastColIdx);
    $amountCol = (int) $report['amount_col_index'];

    $sheetRows = [];
    $merges = [];
    $rowNum = 1;

    $buildMergedCells = static function (
        int $r,
        int $startCol,
        int $endCol,
        string|int $value,
        int $styleIdx,
        bool $isNumber = false
    ) use (&$merges): string {
        $xml = '';
        for ($c = $startCol; $c <= $endCol; $c++) {
            $ref = xlsx_col_letter($c) . $r;
            if ($c === $startCol) {
                if ($isNumber) {
                    $xml .= '<c r="' . $ref . '" s="' . $styleIdx . '"><v>' . (int) $value . '</v></c>';
                } else {
                    $xml .= '<c r="' . $ref . '" t="inlineStr" s="' . $styleIdx . '"><is><t>' . xlsx_escape((string) $value) . '</t></is></c>';
                }
            } else {
                $xml .= '<c r="' . $ref . '" s="' . $styleIdx . '"/>';
            }
        }
        if ($endCol > $startCol) {
            $merges[] = xlsx_col_letter($startCol) . $r . ':' . xlsx_col_letter($endCol) . $r;
        }
        return $xml;
    };

    $addRow = static function (string $cellsXml, ?float $height = null) use (&$sheetRows, &$rowNum): void {
        $htAttr = $height !== null ? sprintf(' ht="%.1f" customHeight="1"', $height) : '';
        $sheetRows[] = '<row r="' . $rowNum . '"' . $htAttr . '>' . $cellsXml . '</row>';
        $rowNum++;
    };

    // Siapkan media logo untuk OOXML Drawing bila tersedia
    $logoBytes = null;
    $logoExt = '';
    $logoContentType = '';
    $logoEmuW = 0;
    $logoEmuH = 0;

    if (!empty($kopData['has_logo']) && ($kopData['logo_path'] ?? '') !== '' && is_file((string) $kopData['logo_path'])) {
        $rawLogo = @file_get_contents((string) $kopData['logo_path']);
        if ($rawLogo !== false) {
            $imgInfo = @getimagesizefromstring($rawLogo);
            if ($imgInfo !== false && $imgInfo[0] > 0 && $imgInfo[1] > 0) {
                $imgType = (int) $imgInfo[2];
                if ($imgType === IMAGETYPE_PNG) {
                    $logoBytes = $rawLogo;
                    $logoExt = 'png';
                    $logoContentType = 'image/png';
                } elseif ($imgType === IMAGETYPE_JPEG) {
                    $logoBytes = $rawLogo;
                    $logoExt = 'jpeg';
                    $logoContentType = 'image/jpeg';
                }
                if ($logoBytes !== null) {
                    // Skalakan proporsional agar pas di area logo kiri (maks. 68 x 68 px)
                    $scale = min(68.0 / (float) $imgInfo[0], 68.0 / (float) $imgInfo[1], 1.0);
                    $logoEmuW = (int) round(((float) $imgInfo[0] * $scale) * 9525);
                    $logoEmuH = (int) round(((float) $imgInfo[1] * $scale) * 9525);
                }
            }
        }
    }

    $hasEmbeddedLogo = ($logoBytes !== null);

    // 0. Kop Surat di Paling Atas (Opsional, bila logo atau teks kop diisi)
    if (!empty($kopData['has_kop'])) {
        $textStartCol = $hasEmbeddedLogo ? 1 : 0;

        // Baris 1 Kop
        $row1Cells = $hasEmbeddedLogo ? '<c r="A' . $rowNum . '" s="0"/>' : '';
        $row1Cells .= $buildMergedCells($rowNum, $textStartCol, $lastColIdx, (string) $kopData['kop_baris_1'], 22);
        $addRow($row1Cells, 24.0);

        // Baris 2 Kop
        $row2Cells = $hasEmbeddedLogo ? '<c r="A' . $rowNum . '" s="0"/>' : '';
        $row2Cells .= $buildMergedCells($rowNum, $textStartCol, $lastColIdx, (string) $kopData['kop_baris_2'], 23);
        $addRow($row2Cells, 21.0);

        // Baris 3 Kop + garis pemisah ganda di bawah kop surat (A..lastCol)
        $row3Cells = $hasEmbeddedLogo ? '<c r="A' . $rowNum . '" s="25"/>' : '';
        $row3Cells .= $buildMergedCells($rowNum, $textStartCol, $lastColIdx, (string) $kopData['kop_baris_3'], 24);
        $addRow($row3Cells, 20.0);

        $rowNum++; // baris pemisah antara kop surat dan judul laporan
    }

    // 1. Judul & Keterangan Laporan (Selalu tampil di bawah garis pemisah kop surat)
    $titleStyle = !empty($kopData['has_kop']) ? 26 : 1;
    $subStyle = !empty($kopData['has_kop']) ? 27 : 2;
    $addRow($buildMergedCells($rowNum, 0, $lastColIdx, (string) $report['judul'], $titleStyle), 24.0);
    $addRow($buildMergedCells($rowNum, 0, $lastColIdx, (string) $report['subjudul'], $subStyle), 20.0);
    $rowNum++; // baris pemisah

    // 2. Ringkasan Laporan (Label di A:B agar tidak terpotong, Nilai di C..akhir)
    if (count($report['ringkasan']) > 0) {
        $addRow($buildMergedCells($rowNum, 0, $lastColIdx, 'Ringkasan Laporan', 11), 22.0);
        foreach ($report['ringkasan'] as $item) {
            $cells = $buildMergedCells($rowNum, 0, 1, (string) $item['label'], 12)
                . $buildMergedCells($rowNum, 2, $lastColIdx, (string) $item['value'], 13);
            $addRow($cells, 21.0);
        }
        $rowNum++;
    }

    // 3. Rekapitulasi per Bulan (khusus Laporan Tahunan) — lebar penuh A:G sejajar tabel rincian
    if (!empty($report['rekap_bulanan'])) {
        $addRow($buildMergedCells($rowNum, 0, $lastColIdx, 'Rekapitulasi per Bulan', 11), 22.0);
        $recHeaderCells = $buildMergedCells($rowNum, 0, 1, 'Bulan', 3)
            . $buildMergedCells($rowNum, 2, 3, 'Jumlah Transaksi', 14)
            . $buildMergedCells($rowNum, 4, $lastColIdx, 'Total Nominal', 15);
        $addRow($recHeaderCells, 24.0);

        $totalRekapTransaksi = 0;
        $totalRekapNominal = 0;
        foreach ($report['rekap_bulanan'] as $idx => $rekap) {
            $isAlt = ($idx % 2 === 1);
            $txtStyle = $isAlt ? 16 : 4;
            $ctrStyle = $isAlt ? 17 : 18;
            $curStyle = $isAlt ? 19 : 5;

            $trx = (int) $rekap['transaksi'];
            $nom = (int) $rekap['total'];
            $totalRekapTransaksi += $trx;
            $totalRekapNominal += $nom;

            $cells = $buildMergedCells($rowNum, 0, 1, (string) $rekap['bulan'], $txtStyle)
                . $buildMergedCells($rowNum, 2, 3, $trx . ' transaksi', $ctrStyle)
                . $buildMergedCells($rowNum, 4, $lastColIdx, $nom, $curStyle, true);
            $addRow($cells, 20.0);
        }

        $recTotalCells = $buildMergedCells($rowNum, 0, 1, 'TOTAL REKAPITULASI', 6)
            . $buildMergedCells($rowNum, 2, 3, $totalRekapTransaksi . ' transaksi', 20)
            . $buildMergedCells($rowNum, 4, $lastColIdx, $totalRekapNominal, 10, true);
        $addRow($recTotalCells, 22.0);
        $rowNum++;
    }

    // 4. Rincian Pembayaran Iuran
    $addRow($buildMergedCells($rowNum, 0, $lastColIdx, 'Rincian Pembayaran Iuran', 11), 22.0);

    $headerCells = '';
    foreach ($columns as $idx => $colName) {
        $ref = xlsx_col_letter($idx) . $rowNum;
        $hStyle = ($idx === $amountCol) ? 15 : (($idx === 0 || ($colCount >= 7 && $idx === 4) || ($colCount === 5 && $idx === 2)) ? 14 : 3);
        $headerCells .= '<c r="' . $ref . '" t="inlineStr" s="' . $hStyle . '"><is><t>' . xlsx_escape((string) $colName) . '</t></is></c>';
    }
    $addRow($headerCells, 24.0);

    if (count($report['rows']) === 0) {
        $addRow($buildMergedCells($rowNum, 0, $lastColIdx, 'Tidak ada data pembayaran untuk periode ini.', 18), 22.0);
    } else {
        $dateColIdx = $colCount >= 7 ? 4 : 2;
        foreach ($report['rows'] as $rowIdx => $row) {
            $isAlt = ($rowIdx % 2 === 1);
            $txtStyle = $isAlt ? 16 : 4;
            $ctrStyle = $isAlt ? 17 : 18;
            $curStyle = $isAlt ? 19 : 5;

            $cells = '';
            foreach ($row as $idx => $val) {
                $ref = xlsx_col_letter($idx) . $rowNum;
                if ($idx === 0 && is_int($val)) {
                    $cells .= '<c r="' . $ref . '" s="' . $ctrStyle . '"><v>' . $val . '</v></c>';
                } elseif ($idx === $amountCol && is_int($val)) {
                    $cells .= '<c r="' . $ref . '" s="' . $curStyle . '"><v>' . $val . '</v></c>';
                } elseif ($idx === $dateColIdx) {
                    $cells .= '<c r="' . $ref . '" t="inlineStr" s="' . $ctrStyle . '"><is><t>' . xlsx_escape((string) $val) . '</t></is></c>';
                } else {
                    $cells .= '<c r="' . $ref . '" t="inlineStr" s="' . $txtStyle . '"><is><t>' . xlsx_escape((string) $val) . '</t></is></c>';
                }
            }
            $addRow($cells, 20.0);
        }
    }

    // Baris TOTAL Rincian
    $totalCells = $buildMergedCells($rowNum, 0, max(0, $amountCol - 1), 'TOTAL', 21)
        . '<c r="' . xlsx_col_letter($amountCol) . $rowNum . '" s="10"><v>' . (int) $report['total_nominal'] . '</v></c>';
    for ($c = $amountCol + 1; $c <= $lastColIdx; $c++) {
        $totalCells .= '<c r="' . xlsx_col_letter($c) . $rowNum . '" s="6"/>';
    }
    $addRow($totalCells, 23.0);

    $rowNum += 2;

    // 5. Blok Tempat, Tanggal, & Tanda Tangan 3 Kolom Sejajar
    $addRow($buildMergedCells($rowNum, 0, $lastColIdx, (string) $sig['tempat_tanggal'], 0), 20.0);
    if (($sig['keterangan_pengurus'] ?? '') !== '') {
        $addRow($buildMergedCells($rowNum, 0, $lastColIdx, (string) $sig['keterangan_pengurus'], 9), 20.0);
    }

    for ($sp = 0; $sp < 4; $sp++) {
        $addRow('', 18.0);
    }

    if ($colCount >= 7) {
        $spans = [[0, 1], [2, 4], [5, 6]];
    } else {
        $spans = [[0, 1], [2, 3], [4, 4]];
    }

    $names = [
        (string) $sig['nama_bendahara_display'],
        (string) $sig['nama_sekretaris_display'],
        (string) $sig['nama_ketua_rt_display'],
    ];
    $roles = ['Bendahara', 'Sekretaris', 'Ketua RT'];

    $nameRowCells = '';
    foreach ($spans as $i => [$sCol, $eCol]) {
        $nameRowCells .= $buildMergedCells($rowNum, $sCol, $eCol, $names[$i], 7);
    }
    $addRow($nameRowCells, 20.0);

    $roleRowCells = '';
    foreach ($spans as $i => [$sCol, $eCol]) {
        $roleRowCells .= $buildMergedCells($rowNum, $sCol, $eCol, $roles[$i], 8);
    }
    $addRow($roleRowCells, 20.0);

    // Lebar kolom proporsional (kolom A cukup lega untuk logo kop surat bila aktif)
    $colAWidth = $hasEmbeddedLogo ? 12 : 8;
    $widths = $colCount >= 7
        ? [$colAWidth, 25, 15, 17, 15, 18, 26]
        : [$colAWidth, 22, 18, 18, 34];
    $colsXml = '<cols>';
    foreach ($widths as $idx => $w) {
        $cIdx = $idx + 1;
        $colsXml .= '<col min="' . $cIdx . '" max="' . $cIdx . '" width="' . $w . '" customWidth="1"/>';
    }
    $colsXml .= '</cols>';

    $mergeXml = '';
    if (count($merges) > 0) {
        $mergeXml = '<mergeCells count="' . count($merges) . '">';
        foreach ($merges as $m) {
            $mergeXml .= '<mergeCell ref="' . $m . '"/>';
        }
        $mergeXml .= '</mergeCells>';
    }

    $drawingTag = $hasEmbeddedLogo ? '<drawing r:id="rId1"/>' : '';
    $lastRowIndex = max(1, $rowNum - 1);
    $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
        . '<dimension ref="A1:' . $lastCol . $lastRowIndex . '"/>'
        . '<sheetViews><sheetView workbookViewId="0"/></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="20"/>'
        . $colsXml
        . '<sheetData>' . implode('', $sheetRows) . '</sheetData>'
        . $mergeXml
        . '<pageMargins left="0.5" right="0.5" top="0.6" bottom="0.6" header="0.3" footer="0.3"/>'
        . '<pageSetup paperSize="9" orientation="portrait" fitToWidth="1" fitToHeight="0"/>'
        . $drawingTag
        . '</worksheet>';

    $stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="1"><numFmt numFmtId="164" formatCode="&quot;Rp &quot;#,##0"/></numFmts>'
        . '<fonts count="9">'
        . '<font><sz val="11"/><color rgb="FF1F2937"/><name val="Calibri"/></font>'                                    // 0: normal
        . '<font><b/><sz val="14"/><color rgb="FF1F2937"/><name val="Calibri"/></font>'                                // 1: judul / kop baris 1 (14pt)
        . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'                                // 2: header putih bold
        . '<font><b/><sz val="11"/><color rgb="FF1F2937"/><name val="Calibri"/></font>'                                // 3: bold gelap
        . '<font><i/><sz val="10.5"/><color rgb="FF52606D"/><name val="Calibri"/></font>'                              // 4: subjudul italic abu
        . '<font><b/><sz val="12.5"/><color rgb="FF1F2937"/><name val="Calibri"/></font>'                              // 5: kop baris 2 bold 12.5pt
        . '<font><sz val="10.5"/><color rgb="FF475569"/><name val="Calibri"/></font>'                                  // 6: kop baris 3 alamat 10.5pt
        . '<font><b/><sz val="10"/><color rgb="FF1F2937"/><name val="Calibri"/></font>'                                // 7: judul laporan di bawah kop (10pt)
        . '<font><i/><sz val="9"/><color rgb="FF52606D"/><name val="Calibri"/></font>'                                 // 8: keterangan/periode di bawah kop (9pt)
        . '</fonts>'
        . '<fills count="6">'
        . '<fill><patternFill patternType="none"/></fill>'                                                             // 0: none
        . '<fill><patternFill patternType="gray125"/></fill>'                                                          // 1: gray125
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF2C3E50"/><bgColor indexed="64"/></patternFill></fill>' // 2: navy header
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFEBF2F7"/><bgColor indexed="64"/></patternFill></fill>' // 3: total biru muda
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFF8FAFC"/><bgColor indexed="64"/></patternFill></fill>' // 4: zebra/ringkasan
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFFFFFFF"/><bgColor indexed="64"/></patternFill></fill>' // 5: putih
        . '</fills>'
        . '<borders count="4">'
        . '<border><left/><right/><top/><bottom/><diagonal/></border>'                                                 // 0: none
        . '<border>'                                                                                                   // 1: thin all
        . '<left style="thin"><color rgb="FFCBD5E1"/></left>'
        . '<right style="thin"><color rgb="FFCBD5E1"/></right>'
        . '<top style="thin"><color rgb="FFCBD5E1"/></top>'
        . '<bottom style="thin"><color rgb="FFCBD5E1"/></bottom>'
        . '<diagonal/>'
        . '</border>'
        . '<border><left/><right/><top/><bottom style="medium"><color rgb="FF2C3E50"/></bottom><diagonal/></border>'   // 2: underline kop biasa
        . '<border><left/><right/><top/><bottom style="double"><color rgb="FF2C3E50"/></bottom><diagonal/></border>'   // 3: garis ganda kop surat
        . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="28">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment vertical="center"/></xf>'                                                                                   // 0: default
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment vertical="center"/></xf>'                                                                      // 1: judul kiri
        . '<xf numFmtId="0" fontId="4" fillId="0" borderId="2" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'                                                      // 2: subjudul kiri + garis bawah
        . '<xf numFmtId="0" fontId="2" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'                      // 3: header kiri
        . '<xf numFmtId="0" fontId="0" fillId="5" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'                       // 4: sel teks kiri
        . '<xf numFmtId="164" fontId="0" fillId="5" borderId="1" xfId="0" applyNumberFormat="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'           // 5: sel rupiah putih
        . '<xf numFmtId="0" fontId="3" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'                      // 6: total kiri
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'                                                                // 7: nama TTD center
        . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'                                                  // 8: jabatan TTD bold center
        . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment vertical="center"/></xf>'                                                                      // 9: bold kiri tanpa border
        . '<xf numFmtId="164" fontId="3" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>' // 10: total rupiah
        . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="left" vertical="bottom"/></xf>'                                                    // 11: judul seksi
        . '<xf numFmtId="0" fontId="0" fillId="4" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'                                    // 12: label ringkasan
        . '<xf numFmtId="0" fontId="3" fillId="5" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'                      // 13: nilai ringkasan
        . '<xf numFmtId="0" fontId="2" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'                    // 14: header tengah
        . '<xf numFmtId="0" fontId="2" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'                     // 15: header kanan
        . '<xf numFmtId="0" fontId="0" fillId="4" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'                       // 16: sel teks zebra
        . '<xf numFmtId="0" fontId="0" fillId="4" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'                                  // 17: sel tengah zebra
        . '<xf numFmtId="0" fontId="0" fillId="5" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'                                  // 18: sel tengah putih
        . '<xf numFmtId="164" fontId="0" fillId="4" borderId="1" xfId="0" applyNumberFormat="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'           // 19: sel rupiah zebra
        . '<xf numFmtId="0" fontId="3" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'                    // 20: total tengah
        . '<xf numFmtId="0" fontId="3" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'                     // 21: total label kanan
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'                                                  // 22: kop baris 1 bold 14 center
        . '<xf numFmtId="0" fontId="5" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'                                                  // 23: kop baris 2 bold 13 center
        . '<xf numFmtId="0" fontId="6" fillId="0" borderId="3" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'                                  // 24: kop baris 3 + garis ganda
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="3" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'                                                                    // 25: sel A3 garis ganda kop
        . '<xf numFmtId="0" fontId="7" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'                                                    // 26: judul laporan kiri 10pt (di bawah kop)
        . '<xf numFmtId="0" fontId="8" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'                                                    // 27: subjudul laporan kiri 9pt (di bawah kop)
        . '</cellXfs>'
        . '</styleSheet>';

    $extraContentTypes = '';
    if ($hasEmbeddedLogo) {
        $extraContentTypes .= '<Default Extension="' . $logoExt . '" ContentType="' . $logoContentType . '"/>';
        $extraContentTypes .= '<Override PartName="/xl/drawings/drawing1.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>';
    }

    $contentTypesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . $extraContentTypes
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '</Types>';

    $rootRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="Laporan Iuran" sheetId="1" r:id="rId1"/></sheets>'
        . '</workbook>';

    $workbookRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>';

    $zipEntries = [
        '[Content_Types].xml'        => $contentTypesXml,
        '_rels/.rels'                => $rootRelsXml,
        'xl/workbook.xml'            => $workbookXml,
        'xl/_rels/workbook.xml.rels' => $workbookRelsXml,
        'xl/styles.xml'              => $stylesXml,
        'xl/worksheets/sheet1.xml'   => $sheetXml,
    ];

    if ($hasEmbeddedLogo) {
        $mediaFileName = 'logo.' . $logoExt;
        $sheetRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing" Target="../drawings/drawing1.xml"/>'
            . '</Relationships>';

        $drawingRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="../media/' . $mediaFileName . '"/>'
            . '</Relationships>';

        $drawingXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" '
            . 'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<xdr:oneCellAnchor>'
            . '<xdr:from><xdr:col>0</xdr:col><xdr:colOff>95250</xdr:colOff><xdr:row>0</xdr:row><xdr:rowOff>57150</xdr:rowOff></xdr:from>'
            . '<xdr:ext cx="' . $logoEmuW . '" cy="' . $logoEmuH . '"/>'
            . '<xdr:pic>'
            . '<xdr:nvPicPr><xdr:cNvPr id="2" name="Logo Kop Surat"/><xdr:cNvPicPr><a:picLocks noChangeAspect="1"/></xdr:cNvPicPr></xdr:nvPicPr>'
            . '<xdr:blipFill><a:blip r:embed="rId1"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill>'
            . '<xdr:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $logoEmuW . '" cy="' . $logoEmuH . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr>'
            . '</xdr:pic>'
            . '<xdr:clientData/>'
            . '</xdr:oneCellAnchor>'
            . '</xdr:wsDr>';

        $zipEntries['xl/worksheets/_rels/sheet1.xml.rels'] = $sheetRelsXml;
        $zipEntries['xl/drawings/drawing1.xml'] = $drawingXml;
        $zipEntries['xl/drawings/_rels/drawing1.xml.rels'] = $drawingRelsXml;
        $zipEntries['xl/media/' . $mediaFileName] = $logoBytes;
    }

    return build_zip_binary($zipEntries);
}

// ============================================================================
// BAGIAN 5: DEKODER PNG MURNI PHP, METRIK FONT AFM, DAN GENERATOR PDF 1.4 A4
// ============================================================================

/**
 * Prediktor Paeth standar PNG (RFC 2083).
 */
function png_paeth_predictor(int $a, int $b, int $c): int
{
    $p = $a + $b - $c;
    $pa = abs($p - $a);
    $pb = abs($p - $b);
    $pc = abs($p - $c);
    if ($pa <= $pb && $pa <= $pc) {
        return $a;
    }
    return $pb <= $pc ? $b : $c;
}

/**
 * Decode berkas PNG 8-bit non-interlaced (Grayscale, RGB, Indexed Palette, Grayscale+Alpha, RGBA)
 * menjadi buffer RGB komposit di atas latar putih murni PHP (tanpa ekstensi GD).
 *
 * @return array{width: int, height: int, rgb: string}|null
 */
function pdf_decode_png_to_rgb(string $bytes): ?array
{
    if (!str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
        return null;
    }

    $len = strlen($bytes);
    $pos = 8;
    $width = 0;
    $height = 0;
    $bitDepth = 0;
    $colorType = -1;
    $interlace = 0;
    $idat = '';
    $plte = '';
    $trns = '';

    while ($pos + 8 <= $len) {
        $chunkLen = unpack('N', substr($bytes, $pos, 4))[1];
        $chunkType = substr($bytes, $pos + 4, 4);
        $pos += 8;
        if ($pos + $chunkLen + 4 > $len) {
            return null;
        }
        $chunkData = substr($bytes, $pos, $chunkLen);
        $pos += $chunkLen + 4; // lewati CRC

        if ($chunkType === 'IHDR') {
            if ($chunkLen < 13) {
                return null;
            }
            $hdr = unpack('Nwidth/Nheight/Cdepth/Ccolor/Ccomp/Cfilter/Cinterlace', $chunkData);
            $width = (int) $hdr['width'];
            $height = (int) $hdr['height'];
            $bitDepth = (int) $hdr['depth'];
            $colorType = (int) $hdr['color'];
            $interlace = (int) $hdr['interlace'];
        } elseif ($chunkType === 'PLTE') {
            $plte .= $chunkData;
        } elseif ($chunkType === 'tRNS') {
            $trns .= $chunkData;
        } elseif ($chunkType === 'IDAT') {
            $idat .= $chunkData;
        } elseif ($chunkType === 'IEND') {
            break;
        }
    }

    // Dukung 8-bit non-interlaced dengan batas piksel aman (cegah decompression bomb)
    if ($width <= 0 || $height <= 0 || ($width * $height) > 1600000 || $bitDepth !== 8 || $interlace !== 0 || $idat === '') {
        return null;
    }
    if (!in_array($colorType, [0, 2, 3, 4, 6], true)) {
        return null;
    }

    $bppMap = [0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4];
    $bpp = $bppMap[$colorType];
    $stride = $width * $bpp;

    $inflated = @gzuncompress($idat);
    if ($inflated === false || strlen($inflated) < ($stride + 1) * $height) {
        return null;
    }

    // Rekonstruksi scanline PNG (hapus filter baris)
    $prevRow = array_fill(0, $stride, 0);
    $rgbOut = '';
    $offset = 0;

    $plteLen = strlen($plte);
    $trnsLen = strlen($trns);

    for ($y = 0; $y < $height; $y++) {
        $filterType = ord($inflated[$offset]);
        $offset++;
        $currRow = array_fill(0, $stride, 0);

        for ($x = 0; $x < $stride; $x++) {
            $raw = ord($inflated[$offset + $x]);
            $left = ($x >= $bpp) ? $currRow[$x - $bpp] : 0;
            $up = $prevRow[$x];
            $upLeft = ($x >= $bpp) ? $prevRow[$x - $bpp] : 0;

            if ($filterType === 0) {
                $val = $raw;
            } elseif ($filterType === 1) {
                $val = ($raw + $left) & 0xFF;
            } elseif ($filterType === 2) {
                $val = ($raw + $up) & 0xFF;
            } elseif ($filterType === 3) {
                $val = ($raw + intdiv($left + $up, 2)) & 0xFF;
            } elseif ($filterType === 4) {
                $val = ($raw + png_paeth_predictor($left, $up, $upLeft)) & 0xFF;
            } else {
                return null;
            }
            $currRow[$x] = $val;
        }
        $offset += $stride;
        $prevRow = $currRow;

        // Konversi baris ke RGB 24-bit (komposit alpha di atas latar putih 255,255,255)
        if ($colorType === 2) {
            for ($p = 0; $p < $stride; $p += 3) {
                $rgbOut .= chr($currRow[$p]) . chr($currRow[$p + 1]) . chr($currRow[$p + 2]);
            }
        } elseif ($colorType === 6) {
            for ($p = 0; $p < $stride; $p += 4) {
                $a = $currRow[$p + 3];
                if ($a === 255) {
                    $rgbOut .= chr($currRow[$p]) . chr($currRow[$p + 1]) . chr($currRow[$p + 2]);
                } elseif ($a === 0) {
                    $rgbOut .= "\xFF\xFF\xFF";
                } else {
                    $inv = 255 - $a;
                    $r = intdiv(($currRow[$p] * $a) + (255 * $inv), 255);
                    $g = intdiv(($currRow[$p + 1] * $a) + (255 * $inv), 255);
                    $b = intdiv(($currRow[$p + 2] * $a) + (255 * $inv), 255);
                    $rgbOut .= chr($r) . chr($g) . chr($b);
                }
            }
        } elseif ($colorType === 0) {
            for ($p = 0; $p < $stride; $p++) {
                $g = chr($currRow[$p]);
                $rgbOut .= $g . $g . $g;
            }
        } elseif ($colorType === 4) {
            for ($p = 0; $p < $stride; $p += 2) {
                $a = $currRow[$p + 1];
                $inv = 255 - $a;
                $v = intdiv(($currRow[$p] * $a) + (255 * $inv), 255);
                $c = chr($v);
                $rgbOut .= $c . $c . $c;
            }
        } elseif ($colorType === 3) {
            for ($p = 0; $p < $stride; $p++) {
                $idx = $currRow[$p];
                $base = $idx * 3;
                if ($base + 2 >= $plteLen) {
                    $rgbOut .= "\xFF\xFF\xFF";
                    continue;
                }
                $r0 = ord($plte[$base]);
                $g0 = ord($plte[$base + 1]);
                $b0 = ord($plte[$base + 2]);
                $a = ($idx < $trnsLen) ? ord($trns[$idx]) : 255;
                if ($a === 255) {
                    $rgbOut .= chr($r0) . chr($g0) . chr($b0);
                } else {
                    $inv = 255 - $a;
                    $r = intdiv(($r0 * $a) + (255 * $inv), 255);
                    $g = intdiv(($g0 * $a) + (255 * $inv), 255);
                    $b = intdiv(($b0 * $a) + (255 * $inv), 255);
                    $rgbOut .= chr($r) . chr($g) . chr($b);
                }
            }
        }
    }

    return [
        'width'  => $width,
        'height' => $height,
        'rgb'    => $rgbOut,
    ];
}

/**
 * Siapkan objek gambar PDF (JPEG langsung via DCTDecode atau PNG via FlateDecode RGB).
 *
 * @return array{width: int, height: int, filter: string, colorSpace: string, data: string}|null
 */
function pdf_prepare_logo_image(string $logoPath): ?array
{
    if ($logoPath === '' || !is_file($logoPath)) {
        return null;
    }
    $bytes = @file_get_contents($logoPath);
    if ($bytes === false) {
        return null;
    }
    $info = @getimagesizefromstring($bytes);
    if ($info === false) {
        return null;
    }

    $type = (int) $info[2];
    if ($type === IMAGETYPE_JPEG) {
        $channels = (int) ($info['channels'] ?? 3);
        $cs = $channels === 1 ? '/DeviceGray' : ($channels === 4 ? '/DeviceCMYK' : '/DeviceRGB');
        return [
            'width'      => (int) $info[0],
            'height'     => (int) $info[1],
            'filter'     => '/DCTDecode',
            'colorSpace' => $cs,
            'data'       => $bytes,
        ];
    }

    if ($type === IMAGETYPE_PNG) {
        $decoded = pdf_decode_png_to_rgb($bytes);
        if ($decoded === null) {
            return null;
        }
        $compressed = gzcompress($decoded['rgb'], 6);
        if ($compressed === false) {
            return null;
        }
        return [
            'width'      => $decoded['width'],
            'height'     => $decoded['height'],
            'filter'     => '/FlateDecode',
            'colorSpace' => '/DeviceRGB',
            'data'       => $compressed,
        ];
    }

    return null;
}

/**
 * Konversi string UTF-8 ke WinAnsi/Latin1 aman & escape karakter khusus string PDF.
 */
function pdf_escape_text(string $text): string
{
    $clean = str_replace(["\r", "\n", "\t"], ' ', $text);
    $clean = str_replace(['—', '–', '•'], ['-', '-', '-'], $clean);
    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $clean);
        if ($converted !== false) {
            $clean = $converted;
        }
    }
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $clean);
}

/**
 * Hitung lebar teks presisi menggunakan metrik resmi Adobe AFM font Helvetica / Helvetica-Bold
 * (satuan 1/1000 em) agar perataan tengah & kanan di PDF sejajar tepat.
 */
function pdf_estimate_width(string $text, float $fontSize, bool $bold = false): float
{
    static $regular = [
        ' ' => 278, '!' => 278, '"' => 355, '#' => 556, '$' => 556, '%' => 889, '&' => 667, "'" => 191,
        '(' => 333, ')' => 333, '*' => 389, '+' => 584, ',' => 278, '-' => 333, '.' => 278, '/' => 278,
        '0' => 556, '1' => 556, '2' => 556, '3' => 556, '4' => 556, '5' => 556, '6' => 556, '7' => 556,
        '8' => 556, '9' => 556, ':' => 278, ';' => 278, '<' => 584, '=' => 584, '>' => 584, '?' => 556,
        '@' => 1015, 'A' => 667, 'B' => 667, 'C' => 722, 'D' => 722, 'E' => 667, 'F' => 611, 'G' => 778,
        'H' => 722, 'I' => 278, 'J' => 500, 'K' => 667, 'L' => 556, 'M' => 833, 'N' => 722, 'O' => 778,
        'P' => 667, 'Q' => 778, 'R' => 722, 'S' => 667, 'T' => 611, 'U' => 722, 'V' => 667, 'W' => 944,
        'X' => 667, 'Y' => 667, 'Z' => 611, '[' => 278, '\\' => 278, ']' => 278, '^' => 469, '_' => 556,
        '`' => 333, 'a' => 556, 'b' => 556, 'c' => 500, 'd' => 556, 'e' => 556, 'f' => 278, 'g' => 556,
        'h' => 556, 'i' => 222, 'j' => 222, 'k' => 500, 'l' => 222, 'm' => 833, 'n' => 556, 'o' => 556,
        'p' => 556, 'q' => 556, 'r' => 333, 's' => 500, 't' => 278, 'u' => 556, 'v' => 500, 'w' => 722,
        'x' => 500, 'y' => 500, 'z' => 500, '{' => 334, '|' => 260, '}' => 334, '~' => 584,
    ];

    static $boldMap = [
        ' ' => 278, '!' => 333, '"' => 474, '#' => 556, '$' => 556, '%' => 889, '&' => 722, "'" => 238,
        '(' => 333, ')' => 333, '*' => 389, '+' => 584, ',' => 278, '-' => 333, '.' => 278, '/' => 278,
        '0' => 556, '1' => 556, '2' => 556, '3' => 556, '4' => 556, '5' => 556, '6' => 556, '7' => 556,
        '8' => 556, '9' => 556, ':' => 333, ';' => 333, '<' => 584, '=' => 584, '>' => 584, '?' => 611,
        '@' => 975, 'A' => 722, 'B' => 722, 'C' => 722, 'D' => 722, 'E' => 667, 'F' => 611, 'G' => 778,
        'H' => 722, 'I' => 278, 'J' => 556, 'K' => 722, 'L' => 611, 'M' => 833, 'N' => 722, 'O' => 778,
        'P' => 667, 'Q' => 778, 'R' => 722, 'S' => 667, 'T' => 611, 'U' => 722, 'V' => 667, 'W' => 944,
        'X' => 667, 'Y' => 667, 'Z' => 611, '[' => 333, '\\' => 278, ']' => 333, '^' => 584, '_' => 556,
        '`' => 333, 'a' => 556, 'b' => 611, 'c' => 556, 'd' => 611, 'e' => 556, 'f' => 333, 'g' => 611,
        'h' => 611, 'i' => 278, 'j' => 278, 'k' => 556, 'l' => 278, 'm' => 889, 'n' => 611, 'o' => 611,
        'p' => 611, 'q' => 611, 'r' => 389, 's' => 556, 't' => 333, 'u' => 611, 'v' => 556, 'w' => 778,
        'x' => 556, 'y' => 556, 'z' => 500, '{' => 389, '|' => 280, '}' => 389, '~' => 584,
    ];

    $clean = str_replace(['—', '–', '•'], ['-', '-', '-'], $text);
    $table = $bold ? $boldMap : $regular;
    $units = 0;
    $len = strlen($clean);
    for ($i = 0; $i < $len; $i++) {
        $ch = $clean[$i];
        $units += $table[$ch] ?? 556;
    }

    return ($units / 1000.0) * $fontSize;
}

/**
 * Potong teks agar pas pada lebar kolom PDF berdasarkan metrik lebar font sesungguhnya.
 */
function pdf_fit_text(string $text, float $maxWidthPt, float $fontSize = 9.0, bool $bold = false): string
{
    if (pdf_estimate_width($text, $fontSize, $bold) <= $maxWidthPt) {
        return $text;
    }
    $ellipsis = '...';
    $ellipsisW = pdf_estimate_width($ellipsis, $fontSize, $bold);
    $budget = max(1.0, $maxWidthPt - $ellipsisW);

    $len = mb_strlen($text, 'UTF-8');
    $out = '';
    for ($i = 0; $i < $len; $i++) {
        $ch = mb_substr($text, $i, 1, 'UTF-8');
        if (pdf_estimate_width($out . $ch, $fontSize, $bold) > $budget) {
            break;
        }
        $out .= $ch;
    }
    return rtrim($out) . $ellipsis;
}

/**
 * Bangun dokumen PDF 1.4 A4 standar murni dari PHP (kop surat + logo, judul laporan di bawah kop,
 * multi-halaman, dan blok tanda tangan 3 kolom presisi).
 */
function generate_pdf_binary(array $report, array $sig, ?array $kop = null): string
{
    $kopData = $kop ?? normalize_letterhead_options([]);
    $logoImage = !empty($kopData['has_logo']) ? pdf_prepare_logo_image((string) $kopData['logo_path']) : null;

    $pageWidth = 595.28;
    $pageHeight = 841.89;
    $marginX = 36.0;
    $contentWidth = $pageWidth - (2 * $marginX);
    $bottomLimit = 56.0;

    $pages = [''];
    $currentPage = 0;
    $y = $pageHeight - 40.0;

    $emit = static function (string $cmd) use (&$pages, &$currentPage): void {
        $pages[$currentPage] .= $cmd . "\n";
    };

    $drawText = static function (float $x, float $yPos, string $text, float $size = 9.5, bool $bold = false, string $rgb = '0.12 0.16 0.22') use ($emit): void {
        $font = $bold ? 'F2' : 'F1';
        $emit(sprintf(
            "BT %s rg /%s %.1f Tf %.2f %.2f Td (%s) Tj ET",
            $rgb,
            $font,
            $size,
            $x,
            $yPos,
            pdf_escape_text($text)
        ));
    };

    $drawTextAligned = static function (float $boxX, float $boxW, float $yPos, string $text, string $align, float $size = 9.0, bool $bold = false, string $rgb = '0.12 0.16 0.22') use ($drawText): void {
        $estW = pdf_estimate_width($text, $size, $bold);
        if ($align === 'right') {
            $x = max($boxX + 3, $boxX + $boxW - 6 - $estW);
        } elseif ($align === 'center') {
            $x = max($boxX + 2, $boxX + (($boxW - $estW) / 2));
        } else {
            $x = $boxX + 5;
        }
        $drawText($x, $yPos, $text, $size, $bold, $rgb);
    };

    $drawRect = static function (float $x, float $yBottom, float $w, float $h, ?string $fillRgb = null, ?string $strokeRgb = null) use ($emit): void {
        if ($fillRgb !== null && $strokeRgb !== null) {
            $emit(sprintf('%s rg %s RG 0.5 w %.2f %.2f %.2f %.2f re B', $fillRgb, $strokeRgb, $x, $yBottom, $w, $h));
        } elseif ($fillRgb !== null) {
            $emit(sprintf('%s rg %.2f %.2f %.2f %.2f re f', $fillRgb, $x, $yBottom, $w, $h));
        } elseif ($strokeRgb !== null) {
            $emit(sprintf('%s RG 0.5 w %.2f %.2f %.2f %.2f re S', $strokeRgb, $x, $yBottom, $w, $h));
        }
    };

    $newPage = static function () use (&$pages, &$currentPage, &$y, $pageHeight): void {
        $pages[] = '';
        $currentPage++;
        $y = $pageHeight - 44.0;
    };

    // 0. Kop Surat di Paling Atas (Opsional)
    if (!empty($kopData['has_kop'])) {
        $kopTopY = $y;
        $logoBoxW = 0.0;
        $logoDrawH = 0.0;

        if ($logoImage !== null) {
            $maxLogoW = 54.0;
            $maxLogoH = 54.0;
            $scale = min($maxLogoW / (float) $logoImage['width'], $maxLogoH / (float) $logoImage['height']);
            $drawW = (float) $logoImage['width'] * $scale;
            $drawH = (float) $logoImage['height'] * $scale;
            $logoDrawH = $drawH;
            $logoBoxW = $drawW + 14.0;

            $logoX = $marginX + (($maxLogoW - $drawW) / 2.0);
            $logoYBottom = $kopTopY - $drawH + 6.0;
            $emit(sprintf('q %.2f 0 0 %.2f %.2f %.2f cm /Im1 Do Q', $drawW, $drawH, $logoX, $logoYBottom));
        }

        $textAreaX = $marginX + $logoBoxW;
        $textAreaW = $contentWidth - $logoBoxW;

        $kopLines = [];
        if (($kopData['kop_baris_1'] ?? '') !== '') {
            $kopLines[] = [(string) $kopData['kop_baris_1'], 14.0, true, '0.12 0.16 0.22', 17.0];
        }
        if (($kopData['kop_baris_2'] ?? '') !== '') {
            $kopLines[] = [(string) $kopData['kop_baris_2'], 11.5, true, '0.17 0.24 0.31', 15.0];
        }
        if (($kopData['kop_baris_3'] ?? '') !== '') {
            $kopLines[] = [(string) $kopData['kop_baris_3'], 9.5, false, '0.35 0.42 0.49', 13.0];
        }

        $totalTextH = 0.0;
        foreach ($kopLines as $ln) {
            $totalTextH += $ln[4];
        }
        $blockH = max($logoDrawH, $totalTextH, 32.0);
        // Pusatkan blok teks secara vertikal sejajar logo
        $textY = $kopTopY - (($blockH - $totalTextH) / 2.0) - 6.0;

        foreach ($kopLines as [$lineStr, $lineSize, $lineBold, $lineRgb, $lineStep]) {
            $fitted = pdf_fit_text($lineStr, $textAreaW - 8.0, $lineSize, $lineBold);
            $drawTextAligned($textAreaX, $textAreaW, $textY, $fitted, 'center', $lineSize, $lineBold, $lineRgb);
            $textY -= $lineStep;
        }

        // Garis pemisah ganda kop surat
        $lineY = $kopTopY - $blockH - 2.0;
        $emit(sprintf('0.17 0.24 0.31 RG 1.8 w %.2f %.2f m %.2f %.2f l S', $marginX, $lineY, $marginX + $contentWidth, $lineY));
        $emit(sprintf('0.17 0.24 0.31 RG 0.6 w %.2f %.2f m %.2f %.2f l S', $marginX, $lineY - 3.0, $marginX + $contentWidth, $lineY - 3.0));
        $y = $lineY - 18.0;

        // Judul & keterangan laporan rata kiri dengan ukuran di bawah Kop Baris 3
        $drawText($marginX, $y, (string) $report['judul'], 9.0, true, '0.17 0.24 0.31');
        $y -= 12.5;
        $drawText($marginX, $y, (string) $report['subjudul'], 8.2, false, '0.35 0.42 0.49');
        $y -= 16.0;
    } else {
        // Tanpa kop surat: header judul langsung di atas
        $drawText($marginX, $y, (string) $report['judul'], 15.0, true, '0.17 0.24 0.31');
        $y -= 17.0;
        $drawText($marginX, $y, (string) $report['subjudul'], 10.0, false, '0.35 0.42 0.49');
        $y -= 10.0;
        $emit(sprintf('0.17 0.24 0.31 RG 1.2 w %.2f %.2f m %.2f %.2f l S', $marginX, $y, $marginX + $contentWidth, $y));
        $y -= 16.0;
    }

    // Ringkasan
    if (count($report['ringkasan']) > 0) {
        $boxH = (count($report['ringkasan']) * 15.0) + 12.0;
        $drawRect($marginX, $y - $boxH + 8.0, $contentWidth, $boxH, '0.96 0.97 0.98', '0.84 0.87 0.90');
        $y -= 6.0;
        foreach ($report['ringkasan'] as $item) {
            $drawText($marginX + 10.0, $y, (string) $item['label'] . ':', 9.0, false, '0.35 0.42 0.49');
            $drawText($marginX + 150.0, $y, (string) $item['value'], 9.5, true, '0.12 0.16 0.22');
            $y -= 15.0;
        }
        $y -= 10.0;
    }

    // Rekap Bulanan khusus laporan tahunan
    if (!empty($report['rekap_bulanan'])) {
        $drawText($marginX, $y, 'Rekapitulasi per Bulan', 10.5, true, '0.17 0.24 0.31');
        $y -= 14.0;

        $recWidths = [160.0, 140.0, 223.28];
        $recHeaders = ['Bulan', 'Jumlah Transaksi', 'Total Nominal'];
        $rowH = 18.0;

        $drawRect($marginX, $y - $rowH + 4.0, $contentWidth, $rowH, '0.17 0.24 0.31', '0.17 0.24 0.31');
        $cx = $marginX;
        foreach ($recHeaders as $i => $hText) {
            $align = $i === 2 ? 'right' : ($i === 1 ? 'center' : 'left');
            $drawTextAligned($cx, $recWidths[$i], $y - 9.0, $hText, $align, 8.5, true, '1 1 1');
            $cx += $recWidths[$i];
        }
        $y -= $rowH;

        foreach ($report['rekap_bulanan'] as $idx => $rek) {
            $fill = ($idx % 2 === 1) ? '0.97 0.98 0.99' : '1 1 1';
            $drawRect($marginX, $y - $rowH + 4.0, $contentWidth, $rowH, $fill, '0.85 0.88 0.91');
            $drawTextAligned($marginX, $recWidths[0], $y - 9.0, (string) $rek['bulan'], 'left', 8.5);
            $drawTextAligned($marginX + $recWidths[0], $recWidths[1], $y - 9.0, (string) $rek['transaksi'] . ' transaksi', 'center', 8.5);
            $drawTextAligned($marginX + $recWidths[0] + $recWidths[1], $recWidths[2], $y - 9.0, format_rupiah((int) $rek['total']), 'right', 8.5);
            $y -= $rowH;
        }
        $y -= 16.0;
    }

    // Tabel Rincian Pembayaran
    $columns = $report['columns'];
    $amountCol = (int) $report['amount_col_index'];
    $colWidths = count($columns) === 7
        ? [26.0, 102.0, 68.0, 82.0, 68.0, 78.0, 99.28]
        : [32.0, 118.0, 92.0, 108.0, 173.28];

    $rowH = 19.0;

    $drawTableHeader = static function () use (&$y, $marginX, $contentWidth, $rowH, $columns, $colWidths, $amountCol, $drawRect, $drawTextAligned): void {
        $drawRect($marginX, $y - $rowH + 4.0, $contentWidth, $rowH, '0.17 0.24 0.31', '0.17 0.24 0.31');
        $cx = $marginX;
        foreach ($columns as $i => $colTitle) {
            $align = ($i === $amountCol) ? 'right' : ($i === 0 ? 'center' : 'left');
            $drawTextAligned($cx, $colWidths[$i], $y - 9.5, (string) $colTitle, $align, 8.5, true, '1 1 1');
            $cx += $colWidths[$i];
        }
        $y -= $rowH;
    };

    if ($y - ($rowH * 3) < $bottomLimit) {
        $newPage();
    }

    $drawText($marginX, $y, 'Rincian Pembayaran Iuran', 10.5, true, '0.17 0.24 0.31');
    $y -= 14.0;
    $drawTableHeader();

    if (count($report['rows']) === 0) {
        $drawRect($marginX, $y - $rowH + 4.0, $contentWidth, $rowH, '1 1 1', '0.85 0.88 0.91');
        $drawTextAligned($marginX, $contentWidth, $y - 9.5, 'Tidak ada data pembayaran untuk periode ini.', 'center', 8.5, false, '0.45 0.50 0.55');
        $y -= $rowH;
    } else {
        foreach ($report['rows'] as $rowIndex => $row) {
            if ($y - $rowH < $bottomLimit) {
                $newPage();
                $drawTableHeader();
            }

            $fill = ($rowIndex % 2 === 1) ? '0.97 0.98 0.99' : '1 1 1';
            $drawRect($marginX, $y - $rowH + 4.0, $contentWidth, $rowH, $fill, '0.85 0.88 0.91');

            $cx = $marginX;
            foreach ($row as $i => $val) {
                $display = ($i === $amountCol && is_int($val)) ? format_rupiah($val) : (string) $val;
                $fit = pdf_fit_text($display, $colWidths[$i] - 8.0, 8.5, false);
                $align = ($i === $amountCol) ? 'right' : ($i === 0 ? 'center' : 'left');
                $drawTextAligned($cx, $colWidths[$i], $y - 9.5, $fit, $align, 8.5);
                $cx += $colWidths[$i];
            }
            $y -= $rowH;
        }
    }

    // Baris TOTAL
    if ($y - $rowH < $bottomLimit) {
        $newPage();
    }
    $drawRect($marginX, $y - $rowH + 4.0, $contentWidth, $rowH, '0.92 0.95 0.97', '0.70 0.76 0.82');
    $drawText($marginX + 6.0, $y - 9.5, 'TOTAL', 9.0, true, '0.12 0.16 0.22');
    $amountX = $marginX;
    for ($i = 0; $i < $amountCol; $i++) {
        $amountX += $colWidths[$i];
    }
    $drawTextAligned($amountX, $colWidths[$amountCol], $y - 9.5, format_rupiah((int) $report['total_nominal']), 'right', 9.0, true, '0.12 0.16 0.22');
    $y -= ($rowH + 26.0);

    // Blok Tanda Tangan Hibrida (tetap tepat di bawah tabel)
    $sigNeededHeight = (($sig['keterangan_pengurus'] ?? '') !== '' ? 132.0 : 118.0);
    if ($y - $sigNeededHeight < $bottomLimit) {
        $newPage();
        $y -= 10.0;
    }

    $drawText($marginX, $y, (string) $sig['tempat_tanggal'], 9.5, false, '0.12 0.16 0.22');
    $y -= 14.0;
    if (($sig['keterangan_pengurus'] ?? '') !== '') {
        $drawText($marginX, $y, (string) $sig['keterangan_pengurus'], 9.5, true, '0.12 0.16 0.22');
        $y -= 14.0;
    }

    $y -= 50.0;

    $colW3 = $contentWidth / 3.0;
    $sigCols = [
        [(string) $sig['nama_bendahara_display'], 'Bendahara'],
        [(string) $sig['nama_sekretaris_display'], 'Sekretaris'],
        [(string) $sig['nama_ketua_rt_display'], 'Ketua RT'],
    ];

    foreach ($sigCols as $idx => [$namaDisp, $roleDisp]) {
        $bx = $marginX + ($idx * $colW3);
        $drawTextAligned($bx, $colW3, $y, pdf_fit_text($namaDisp, $colW3 - 10.0, 9.5, false), 'center', 9.5, false, '0.12 0.16 0.22');
        $drawTextAligned($bx, $colW3, $y - 16.0, $roleDisp, 'center', 9.5, true, '0.12 0.16 0.22');
    }

    // Footer nomor halaman
    $totalPages = count($pages);
    for ($p = 0; $p < $totalPages; $p++) {
        $footer = sprintf('Halaman %d dari %d', $p + 1, $totalPages);
        $pages[$p] .= sprintf(
            "BT 0.45 0.50 0.55 rg /F1 8.0 Tf %.2f 28.00 Td (%s) Tj ET\n",
            $pageWidth - $marginX - pdf_estimate_width($footer, 8.0, false),
            pdf_escape_text($footer)
        );
    }

    // Rakit objek PDF 1.4 (termasuk XObject gambar /Im1 bila logo aktif)
    $objects = [];
    $pageObjIds = [];
    $nextObjId = 5;
    $imageObjId = null;

    if ($logoImage !== null) {
        $imageObjId = $nextObjId++;
        $imgData = $logoImage['data'];
        $objects[$imageObjId] = sprintf(
            "<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace %s /BitsPerComponent 8 /Filter %s /Length %d >>\nstream\n%s\nendstream",
            $logoImage['width'],
            $logoImage['height'],
            $logoImage['colorSpace'],
            $logoImage['filter'],
            strlen($imgData),
            $imgData
        );
    }

    for ($p = 0; $p < $totalPages; $p++) {
        $pageObjId = $nextObjId++;
        $contentObjId = $nextObjId++;
        $pageObjIds[] = $pageObjId;

        $xobjRes = ($p === 0 && $imageObjId !== null) ? ' /XObject << /Im1 ' . $imageObjId . ' 0 R >>' : '';
        $stream = $pages[$p];
        $objects[$pageObjId] = sprintf(
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2f %.2f] /Resources << /Font << /F1 3 0 R /F2 4 0 R >>%s >> /Contents %d 0 R >>',
            $pageWidth,
            $pageHeight,
            $xobjRes,
            $contentObjId
        );
        $objects[$contentObjId] = "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream";
    }

    $kidsRefs = implode(' ', array_map(static fn(int $id): string => $id . ' 0 R', $pageObjIds));
    $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $objects[2] = '<< /Type /Pages /Kids [ ' . $kidsRefs . ' ] /Count ' . $totalPages . ' >>';
    $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
    $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
    ksort($objects);

    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [0 => 0];
    foreach ($objects as $id => $body) {
        $offsets[$id] = strlen($pdf);
        $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
    }

    $xrefPos = strlen($pdf);
    $objCount = count($objects) + 1;
    $pdf .= "xref\n0 " . $objCount . "\n";
    $pdf .= "0000000000 65535 f \n";
    for ($i = 1; $i < $objCount; $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= "trailer\n<< /Size " . $objCount . " /Root 1 0 R >>\nstartxref\n" . $xrefPos . "\n%%EOF";

    return $pdf;
}
