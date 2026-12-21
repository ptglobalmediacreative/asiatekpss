<?php
date_default_timezone_set('Asia/Jakarta');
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

/* Dashboard scope and date filters. All filtering is enforced on the server.
   Month means WIB calendar month. Total Customer and Total Sales are all-time counts. */
function dashboardRole($value): string
{
    return strtolower(trim(preg_replace('/\s+/', ' ', str_replace(['_', '-'], ' ', (string)$value))));
}
function dashboardQuery(PDO $pdo, string $sql, array $params = []): PDOStatement
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}
function dashboardCount($value): string
{
    return $value === null ? '—' : number_format((int)$value, 0, ',', '.');
}
function dashboardScope(string $column, ?int $salesId): string
{
    return $salesId === null ? '' : ' AND ' . $column . ' = ?';
}
function dashboardParams(array $params, ?int $salesId): array
{
    if ($salesId !== null) $params[] = $salesId;
    return $params;
}
function dashboardDate($value): string
{
    if (!$value) return '—';
    $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string)$value, new DateTimeZone('Asia/Jakarta'));
    return $d ? $d->format('d-m-Y H:i') . ' WIB' : '—';
}
function dashboardError(array &$messages, string $section, Throwable $e): void
{
    error_log('AIM PSS Dashboard ' . $section . ': ' . $e->getMessage());
    $messages[] = $section . ' belum dapat dimuat.';
}

$warnings = [];
$filterNotice = '';
$currentUserId = (int)$_SESSION['user_id'];
$roleVerified = false;
$dashboardRole = '';
// Read the current role from MySQL so old sessions cannot grant stale full-view rights.
try {
    $currentUser = dashboardQuery($pdo, 'SELECT id, full_name, username, role FROM users WHERE id=? LIMIT 1', [$currentUserId])->fetch();
    if (!$currentUser) {
        http_response_code(403);
        exit('Akses dashboard tidak tersedia.');
    }
    $dashboardRole = dashboardRole($currentUser['role']);
    $roleVerified = true;
} catch (Throwable $e) {
    dashboardError($warnings, 'Hak akses pengguna', $e);
    // Fail closed: no access to all sales if role verification fails.
}
$fullViewRoles = ['direksi', 'it support', 'admin', 'sales manager', 'leader'];
$canViewAllSales = $roleVerified && in_array($dashboardRole, $fullViewRoles, true);
$salesRoles = ['sales', 'sales manager'];
$roleExpr = "LOWER(TRIM(REPLACE(REPLACE(u.role, '_', ' '), '-', ' ')))";
$salesList = [];
$salesListReady = !$canViewAllSales;
if ($canViewAllSales) {
    try {
        $salesRows = dashboardQuery($pdo, "SELECT u.id,u.full_name,u.username,u.role FROM users u
            WHERE $roleExpr IN ('sales','sales manager')
            ORDER BY COALESCE(NULLIF(u.full_name,''),u.username),u.id")->fetchAll();
        foreach ($salesRows as $user) {
            $salesList[(int)$user['id']] = [
                'name' => trim((string)($user['full_name'] ?? '')) ?: (string)($user['username'] ?? ('User #' . $user['id'])),
                'role' => ucwords(dashboardRole($user['role']))
            ];
        }
        $salesListReady = true;
    } catch (Throwable $e) {
        dashboardError($warnings, 'Daftar sales', $e);
    }
}

// Regular users always get their OWN data, even if another ID is supplied in the URL.
$selectedSales = $canViewAllSales ? null : $currentUserId;
if ($canViewAllSales) {
    $requestedSales = $_GET['sales'] ?? 'all';
    if ($requestedSales !== 'all' && $requestedSales !== '') {
        $validSalesId = is_string($requestedSales) && ctype_digit($requestedSales)
            ? filter_var($requestedSales, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) : false;
        if ($validSalesId !== false && isset($salesList[$validSalesId])) {
            $selectedSales = (int)$validSalesId;
        } else {
            $filterNotice = 'Pilihan sales tidak valid atau tidak tersedia. Menampilkan semua sales.';
        }
    }
}
$scopeLabel = $selectedSales === null ? 'Semua Sales' :
    ($canViewAllSales ? $salesList[$selectedSales]['name'] : $fullName . ' (Saya)');

$tz = new DateTimeZone('Asia/Jakarta');
$now = new DateTimeImmutable('now', $tz);
$month = $now->format('Y-m');
$requestedMonth = $_GET['month'] ?? $month;
if (is_string($requestedMonth) && preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D', $requestedMonth)
    && (int)substr($requestedMonth,0,4) <= 9998) {
    $month = $requestedMonth;
} else {
    $filterNotice .= ($filterNotice ? ' ' : '') . 'Periode tidak valid. Menampilkan bulan sekarang.';
}
$monthStart = DateTimeImmutable::createFromFormat('!Y-m', $month, $tz);
$monthEnd = $monthStart->modify('+1 month');
$startDate = $monthStart->format('Y-m-d H:i:s');
$endDate = $monthEnd->format('Y-m-d H:i:s');
$monthNames = [1=>'Januari',2=>'Februari',3=>'Maret',4=>'April',5=>'Mei',6=>'Juni',7=>'Juli',8=>'Agustus',9=>'September',10=>'Oktober',11=>'November',12=>'Desember'];
$monthLabel = $monthNames[(int)$monthStart->format('n')] . ' ' . $monthStart->format('Y');
$daysInMonth = (int)$monthStart->format('t');
$today = $now->format('Y-m-d');

// Total Sales: headcount, not transaction value. Month does not change the headcount.
$totalSales = !$roleVerified ? null : ($canViewAllSales
    ? ($salesListReady ? ($selectedSales === null ? count($salesList) : 1) : null)
    : (in_array($dashboardRole, $salesRoles, true) ? 1 : 0));
$totalCustomer = null;
$newCustomer = null;
$leadReady = false;
$accountTrendReady = false;
$activityTrendReady = false;
$pipelineReady = false;
$recentReady = false;
$topReady = false;

$accountScope = dashboardScope('a.assigned_to', $selectedSales);
$activityScope = dashboardScope('s.sales_id', $selectedSales);
$monthParams = dashboardParams([$startDate, $endDate], $selectedSales);
$dayAccounts = array_fill(1, $daysInMonth, 0);
$dayActivities = array_fill(1, $daysInMonth, 0);

// Counts are scoped to current account ownership; all-time total ignores month.
try {
    $stats = dashboardQuery($pdo, "SELECT COUNT(*) AS total_count,
        COALESCE(SUM(CASE WHEN a.created_at>=? AND a.created_at<? THEN 1 ELSE 0 END),0) AS new_count
        FROM accounts a WHERE 1=1 $accountScope", $monthParams)->fetch();
    $totalCustomer = (int)$stats['total_count'];
    $newCustomer = (int)$stats['new_count'];
} catch (Throwable $e) {
    dashboardError($warnings, 'Statistik customer', $e);
}
try {
    $q = dashboardQuery($pdo, "SELECT DAY(a.created_at) AS day_no,COUNT(*) AS total
        FROM accounts a WHERE a.created_at>=? AND a.created_at<? $accountScope
        GROUP BY DAY(a.created_at)", $monthParams);
    foreach ($q->fetchAll() as $row) {
        $day = (int)$row['day_no'];
        if (isset($dayAccounts[$day])) $dayAccounts[$day] = (int)$row['total'];
    }
    $accountTrendReady = true;
} catch (Throwable $e) {
    dashboardError($warnings, 'Grafik customer', $e);
}

// Lead Source from Account Management for the selected month.
$leadCounts = ['Call'=>0,'Chat'=>0,'Meeting'=>0,'Canvasing'=>0,'Referensi'=>0,'Website'=>0,'Lainnya'=>0];
$leadColors = ['Call'=>'#4e58e8','Chat'=>'#43c3dd','Meeting'=>'#8b6be8','Canvasing'=>'#f4c13a','Referensi'=>'#f15e4e','Website'=>'#4da97b','Lainnya'=>'#aab0ba'];
$leadNames = ['call'=>'Call','chat'=>'Chat','meeting'=>'Meeting','canvasing'=>'Canvasing','canvassing'=>'Canvasing','referensi'=>'Referensi','referral'=>'Referensi','website'=>'Website'];
try {
    $q = dashboardQuery($pdo, "SELECT a.lead_source, COUNT(*) AS total
        FROM accounts a WHERE a.created_at>=? AND a.created_at<? $accountScope
        GROUP BY a.lead_source", $monthParams);
    foreach ($q->fetchAll() as $row) {
        $key = $leadNames[strtolower(trim((string)$row['lead_source']))] ?? 'Lainnya';
        $leadCounts[$key] += (int)$row['total'];
    }
    $leadReady = true;
} catch (Throwable $e) {
    dashboardError($warnings, 'Lead Source', $e);
}
$leadTotal = $leadReady ? array_sum($leadCounts) : null;
$donutStyle = '#edf0f4';
if ($leadTotal > 0) {
    $pointer = 0;
    $segments = [];
    foreach ($leadCounts as $name=>$count) {
        if (!$count) continue;
        $from = $pointer * 100 / $leadTotal;
        $pointer += $count;
        $to = $pointer * 100 / $leadTotal;
        $segments[] = $leadColors[$name] . ' ' . number_format($from, 5, '.', '') . '% ' . number_format($to, 5, '.', '') . '%';
    }
    $donutStyle = 'conic-gradient(' . implode(',', $segments) . ')';
}

// Sales Pipeline: counts of activities opened during the month, grouped by current prospect stage.
$pipeline = ['Suspect'=>0,'Prospect'=>0,'Hot Prospect'=>0,'Deal'=>0,'Lost Deal'=>0];
$stageColors = ['Suspect'=>'#959bef','Prospect'=>'#4e58e8','Hot Prospect'=>'#f4c13a','Deal'=>'#4da97b','Lost Deal'=>'#f15e4e'];
try {
    $q = dashboardQuery($pdo, "SELECT s.prospect_type,COUNT(*) AS total
        FROM sales_activities s WHERE s.created_at>=? AND s.created_at<? $activityScope
        GROUP BY s.prospect_type", $monthParams);
    foreach ($q->fetchAll() as $row) {
        $key = (string)$row['prospect_type'];
        if (!isset($pipeline[$key])) {
            $pipeline[$key !== '' ? $key : 'Lainnya'] = (int)$row['total'];
        } else {
            $pipeline[$key] += (int)$row['total'];
        }
    }
    $pipelineReady = true;
} catch (Throwable $e) {
    dashboardError($warnings, 'Sales Pipeline', $e);
}
$pipelineTotal = $pipelineReady ? array_sum($pipeline) : null;
$pipelineMax = max(1, max($pipeline));

// Daily activity count follows the owner of Sales Activity, not the logged-in administrator.
try {
    $q = dashboardQuery($pdo, "SELECT DAY(l.created_at) AS day_no,COUNT(*) AS total
        FROM sales_activity_logs l JOIN sales_activities s ON s.id=l.activity_id
        WHERE l.created_at>=? AND l.created_at<? $activityScope GROUP BY DAY(l.created_at)", $monthParams);
    foreach ($q->fetchAll() as $row) {
        $day = (int)$row['day_no'];
        if (isset($dayActivities[$day])) $dayActivities[$day] = (int)$row['total'];
    }
    $activityTrendReady = true;
} catch (Throwable $e) {
    dashboardError($warnings, 'Grafik aktivitas', $e);
}
$chartPeak = max(1, max($dayAccounts), max($dayActivities));
$chartStep = max(1, (int)ceil($chartPeak / 4));
$chartMax = $chartStep * 4;

// Recent Sales Activities — current status, input date in selected month.
$recentActivities = [];
try {
    $recentActivities = dashboardQuery($pdo, "SELECT l.id,l.subject,l.activity_type,l.created_at,l.due_date,l.status,
        s.id AS activity_id,s.activity_number,a.company_name,a.business_type,
        COALESCE(NULLIF(u.full_name,''),u.username) AS sales_name
        FROM sales_activity_logs l JOIN sales_activities s ON s.id=l.activity_id
        LEFT JOIN accounts a ON a.id=s.account_id LEFT JOIN users u ON u.id=l.sales_id
        WHERE l.created_at>=? AND l.created_at<? $activityScope
        ORDER BY l.created_at DESC,l.id DESC LIMIT 5", $monthParams)->fetchAll();
    foreach ($recentActivities as &$activity) {
        $activity['display_status'] = $activity['status'] === 'Complete' ? 'Complete' :
            (!empty($activity['due_date']) && $activity['due_date'] < $today ? 'Overdue' : 'Pending');
    }
    unset($activity);
    $recentReady = true;
} catch (Throwable $e) {
    dashboardError($warnings, 'Riwayat aktivitas', $e);
}

// Ranking counts NEW customers, not revenue or orders (transaction module comes later).
$topSales = [];
try {
    $userScope = dashboardScope('u.id', $selectedSales);
    $topSales = dashboardQuery($pdo, "SELECT u.id,COALESCE(NULLIF(u.full_name,''),u.username) AS sales_name,
        COUNT(a.id) AS customer_count
        FROM users u LEFT JOIN accounts a ON a.assigned_to=u.id AND a.created_at>=? AND a.created_at<?
        WHERE $roleExpr IN ('sales','sales manager') $userScope
        GROUP BY u.id,u.full_name,u.username HAVING COUNT(a.id)>0
        ORDER BY customer_count DESC,sales_name ASC,u.id ASC LIMIT 5", $monthParams)->fetchAll();
    $topReady = true;
} catch (Throwable $e) {
    dashboardError($warnings, 'Top Sales', $e);
}

?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard | AIM PSS</title>
    <link rel="icon" type="image/png" href="images/favicon.png">
    <link rel="stylesheet" href="css/dashboard.css?v=5.0">
    <link rel="stylesheet" href="css/sidebar.css?v=3.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
</head>
<body>
<div class="app-shell">
    <?php include __DIR__ . '/sidebar.php'; ?>
    <main class="content dash-content">
        <section class="welcome-row">
            <div>
                <div class="eyebrow">PT ASIATEK INDO MAKMUR</div>
                <h1>Dashboard Overview</h1>
                <p>Selamat datang kembali, <?= h($fullName) ?>. Berikut ringkasan performa bisnis Anda.</p>
            </div>
            <div class="welcome-date">
                <span class="date-label">HARI INI</span>
                <b><?= h($now->format('d') . ' ' . $monthNames[(int)$now->format('n')] . ' ' . $now->format('Y')) ?></b>
            </div>
        </section>

        <form class="dash-filters" method="get" action="dashboard.php">
            <div class="dash-filter-period">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4m8-4v4M3 10h18"/></svg>
                <div><span>Periode Dashboard</span><strong><?= h($monthLabel) ?></strong><small><?= h($scopeLabel) ?></small></div>
            </div>
            <div class="dash-filter-controls">
                <label class="dash-filter-field">Pilih Bulan
                    <input type="month" name="month" value="<?= h($month) ?>" required aria-label="Pilih bulan dashboard">
                </label>
                <label class="dash-filter-field dash-sales-field">Pilih Sales
                    <?php if ($canViewAllSales): ?>
                        <select name="sales" aria-label="Pilih sales">
                            <option value="all" <?= $selectedSales === null ? 'selected' : '' ?>>Semua Sales</option>
                            <?php foreach ($salesList as $sid=>$user): ?>
                                <option value="<?= (int)$sid ?>" <?= $selectedSales === (int)$sid ? 'selected' : '' ?>><?= h($user['name'] . ' — ' . $user['role']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php else: ?>
                        <input readonly value="<?= h($scopeLabel) ?>" aria-label="Sales yang dapat dilihat">
                    <?php endif; ?>
                </label>
                <button class="dash-apply" type="submit">Terapkan</button>
                <a class="dash-reset" href="dashboard.php">Reset</a>
            </div>
        </form>
        <?php if ($filterNotice): ?><div class="dash-notice" role="status"><?= h($filterNotice) ?></div><?php endif; ?>
        <?php if ($warnings): ?><div class="dash-notice dash-warning" role="alert"><?= h(implode(' ', $warnings)) ?> Periksa struktur database atau error log PHP.</div><?php endif; ?>

        <section class="kpi-grid" aria-label="Business overview">
            <article class="kpi-card">
                <div class="kpi-card-top"><span class="kpi-icon icon-indigo"><svg viewBox="0 0 24 24"><path d="M4 19V5m0 14h16M7 15l4-4 3 2 5-6"/></svg></span></div>
                <span class="kpi-label">Total Sales</span>
                <strong><?= dashboardCount($totalSales) ?></strong>
                <span class="kpi-foot">Sales &amp; Sales Manager</span>
            </article>
            <article class="kpi-card">
                <div class="kpi-card-top"><span class="kpi-icon icon-yellow"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="3"/><path d="M3 20v-1a6 6 0 0 1 12 0v1M16 5a3 3 0 0 1 0 6M18 14a5 5 0 0 1 3 5v1"/></svg></span></div>
                <span class="kpi-label">New Customer</span>
                <strong><?= dashboardCount($newCustomer) ?></strong>
                <span class="kpi-foot">Account baru · <?= h($monthLabel) ?></span>
            </article>
            <article class="kpi-card">
                <div class="kpi-card-top"><span class="kpi-icon icon-coral"><svg viewBox="0 0 24 24"><path d="M5 8h14l1 13H4L5 8zM9 8V6a3 3 0 0 1 6 0v2M9 13h6"/></svg></span></div>
                <span class="kpi-label">Total Order</span>
                <strong>—</strong>
                <span class="kpi-foot">Menunggu modul transaksi</span>
            </article>
            <article class="kpi-card">
                <div class="kpi-card-top"><span class="kpi-icon icon-cyan"><svg viewBox="0 0 24 24"><path d="M12 3v18M17 7.5c0-1.7-2.2-3-5-3s-5 1.3-5 3 2.2 3 5 3 5 1.3 5 3-2.2 3-5 3-5-1.3-5-3"/></svg></span></div>
                <span class="kpi-label">Total Earning</span>
                <strong>—</strong>
                <span class="kpi-foot">Menunggu modul transaksi</span>
            </article>
            <article class="kpi-card">
                <div class="kpi-card-top"><span class="kpi-icon icon-purple"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="3"/><path d="M3 20v-1a6 6 0 0 1 12 0v1M16 8h5M18.5 5.5v5M17 15h4"/></svg></span></div>
                <span class="kpi-label">Total Customer</span>
                <strong><?= dashboardCount($totalCustomer) ?></strong>
                <span class="kpi-foot">Seluruh account · semua periode</span>
            </article>
        </section>

        <section class="dashboard-grid analytics-grid">
            <article class="panel performance-panel">
                <div class="panel-heading">
                    <div><h2>Sales Performance</h2><p>Customer baru &amp; aktivitas harian · <?= h($monthLabel) ?></p></div>
                    <span class="panel-tag"><?= h($monthLabel) ?></span>
                </div>
                <div class="dash-chart-legend">
                    <?php if ($accountTrendReady): ?><span><i style="background:#4e58e8"></i>New Customer <b><?= dashboardCount(array_sum($dayAccounts)) ?></b></span><?php endif; ?>
                    <?php if ($activityTrendReady): ?><span><i style="background:#43c3dd"></i>Aktivitas <b><?= dashboardCount(array_sum($dayActivities)) ?></b></span><?php endif; ?>
                </div>
                <?php if (!$accountTrendReady && !$activityTrendReady): ?>
                    <div class="empty-state"><div class="empty-state-icon">↗</div><b>Grafik belum dapat dimuat</b><span>Periksa database Account Management dan Sales Activity.</span></div>
                <?php else: ?>
                    <div class="dash-chart-scroll">
                        <div class="dash-daily-chart">
                            <div class="dash-y-axis">
                                <?php for ($level=4;$level>=0;$level--): ?><span><?= dashboardCount($level*$chartStep) ?></span><?php endfor; ?>
                            </div>
                            <div class="dash-chart-body">
                                <div class="dash-bars-area">
                                    <div class="dash-gridlines" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i></div>
                                    <div class="dash-day-bars" style="--days:<?= $daysInMonth ?>">
                                    <?php for ($day=1;$day<=$daysInMonth;$day++):
                                        $description = $day . ' ' . $monthLabel . ': '
                                            . ($accountTrendReady ? $dayAccounts[$day].' customer baru' : 'customer tidak tersedia')
                                            . ', ' . ($activityTrendReady ? $dayActivities[$day].' aktivitas' : 'aktivitas tidak tersedia');
                                    ?>
                                        <div class="dash-day-group" title="<?= h($description) ?>" aria-label="<?= h($description) ?>">
                                            <?php if ($accountTrendReady): ?><span class="dash-account-bar" style="height:<?= number_format($dayAccounts[$day]*100/$chartMax,4,'.','') ?>%"></span><?php endif; ?>
                                            <?php if ($activityTrendReady): ?><span class="dash-activity-bar" style="height:<?= number_format($dayActivities[$day]*100/$chartMax,4,'.','') ?>%"></span><?php endif; ?>
                                        </div>
                                    <?php endfor; ?>
                                    </div>
                                    <?php if (array_sum($dayAccounts)+array_sum($dayActivities)===0): ?><div class="dash-chart-no-data">Belum ada data pada periode ini.</div><?php endif; ?>
                                </div>
                                <div class="dash-x-axis" style="--days:<?= $daysInMonth ?>">
                                    <?php for ($day=1;$day<=$daysInMonth;$day++): ?><span><?= $day===1 || $day%5===0 || $day===$daysInMonth ? $day : '' ?></span><?php endfor; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="chart-footnote">Jumlah account dan catatan aktivitas berdasarkan tanggal input WIB.</div>
                <?php endif; ?>
            </article>
            <article class="panel source-panel">
                <div class="panel-heading"><div><h2>Lead Source</h2><p>Sumber account baru · <?= h($monthLabel) ?></p></div></div>
                <div class="donut-wrap">
                    <div class="donut-chart" style="background:<?= h($donutStyle) ?>" aria-label="<?= $leadReady ? h('Total '.$leadTotal.' account baru') : 'Data tidak tersedia' ?>">
                        <div class="donut-center"><span>Total Account</span><b><?= dashboardCount($leadTotal) ?></b></div>
                    </div>
                </div>
                <div class="legend dash-lead-legend">
                    <?php foreach ($leadCounts as $label=>$count): ?>
                        <span><i style="background:<?= h($leadColors[$label]) ?>"></i><?= h($label) ?> <b><?= $leadReady ? dashboardCount($count) : '—' ?></b></span>
                    <?php endforeach; ?>
                </div>
                <div class="chart-footnote"><?= !$leadReady ? 'Data Lead Source belum tersedia.' : ($leadTotal === 0 ? 'Belum ada account baru pada periode ini.' : 'Distribusi sumber Account Management.') ?></div>
            </article>
        </section>

        <section class="dashboard-grid lower-grid">
            <article class="panel pipeline-panel">
                <div class="panel-heading"><div><h2>Sales Pipeline</h2><p>Jumlah Sales Activity per jenis prospek</p></div><span class="panel-tag"><?= dashboardCount($pipelineTotal) ?> prospek</span></div>
                <?php if (!$pipelineReady): ?>
                    <div class="empty-state"><div class="empty-state-icon">↗</div><b>Data pipeline belum dapat dimuat</b><span>Periksa tabel sales_activities.</span></div>
                <?php else: ?>
                    <div class="dashboard-pipeline" aria-label="Jumlah prospek berdasarkan tahapan">
                        <?php foreach ($pipeline as $stage=>$count): ?>
                            <div class="dash-stage-column" title="<?= h($stage . ': ' . $count) ?>">
                                <div class="dash-stage-bar-wrap"><div class="dash-stage-bar" style="height:<?= $count*100/$pipelineMax ?>%;background:<?= h($stageColors[$stage] ?? '#aab0ba') ?>"></div><b><?= dashboardCount($count) ?></b></div>
                                <span><?= h($stage) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="pipeline-note">Sales Activity yang dibuat pada <?= h($monthLabel) ?>, menggunakan tahap prospek saat ini.</div>
                <?php endif; ?>
            </article>
            <article class="panel stage-panel">
                <div class="panel-heading"><div><h2>Opportunities by Stage</h2><p>Distribusi jumlah peluang, bukan nilai penjualan</p></div></div>
                <?php if (!$pipelineReady): ?>
                    <div class="empty-state"><div class="empty-state-icon">↗</div><b>Data peluang belum dapat dimuat</b></div>
                <?php else: ?>
                    <div class="dash-stage-list">
                    <?php foreach ($pipeline as $stage=>$count): $percent = $pipelineTotal ? $count*100/$pipelineTotal : 0; ?>
                        <div class="dash-stage-row"><span><i style="background:<?= h($stageColors[$stage] ?? '#aab0ba') ?>"></i><?= h($stage) ?></span><div class="dash-stage-track"><i style="width:<?= number_format($percent,4,'.','') ?>%;background:<?= h($stageColors[$stage] ?? '#aab0ba') ?>"></i></div><b><?= dashboardCount($count) ?></b><small><?= number_format($percent,1,',','.') ?>%</small></div>
                    <?php endforeach; ?>
                    </div>
                    <div class="chart-footnote">Total <?= dashboardCount($pipelineTotal) ?> Sales Activity · <?= h($monthLabel) ?></div>
                <?php endif; ?>
            </article>
        </section>

        <section class="dashboard-grid activity-grid">
            <article class="panel activity-panel">
                <div class="panel-heading"><div><h2>Recent Sales Activities</h2><p>Aktivitas terbaru · <?= h($monthLabel) ?></p></div><a href="sales-activity.php">Lihat semua <span>→</span></a></div>
                <?php if (!$recentReady || !$recentActivities): ?>
                    <div class="empty-state"><div class="empty-state-icon">◷</div><b><?= $recentReady ? 'Belum ada aktivitas pada periode ini' : 'Data aktivitas belum dapat dimuat' ?></b><span><?= $recentReady ? 'Aktivitas yang ditambahkan akan tampil di sini.' : 'Periksa tabel sales_activity_logs.' ?></span></div>
                <?php else: ?>
                    <div class="dash-recent-list">
                    <?php foreach ($recentActivities as $item): ?>
                        <a class="dash-recent-item" href="detailaktivitas.php?id=<?= (int)$item['activity_id'] ?>">
                            <span class="dash-recent-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="5" y="3" width="14" height="18" rx="2"/><path d="M9 8h6m-6 4h6m-6 4h4"/></svg></span>
                            <div class="dash-recent-info"><b><?= h($item['subject']) ?></b><span><?= h(trim(($item['company_name'] ?? '') . (!empty($item['business_type']) ? ', ' . $item['business_type'] : '')) ?: 'Account tidak tersedia') ?> · <?= h($item['sales_name'] ?? '—') ?></span><small><?= h(dashboardDate($item['created_at'])) ?> · <?= h($item['activity_type']) ?></small></div>
                            <span class="dash-status <?= h(strtolower($item['display_status'])) ?>"><?= h($item['display_status']) ?></span>
                        </a>
                    <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </article>
            <article class="panel top-sales-panel">
                <div class="panel-heading"><div><h2>Top Sales</h2><p>Berdasarkan jumlah customer baru · <?= h($monthLabel) ?></p></div><?php if ($selectedSales===null): ?><span class="panel-tag">Top 5</span><?php endif; ?></div>
                <?php if (!$topReady || !$topSales): ?>
                    <div class="empty-state"><div class="empty-state-icon">♙</div><b><?= $topReady ? 'Belum ada customer baru' : 'Data sales belum dapat dimuat' ?></b><span><?= $topReady ? 'Peringkat dihitung berdasarkan account baru pada periode terpilih.' : 'Periksa tabel users dan accounts.' ?></span></div>
                <?php else: ?>
                    <div class="dash-top-list">
                    <?php foreach ($topSales as $index=>$sales): ?>
                        <div class="dash-top-item">
                            <?php if ($selectedSales===null): ?><span class="dash-rank"><?= $index+1 ?></span><?php endif; ?>
                            <span class="dash-sales-avatar"><?= h(userInitials((string)$sales['sales_name'])) ?></span>
                            <div><b><?= h($sales['sales_name'] ?: '—') ?></b><small>New Customer</small></div>
                            <strong><?= dashboardCount($sales['customer_count']) ?></strong>
                        </div>
                    <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </article>
        </section>

        <footer class="page-footer">
            <span>© <?= h($now->format('Y')) ?> PT ASIATEK INDO MAKMUR. All Rights Reserved.</span>
            <span>AIM PSS <i>•</i> Sales Management System</span>
        </footer>
    </main>
    </div>
</div>
</body>
</html>
