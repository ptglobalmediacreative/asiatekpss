<?php
if (session_status() !== PHP_SESSION_ACTIVE) session_start();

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

function h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
function userInitials(string $name): string {
    $parts = preg_split('/\s+/', trim($name));
    return strtoupper(substr($parts[0] ?? 'U', 0, 1) .
        (count($parts) > 1 ? substr(end($parts), 0, 1) : ''));
}
$initials = userInitials((string)$fullName);
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Dashboard | AIM PSS</title>
<link rel="icon" type="image/png" href="images/favicon.png">
<link rel="stylesheet" href="css/dashboard.css?v=1.0">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
</head>
<body>
<div class="app-shell">
<aside class="sidebar" id="sidebar">
    <div class="brand">
        <div class="brand-logo"><img src="images/logo.png" alt="AIM"></div>
        <div class="brand-name"><strong>AIM PSS</strong><span>Business Management</span></div>
        <button class="sidebar-close" id="sidebarClose" aria-label="Tutup menu">&times;</button>
    </div>

    <div class="nav-caption">MENU UTAMA</div>
    <nav class="navigation">
        <a class="nav-link active" href="dashboard.php"><span class="nav-icon">▦</span>Dashboard</a>
        <a class="nav-link" href="#"><span class="nav-icon">◉</span>Sales Activity <small>Soon</small></a>
        <a class="nav-link" href="#"><span class="nav-icon">▤</span>Account Management <small>Soon</small></a>
        <a class="nav-link" href="#"><span class="nav-icon">◈</span>Sales Pipeline <small>Soon</small></a>
        <a class="nav-link" href="#"><span class="nav-icon">▧</span>Quotation <small>Soon</small></a>
        <a class="nav-link" href="#"><span class="nav-icon">▣</span>Transaction Request <small>Soon</small></a>
    </nav>

    <div class="nav-caption second-caption">ANALISIS & PENGATURAN</div>
    <nav class="navigation">
        <a class="nav-link" href="#"><span class="nav-icon">▥</span>Sales Report <small>Soon</small></a>
        <?php if (in_array(strtolower((string)$role), ['admin','administrator','superadmin'], true)): ?>
        <a class="nav-link" href="#"><span class="nav-icon">⚙</span>User Management <small>Soon</small></a>
        <?php endif; ?>
    </nav>

    <div class="sidebar-bottom">
        <div class="help-card"><b>Butuh bantuan?</b><p>Hubungi administrator sistem AIM PSS.</p></div>
        <a class="logout-link" href="logout.php" onclick="return confirm('Apakah Anda yakin ingin keluar?')">↪ &nbsp; Logout</a>
        <div class="version">AIM PSS · Version 1.0</div>
    </div>
</aside>

<div class="main-area">
<header class="topbar">
    <div class="topbar-left">
        <button class="menu-toggle" id="menuToggle" aria-label="Buka menu">☰</button>
        <div><div class="breadcrumb">Workspace <span>/</span> <b>Dashboard</b></div><div class="topbar-title">Dashboard Overview</div></div>
    </div>
    <div class="topbar-right">
        <div class="date-chip"><?= h(date('d M Y')) ?></div>
        <div class="profile">
            <div class="avatar"><?= h($initials) ?></div>
            <div class="profile-info"><b><?= h($fullName) ?></b><span><?= h(ucwords(str_replace(['_','-'],' ',(string)$role))) ?></span></div>
        </div>
    </div>
</header>

<main class="content">
<section class="welcome-row">
    <div><div class="eyebrow">PT ASIATEK INDO MAKMUR</div><h1>Selamat datang, <?= h($fullName) ?> <span>👋</span></h1><p>Berikut ringkasan aktivitas dan performa bisnis AIM PSS.</p></div>
    <label class="period-control">PERIODE
        <select id="periodSelect"><option>Bulan Ini</option><option>Kuartal Ini</option><option>Tahun Ini</option></select>
    </label>
</section>

<section class="section-heading"><div><h2>Business Summary</h2><p>Indikator utama performa penjualan</p></div><span class="data-status">● Menunggu integrasi database</span></section>
<section class="kpi-grid">
    <article class="kpi-card"><div class="kpi-top"><span class="kpi-icon blue">▣</span><small>SALES</small></div><label>Total Penjualan</label><strong>—</strong><p>Nilai penjualan pada periode terpilih</p></article>
    <article class="kpi-card"><div class="kpi-top"><span class="kpi-icon gold">⚙</span><small>UNIT</small></div><label>Unit Terjual</label><strong>— <i>Unit</i></strong><p>Total unit berdasarkan transaksi</p></article>
    <article class="kpi-card"><div class="kpi-top"><span class="kpi-icon purple">◈</span><small>PIPELINE</small></div><label>Total Pipeline</label><strong>—</strong><p>Potensi nilai dari seluruh prospek aktif</p></article>
    <article class="kpi-card"><div class="kpi-top"><span class="kpi-icon green">▤</span><small>QUOTATION</small></div><label>Total Quotation</label><strong>— <i>Dokumen</i></strong><p>Quotation yang dibuat pada periode ini</p></article>
</section>

<section class="two-columns">
    <article class="panel">
        <div class="panel-heading"><div><h3>Sales Performance</h3><p>Tren penjualan bulanan</p></div><span class="panel-tag">Overview</span></div>
        <div class="empty-state chart-empty"><div class="empty-icon">▥</div><b>Grafik penjualan belum tersedia</b><span>Grafik akan tampil setelah data transaksi terhubung.</span></div>
    </article>
    <article class="panel">
        <div class="panel-heading"><div><h3>Sales Pipeline</h3><p>Distribusi tahapan prospek</p></div><span class="panel-tag">Pipeline</span></div>
        <div class="pipeline">
            <div class="stage"><span><i class="dot d1"></i>Prospecting</span><b>—</b></div><div class="track"></div>
            <div class="stage"><span><i class="dot d2"></i>Negotiation</span><b>—</b></div><div class="track"></div>
            <div class="stage"><span><i class="dot d3"></i>Quotation</span><b>—</b></div><div class="track"></div>
            <div class="stage"><span><i class="dot d4"></i>Closing</span><b>—</b></div><div class="track"></div>
            <div class="note">Data pipeline akan ditampilkan berdasarkan status prospek di database.</div>
        </div>
    </article>
</section>

<section class="two-columns lower">
    <article class="panel">
        <div class="panel-heading"><div><h3>Recent Sales Activities</h3><p>Aktivitas terbaru dari tim sales</p></div><a href="#">Lihat semua →</a></div>
        <div class="empty-state"><div class="empty-icon">◷</div><b>Belum ada aktivitas untuk ditampilkan</b><span>Aktivitas sales terbaru akan muncul di bagian ini.</span></div>
    </article>
    <article class="panel">
        <div class="panel-heading"><div><h3>Top Sales</h3><p>Peringkat performa tim sales</p></div><span class="panel-tag">Ranking</span></div>
        <div class="empty-state"><div class="empty-icon">♙</div><b>Data sales belum tersedia</b><span>Peringkat akan dihitung dari data penjualan.</span></div>
    </article>
</section>
<footer class="page-footer"><span>© <?= h(date('Y')) ?> PT ASIATEK INDO MAKMUR. All Rights Reserved.</span><span>AIM PSS · Business Management System</span></footer>
</main>
</div>
</div>
<div class="mobile-overlay" id="mobileOverlay"></div>
<script>
const sidebar=document.getElementById('sidebar');
const overlay=document.getElementById('mobileOverlay');
document.getElementById('menuToggle')?.addEventListener('click',()=>{sidebar.classList.add('open');overlay.classList.add('show');});
document.getElementById('sidebarClose')?.addEventListener('click',()=>{sidebar.classList.remove('open');overlay.classList.remove('show');});
overlay?.addEventListener('click',()=>{sidebar.classList.remove('open');overlay.classList.remove('show');});
</script>
</body>
</html>
