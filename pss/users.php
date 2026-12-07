<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/config/config.php';
$fullName = $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User';
$roleName = $_SESSION['role'] ?? 'User';
$profilePhoto = null;
try {
    $photoStmt = $pdo->prepare('SELECT profile_photo FROM users WHERE id = :id LIMIT 1');
    $photoStmt->execute(['id' => $_SESSION['user_id']]);
    $profilePhoto = $photoStmt->fetchColumn() ?: null;
} catch (Throwable $e) { $profilePhoto = null; }
function userInitials(string $name): string {
    $parts = preg_split('/\\s+/', trim($name));
    return strtoupper(substr($parts[0] ?? 'U', 0, 1) . (count($parts) > 1 ? substr((string) end($parts), 0, 1) : ''));
}
$initials = userInitials((string) $fullName);
$displayRole = ucwords(str_replace(['_', '-'], ' ', (string) $roleName));

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

$role = strtolower((string) ($_SESSION['role'] ?? ''));
if (!in_array($role, ['admin', 'administrator', 'superadmin'], true)) {
    http_response_code(403);
    exit('Akses ditolak. Halaman ini hanya dapat diakses oleh administrator.');
}

if (empty($_SESSION['csrf_users'])) {
    $_SESSION['csrf_users'] = bin2hex(random_bytes(32));
}

$success = '';
$error = '';
$old = [
    'full_name' => '',
    'birth_place' => '',
    'birth_date' => '',
    'phone' => '',
    'employee_id' => '',
    'position' => '',
    'email' => '',
    'username' => ''
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($old as $key => $_) {
        $old[$key] = trim((string) ($_POST[$key] ?? ''));
    }

    $token = (string) ($_POST['csrf_token'] ?? '');
    $password = (string) ($_POST['password'] ?? '');

    if (!hash_equals($_SESSION['csrf_users'], $token)) {
        $error = 'Sesi formulir tidak valid. Muat ulang halaman dan coba kembali.';
    } elseif (
        $old['full_name'] === '' ||
        $old['birth_place'] === '' ||
        $old['birth_date'] === '' ||
        $old['phone'] === '' ||
        $old['employee_id'] === '' ||
        $old['position'] === '' ||
        $old['email'] === '' ||
        $old['username'] === '' ||
        $password === ''
    ) {
        $error = 'Semua kolom wajib diisi.';
    } elseif (!filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
        $error = 'Format email tidak valid.';
    } elseif (!preg_match('/^[A-Za-z0-9._-]{3,100}$/', $old['username'])) {
        $error = 'Username minimal 3 karakter dan hanya boleh berisi huruf, angka, titik, garis bawah, atau strip.';
    } elseif (strlen($password) < 10) {
        $error = 'Password minimal 10 karakter.';
    } elseif (!preg_match('/^[0-9+() .-]{8,20}$/', $old['phone'])) {
        $error = 'Nomor handphone tidak valid. Gunakan 8–20 karakter angka atau simbol +()- dan spasi.';
    } else {
        try {
            $duplicate = $pdo->prepare(
                'SELECT id FROM users
                 WHERE username = :username
                    OR email = :email
                    OR employee_id = :employee_id
                 LIMIT 1'
            );
            $duplicate->execute([
                'username' => $old['username'],
                'email' => $old['email'],
                'employee_id' => $old['employee_id']
            ]);

            if ($duplicate->fetch(PDO::FETCH_ASSOC)) {
                $error = 'Username, email, atau nomor identitas karyawan sudah terdaftar.';
            } else {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $insert = $pdo->prepare(
                    'INSERT INTO users
                    (username, password_hash, full_name, role, is_active,
                     birth_place, birth_date, phone, employee_id, position, email)
                    VALUES
                    (:username, :password_hash, :full_name, :role, 1,
                     :birth_place, :birth_date, :phone, :employee_id, :position, :email)'
                );
                $insert->execute([
                    'username' => $old['username'],
                    'password_hash' => $hash,
                    'full_name' => $old['full_name'],
                    'role' => 'sales',
                    'birth_place' => $old['birth_place'],
                    'birth_date' => $old['birth_date'],
                    'phone' => $old['phone'],
                    'employee_id' => $old['employee_id'],
                    'position' => $old['position'],
                    'email' => $old['email']
                ]);

                $success = 'User baru berhasil ditambahkan dan sudah dapat digunakan untuk login.';
                foreach ($old as $key => $_) {
                    $old[$key] = '';
                }
            }
        } catch (PDOException $e) {
            $error = 'Data gagal disimpan. Pastikan SQL penambahan kolom sudah dijalankan dan tidak ada data duplikat.';
        }
    }
}

$users = [];
try {
    $list = $pdo->query(
        'SELECT id, full_name, username, birth_place, birth_date, phone,
                employee_id, position, email, role, is_active, created_at
         FROM users
         ORDER BY id DESC'
    );
    $users = $list->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $error = $error ?: 'Data user belum dapat ditampilkan. Periksa struktur tabel users.';
}

$totalUsers = count($users);
$activeUsers = count(array_filter($users, static fn($u) => (int) $u['is_active'] === 1));
$showAddForm = ($_SERVER['REQUEST_METHOD'] === 'POST' && $error !== '');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Management | AIM PSS</title>
    <link rel="icon" type="image/png" href="images/favicon.png">
    <link rel="stylesheet" href="css/dashboard.css?v=4.1">
    <link rel="stylesheet" href="css/sidebar.css?v=1.0">
    <link rel="stylesheet" href="css/users.css?v=2.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
</head>
<body>
<div class="app-shell">
    <?php include __DIR__ . '/sidebar.php'; ?>
    <div class="main-area">
        <header class="topbar">
            <div class="topbar-left">
                <button class="menu-toggle" id="menuToggle" type="button" aria-label="Buka menu">☰</button>
                <span class="topbar-section-title">AIM PSS <span>/</span> User Management</span>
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
        <main class="content user-management-content">

            <div class="um-heading">
                <div>
                    <span class="eyebrow">ACCOUNT &amp; ACCESS CONTROL</span>
                    <h1>User Management</h1>
                    <p>Kelola akun pengguna yang memiliki akses ke sistem AIM PSS.</p>
                </div>
                <a class="um-back" href="dashboard.php">← Dashboard</a>
            </div>

            <?php if ($success): ?><div class="um-notice success"><?= h($success) ?></div><?php endif; ?>
            <?php if ($error): ?><div class="um-notice error"><?= h($error) ?></div><?php endif; ?>

            <section class="um-summary">
                <article class="um-summary-card"><span class="um-summary-icon">♙</span><div><small>Total User</small><strong><?= number_format($totalUsers) ?></strong></div></article>
                <article class="um-summary-card"><span class="um-summary-icon">✓</span><div><small>User Aktif</small><strong><?= number_format($activeUsers) ?></strong></div></article>
            </section>

            <div class="um-modal-backdrop" id="addUserPanel"<?= $showAddForm ? '' : ' hidden' ?> role="presentation">
                <section class="um-modal-card" role="dialog" aria-modal="true" aria-labelledby="addUserTitle">
                <div class="um-card-title um-form-heading">
                    <div><span class="um-form-kicker">FORMULIR PENGGUNA</span><h2 id="addUserTitle">Tambah User Baru</h2><p>Lengkapi informasi karyawan untuk membuat akun akses sistem.</p></div>
                    <div class="um-form-heading-actions">
                        <span class="um-required">* Wajib diisi</span>
                        <button type="button" class="um-close-form" id="closeAddUser">Tutup</button>
                    </div>
                </div>
                <form method="post" class="user-form" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_users']) ?>">
                    <div class="um-form-grid">
                        <label>Nama Lengkap <em>*</em><input type="text" name="full_name" maxlength="150" value="<?= h($old['full_name']) ?>" placeholder="Masukkan nama lengkap" required></label>
                        <label>Tempat Lahir <em>*</em><input type="text" name="birth_place" maxlength="100" value="<?= h($old['birth_place']) ?>" placeholder="Contoh: Jakarta" required></label>
                        <label>Tanggal Lahir <em>*</em><input type="date" name="birth_date" value="<?= h($old['birth_date']) ?>" required></label>
                        <label>Nomor Handphone <em>*</em><input type="tel" name="phone" maxlength="20" value="<?= h($old['phone']) ?>" placeholder="Contoh: 081234567890" required></label>
                        <label>Nomor Identitas Karyawan <em>*</em><input type="text" name="employee_id" maxlength="50" value="<?= h($old['employee_id']) ?>" placeholder="Masukkan nomor identitas karyawan" required></label>
                        <label>Jabatan <em>*</em><input type="text" name="position" maxlength="100" value="<?= h($old['position']) ?>" placeholder="Contoh: Sales Executive" required></label>
                        <label>Email <em>*</em><input type="email" name="email" maxlength="150" value="<?= h($old['email']) ?>" placeholder="nama@perusahaan.com" required></label>
                        <label>Username Login <em>*</em><input type="text" name="username" maxlength="100" value="<?= h($old['username']) ?>" placeholder="Username untuk login" required></label>
                        <label class="um-full">Password <em>*</em><input type="password" name="password" minlength="10" maxlength="72" placeholder="Minimal 10 karakter" autocomplete="new-password" required><small>Password akan disimpan dalam bentuk hash, bukan teks biasa.</small></label>
                    </div>
                    <div class="um-actions"><span>Akun baru akan dibuat dengan status aktif dan akses standar Sales.</span><button type="submit" class="um-primary">＋ Tambahkan User</button></div>
                </form>
                </section>
            </div>

            <section class="um-card">
                <div class="um-card-title um-list-heading">
                    <div><h2>Daftar Pengguna</h2><p>Daftar akun yang sudah terdaftar di AIM PSS.</p></div>
                    <div class="um-list-actions">
                        <span class="um-count"><?= number_format($totalUsers) ?> pengguna</span>
                        <button type="button" class="um-primary um-add-toggle" id="toggleAddUser"
                                aria-expanded="<?= $showAddForm ? 'true' : 'false' ?>"
                                aria-controls="addUserPanel">
                            <span class="um-toggle-icon">＋</span> Tambah User Baru
                        </button>
                    </div>
                </div>
                <div class="um-table-wrap">
                    <table class="um-table">
                        <thead><tr><th>Nama &amp; Username</th><th>No. Identitas</th><th>Jabatan</th><th>Kontak</th><th>Role Sistem</th><th>Status</th></tr></thead>
                        <tbody>
                        <?php if (!$users): ?>
                            <tr><td colspan="6" class="um-empty">Belum ada data pengguna.</td></tr>
                        <?php else: ?>
                            <?php foreach ($users as $u): ?>
                                <tr>
                                    <td><b><?= h($u['full_name']) ?></b><small>@<?= h($u['username']) ?></small></td>
                                    <td><?= h($u['employee_id'] ?: '-') ?></td>
                                    <td><?= h($u['position'] ?: '-') ?></td>
                                    <td><?= h($u['phone'] ?: '-') ?><small><?= h($u['email'] ?: '') ?></small></td>
                                    <td><span class="um-role"><?= h(ucwords((string) $u['role'])) ?></span></td>
                                    <td><span class="um-status <?= (int) $u['is_active'] === 1 ? 'active' : 'inactive' ?>"><?= (int) $u['is_active'] === 1 ? 'Aktif' : 'Nonaktif' ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
            <p class="um-footnote">Catatan: pembuatan akun dari halaman ini memberikan role sistem Sales. Pengaturan hak akses administrator tetap dibatasi untuk akun administrator.</p>
        
        </main>
    </div>
</div>
<div class="mobile-overlay" id="mobileOverlay"></div>
<script src="js/sidebar.js?v=1.0" defer></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const modal = document.getElementById('addUserPanel');
    const openButton = document.getElementById('toggleAddUser');
    const closeButton = document.getElementById('closeAddUser');
    const dialog = modal ? modal.querySelector('.um-modal-card') : null;
    if (!modal || !openButton || !dialog) return;

    function openModal() {
        modal.hidden = false;
        document.body.classList.add('um-modal-open');
        openButton.setAttribute('aria-expanded', 'true');
        const firstInput = modal.querySelector('input:not([type="hidden"])');
        if (firstInput) firstInput.focus();
    }

    function closeModal() {
        modal.hidden = true;
        document.body.classList.remove('um-modal-open');
        openButton.setAttribute('aria-expanded', 'false');
        openButton.focus();
    }

    openButton.addEventListener('click', openModal);
    if (closeButton) closeButton.addEventListener('click', closeModal);

    modal.addEventListener('click', function (event) {
        if (event.target === modal) closeModal();
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !modal.hidden) closeModal();
    });
});
</script>

</body>
</html>
