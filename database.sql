-- ============================================================================
-- Berkas: database.sql
-- Fungsi: Skema basis data MySQL/MariaDB untuk aplikasi Iuran Warga v1 beserta
--         data contoh sintetis (10 warga dan 100 transaksi acak non-pribadi).
-- ============================================================================

-- Buat basis data jika belum ada dengan set karakter utf8mb4
CREATE DATABASE IF NOT EXISTS db_iuran_warga
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE db_iuran_warga;

-- 1. Buat Tabel Warga
CREATE TABLE IF NOT EXISTS warga (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nama VARCHAR(100) NOT NULL,
    alamat TEXT NOT NULL,
    no_hp VARCHAR(20) NOT NULL,
    INDEX idx_warga_nama (nama),
    INDEX idx_warga_alamat (alamat(100))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Buat Tabel Pembayaran Iuran
CREATE TABLE IF NOT EXISTS pembayaran_iuran (
    id INT AUTO_INCREMENT PRIMARY KEY,
    id_warga INT NOT NULL,
    bulan_bayar TINYINT UNSIGNED NOT NULL,
    tahun_bayar SMALLINT UNSIGNED NOT NULL,
    jumlah INT UNSIGNED NOT NULL,
    tgl_bayar DATE NOT NULL,
    keterangan TEXT NULL,
    UNIQUE KEY uq_warga_bulan_tahun (id_warga, bulan_bayar, tahun_bayar),
    INDEX idx_tgl_bayar_id (tgl_bayar, id),
    CONSTRAINT fk_pembayaran_warga
        FOREIGN KEY (id_warga) REFERENCES warga(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2b. Buat Tabel Pengaturan Laporan (Kop Surat, Tempat, Tanggal, dan Penandatangan Tersimpan)
CREATE TABLE IF NOT EXISTS pengaturan_laporan (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO pengaturan_laporan (id) VALUES (1);

-- 3. Data Contoh Sintetis Tabel Warga (10 Warga Berbeda — Bukan Data Pribadi Asli)
INSERT IGNORE INTO warga (id, nama, alamat, no_hp) VALUES
    (1, 'Ahmad Santoso', 'Blok I/1', '081200000001'),
    (2, 'Siti Rahmawati', 'Blok I/2', '081200000002'),
    (3, 'Budi Prasetyo', 'Blok I/5', '081200000003'),
    (4, 'Dewi Lestari', 'Blok I/12', '081200000004'),
    (5, 'Eko Nugroho', 'Blok II/1', '081200000005'),
    (6, 'Fitri Handayani', 'Blok II/4', '081200000006'),
    (7, 'Gunawan Putra', 'Blok II/10', '081200000007'),
    (8, 'Hesti Wulandari', 'Blok III/2', '081200000008'),
    (9, 'Indra Kusuma', 'Blok III/7', '081200000009'),
    (10, 'Joko Purnomo', 'Blok IV/3', '081200000010');

-- 4. Data Contoh Sintetis Tabel Pembayaran Iuran (100 Transaksi Acak dari 10 Warga)
-- Catatan: Bulan 1=Januari, 2=Februari, ..., 12=Desember.
INSERT IGNORE INTO pembayaran_iuran (
    id_warga,
    bulan_bayar,
    tahun_bayar,
    jumlah,
    tgl_bayar,
    keterangan
) VALUES
    (1, 3, 2025, 50000, '2025-03-26', 'Transfer bank lokal'),
    (1, 4, 2025, 50000, '2025-04-03', 'Bayar borongan'),
    (1, 5, 2025, 50000, '2025-05-16', 'Lunas tepat waktu'),
    (1, 7, 2025, 50000, '2025-07-13', 'Titip lewat pengurus RT'),
    (1, 9, 2025, 50000, '2025-09-15', 'Bayar tunai ke bendahara'),
    (1, 2, 2026, 50000, '2026-02-18', 'Transfer bank lokal'),
    (1, 5, 2026, 50000, '2026-05-18', 'Lunas di awal bulan'),
    (1, 6, 2026, 50000, '2026-06-12', 'Titip lewat pengurus RT'),
    (1, 8, 2026, 50000, '2026-08-19', 'Bayar borongan'),
    (1, 10, 2026, 50000, '2026-10-10', ''),
    (1, 12, 2026, 50000, '2026-12-28', 'Bayar tunai ke bendahara'),
    (2, 3, 2025, 50000, '2025-03-16', 'Bayar borongan'),
    (2, 10, 2025, 50000, '2025-10-25', 'Bayar tunai ke bendahara'),
    (2, 11, 2025, 50000, '2025-11-21', 'Bayar tunai ke bendahara'),
    (2, 12, 2025, 50000, '2025-12-07', 'Transfer bank lokal'),
    (2, 2, 2026, 50000, '2026-02-27', 'Transfer bank lokal'),
    (2, 4, 2026, 50000, '2026-04-14', 'Lunas tepat waktu'),
    (2, 6, 2026, 50000, '2026-06-12', 'Lunas di awal bulan'),
    (2, 7, 2026, 50000, '2026-07-10', 'Transfer bank lokal'),
    (3, 4, 2025, 50000, '2025-04-25', 'Lunas tepat waktu'),
    (3, 6, 2025, 50000, '2025-06-04', 'Transfer bank lokal'),
    (3, 10, 2025, 50000, '2025-10-16', 'Bayar tunai ke bendahara'),
    (3, 11, 2025, 50000, '2025-11-07', 'Lunas di awal bulan'),
    (3, 12, 2025, 50000, '2025-12-23', 'Lunas tepat waktu'),
    (3, 2, 2026, 50000, '2026-02-08', 'Lunas tepat waktu'),
    (3, 3, 2026, 50000, '2026-03-03', 'Titip lewat pengurus RT'),
    (3, 7, 2026, 50000, '2026-07-12', 'Titip lewat pengurus RT'),
    (3, 8, 2026, 50000, '2026-08-28', 'Titip lewat pengurus RT'),
    (3, 10, 2026, 50000, '2026-10-01', 'Titip lewat pengurus RT'),
    (3, 11, 2026, 50000, '2026-11-05', 'Transfer bank lokal'),
    (3, 12, 2026, 50000, '2026-12-20', 'Bayar tunai ke bendahara'),
    (4, 1, 2025, 50000, '2025-01-24', 'Lunas di awal bulan'),
    (4, 2, 2025, 50000, '2025-02-23', 'Lunas tepat waktu'),
    (4, 3, 2025, 50000, '2025-03-15', ''),
    (4, 9, 2025, 50000, '2025-09-04', 'Bayar borongan'),
    (4, 10, 2025, 50000, '2025-10-02', 'Bayar tunai ke bendahara'),
    (4, 1, 2026, 50000, '2026-01-17', 'Titip lewat pengurus RT'),
    (4, 3, 2026, 50000, '2026-03-03', 'Titip lewat pengurus RT'),
    (4, 4, 2026, 50000, '2026-04-12', ''),
    (4, 6, 2026, 50000, '2026-06-14', 'Lunas tepat waktu'),
    (4, 7, 2026, 50000, '2026-07-01', 'Bayar tunai ke bendahara'),
    (4, 9, 2026, 50000, '2026-09-14', 'Lunas di awal bulan'),
    (4, 10, 2026, 50000, '2026-10-16', 'Transfer bank lokal'),
    (4, 11, 2026, 50000, '2026-11-03', 'Transfer bank lokal'),
    (4, 12, 2026, 50000, '2026-12-25', 'Lunas tepat waktu'),
    (5, 2, 2025, 50000, '2025-02-02', 'Lunas tepat waktu'),
    (5, 3, 2025, 50000, '2025-03-24', 'Titip lewat pengurus RT'),
    (5, 5, 2025, 50000, '2025-05-11', 'Transfer bank lokal'),
    (5, 9, 2025, 50000, '2025-09-03', 'Transfer bank lokal'),
    (5, 11, 2025, 50000, '2025-11-08', 'Titip lewat pengurus RT'),
    (5, 12, 2025, 50000, '2025-12-16', ''),
    (5, 5, 2026, 50000, '2026-05-14', 'Lunas tepat waktu'),
    (5, 6, 2026, 50000, '2026-06-22', 'Bayar borongan'),
    (5, 7, 2026, 50000, '2026-07-01', ''),
    (5, 9, 2026, 50000, '2026-09-20', 'Lunas tepat waktu'),
    (6, 3, 2025, 50000, '2025-03-23', 'Titip lewat pengurus RT'),
    (6, 4, 2025, 50000, '2025-04-17', 'Titip lewat pengurus RT'),
    (6, 5, 2025, 50000, '2025-05-26', ''),
    (6, 10, 2025, 50000, '2025-10-08', 'Lunas di awal bulan'),
    (6, 1, 2026, 50000, '2026-01-15', 'Bayar borongan'),
    (6, 3, 2026, 50000, '2026-03-21', 'Lunas di awal bulan'),
    (6, 8, 2026, 50000, '2026-08-20', ''),
    (6, 9, 2026, 50000, '2026-09-14', 'Titip lewat pengurus RT'),
    (7, 2, 2025, 50000, '2025-02-03', 'Lunas di awal bulan'),
    (7, 3, 2025, 50000, '2025-03-28', 'Bayar borongan'),
    (7, 4, 2025, 50000, '2025-04-10', 'Lunas di awal bulan'),
    (7, 5, 2025, 50000, '2025-05-11', 'Lunas di awal bulan'),
    (7, 6, 2025, 50000, '2025-06-15', ''),
    (7, 8, 2025, 50000, '2025-08-26', ''),
    (7, 12, 2025, 50000, '2025-12-15', 'Bayar borongan'),
    (7, 1, 2026, 50000, '2026-01-18', 'Transfer bank lokal'),
    (7, 9, 2026, 50000, '2026-09-08', 'Lunas tepat waktu'),
    (7, 12, 2026, 50000, '2026-12-18', 'Transfer bank lokal'),
    (8, 1, 2025, 50000, '2025-01-04', 'Lunas di awal bulan'),
    (8, 3, 2025, 50000, '2025-03-21', 'Bayar borongan'),
    (8, 4, 2025, 50000, '2025-04-16', 'Transfer bank lokal'),
    (8, 11, 2025, 50000, '2025-11-11', 'Lunas tepat waktu'),
    (8, 3, 2026, 50000, '2026-03-28', 'Titip lewat pengurus RT'),
    (8, 5, 2026, 50000, '2026-05-23', 'Bayar tunai ke bendahara'),
    (8, 9, 2026, 50000, '2026-09-16', 'Bayar borongan'),
    (8, 10, 2026, 50000, '2026-10-13', 'Lunas di awal bulan'),
    (9, 3, 2025, 50000, '2025-03-21', 'Transfer bank lokal'),
    (9, 8, 2025, 50000, '2025-08-20', 'Bayar borongan'),
    (9, 11, 2025, 50000, '2025-11-26', 'Bayar borongan'),
    (9, 2, 2026, 50000, '2026-02-28', 'Transfer bank lokal'),
    (9, 4, 2026, 50000, '2026-04-05', 'Bayar borongan'),
    (9, 6, 2026, 50000, '2026-06-17', 'Transfer bank lokal'),
    (9, 8, 2026, 50000, '2026-08-20', 'Lunas tepat waktu'),
    (9, 10, 2026, 50000, '2026-10-11', 'Lunas tepat waktu'),
    (10, 2, 2025, 50000, '2025-02-20', 'Transfer bank lokal'),
    (10, 5, 2025, 50000, '2025-05-28', 'Lunas tepat waktu'),
    (10, 6, 2025, 50000, '2025-06-21', 'Bayar tunai ke bendahara'),
    (10, 11, 2025, 50000, '2025-11-12', 'Bayar tunai ke bendahara'),
    (10, 12, 2025, 50000, '2025-12-18', 'Lunas tepat waktu'),
    (10, 1, 2026, 50000, '2026-01-14', 'Transfer bank lokal'),
    (10, 4, 2026, 50000, '2026-04-22', 'Bayar tunai ke bendahara'),
    (10, 5, 2026, 50000, '2026-05-15', 'Lunas tepat waktu'),
    (10, 6, 2026, 50000, '2026-06-26', 'Transfer bank lokal'),
    (10, 8, 2026, 50000, '2026-08-12', ''),
    (10, 11, 2026, 50000, '2026-11-24', 'Titip lewat pengurus RT');
