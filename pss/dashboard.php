<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$configPath = __DIR__ . '/config/config.php';
if (!is_file($configPath)) {
    http_response_code(500);
    exit('File konfigurasi database tidak ditemukan.');
}
require_once $configPath;

$fullName = $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User';
$role = $_SESSION['role'] ?? 'User';
$profilePhoto = null;

try {
    $profileStmt = $pdo->prepare('SELECT profile_photo FROM users WHERE id = :id LIMIT 1');
    $profileStmt->execute(['id' => $_SESSION['user_id']]);
    $profilePhoto = $profileStmt->fetchColumn() ?: null;
} catch (Throwable $e) {
    // Kolom profile_photo perlu ditambahkan melalui SQL migrasi yang disertakan.
}

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function userInitials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name));
    $first = substr($parts[0] ?? 'U', 0, 1);
    $last = count($parts) > 1 ? substr((string) end($parts), 0, 1) : '';
    return strtoupper($first . $last);
}

$initials = userInitials((string) $fullName);
$displayRole = ucwords(str_replace(['_', '-'], ' ', (string) $role));
$isAdmin = in_array(strtolower((string) $role), ['admin', 'administrator', 'superadmin'], true);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard | AIM PSS</title>
    <link rel="icon" type="image/png" href="images/favicon.png">
    <link rel="stylesheet" href="css/dashboard.css?v=4.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
</head>
<body>
<div class="app-shell">
    <aside class="sidebar" id="sidebar">
        <div class="brand">
            <div class="brand-logo"><img src="images/logo.png" alt="Logo AIM"></div>
            <div class="brand-name">
                <strong>AIM PSS</strong>
                <span>Sales Management</span>
            </div>
            <button class="sidebar-close" id="sidebarClose" type="button" aria-label="Tutup menu">&times;</button>
        </div>

        <div class="nav-caption">WORKSPACE</div>
        <nav class="navigation" aria-label="Navigasi utama">
            <a class="nav-link active" href="dashboard.php">
                <span class="nav-icon"><svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg></span>
                <span>Dashboard</span>
            </a>
            <a class="nav-link" href="#"><span class="nav-icon"><svg viewBox="0 0 24 24"><path d="M4 19V5m0 14h16M7 15l4-4 3 2 5-6"/></svg></span><span>Sales Activity</span></a>
            <a class="nav-link" href="#"><span class="nav-icon"><svg viewBox="0 0 24 24"><path d="M3 21h18M5 21V7l7-4 7 4v14M9 10h.01M15 10h.01M9 14h.01M15 14h.01M10 21v-4h4v4"/></svg></span><span>Account Management</span></a>
            <a class="nav-link" href="#"><span class="nav-icon"><svg viewBox="0 0 24 24"><path d="M3 17l6-6 4 3 8-9M15 5h6v6"/></svg></span><span>Sales Pipeline</span></a>
            <a class="nav-link" href="#"><span class="nav-icon"><svg viewBox="0 0 24 24"><path d="M7 3h8l5 5v13H4V3h3zm8 0v6h5M8 13h8M8 17h8"/></svg></span><span>Quotation</span></a>
            <a class="nav-link" href="#"><span class="nav-icon"><svg viewBox="0 0 24 24"><path d="M4 5h16v14H4zM8 9h8M8 13h5M8 17h3"/></svg></span><span>Transaction Request</span></a>
        </nav>

        <div class="nav-caption section-caption">ANALYTICS & SETTINGS</div>
        <nav class="navigation" aria-label="Analisis dan pengaturan">
            <a class="nav-link" href="#"><span class="nav-icon"><svg viewBox="0 0 24 24"><path d="M4 19V5m0 14h16M7 15l3-4 3 2 5-7"/></svg></span><span>Sales Report</span></a>
            <?php if ($isAdmin): ?>
                <a class="nav-link" href="#"><span class="nav-icon"><svg viewBox="0 0 24 24"><path d="M12 15.5a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7z"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1-1.7 2.9-.2-.1a1.7 1.7 0 0 0-1.8.1l-.2.1h-3.4l-.1-.2a1.7 1.7 0 0 0-1.6-1l-.2.1-3-1.7.1-.2a1.7 1.7 0 0 0-.1-1.8l-.1-.2v-3.4l.2-.1a1.7 1.7 0 0 0 1-1.6l-.1-.2 1.7-3 .2.1a1.7 1.7 0 0 0 1.8-.1l.2-.1h3.4l.1.2a1.7 1.7 0 0 0 1.6 1l.2-.1 3 1.7-.1.2a1.7 1.7 0 0 0 .1 1.8l.1.2V15z"/></svg></span><span>User Management</span></a>
            <?php endif; ?>
        </nav>

        <div class="sidebar-bottom">
            <div class="help-card">
                <div class="help-icon">?</div>
                <div><b>Butuh bantuan?</b><p>Hubungi administrator AIM PSS untuk bantuan sistem.</p></div>
            </div>
            <a class="logout-link" href="logout.php" onclick="return confirm('Apakah Anda yakin ingin keluar?')">
                <span class="logout-icon">↪</span> Logout
            </a>
            <div class="version">AIM PSS <span>•</span> Version 2.0</div>
        </div>
    </aside>

    <div class="main-area">
        <header class="topbar">
            <div class="topbar-left">
                <button class="menu-toggle" id="menuToggle" type="button" aria-label="Buka menu">☰</button>
                <span class="topbar-section-title">AIM PSS <span>/</span> Dashboard</span>
            </div>
            <div class="topbar-right">
                <button class="icon-button notification-button" type="button" aria-label="Notifikasi">
                    <svg viewBox="0 0 24 24"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg>
                    <i></i>
                </button>
                <span class="topbar-divider"></span>
                <a class="profile profile-link" href="profile.php" title="Edit profil dan pengaturan akun">
                    <div class="avatar">
                        <?php if ($profilePhoto): ?>
                            <img src="<?= h($profilePhoto) ?>" alt="Foto profil">
                        <?php else: ?>
                            <?= h($initials) ?>
                        <?php endif; ?>
                    </div>
                    <div class="profile-info"><b><?= h($fullName) ?></b><span><?= h($displayRole) ?></span></div>
                    <span class="profile-chevron">⌄</span>
                </a>
            </div>
        </header>

        <main class="content">
            <section class="welcome-row">
                <div>
                    <div class="eyebrow">PT ASIATEK INDO MAKMUR</div>
                    <h1>Dashboard Overview</h1>
                    <p>Selamat datang kembali, <?= h($fullName) ?>. Berikut ringkasan performa bisnis Anda.</p>
                </div>
                <div class="welcome-date">
                    <span class="date-label">HARI INI</span>
                    <b><?= h(date('d F Y')) ?></b>
                </div>
            </section>

            <section class="kpi-grid" aria-label="Business overview">
                <article class="kpi-card">
                    <div class="kpi-card-top">
                        <span class="kpi-icon icon-indigo"><svg viewBox="0 0 24 24"><path d="M4 19V5m0 14h16M7 15l4-4 3 2 5-6"/></svg></span>
                        <button class="more-button" type="button" aria-label="Lainnya">⋮</button>
                    </div>
                    <span class="kpi-label">Total Sales</span>
                    <strong>—</strong>
                    <span class="kpi-foot">Total nilai penjualan</span>
                </article>

                <article class="kpi-card">
                    <div class="kpi-card-top">
                        <span class="kpi-icon icon-yellow"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="3"/><path d="M3 20v-1a6 6 0 0 1 12 0v1M16 5a3 3 0 0 1 0 6M18 14a5 5 0 0 1 3 5v1"/></svg></span>
                        <button class="more-button" type="button" aria-label="Lainnya">⋮</button>
                    </div>
                    <span class="kpi-label">New Customer</span>
                    <strong>—</strong>
                    <span class="kpi-foot">Customer baru terdaftar</span>
                </article>

                <article class="kpi-card">
                    <div class="kpi-card-top">
                        <span class="kpi-icon icon-coral"><svg viewBox="0 0 24 24"><path d="M5 8h14l1 13H4L5 8zM9 8V6a3 3 0 0 1 6 0v2M9 13h6"/></svg></span>
                        <button class="more-button" type="button" aria-label="Lainnya">⋮</button>
                    </div>
                    <span class="kpi-label">Total Order</span>
                    <strong>—</strong>
                    <span class="kpi-foot">Jumlah order yang tercatat</span>
                </article>

                <article class="kpi-card">
                    <div class="kpi-card-top">
                        <span class="kpi-icon icon-cyan"><svg viewBox="0 0 24 24"><path d="M12 3v18M17 7.5c0-1.7-2.2-3-5-3s-5 1.3-5 3 2.2 3 5 3 5 1.3 5 3-2.2 3-5 3-5-1.3-5-3"/></svg></span>
                        <button class="more-button" type="button" aria-label="Lainnya">⋮</button>
                    </div>
                    <span class="kpi-label">Total Earning</span>
                    <strong>—</strong>
                    <span class="kpi-foot">Total pendapatan penjualan</span>
                </article>

                <article class="kpi-card">
                    <div class="kpi-card-top">
                        <span class="kpi-icon icon-purple"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="3"/><path d="M3 20v-1a6 6 0 0 1 12 0v1M16 8h5M18.5 5.5v5M17 15h4"/></svg></span>
                        <button class="more-button" type="button" aria-label="Lainnya">⋮</button>
                    </div>
                    <span class="kpi-label">Total Customer</span>
                    <strong>—</strong>
                    <span class="kpi-foot">Seluruh customer terdaftar</span>
                </article>
            </section>

            <section class="dashboard-grid analytics-grid">
                <article class="panel performance-panel">
                    <div class="panel-heading">
                        <div><h2>Sales Performance</h2><p>Ringkasan tren penjualan bulanan</p></div>
                        <div class="panel-actions"><span class="period-tabs"><button type="button">1D</button><button type="button">1W</button><button class="selected" type="button">1M</button><button type="button">1Y</button></span><button class="more-button" type="button" aria-label="Lainnya">•••</button></div>
                    </div>
                    <div class="chart-placeholder">
                        <div class="chart-y-labels"><span>—</span><span>—</span><span>—</span><span>—</span><span>—</span></div>
                        <div class="chart-area">
                            <div class="chart-grid-lines"><i></i><i></i><i></i><i></i><i></i></div>
                            <div class="chart-empty-message"><span class="chart-empty-icon">↗</span><b>Sales analytics akan ditampilkan di sini</b><small>Menunggu data transaksi dari database</small></div>
                            <div class="chart-months"><span>Jan</span><span>Feb</span><span>Mar</span><span>Apr</span><span>Mei</span><span>Jun</span><span>Jul</span><span>Agu</span><span>Sep</span><span>Okt</span><span>Nov</span><span>Des</span></div>
                        </div>
                    </div>
                </article>

                <article class="panel source-panel">
                    <div class="panel-heading"><div><h2>Lead Source</h2><p>Sumber prospek penjualan</p></div><button class="more-button" type="button" aria-label="Lainnya">•••</button></div>
                    <div class="donut-wrap">
                        <div class="donut-chart"><div class="donut-center"><span>Total Leads</span><b>—</b></div></div>
                    </div>
                    <div class="legend">
                        <span><i class="legend-indigo"></i>Referral</span>
                        <span><i class="legend-coral"></i>Website</span>
                        <span><i class="legend-yellow"></i>Direct</span>
                        <span><i class="legend-cyan"></i>Other</span>
                    </div>
                    <div class="chart-footnote">Distribusi akan aktif setelah sumber lead tersedia.</div>
                </article>
            </section>

            <section class="dashboard-grid lower-grid">
                <article class="panel pipeline-panel">
                    <div class="panel-heading">
                        <div><h2>Sales Pipeline</h2><p>Perkembangan prospek berdasarkan tahapan</p></div>
                        <span class="panel-tag">Pipeline overview</span>
                    </div>
                    <div class="pipeline-visual">
                        <div class="pipeline-legend"><span><i class="legend-indigo"></i>Prospecting</span><span><i class="legend-purple"></i>Negotiation</span><span><i class="legend-cyan"></i>Closing</span></div>
                        <div class="pipeline-bars">
                            <div class="pipeline-bar-group"><div class="pipeline-bar"><i style="height:34%"></i><i style="height:28%"></i><i style="height:38%"></i></div><span>Prospecting</span></div>
                            <div class="pipeline-bar-group"><div class="pipeline-bar"><i style="height:28%"></i><i style="height:35%"></i><i style="height:24%"></i></div><span>Qualification</span></div>
                            <div class="pipeline-bar-group"><div class="pipeline-bar"><i style="height:25%"></i><i style="height:29%"></i><i style="height:20%"></i></div><span>Negotiation</span></div>
                            <div class="pipeline-bar-group"><div class="pipeline-bar"><i style="height:18%"></i><i style="height:22%"></i><i style="height:15%"></i></div><span>Closing</span></div>
                        </div>
                        <div class="pipeline-note">Visual tahapan disiapkan. Nilai dan jumlah prospek akan mengikuti data database.</div>
                    </div>
                </article>

                <article class="panel stage-panel">
                    <div class="panel-heading"><div><h2>Opportunities by Stage</h2><p>Nilai peluang pada setiap tahapan</p></div><button class="more-button" type="button" aria-label="Lainnya">•••</button></div>
                    <div class="stage-summary">
                        <div><span>Prospecting</span><b>—</b></div>
                        <div><span>Qualification</span><b>—</b></div>
                        <div><span>Negotiation</span><b>—</b></div>
                        <div><span>Closing</span><b>—</b></div>
                    </div>
                    <div class="stage-wave">
                        <svg viewBox="0 0 600 130" preserveAspectRatio="none" aria-hidden="true"><path d="M0 45 C65 55 85 65 150 62 S235 78 300 72 S390 87 450 90 S535 105 600 108 L600 130 L0 130Z" fill="url(#waveFill)"/><path d="M0 45 C65 55 85 65 150 62 S235 78 300 72 S390 87 450 90 S535 105 600 108" fill="none" stroke="#5864e8" stroke-width="2"/><defs><linearGradient id="waveFill" x1="0" x2="1"><stop stop-color="#5362e8" stop-opacity=".88"/><stop offset="1" stop-color="#9da5f4" stop-opacity=".75"/></linearGradient></defs></svg>
                    </div>
                    <div class="chart-footnote">Grafik ilustrasi tata letak, bukan data aktual.</div>
                </article>
            </section>

            <section class="dashboard-grid activity-grid">
                <article class="panel activity-panel">
                    <div class="panel-heading"><div><h2>Recent Sales Activities</h2><p>Aktivitas terbaru dari tim sales</p></div><a href="#">Lihat semua <span>→</span></a></div>
                    <div class="empty-state"><div class="empty-state-icon">◷</div><b>Belum ada aktivitas untuk ditampilkan</b><span>Aktivitas sales terbaru akan muncul setelah modul terhubung.</span></div>
                </article>
                <article class="panel top-sales-panel">
                    <div class="panel-heading"><div><h2>Top Sales</h2><p>Performa tim sales</p></div><span class="panel-tag">Ranking</span></div>
                    <div class="empty-state"><div class="empty-state-icon">♙</div><b>Data sales belum tersedia</b><span>Peringkat dihitung dari data penjualan.</span></div>
                </article>
            </section>

            <footer class="page-footer">
                <span>© <?= h(date('Y')) ?> PT ASIATEK INDO MAKMUR. All Rights Reserved.</span>
                <span>AIM PSS <i>•</i> Sales Management System</span>
            </footer>
        </main>
    </div>
</div>
<div class="mobile-overlay" id="mobileOverlay"></div>
<script>
(function () {
    const sidebar = document.getElementById('sidebar');
    const overlay = document.getElementById('mobileOverlay');
    const openButton = document.getElementById('menuToggle');
    const closeButton = document.getElementById('sidebarClose');

    function closeSidebar() {
        sidebar.classList.remove('open');
        overlay.classList.remove('show');
    }

    openButton?.addEventListener('click', function () {
        sidebar.classList.add('open');
        overlay.classList.add('show');
    });
    closeButton?.addEventListener('click', closeSidebar);
    overlay?.addEventListener('click', closeSidebar);
})();
</script>
</body>
</html>
