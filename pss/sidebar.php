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

// Profile dropdown/modal: seluruh proses dijalankan langsung dari shared sidebar.
require_once __DIR__ . '/config/config.php';
// Gunakan koneksi PDO yang sudah disediakan konfigurasi aplikasi.
$aimDb = $pdo ?? $GLOBALS['pdo'] ?? null;
if (!($aimDb instanceof PDO)) {
    foreach ([$conn ?? null, $db ?? null, $connection ?? null] as $candidate) {
        if ($candidate instanceof PDO) { $aimDb = $candidate; break; }
    }
}
if (empty($_SESSION['csrf_profile'])) {
    $_SESSION['csrf_profile'] = bin2hex(random_bytes(32));
}
$aimProfileMessage = '';
$aimProfileError = '';
$aimProfileId = (int)($_SESSION['user_id'] ?? 0);
$aimProfileUser = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['aim_profile_action'])) {
    $token = (string)($_POST['csrf_token'] ?? '');
    if (!($aimDb instanceof PDO) || $aimProfileId < 1 || !hash_equals($_SESSION['csrf_profile'], $token)) {
        $aimProfileError = 'Sesi tidak valid. Silakan muat ulang halaman dan coba kembali.';
    } else {
        $profileAction = (string)$_POST['aim_profile_action'];
        $aimStage = 'database';
        $aimNewFile = null;
        try {
            $aimDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            if ($profileAction === 'change_password') {
                $q = $aimDb->prepare('SELECT password_hash FROM users WHERE id = :id LIMIT 1');
                $q->execute(['id' => $aimProfileId]);
                $hash = (string)$q->fetchColumn();
                $current = (string)($_POST['current_password'] ?? '');
                $new = (string)($_POST['new_password'] ?? '');
                $confirm = (string)($_POST['confirm_password'] ?? '');
                if (!$hash || !password_verify($current, $hash)) {
                    $aimProfileError = 'Password saat ini tidak sesuai.';
                } elseif (strlen($new) < 10) {
                    $aimProfileError = 'Password baru minimal 10 karakter.';
                } elseif ($new !== $confirm) {
                    $aimProfileError = 'Konfirmasi password baru tidak sama.';
                } elseif ($new === $current) {
                    $aimProfileError = 'Password baru harus berbeda dari password saat ini.';
                } else {
                    $q = $aimDb->prepare('UPDATE users SET password_hash = :hash WHERE id = :id');
                    $q->execute(['hash' => password_hash($new, PASSWORD_DEFAULT), 'id' => $aimProfileId]);
                    $aimProfileMessage = 'Password berhasil diperbarui.';
                }
            } elseif ($profileAction === 'upload_photo') {
                if (empty($_FILES['profile_photo']) || $_FILES['profile_photo']['error'] !== UPLOAD_ERR_OK) {
                    $aimProfileError = 'Pilih foto terlebih dahulu dan pastikan proses upload berhasil.';
                } elseif ((int)$_FILES['profile_photo']['size'] > 2 * 1024 * 1024) {
                    $aimProfileError = 'Ukuran foto maksimal 2 MB.';
                } else {
                    $tmp = $_FILES['profile_photo']['tmp_name'];
                    $aimStage = 'image';
                    $imageInfo = @getimagesize($tmp);
                    $mime = $imageInfo['mime'] ?? ''; 
                    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                    if (!isset($allowed[$mime]) || $imageInfo === false) {
                        $aimProfileError = 'Format foto harus JPG, PNG, atau WEBP.';
                    } else {
                        $aimStage = 'folder';
                        $dir = __DIR__ . '/uploads/profiles';
                        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                            $aimProfileError = 'Folder foto tidak dapat dibuat. Periksa izin folder hosting.';
                        } else {
                            $aimStage = 'database';
                            $q = $aimDb->prepare('SELECT profile_photo FROM users WHERE id = :id LIMIT 1');
                            $q->execute(['id' => $aimProfileId]);
                            $oldPhoto = (string)$q->fetchColumn();
                            $filename = 'user_' . $aimProfileId . '_' . bin2hex(random_bytes(8)) . '.' . $allowed[$mime];
                            $aimStage = 'folder';
                            if (!is_writable($dir)) {
                                throw new RuntimeException('Upload directory is not writable');
                            }
                            if (move_uploaded_file($tmp, $dir . '/' . $filename)) {
                                $aimNewFile = $dir . '/' . $filename;
                                $aimStage = 'database';
                                $photoPath = 'uploads/profiles/' . $filename;
                                $q = $aimDb->prepare('UPDATE users SET profile_photo = :photo WHERE id = :id');
                                $q->execute(['photo' => $photoPath, 'id' => $aimProfileId]);
                                $aimNewFile = null;
                                if ($oldPhoto !== '' && strpos($oldPhoto, 'uploads/profiles/') === 0) {
                                    $oldFile = __DIR__ . '/' . $oldPhoto;
                                    if (is_file($oldFile) && realpath(dirname($oldFile)) === realpath($dir)) @unlink($oldFile);
                                }
                                $aimProfileMessage = 'Foto profil berhasil diperbarui.';
                            } else {
                                $aimProfileError = 'Foto gagal disimpan. Silakan coba kembali.';
                            }
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('AIM profile update: ' . $e->getMessage());
            if ($aimNewFile !== null && is_file($aimNewFile)) @unlink($aimNewFile);
            $sqlState = $e instanceof PDOException ? (string)$e->getCode() : '';
            if ($sqlState === '42S22') {
                $aimProfileError = $profileAction === 'upload_photo'
                    ? 'Kolom profile_photo tidak ditemukan. Periksa struktur tabel users.'
                    : 'Kolom password_hash tidak ditemukan. Sesuaikan dengan kolom password pada sistem login.';
            } elseif ($aimStage === 'folder') {
                $aimProfileError = 'Folder uploads/profiles tidak dapat ditulis. Periksa kepemilikan dan izin folder hosting.';
            } elseif ($aimStage === 'image') {
                $aimProfileError = 'Foto tidak dapat dibaca oleh PHP. Periksa format file dan konfigurasi PHP.';
            } else {
                $aimProfileError = 'Pembaruan profil gagal pada database. Periksa PHP error log (AIM profile update).';
            }
        }
    }
}

$aimProfileLoadError = '';
try {
    if (!($aimDb instanceof PDO)) {
        throw new RuntimeException('Koneksi PDO tidak ditemukan pada config/config.php.');
    }
    if ($aimProfileId < 1) {
        $aimProfileLoadError = 'Sesi pengguna tidak ditemukan. Silakan login ulang.';
    } else {
        // Hindari kegagalan SELECT akibat kolom profil opsional yang belum tersedia.
        $q = $aimDb->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
        if (!$q || !$q->execute(['id' => $aimProfileId])) {
            throw new RuntimeException('Query users gagal dijalankan.');
        }
        $aimProfileUser = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        if (!$aimProfileUser) {
            $aimProfileLoadError = 'Akun pengguna tidak ditemukan. Silakan login ulang.';
        } else {
            $aimProfileUser = array_intersect_key($aimProfileUser, array_flip([
                'id', 'full_name', 'username', 'birth_place', 'birth_date',
                'phone', 'employee_id', 'position', 'email', 'role', 'profile_photo'
            ]));
            $aimProfileUser += array_fill_keys(['full_name', 'username', 'role', 'profile_photo'], '');
        }
    }
} catch (Throwable $e) {
    error_log('AIM profile load: ' . $e->getMessage());
    $aimProfileLoadError = 'Data profil gagal dimuat. Hubungi administrator untuk memeriksa koneksi database.';
}

// The browser can use clean URLs or legacy .php URLs.
$aimRequestPath = parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
$currentPage = basename(rtrim((string)$aimRequestPath, '/'));
if ($currentPage === '' || $currentPage === 'pss') {
    $currentPage = basename((string)($_SERVER['SCRIPT_NAME'] ?? $_SERVER['PHP_SELF'] ?? ''));
}
// Keep the original .php keys for active sidebar and breadcrumb mapping.
if ($currentPage !== '' && !preg_match('/\.php$/i', $currentPage)) {
    $currentPage .= '.php';
}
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
        <a class="nav-link<?= aim_sidebar_active($currentPage, ['dashboard.php']) ?>" href="/pss/dashboard">
            <span class="nav-icon">
                <svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg>
            </span>
            <span>Dashboard</span>
        </a>

        <a class="nav-link<?= aim_sidebar_active($currentPage, ['sales-activity.php', 'sales_activity.php', 'detailaktivitas.php']) ?>" href="/pss/sales-activity">
            <span class="nav-icon"><svg viewBox="0 0 24 24"><path d="M4 19V5m0 14h16M7 15l4-4 3 2 5-6"/></svg></span>
            <span>Sales Activity</span>
        </a>

        <a class="nav-link<?= aim_sidebar_active($currentPage, ['accounts.php', 'account-management.php', 'account_management.php', 'accountmanagement.php']) ?>" href="/pss/accounts">
            <span class="nav-icon"><svg viewBox="0 0 24 24"><path d="M3 21h18M5 21V7l7-4 7 4v14M9 10h.01M15 10h.01M9 14h.01M15 14h.01M10 21v-4h4v4"/></svg></span>
            <span>Account Management</span>
        </a>

        <a class="nav-link<?= aim_sidebar_active($currentPage, ['sales-pipeline.php', 'sales_pipeline.php']) ?>" href="/pss/sales-pipeline">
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
            <a class="nav-link<?= aim_sidebar_active($currentPage, ['users.php']) ?>" href="/pss/users">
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

        <a class="logout-link" href="/pss/logout" onclick="return confirm('Apakah Anda yakin ingin keluar?')">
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
    'sales-activity.php' => 'Sales Activity',
    'sales_activity.php' => 'Sales Activity',
    'detailaktivitas.php' => 'Sales Activity',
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
if ($aimProfileUser) {
    $aimTopbarName = (string)($aimProfileUser['full_name'] ?: ($aimProfileUser['username'] ?: $aimTopbarName));
    $aimTopbarRole = $aimProfileUser['role'] ? ucwords(str_replace(['_', '-'], ' ', (string)$aimProfileUser['role'])) : $aimTopbarRole;
    $aimTopbarPhoto = $aimProfileUser['profile_photo'] ?: null;
    $aimTopbarInitials = '';
}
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
            <?php
            $aimNoticeItems = [];
            $aimNoticeUnread = 0;
            $aimNoticeError = '';
            if (empty($_SESSION['csrf_notice'])) $_SESSION['csrf_notice'] = bin2hex(random_bytes(32));
            try {
                if (!($aimDb instanceof PDO) || $aimProfileId < 1) throw new RuntimeException('Session or PDO unavailable');
                require_once __DIR__ . '/notification_helper.php';
                $aimDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                if ($aimProfileMessage !== '') aim_notify($aimDb, $aimProfileId, 'Pengaturan akun', $aimProfileMessage, 'success');
                $q = $aimDb->prepare('SELECT id,title,message,type,created_at AS time,read_at IS NOT NULL AS `read` FROM notifications WHERE user_id=? ORDER BY (read_at IS NULL) DESC,id DESC LIMIT 100');
                $q->execute([$aimProfileId]);
                $aimNoticeItems = $q->fetchAll(PDO::FETCH_ASSOC);
                $q = $aimDb->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND read_at IS NULL');
                $q->execute([$aimProfileId]);
                $aimNoticeUnread = (int)$q->fetchColumn();
            } catch (Throwable $e) {
                error_log('AIM notification load: ' . $e->getMessage());
                $aimNoticeError = 'Notifikasi belum dapat dimuat. Periksa konfigurasi database.';
            }
            ?>
            <details class="aim-notice" id="aimNotice">
                <summary class="icon-button notification-button" id="aimNoticeOpen" aria-label="Notifikasi" aria-controls="aimNoticePanel">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg>
                    <span class="aim-notice-badge" id="aimNoticeBadge" <?= $aimNoticeUnread ? '' : 'hidden' ?>><?= min(99, $aimNoticeUnread) ?><?= $aimNoticeUnread > 99 ? '+' : '' ?></span>
                </summary>
                <section class="aim-notice-panel" id="aimNoticePanel" aria-labelledby="aimNoticeTitle">
                    <div class="aim-notice-header">
                        <div><span class="aim-notice-kicker">AIM PSS / ACTIVITY CENTER</span><h2 id="aimNoticeTitle">Notifikasi</h2><p>Informasi dan aktivitas terbaru Anda.</p></div>
                        <button type="button" class="aim-notice-close" id="aimNoticeClose" onclick="this.closest('details').open=false" aria-label="Tutup notifikasi">&times;</button>
                    </div>
                    <div class="aim-notice-toolbar">
                        <div class="aim-notice-filters" role="group" aria-label="Filter notifikasi">
                            <button type="button" data-notice-filter="all" aria-pressed="true">Semua</button>
                            <button type="button" data-notice-filter="unread" aria-pressed="false">Belum dibaca <span id="aimNoticeCount"><?= $aimNoticeUnread ?></span></button>
                        </div>
                        <button type="button" id="aimNoticeReadAll" class="aim-notice-readall">Tandai semua dibaca</button>
                    </div>
                    <div id="aimNoticeStatus" role="status" style="padding:8px 16px;color:#a3312b" <?= $aimNoticeError ? '' : 'hidden' ?>><?= aim_topbar_escape($aimNoticeError) ?></div>
                    <div class="aim-notice-list">
                        <?php foreach ($aimNoticeItems as $notice):
                            $type = in_array($notice['type'] ?? '', ['success', 'warning', 'info'], true) ? $notice['type'] : 'info'; ?>
                            <button type="button" class="aim-notice-item" data-id="<?= (int)$notice['id'] ?>" data-unread="<?= empty($notice['read']) ? '1' : '0' ?>">
                                <span class="aim-notice-symbol <?= $type ?>" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><?php if ($type === 'success'): ?><path d="m8 12 3 3 5-6"/><?php elseif ($type === 'warning'): ?><path d="M12 7v6m0 4h.01"/><?php else: ?><path d="M12 11v6m0-10h.01"/><?php endif; ?></svg></span>
                                <span class="aim-notice-copy"><strong><?= aim_topbar_escape($notice['title'] ?? 'Notifikasi') ?></strong><span><?= aim_topbar_escape($notice['message'] ?? '') ?></span><small><?= aim_topbar_escape($notice['time'] ?? '') ?></small></span>
                                <span class="aim-notice-dot" aria-hidden="true"></span>
                            </button>
                        <?php endforeach; ?>
                        <div class="aim-notice-empty" id="aimNoticeEmpty" <?= $aimNoticeItems ? 'hidden' : '' ?>>
                            <span class="aim-notice-empty-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg></span>
                            <strong id="aimNoticeEmptyTitle">Belum ada notifikasi</strong><p>Informasi terbaru akan muncul di sini.</p>
                        </div>
                    </div>
                    <div class="aim-notice-footer"><span class="aim-notice-footer-dot"></span> AIM PSS &middot; Notification Center</div>
                </section>
            </details>
            <span class="topbar-divider"></span>
            <button class="profile profile-link" id="aimProfileOpen" type="button" title="Lihat detail profil dan pengaturan akun">
                <div class="avatar">
                    <?php if ($aimTopbarPhoto): ?>
                        <img src="<?= aim_topbar_escape($aimTopbarPhoto) ?>" alt="Foto profil">
                    <?php else: ?>
                        <?= aim_topbar_escape($aimTopbarInitials) ?>
                    <?php endif; ?>
                </div>
                <div class="profile-info"><b><?= aim_topbar_escape($aimTopbarName) ?></b><span><?= aim_topbar_escape($aimTopbarRole) ?></span></div>
                <span class="profile-chevron">⌄</span>
            </button>
        </div>
    </header>

    <div class="aim-profile-backdrop" id="aimProfileModal" hidden>
      <section class="aim-profile-dialog" role="dialog" aria-modal="true" aria-labelledby="aimProfileTitle">
        <div class="aim-profile-heading">
          <div><span>ACCOUNT SETTINGS</span><h2 id="aimProfileTitle">Profile Saya</h2><p>Detail akun dan pengaturan keamanan Anda.</p></div>
          <button type="button" class="aim-profile-close" id="aimProfileClose" aria-label="Tutup">&times;</button>
        </div>
        <?php if ($aimProfileMessage): ?><div class="aim-profile-alert success"><?= aim_topbar_escape($aimProfileMessage) ?></div><?php endif; ?>
        <?php if ($aimProfileError): ?><div class="aim-profile-alert error"><?= aim_topbar_escape($aimProfileError) ?></div><?php endif; ?>
        <?php if ($aimProfileUser): ?>
        <div class="aim-profile-summary">
          <div class="aim-profile-large-avatar">
            <?php if (!empty($aimProfileUser['profile_photo'])): ?><img src="<?= aim_topbar_escape($aimProfileUser['profile_photo']) ?>?v=<?= (int)@filemtime(__DIR__ . '/' . $aimProfileUser['profile_photo']) ?>" alt="Foto profil">
            <?php else: ?><?= aim_topbar_escape($aimTopbarInitials) ?><?php endif; ?>
          </div>
          <div><strong><?= aim_topbar_escape($aimProfileUser['full_name'] ?: $aimProfileUser['username']) ?></strong><span>@<?= aim_topbar_escape($aimProfileUser['username']) ?> · <?= aim_topbar_escape(ucwords(str_replace(['_', '-'], ' ', (string)$aimProfileUser['role']))) ?></span></div>
        </div>
        <div class="aim-profile-section-title">Detail Profile</div>
        <div class="aim-profile-details">
          <?php
          $profileDetails = [
            'Nama Lengkap' => $aimProfileUser['full_name'] ?? '',
            'Username' => $aimProfileUser['username'] ?? '',
            'Email' => $aimProfileUser['email'] ?? '',
            'Nomor Handphone' => $aimProfileUser['phone'] ?? '',
            'Nomor Identitas Karyawan' => $aimProfileUser['employee_id'] ?? '',
            'Jabatan' => $aimProfileUser['position'] ?? '',
            'Tempat, Tanggal Lahir' => trim((string)($aimProfileUser['birth_place'] ?? '') . (!empty($aimProfileUser['birth_date']) ? ', ' . date('d-m-Y', strtotime($aimProfileUser['birth_date'])) : '')),
            'Role Sistem' => ucwords(str_replace(['_', '-'], ' ', (string)($aimProfileUser['role'] ?? ''))),
          ];
          foreach ($profileDetails as $label => $value): ?>
            <div><small><?= aim_topbar_escape($label) ?></small><strong><?= aim_topbar_escape($value !== '' ? $value : '-') ?></strong></div>
          <?php endforeach; ?>
        </div>
        <div class="aim-profile-forms">
          <form method="post" enctype="multipart/form-data" class="aim-profile-form">
            <h3>Foto Profile</h3><p>Ganti foto yang tampil di topbar. JPG, PNG, WEBP · Maksimal 2 MB.</p>
            <input type="hidden" name="csrf_token" value="<?= aim_topbar_escape($_SESSION['csrf_profile']) ?>">
            <input type="hidden" name="aim_profile_action" value="upload_photo">
            <input type="file" name="profile_photo" accept="image/jpeg,image/png,image/webp" required>
            <button type="submit">Upload Foto</button>
          </form>
          <form method="post" class="aim-profile-form" autocomplete="off">
            <h3>Change Password</h3><p>Masukkan password saat ini untuk mengubah password akun.</p>
            <input type="hidden" name="csrf_token" value="<?= aim_topbar_escape($_SESSION['csrf_profile']) ?>">
            <input type="hidden" name="aim_profile_action" value="change_password">
            <label>Password Saat Ini<input type="password" name="current_password" autocomplete="current-password" required></label>
            <label>Password Baru<input type="password" name="new_password" minlength="10" maxlength="72" autocomplete="new-password" required><small>Minimal 10 karakter.</small></label>
            <label>Konfirmasi Password Baru<input type="password" name="confirm_password" minlength="10" maxlength="72" autocomplete="new-password" required></label>
            <button type="submit">Simpan Password</button>
          </form>
        </div>
        <?php else: ?><div class="aim-profile-alert error"><?= aim_topbar_escape($aimProfileLoadError ?: 'Data profil belum dapat dimuat.') ?></div><?php endif; ?>
      </section>
    </div>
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
        if (event.key === 'Escape') { closeSidebar(); closeProfile(); }
    });

    const noticeRoot = document.getElementById('aimNotice');
    const noticeOpen = document.getElementById('aimNoticeOpen');
    const noticePanel = document.getElementById('aimNoticePanel');
    const noticeClose = document.getElementById('aimNoticeClose');
    if (noticeRoot && noticeOpen && noticePanel && noticeClose) {
    const noticeItems = Array.from(noticeRoot.querySelectorAll('.aim-notice-item'));
    const noticeFilters = Array.from(noticeRoot.querySelectorAll('[data-notice-filter]'));
    const noticeReadAll = document.getElementById('aimNoticeReadAll');
    let noticeFilter = 'all';
    let totalUnread = <?= (int)$aimNoticeUnread ?>;
    let noticeBusy = false;
    function refreshNotices() {
        const count = totalUnread;
        const badge = document.getElementById('aimNoticeBadge');
        badge.hidden = count === 0;
        badge.textContent = count > 99 ? '99+' : String(count);
        noticeOpen.setAttribute('aria-label', 'Notifikasi, ' + count + ' belum dibaca');
        document.getElementById('aimNoticeCount').textContent = count;
        noticeReadAll.disabled = count === 0 || noticeBusy;
        noticeItems.forEach(item => { item.hidden = noticeFilter === 'unread' && item.dataset.unread !== '1'; });
        document.getElementById('aimNoticeEmpty').hidden = noticeItems.some(item => !item.hidden);
        document.getElementById('aimNoticeEmptyTitle').textContent = noticeFilter === 'unread' ? 'Tidak ada notifikasi belum dibaca' : 'Belum ada notifikasi';
        noticeFilters.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.noticeFilter === noticeFilter)));
    }
    function closeNotices(restoreFocus = false) {
        noticeRoot.open = false;
        if (restoreFocus) noticeOpen.focus();
    }
    noticeClose.addEventListener('click', () => closeNotices(true));
    noticeFilters.forEach(button => button.addEventListener('click', () => { noticeFilter = button.dataset.noticeFilter; refreshNotices(); }));
    async function saveNotice(action, item = null) {
        if (noticeBusy || (item && item.dataset.unread !== '1')) return;
        noticeBusy = true; refreshNotices();
        const status = document.getElementById('aimNoticeStatus');
        try {
            const body = new URLSearchParams({action, csrf_token: <?= json_encode($_SESSION['csrf_notice']) ?>, id: item ? item.dataset.id : ''});
            const response = await fetch('api/notification_api.php', {method:'POST', body, credentials:'same-origin'});
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error('Save failed');
            totalUnread = data.unread;
            if (item) item.dataset.unread = '0';
            else noticeItems.forEach(n => n.dataset.unread = '0');
            status.hidden = true;
        } catch (e) { status.textContent = 'Status belum berhasil disimpan. Silakan coba lagi.'; status.hidden = false; }
        finally { noticeBusy = false; refreshNotices(); }
    }
    noticeItems.forEach(item => item.addEventListener('click', () => saveNotice('read', item)));
    noticeReadAll.addEventListener('click', () => saveNotice('read_all'));
    document.addEventListener('click', event => { if (!noticeRoot.contains(event.target)) closeNotices(); });
    document.addEventListener('keydown', event => { if (event.key === 'Escape' && noticeRoot.open) closeNotices(true); });
    refreshNotices();
    }

    const profileModal = document.getElementById('aimProfileModal');
    const profileOpen = document.getElementById('aimProfileOpen');
    const profileClose = document.getElementById('aimProfileClose');
    function openProfile() { if (profileModal) { profileModal.hidden = false; document.body.classList.add('aim-profile-open'); } }
    function closeProfile() { if (profileModal) { profileModal.hidden = true; document.body.classList.remove('aim-profile-open'); } }
    if (profileOpen) profileOpen.addEventListener('click', openProfile);
    if (profileClose) profileClose.addEventListener('click', closeProfile);
    if (profileModal) profileModal.addEventListener('click', function(e) { if (e.target === profileModal) closeProfile(); });
    if (profileModal && <?= json_encode((bool)($aimProfileMessage || $aimProfileError)) ?>) openProfile();
})();
</script>

