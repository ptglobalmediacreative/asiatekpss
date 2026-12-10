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

$role = strtolower(trim(str_replace(['_', '-'], ' ', (string) ($_SESSION['role'] ?? ''))));
$fullAccessRoles = ['it support', 'direksi', 'admin'];
$hasFullAccess = in_array($role, $fullAccessRoles, true);
$canDeleteUsers = in_array($role, ['it support', 'direksi'], true);
if (!$hasFullAccess) {
    http_response_code(403);
    exit('Akses ditolak. Halaman ini hanya dapat diakses oleh IT Support, Direksi, atau Admin.');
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
    'username' => '',
    'role' => 'Sales'
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['form_action'] ?? 'create');
    if ($action === 'delete') {
        $id = (int)($_POST['user_id'] ?? 0);
        $token = (string)($_POST['csrf_token'] ?? '');
        if (!hash_equals($_SESSION['csrf_users'], $token)) {
            $error = 'Sesi formulir tidak valid. Muat ulang halaman dan coba kembali.';
        } elseif (!$canDeleteUsers) {
            $error = 'Hanya IT Support dan Direksi yang dapat menghapus pengguna.';
        } elseif ($id < 1 || $id === (int)$_SESSION['user_id']) {
            $error = 'Akun sendiri atau ID pengguna tidak valid tidak dapat dihapus.';
        } else {
            try {
                $assignedCheck = $pdo->prepare('SELECT COUNT(*) FROM accounts WHERE assigned_to = :id');
                $assignedCheck->execute(['id' => $id]);
                if ((int)$assignedCheck->fetchColumn() > 0) {
                    $error = 'Pengguna masih memiliki account yang ditugaskan. Pindahkan penugasan account terlebih dahulu.';
                } else {
                    $deleteUser = $pdo->prepare('DELETE FROM users WHERE id = :id');
                    $deleteUser->execute(['id' => $id]);
                    $success = $deleteUser->rowCount() > 0 ? 'Pengguna berhasil dihapus.' : 'Pengguna tidak ditemukan atau sudah dihapus.';
                }
            } catch (PDOException $e) {
                $error = 'Pengguna gagal dihapus. Periksa relasi data pengguna terlebih dahulu.';
            }
        }
    } elseif ($action === 'update') {
        $id = (int)($_POST['user_id'] ?? 0);
        $edit = [];
        foreach (['full_name','birth_place','birth_date','phone','employee_id','position','email','username','role'] as $key) {
            $edit[$key] = trim((string)($_POST[$key] ?? ''));
        }
        $newPassword = (string)($_POST['password'] ?? '');
        $allowedRoles = ['IT Support','Admin','Sales','Sales Manager','Leader','Direksi'];
        $token = (string)($_POST['csrf_token'] ?? '');
        if (!hash_equals($_SESSION['csrf_users'], $token)) {
            $error = 'Sesi formulir tidak valid. Muat ulang halaman dan coba kembali.';
        } elseif ($id < 1 || in_array('', $edit, true)) {
            $error = 'Semua kolom wajib diisi.';
        } elseif (!in_array($edit['role'], $allowedRoles, true)) {
            $error = 'Role yang dipilih tidak valid.';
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
                    $sql = 'UPDATE users SET full_name=:full_name, birth_place=:birth_place, birth_date=:birth_date, phone=:phone, employee_id=:employee_id, position=:position, email=:email, username=:username, role=:role';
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
        $password === '' ||
        $old['role'] === ''
    ) {
        $error = 'Semua kolom wajib diisi.';
    } elseif (!in_array($old['role'], ['IT Support','Admin','Sales','Sales Manager','Leader','Direksi'], true)) {
        $error = 'Role yang dipilih tidak valid.';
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
                    'role' => $old['role'],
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
    <link rel="stylesheet" href="css/dashboard.css?v=4.0">
    <link rel="stylesheet" href="css/sidebar.css?v=2.0">
    <link rel="stylesheet" href="css/users.css?v=8.2">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>.inline-user-delete{display:inline;margin:0}.inline-delete-form{display:inline;margin:0}</style>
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
            </div>

            <?php if ($success): ?><div class="um-notice success"><?= h($success) ?></div><?php endif; ?>
            <?php if ($error): ?><div class="um-notice error"><?= h($error) ?></div><?php endif; ?>
            <div class="um-modal-backdrop" id="createModal" hidden>
                <section class="um-modal-card" role="dialog" aria-modal="true" aria-labelledby="createModalTitle">
                    <div class="um-card-title um-form-heading">
                        <div><span class="um-form-kicker">NEW ACCOUNT</span><h2 id="createModalTitle">Tambah User Baru</h2><p>Isi informasi karyawan untuk membuat akun sistem.</p></div>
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
                            <label>Role / Hak Akses <em>*</em>
                                <select name="role" required>
                                    <option value="">Pilih Role</option>
                                <option value="IT Support">IT Support</option>
                                <option value="Admin">Admin</option>
                                <option value="Sales">Sales</option>
                                <option value="Sales Manager">Sales Manager</option>
                                <option value="Leader">Leader</option>
                                <option value="Direksi">Direksi</option>
                                </select>
                            </label>
                            <label>Email <em>*</em><input type="email" name="email" maxlength="150" value="<?= h($old['email']) ?>" placeholder="nama@perusahaan.com" required></label>
                            <label>Username Login <em>*</em><input type="text" name="username" maxlength="100" value="<?= h($old['username']) ?>" placeholder="Username untuk login" required></label>
                            <label>Password <em>*</em><input type="password" name="password" minlength="10" maxlength="72" placeholder="Minimal 10 karakter" autocomplete="new-password" required><small>Password disimpan dalam bentuk hash.</small></label>
                        </div>
                        <div class="um-actions"><span>Pilih role sesuai jabatan dan hak akses pengguna.</span><button type="submit" class="um-primary">Simpan User</button></div>
                    </form>
                </section>
            </div>
            <section class="um-card um-users-card">
<div class="um-toolbar">
 <div class="um-toolbar-left">
  <label class="um-search"><span>⌕</span><input type="search" id="userSearch" placeholder="Search name, email, username..."></label>
  <select id="roleFilter" class="um-filter"><option value="">Semua Role</option><option value="it support">IT Support</option><option value="admin">Admin</option><option value="sales">Sales</option><option value="sales manager">Sales Manager</option><option value="leader">Leader</option><option value="direksi">Direksi</option></select>
  <select id="statusFilter" class="um-filter"><option value="">Semua Status</option><option value="active">Aktif</option><option value="inactive">Nonaktif</option></select>
  <select id="dateFilter" class="um-filter"><option value="">Semua Tanggal</option><option value="30">30 Hari Terakhir</option><option value="90">90 Hari Terakhir</option><option value="365">1 Tahun Terakhir</option></select>
 </div>
 <div class="um-toolbar-right"><button type="button" class="um-export" id="exportUsers">⇧ Export</button><button type="button" class="um-primary" id="openCreateModal">＋ Add User</button></div>
</div>
<div class="um-table-wrap"><table class="um-table" id="usersTable">
<thead><tr><th class="um-check-col"><input type="checkbox" id="selectAllUsers" aria-label="Pilih semua"></th><th>Full Name</th><th>Email</th><th>Username</th><th>Status</th><th>Role</th><th>Joined Date</th><th>Last Active</th><th class="um-action-head">Actions</th></tr></thead>
<tbody id="usersTableBody">
<?php if (!$users): ?><tr><td colspan="9" class="um-empty">Belum ada data pengguna.</td></tr>
<?php else: foreach ($users as $u):
 $joinedTimestamp = !empty($u['created_at']) ? strtotime((string)$u['created_at']) : false;
 $joinedLabel = $joinedTimestamp ? date('d M Y', $joinedTimestamp) : '-';
 $statusKey = (int)$u['is_active'] === 1 ? 'active' : 'inactive';
 $initials = strtoupper(substr((string)($u['full_name'] ?? 'U'), 0, 1));
?>
<tr data-search="<?= h(strtolower(($u['full_name'] ?? '').' '.($u['email'] ?? '').' '.($u['username'] ?? ''))) ?>" data-role="<?= h(strtolower((string)$u['role'])) ?>" data-status="<?= h($statusKey) ?>" data-date="<?= h($joinedTimestamp ? date('Y-m-d',$joinedTimestamp) : '') ?>">
 <td class="um-check-col"><input type="checkbox" class="row-user-check" aria-label="Pilih pengguna"></td>
 <td><div class="um-person"><span class="um-avatar"><?= h($initials) ?></span><strong><?= h($u['full_name']) ?></strong></div></td>
 <td><?= h($u['email'] ?: '-') ?></td><td><?= h($u['username']) ?></td>
 <td><span class="um-status <?= $statusKey ?>"><?= $statusKey === 'active' ? 'Active' : 'Inactive' ?></span></td>
 <td><span class="um-role"><?= h(ucwords((string)$u['role'])) ?></span></td><td><?= h($joinedLabel) ?></td><td class="um-last-active">—</td>
 <td class="um-action-cell"><div class="um-row-actions">
  <button type="button" class="um-icon-action js-edit-user" title="Edit" aria-label="Edit user" data-user='<?= h(json_encode($u, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG)) ?>'>✎</button>
  <?php if ($canDeleteUsers): ?>
   <form method="post" class="inline-user-delete" onsubmit="return confirm('Hapus pengguna <?= h(addslashes((string)$u['full_name'])) ?>? Tindakan ini tidak dapat dibatalkan.');">
    <input type="hidden" name="form_action" value="delete"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>"><input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_users']) ?>">
    <button type="submit" class="um-icon-action delete" title="Hapus" aria-label="Hapus user">▤</button>
   </form>
  <?php else: ?><button type="button" class="um-icon-action delete" title="Tidak memiliki izin hapus" aria-label="Tidak memiliki izin hapus" disabled>▤</button><?php endif; ?>
  <button type="button" class="um-text-detail js-detail-user" data-user='<?= h(json_encode($u, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG)) ?>'>Detail</button>
 </div></td>
</tr>
<?php endforeach; endif; ?>
</tbody></table></div>
<div class="um-table-footer"><div class="um-rows-control">Rows per page <select id="rowsPerPage"><option>10</option><option>25</option><option>50</option></select><span id="rowCount">of <?= number_format($totalUsers) ?> users</span></div><div class="um-pagination" id="userPagination"></div></div>
</section>
<p class="um-footnote">Role pengguna menentukan kategori akses akun. Pastikan role dipilih sesuai kewenangan karyawan.</p>
        
        </main>
    </div>
</div>

<div class="um-modal-backdrop" id="detailModal" hidden>
    <section class="um-modal-card um-detail-modal" role="dialog" aria-modal="true" aria-labelledby="detailModalTitle">
        <div class="um-card-title um-form-heading">
            <div><span class="um-form-kicker">USER PROFILE</span><h2 id="detailModalTitle">Detail Pengguna</h2><p>Informasi akun dan data karyawan.</p></div>
        </div>
        <div class="um-detail-grid" id="detailContent"></div>
        <div class="um-actions"><span>Detail akun pengguna AIM PSS.</span><button type="button" class="um-primary js-close-modal">Selesai</button></div>
    </section>
</div>

<div class="um-modal-backdrop" id="editModal" hidden>
    <section class="um-modal-card" role="dialog" aria-modal="true" aria-labelledby="editModalTitle">
        <div class="um-card-title um-form-heading">
            <div><span class="um-form-kicker">UPDATE ACCOUNT</span><h2 id="editModalTitle">Edit Pengguna</h2><p>Perbarui informasi pengguna tanpa meninggalkan halaman ini.</p></div>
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
                <label>Role / Hak Akses <em>*</em>
                    <select name="role" id="edit_role" required>
                        <option value="">Pilih Role</option>
                    <option value="IT Support">IT Support</option>
                    <option value="Admin">Admin</option>
                    <option value="Sales">Sales</option>
                    <option value="Sales Manager">Sales Manager</option>
                    <option value="Leader">Leader</option>
                    <option value="Direksi">Direksi</option>
                    </select>
                </label>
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


    const tableBody = document.getElementById('usersTableBody');
    if (tableBody) {
        const allRows = Array.from(tableBody.querySelectorAll('tr[data-search]'));
        const searchInput = document.getElementById('userSearch');
        const roleFilter = document.getElementById('roleFilter');
        const statusFilter = document.getElementById('statusFilter');
        const dateFilter = document.getElementById('dateFilter');
        const pageSize = document.getElementById('rowsPerPage');
        const pagination = document.getElementById('userPagination');
        const rowCount = document.getElementById('rowCount');
        let page = 1;
        const filtered = () => {
            const q = searchInput.value.toLowerCase().trim();
            const role = roleFilter.value.toLowerCase();
            const status = statusFilter.value;
            const days = Number(dateFilter.value || 0);
            const cutoff = days ? new Date(Date.now() - days * 86400000) : null;
            return allRows.filter(r => {
                const d = r.dataset.date ? new Date(r.dataset.date + 'T00:00:00') : null;
                return (!q || r.dataset.search.includes(q)) && (!role || r.dataset.role.includes(role)) &&
                    (!status || r.dataset.status === status) && (!cutoff || (d && d >= cutoff));
            });
        };
        function render() {
            const rows = filtered(), size = Number(pageSize.value || 10), pages = Math.max(1, Math.ceil(rows.length / size));
            page = Math.min(page, pages);
            const visible = new Set(rows.slice((page - 1) * size, page * size));
            allRows.forEach(r => r.hidden = !visible.has(r));
            tableBody.querySelector('.um-empty-row')?.remove();
            if (!rows.length) {
                const tr = document.createElement('tr'); tr.className = 'um-empty-row';
                tr.innerHTML = '<td colspan="9" class="um-empty">Tidak ada pengguna yang cocok dengan filter.</td>';
                tableBody.appendChild(tr);
            }
            rowCount.textContent = `of ${rows.length} users`;
            pagination.innerHTML = '';
            const add = (label, target, disabled, active) => {
                const b = document.createElement('button'); b.type = 'button'; b.textContent = label;
                b.disabled = disabled; if (active) b.className = 'active';
                b.addEventListener('click', () => { page = target; render(); }); pagination.appendChild(b);
            };
            add('‹', page - 1, page <= 1, false);
            for (let n = 1; n <= pages; n++) add(String(n), n, false, n === page);
            add('›', page + 1, page >= pages, false);
        }
        [searchInput, roleFilter, statusFilter, dateFilter, pageSize].forEach(el => {
            el.addEventListener('input', () => { page = 1; render(); });
            el.addEventListener('change', () => { page = 1; render(); });
        });
        document.getElementById('selectAllUsers')?.addEventListener('change', e => {
            allRows.filter(r => !r.hidden).forEach(r => { const c = r.querySelector('.row-user-check'); if (c) c.checked = e.target.checked; });
        });
        document.getElementById('exportUsers')?.addEventListener('click', () => {
            const headers = ['Full Name','Email','Username','Status','Role','Joined Date'];
            const csv = [headers, ...filtered().map(r => Array.from(r.cells).slice(1,7).map(c => c.innerText.trim()))]
                .map(a => a.map(v => '"' + String(v).replace(/"/g, '""') + '"').join(',')).join('\r\n');
            const url = URL.createObjectURL(new Blob(['\ufeff' + csv], {type:'text/csv;charset=utf-8;'}));
            const a = document.createElement('a'); a.href = url; a.download = 'aim-pss-users.csv'; a.click(); URL.revokeObjectURL(url);
        });
        render();
    }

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
        ['full_name','birth_place','birth_date','phone','employee_id','position','email','username','role'].forEach(key=>{
            document.getElementById('edit_'+key).value=u[key]||'';
        });
        openModal(document.getElementById('editModal'));
    }));
    if (document.querySelector('.um-notice.error') && <?= json_encode($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['form_action'] ?? 'create') === 'create')) ?>) {
        openModal(document.getElementById('createModal'));
    }
    if (document.querySelector('.um-notice.error') && <?= json_encode($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['form_action'] ?? '') === 'update')) ?>) {
        const posted = <?= json_encode(array_intersect_key($_POST, array_flip(['user_id','full_name','birth_place','birth_date','phone','employee_id','position','email','username','role'])), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
        document.getElementById('edit_user_id').value = posted.user_id || '';
        ['full_name','birth_place','birth_date','phone','employee_id','position','email','username','role'].forEach(key => {
            document.getElementById('edit_' + key).value = posted[key] || '';
        });
        openModal(document.getElementById('editModal'));
    }
})();
</script></body>
</html>
