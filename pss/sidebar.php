<?php
/**
 * Shared sidebar AIM PSS.
 *
 * Cara pakai:
 *   <?php include __DIR__ . '/sidebar.php'; ?>
 *
 * File ini hanya merender sidebar. Pastikan halaman pemanggil sudah
 * memuat css/dashboard.css dan memiliki autentikasi session.
 */

$currentPage = basename($_SERVER['PHP_SELF'] ?? '');
$currentRole = strtolower(trim((string) ($_SESSION['role'] ?? '')));
$currentRole = preg_replace('/[\s_-]+/', '', $currentRole);

// Menu User Management hanya ditampilkan untuk IT Support dan Direksi.
$isSidebarAdmin = in_array($currentRole, ['itsupport', 'direksi'], true);

if (!function_exists('aim_sidebar_active')) {
    function aim_sidebar_active(string $page, array $pages): string
    {
        return in_array($page, $pages, true) ? ' active' : '';
    }
}
?>

<aside class="sidebar" id="sidebar">
    <div class="brand">
        <div class="brand-logo">
            <img src="images/logo.png" alt="Logo AIM">
        </div>
        <div class="brand-name">
            <strong>AIM PSS</strong>
            <span>Sales Management</span>
        </div>
        <button class="sidebar-close" id="sidebarClose" type="button" aria-label="Tutup menu">&times;</button>
    </div>

    <div class="nav-caption">WORKSPACE</div>
    <nav class="navigation" aria-label="Navigasi utama">
        <a class="nav-link<?= aim_sidebar_active($currentPage, ['dashboard.php']) ?>" href="dashboard.php">
            <span class="nav-icon">
                <svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg>
            </span>
            <span>Dashboard</span>
        </a>

        <a class="nav-link<?= aim_sidebar_active($currentPage, ['sales-activity.php', 'sales_activity.php']) ?>" href="#">
            <span class="nav-icon"><svg viewBox="0 0 24 24"><path d="M4 19V5m0 14h16M7 15l4-4 3 2 5-6"/></svg></span>
            <span>Sales Activity</span>
        </a>

        <a class="nav-link<?= aim_sidebar_active($currentPage, ['accounts.php', 'account-management.php', 'account_management.php', 'accountmanagement.php']) ?>" href="accounts.php">
            <span class="nav-icon"><svg viewBox="0 0 24 24"><path d="M3 21h18M5 21V7l7-4 7 4v14M9 10h.01M15 10h.01M9 14h.01M15 14h.01M10 21v-4h4v4"/></svg></span>
            <span>Account Management</span>
        </a>

        <a class="nav-link<?= aim_sidebar_active($currentPage, ['sales-pipeline.php', 'sales_pipeline.php']) ?>" href="#">
            <span class="nav-icon"><svg viewBox="0 0 24 24"><path d="M3 17l6-6 4 3 8-9M15 5h6v6"/></svg></span>
            <span>Sales Pipeline</span>
        </a>

        <a class="nav-link<?= aim_sidebar_active($currentPage, ['quotation.php']) ?>" href="#">
            <span class="nav-icon"><svg viewBox="0 0 24 24"><path d="M7 3h8l5 5v13H4V3h3zm8 0v6h5M8 13h8M8 17h8"/></svg></span>
            <span>Quotation</span>
        </a>

        <a class="nav-link<?= aim_sidebar_active($currentPage, ['transaction-request.php', 'transaction_request.php']) ?>" href="#">
            <span class="nav-icon"><svg viewBox="0 0 24 24"><path d="M4 5h16v14H4zM8 9h8M8 13h5M8 17h3"/></svg></span>
            <span>Transaction Request</span>
        </a>
    </nav>

    <div class="nav-caption section-caption">ANALYTICS &amp; SETTINGS</div>
    <nav class="navigation" aria-label="Analisis dan pengaturan">
        <a class="nav-link<?= aim_sidebar_active($currentPage, ['sales-report.php', 'sales_report.php']) ?>" href="#">
            <span class="nav-icon"><svg viewBox="0 0 24 24"><path d="M4 19V5m0 14h16M7 15l3-4 3 2 5-7"/></svg></span>
            <span>Sales Report</span>
        </a>

        <?php if ($isSidebarAdmin): ?>
            <a class="nav-link<?= aim_sidebar_active($currentPage, ['users.php']) ?>" href="users.php">
                <span class="nav-icon"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="3"/><path d="M3 20v-1a6 6 0 0 1 12 0v1M16 8h5M18.5 5.5v5M17 15h4"/></svg></span>
                <span>User Management</span>
            </a>
        <?php endif; ?>
    </nav>

    <div class="sidebar-bottom">
        <div class="help-card">
            <div class="help-icon">?</div>
            <div>
                <b>Butuh bantuan?</b>
                <p>Hubungi administrator AIM PSS untuk bantuan sistem.</p>
            </div>
        </div>

        <a class="logout-link" href="logout.php" onclick="return confirm('Apakah Anda yakin ingin keluar?')">
            <span class="logout-icon">↪</span> Logout
        </a>

        <div class="version">AIM PSS <span>•</span> Version 2.0</div>
    </div>
</aside>
