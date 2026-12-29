<?php
/**
 * Berkas: navbar.php
 * Fungsi: Komponen bilah navigasi utama yang disertakan di seluruh halaman web,
 *         lengkap dengan tautan lompat (skip link) aksesibilitas, penanda halaman aktif,
 *         serta wadah pesan notifikasi kilat (flash container).
 */
declare(strict_types=1);

// Cegah akses HTTP langsung ke berkas komponen parsial
if (!defined('APP_INIT')) {
    http_response_code(403);
    exit('Akses langsung tidak diizinkan.');
}

// Deteksi halaman aktif untuk menandai menu navigasi dan atribut aria-current
$currentPage = basename($_SERVER['PHP_SELF'] ?? 'index.php');
$isWargaSection = in_array($currentPage, ['warga.php', 'detail_warga.php'], true);
$isLaporanSection = in_array($currentPage, ['laporan.php', 'export_laporan.php'], true);
?>
<header class="site-header no-print">
    <a href="#main-content" class="skip-link visually-hidden">Langsung ke konten utama</a>
    <nav class="navbar" aria-label="Utama">
        <div class="logo">
            <a href="index.php">
                <span class="logo-mark" aria-hidden="true">
                    <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" focusable="false">
                        <path d="M3 10.5 12 3l9 7.5"></path>
                        <path d="M5 9.5V20h14V9.5"></path>
                        <path d="M9 20v-6h6v6"></path>
                    </svg>
                </span>
                <span>IuranWarga</span>
                <span class="logo-version">v1</span>
            </a>
        </div>
        <ul>
            <li>
                <a href="index.php" class="<?= $currentPage === 'index.php' ? 'active' : '' ?>" <?= $currentPage === 'index.php' ? 'aria-current="page"' : '' ?>>
                    <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                        <rect x="3" y="3" width="7" height="7" rx="1"></rect>
                        <rect x="14" y="3" width="7" height="7" rx="1"></rect>
                        <rect x="3" y="14" width="7" height="7" rx="1"></rect>
                        <rect x="14" y="14" width="7" height="7" rx="1"></rect>
                    </svg>
                    <span>Dasbor</span>
                </a>
            </li>
            <li>
                <a href="pembayaran.php" class="<?= $currentPage === 'pembayaran.php' ? 'active' : '' ?>" <?= $currentPage === 'pembayaran.php' ? 'aria-current="page"' : '' ?>>
                    <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                        <rect x="2" y="5" width="20" height="14" rx="2"></rect>
                        <path d="M2 10h20"></path>
                        <path d="M6 15h4"></path>
                    </svg>
                    <span>Catat Pembayaran</span>
                </a>
            </li>
            <li>
                <a href="warga.php" class="<?= $isWargaSection ? 'active' : '' ?>" <?= $isWargaSection ? 'aria-current="page"' : '' ?>>
                    <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                        <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path>
                        <circle cx="9" cy="7" r="4"></circle>
                        <path d="M22 21v-2a4 4 0 0 0-3-3.87"></path>
                        <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
                    </svg>
                    <span>Kelola Warga</span>
                </a>
            </li>
            <li>
                <a href="laporan.php" class="<?= $isLaporanSection ? 'active' : '' ?>" <?= $isLaporanSection ? 'aria-current="page"' : '' ?>>
                    <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                        <path d="M14 2v6h6"></path>
                        <path d="M8 13h8"></path>
                        <path d="M8 17h5"></path>
                    </svg>
                    <span>Laporan</span>
                </a>
            </li>
        </ul>
    </nav>
</header>
<?= render_flash_container() ?>
