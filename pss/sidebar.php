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

<?php
// Judul halaman otomatis mengikuti file yang sedang dibuka.
$aimPageTitles = [
    'dashboard.php' => 'Dashboard',
    'accounts.php' => 'Account Management',
    'account-management.php' => 'Account Management',
    'account_management.php' => 'Account Management',
    'accountmanagement.php' => 'Account Management',
    'users.php' => 'User Management',
    'profile.php' => 'My Profile',
    'sales-activity.php' => 'Sales Activity',
    'sales_activity.php' => 'Sales Activity',
    'sales-pipeline.php' => 'Sales Pipeline',
    'sales_pipeline.php' => 'Sales Pipeline',
    'quotation.php' => 'Quotation',
    'transaction-request.php' => 'Transaction Request',
    'transaction_request.php' => 'Transaction Request',
    'sales-report.php' => 'Sales Report',
    'sales_report.php' => 'Sales Report',
];
$aimPageTitle = $aimPageTitles[$currentPage] ?? 'AIM PSS';
$aimTopbarName = (string)($fullName ?? $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
$aimTopbarRole = (string)($displayRole ?? ucwords(str_replace(['_', '-'], ' ', (string)($_SESSION['role'] ?? 'User'))));
$aimTopbarPhoto = $profilePhoto ?? null;
$aimTopbarInitials = $initials ?? '';
if ($aimTopbarInitials === '') {
    $aimParts = preg_split('/\s+/', trim($aimTopbarName));
    $aimTopbarInitials = strtoupper(substr($aimParts[0] ?? 'U', 0, 1) . (count($aimParts) > 1 ? substr((string)end($aimParts), 0, 1) : ''));
}
if (!function_exists('aim_topbar_escape')) {
    function aim_topbar_escape($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}
?>

<div class="mobile-overlay" id="mobileOverlay" aria-hidden="true"></div>
<div class="main-area">
    <header class="topbar">
        <div class="topbar-left">
            <button class="menu-toggle" id="menuToggle" type="button" aria-label="Buka menu" aria-controls="sidebar" aria-expanded="false">☰</button>
            <span class="topbar-section-title">AIM PSS <span>/</span> <?= aim_topbar_escape($aimPageTitle) ?></span>
        </div>
        <div class="topbar-right">
            <button class="icon-button notification-button" type="button" aria-label="Notifikasi">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg>
                <i></i>
            </button>
            <span class="topbar-divider"></span>
            <a class="profile profile-link" href="profile.php" title="Edit profil dan pengaturan akun">
                <div class="avatar">
                    <?php if ($aimTopbarPhoto): ?>
                        <img src="<?= aim_topbar_escape($aimTopbarPhoto) ?>" alt="Foto profil">
                    <?php else: ?>
                        <?= aim_topbar_escape($aimTopbarInitials) ?>
                    <?php endif; ?>
                </div>
                <div class="profile-info"><b><?= aim_topbar_escape($aimTopbarName) ?></b><span><?= aim_topbar_escape($aimTopbarRole) ?></span></div>
                <span class="profile-chevron">⌄</span>
            </a>
        </div>
    </header>
<script>
(function () {
    const sidebar = document.getElementById('sidebar');
    const menu = document.getElementById('menuToggle');
    const closeButton = document.getElementById('sidebarClose');
    const overlay = document.getElementById('mobileOverlay');

    function openSidebar() {
        if (!sidebar) return;
        sidebar.classList.add('open');
        if (overlay) overlay.classList.add('show');
        if (menu) menu.setAttribute('aria-expanded', 'true');
        document.body.classList.add('sidebar-open');
    }
    function closeSidebar() {
        if (!sidebar) return;
        sidebar.classList.remove('open');
        if (overlay) overlay.classList.remove('show');
        if (menu) menu.setAttribute('aria-expanded', 'false');
        document.body.classList.remove('sidebar-open');
    }
    if (menu) menu.addEventListener('click', openSidebar);
    if (closeButton) closeButton.addEventListener('click', closeSidebar);
    if (overlay) overlay.addEventListener('click', closeSidebar);
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') closeSidebar();
    });
})();
</script>

