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
$isAdmin = in_array($role, ['admin', 'administrator', 'superadmin'], true);
if (!$isAdmin) {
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
    $action = (string)($_POST['form_action'] ?? 'create');
    if ($action === 'update') {
        $id = (int)($_POST['user_id'] ?? 0);
        $edit = [];
        foreach (['full_name','birth_place','birth_date','phone','employee_id','position','email','username'] as $key) {
            $edit[$key] = trim((string)($_POST[$key] ?? ''));
        }
        $newPassword = (string)($_POST['password'] ?? '');
        $token = (string)($_POST['csrf_token'] ?? '');
        if (!hash_equals($_SESSION['csrf_users'], $token)) {
            $error = 'Sesi formulir tidak valid. Muat ulang halaman dan coba kembali.';
        } elseif ($id < 1 || in_array('', $edit, true)) {
            $error = 'Semua kolom wajib diisi.';
        } elseif (!filter_var($edit['email'], FILTER_VALIDATE_EMAIL)) {
            $error = 'Format email tidak valid.';
        } elseif (!preg_match('/^[A-Za-z0-9._-]{3,100}$/', $edit['username'])) {
            $error = 'Format username tidak valid.';
        } elseif (!preg_match('/^[0-9+() .-]{8,20}$/', $edit['phone'])) {
            $error = 'Nomor handphone tidak valid.';
        } elseif ($newPassword !== '' && strlen($newPassword) < 10) {
            $error = 'Password baru minimal 10 karakter.';
        } else {
            try {
                $dup = $pdo->prepare('SELECT id FROM users WHERE (username=:username OR email=:email OR employee_id=:employee_id) AND id<>:id LIMIT 1');
                $dup->execute(['username'=>$edit['username'],'email'=>$edit['email'],'employee_id'=>$edit['employee_id'],'id'=>$id]);
                if ($dup->fetchColumn()) {
                    $error = 'Username, email, atau nomor identitas sudah digunakan user lain.';
                } else {
                    $sql = 'UPDATE users SET full_name=:full_name, birth_place=:birth_place, birth_date=:birth_date, phone=:phone, employee_id=:employee_id, position=:position, email=:email, username=:username';
                    $params = $edit + ['id'=>$id];
                    if ($newPassword !== '') {
                        $sql .= ', password_hash=:password_hash';
                        $params['password_hash'] = password_hash($newPassword, PASSWORD_DEFAULT);
                    }
                    $sql .= ' WHERE id=:id';
                    $upd = $pdo->prepare($sql);
                    $upd->execute($params);
                    $success = 'Data pengguna berhasil diperbarui.';
                }
            } catch (PDOException $e) {
                $error = 'Data pengguna gagal diperbarui. Periksa kembali data dan struktur database.';
            }
        }
    } else {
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
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Management | AIM PSS</title>
    <link rel="icon" type="image/png" href="images/favicon.png">
    <link rel="stylesheet" href="css/dashboard.css?v=4.1">
    <link rel="stylesheet" href="css/users.css?v=3.0">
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
            <a class="nav-link" href="dashboard.php">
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
                <a class="nav-link active" href="users.php"><span class="nav-icon"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="3"/><path d="M3 20v-1a6 6 0 0 1 12 0v1M16 8h5M18.5 5.5v5M17 15h4"/></svg></span><span>User Management</span></a>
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

            <section class="um-card um-list-card">
                <div class="um-card-title um-list-heading">
                    <div><h2>Tambah User Baru</h2><p>Buat akun akses baru untuk karyawan AIM.</p></div>
                    <button type="button" class="um-primary um-add-toggle" id="openCreateModal">＋ Tambah User</button>
                </div>
            </section>

            <div class="um-modal-backdrop" id="createModal" hidden>
                <section class="um-modal-card" role="dialog" aria-modal="true" aria-labelledby="createModalTitle">
                    <div class="um-card-title um-form-heading">
                        <div><span class="um-form-kicker">NEW ACCOUNT</span><h2 id="createModalTitle">Tambah User Baru</h2><p>Isi informasi karyawan untuk membuat akun sistem.</p></div>
                        <button type="button" class="um-close-form js-close-modal">Tutup ✕</button>
                    </div>
                    <form method="post" class="user-form" autocomplete="off">
                        <input type="hidden" name="form_action" value="create">
                        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_users']) ?>">
                        <div class="um-form-grid">
                            <label>Nama Lengkap <em>*</em><input type="text" name="full_name" maxlength="150" value="<?= h($old['full_name']) ?>" placeholder="Masukkan nama lengkap" required></label>
                            <label>Tempat Lahir <em>*</em><input type="text" name="birth_place" maxlength="100" value="<?= h($old['birth_place']) ?>" placeholder="Contoh: Jakarta" required></label>
                            <label>Tanggal Lahir <em>*</em><input type="date" name="birth_date" value="<?= h($old['birth_date']) ?>" required></label>
                            <label>Nomor Handphone <em>*</em><input type="tel" name="phone" maxlength="20" value="<?= h($old['phone']) ?>" placeholder="Contoh: 081234567890" required></label>
                            <label>Nomor Identitas Karyawan <em>*</em><input type="text" name="employee_id" maxlength="50" value="<?= h($old['employee_id']) ?>" placeholder="Nomor identitas karyawan" required></label>
                            <label>Jabatan <em>*</em><input type="text" name="position" maxlength="100" value="<?= h($old['position']) ?>" placeholder="Contoh: Sales Executive" required></label>
                            <label>Email <em>*</em><input type="email" name="email" maxlength="150" value="<?= h($old['email']) ?>" placeholder="nama@perusahaan.com" required></label>
                            <label>Username Login <em>*</em><input type="text" name="username" maxlength="100" value="<?= h($old['username']) ?>" placeholder="Username untuk login" required></label>
                            <label class="um-full">Password <em>*</em><input type="password" name="password" minlength="10" maxlength="72" placeholder="Minimal 10 karakter" autocomplete="new-password" required><small>Password disimpan dalam bentuk hash.</small></label>
                        </div>
                        <div class="um-actions"><span>Akun baru otomatis aktif dengan role Sales.</span><button type="submit" class="um-primary">Simpan User</button></div>
                    </form>
                </section>
            </div>
            <section class="um-card">
                <div class="um-card-title">
                    <div><h2>Daftar Pengguna</h2><p>Daftar akun yang sudah terdaftar di AIM PSS.</p></div>
                    <span class="um-count"><?= number_format($totalUsers) ?> pengguna</span>
                </div>
                <div class="um-table-wrap">
                    <table class="um-table">
                        <thead><tr><th>Nama &amp; Username</th><th>No. Identitas</th><th>Jabatan</th><th>Kontak</th><th>Role Sistem</th><th>Status</th><th class="um-action-head">Aksi</th></tr></thead>
                        <tbody>
                        <?php if (!$users): ?>
                            <tr><td colspan="7" class="um-empty">Belum ada data pengguna.</td></tr>
                        <?php else: ?>
                            <?php foreach ($users as $u): ?>
                                <tr>
                                    <td><b><?= h($u['full_name']) ?></b><small>@<?= h($u['username']) ?></small></td>
                                    <td><?= h($u['employee_id'] ?: '-') ?></td>
                                    <td><?= h($u['position'] ?: '-') ?></td>
                                    <td><?= h($u['phone'] ?: '-') ?><small><?= h($u['email'] ?: '') ?></small></td>
                                    <td><span class="um-role"><?= h(ucwords((string) $u['role'])) ?></span></td>
                                    <td><span class="um-status <?= (int) $u['is_active'] === 1 ? 'active' : 'inactive' ?>"><?= (int) $u['is_active'] === 1 ? 'Aktif' : 'Nonaktif' ?></span></td>
                                    <td class="um-action-cell">
                                        <div class="um-row-actions">
                                            <button type="button" class="um-action-btn detail js-detail-user"
                                                data-user='<?= h(json_encode($u, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG)) ?>'>Detail</button>
                                            <button type="button" class="um-action-btn edit js-edit-user"
                                                data-user='<?= h(json_encode($u, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG)) ?>'>Edit</button>
                                        </div>
                                    </td>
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

<div class="um-modal-backdrop" id="detailModal" hidden>
    <section class="um-modal-card um-detail-modal" role="dialog" aria-modal="true" aria-labelledby="detailModalTitle">
        <div class="um-card-title um-form-heading">
            <div><span class="um-form-kicker">USER PROFILE</span><h2 id="detailModalTitle">Detail Pengguna</h2><p>Informasi akun dan data karyawan.</p></div>
            <button type="button" class="um-close-form js-close-modal">Tutup ✕</button>
        </div>
        <div class="um-detail-grid" id="detailContent"></div>
        <div class="um-actions"><span>Detail akun pengguna AIM PSS.</span><button type="button" class="um-primary js-close-modal">Selesai</button></div>
    </section>
</div>

<div class="um-modal-backdrop" id="editModal" hidden>
    <section class="um-modal-card" role="dialog" aria-modal="true" aria-labelledby="editModalTitle">
        <div class="um-card-title um-form-heading">
            <div><span class="um-form-kicker">UPDATE ACCOUNT</span><h2 id="editModalTitle">Edit Pengguna</h2><p>Perbarui informasi pengguna tanpa meninggalkan halaman ini.</p></div>
            <button type="button" class="um-close-form js-close-modal">Tutup ✕</button>
        </div>
        <form method="post" class="user-form" autocomplete="off" id="editUserForm">
            <input type="hidden" name="form_action" value="update">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_users']) ?>">
            <input type="hidden" name="user_id" id="edit_user_id">
            <div class="um-form-grid">
                <label>Nama Lengkap <em>*</em><input name="full_name" id="edit_full_name" required maxlength="150"></label>
                <label>Tempat Lahir <em>*</em><input name="birth_place" id="edit_birth_place" required maxlength="100"></label>
                <label>Tanggal Lahir <em>*</em><input type="date" name="birth_date" id="edit_birth_date" required></label>
                <label>Nomor Handphone <em>*</em><input name="phone" id="edit_phone" required maxlength="20"></label>
                <label>Nomor Identitas Karyawan <em>*</em><input name="employee_id" id="edit_employee_id" required maxlength="50"></label>
                <label>Jabatan <em>*</em><input name="position" id="edit_position" required maxlength="100"></label>
                <label>Email <em>*</em><input type="email" name="email" id="edit_email" required maxlength="150"></label>
                <label>Username Login <em>*</em><input name="username" id="edit_username" required maxlength="100"></label>
                <label class="um-full">Password Baru <input type="password" name="password" minlength="10" maxlength="72" autocomplete="new-password" placeholder="Kosongkan jika tidak ingin mengganti password"><small>Password lama tidak ditampilkan demi keamanan.</small></label>
            </div>
            <div class="um-actions"><span>Perubahan akan langsung disimpan ke database.</span><button type="submit" class="um-primary">Simpan Perubahan</button></div>
        </form>
    </section>
</div>

<script>
(function () {
    const sidebar=document.getElementById('sidebar');
    const menu=document.getElementById('menuToggle');
    const closeSide=document.getElementById('sidebarClose');
    if(menu&&sidebar) menu.addEventListener('click',()=>sidebar.classList.add('open'));
    if(closeSide&&sidebar) closeSide.addEventListener('click',()=>sidebar.classList.remove('open'));

    const modals = ['createModal','detailModal','editModal'].map(id=>document.getElementById(id)).filter(Boolean);
    function openModal(modal){ if(!modal)return; modal.hidden=false; document.body.classList.add('um-modal-open'); }
    function closeModal(modal){ if(!modal)return; modal.hidden=true; if(!modals.some(m=>!m.hidden))document.body.classList.remove('um-modal-open'); }
    document.getElementById('openCreateModal')?.addEventListener('click',()=>openModal(document.getElementById('createModal')));
    document.querySelectorAll('.js-close-modal').forEach(btn=>btn.addEventListener('click',()=>closeModal(btn.closest('.um-modal-backdrop'))));
    modals.forEach(modal=>modal.addEventListener('click',e=>{if(e.target===modal)closeModal(modal);}));
    document.addEventListener('keydown',e=>{if(e.key==='Escape')modals.forEach(closeModal);});

    const esc = value => String(value ?? '').replace(/[&<>"']/g, c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]));
    const labels = [
      ['Nama Lengkap','full_name'],['Username','username'],['Tempat Lahir','birth_place'],
      ['Tanggal Lahir','birth_date'],['Nomor Handphone','phone'],['No. Identitas','employee_id'],
      ['Jabatan','position'],['Email','email'],['Role Sistem','role'],['Status','is_active']
    ];
    document.querySelectorAll('.js-detail-user').forEach(btn=>btn.addEventListener('click',()=>{
        const u=JSON.parse(btn.dataset.user||'{}');
        document.getElementById('detailContent').innerHTML=labels.map(([label,key])=>{
            let value=u[key] ?? '-';
            if(key==='is_active') value=Number(value)===1?'Aktif':'Nonaktif';
            return `<div class="um-detail-item"><span>${esc(label)}</span><strong>${esc(value||'-')}</strong></div>`;
        }).join('');
        openModal(document.getElementById('detailModal'));
    }));
    document.querySelectorAll('.js-edit-user').forEach(btn=>btn.addEventListener('click',()=>{
        const u=JSON.parse(btn.dataset.user||'{}');
        document.getElementById('edit_user_id').value=u.id||'';
        ['full_name','birth_place','birth_date','phone','employee_id','position','email','username'].forEach(key=>{
            document.getElementById('edit_'+key).value=u[key]||'';
        });
        openModal(document.getElementById('editModal'));
    }));
    if (document.querySelector('.um-notice.error') && <?= json_encode($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['form_action'] ?? 'create') === 'create')) ?>) {
        openModal(document.getElementById('createModal'));
    }
    if (document.querySelector('.um-notice.error') && <?= json_encode($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['form_action'] ?? '') === 'update')) ?>) {
        const posted = <?= json_encode(array_intersect_key($_POST, array_flip(['user_id','full_name','birth_place','birth_date','phone','employee_id','position','email','username'])), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
        document.getElementById('edit_user_id').value = posted.user_id || '';
        ['full_name','birth_place','birth_date','phone','employee_id','position','email','username'].forEach(key => {
            document.getElementById('edit_' + key).value = posted[key] || '';
        });
        openModal(document.getElementById('editModal'));
    }
})();
</script></body>
</html>
