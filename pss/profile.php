<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/config/config.php';

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name));
    $first = substr($parts[0] ?? 'U', 0, 1);
    $last = count($parts) > 1 ? substr((string) end($parts), 0, 1) : '';
    return strtoupper($first . $last);
}

$userId = (int) $_SESSION['user_id'];
$message = '';
$messageType = 'success';

if (empty($_SESSION['csrf_profile'])) {
    $_SESSION['csrf_profile'] = bin2hex(random_bytes(32));
}

$stmt = $pdo->prepare('SELECT id, username, full_name, role, password_hash, profile_photo FROM users WHERE id = :id LIMIT 1');
$stmt->execute(['id' => $userId]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    session_destroy();
    header('Location: login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_profile'], $token)) {
        $message = 'Sesi formulir tidak valid. Silakan muat ulang halaman.';
        $messageType = 'error';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'profile') {
            $newName = trim((string) ($_POST['full_name'] ?? ''));
            $newUsername = trim((string) ($_POST['username'] ?? ''));

            if ($newName === '' || mb_strlen($newName) > 150) {
                $message = 'Nama lengkap wajib diisi dan maksimal 150 karakter.';
                $messageType = 'error';
            } elseif ($newUsername === '' || !preg_match('/^[A-Za-z0-9._-]{3,100}$/', $newUsername)) {
                $message = 'Username harus 3–100 karakter dan hanya boleh berisi huruf, angka, titik, garis bawah, atau strip.';
                $messageType = 'error';
            } else {
                $check = $pdo->prepare('SELECT id FROM users WHERE username = :username AND id <> :id LIMIT 1');
                $check->execute(['username' => $newUsername, 'id' => $userId]);
                if ($check->fetch()) {
                    $message = 'Username tersebut sudah digunakan oleh pengguna lain.';
                    $messageType = 'error';
                } else {
                    $pdo->prepare('UPDATE users SET full_name = :full_name, username = :username WHERE id = :id')
                        ->execute(['full_name' => $newName, 'username' => $newUsername, 'id' => $userId]);

                    $_SESSION['full_name'] = $newName;
                    $_SESSION['username'] = $newUsername;
                    $message = 'Data profil berhasil diperbarui.';
                    $stmt->execute(['id' => $userId]);
                    $user = $stmt->fetch(PDO::FETCH_ASSOC);
                }
            }
        } elseif ($action === 'password') {
            $currentPassword = (string) ($_POST['current_password'] ?? '');
            $newPassword = (string) ($_POST['new_password'] ?? '');
            $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

            if (!password_verify($currentPassword, $user['password_hash'])) {
                $message = 'Password saat ini tidak sesuai.';
                $messageType = 'error';
            } elseif (strlen($newPassword) < 10) {
                $message = 'Password baru minimal 10 karakter.';
                $messageType = 'error';
            } elseif ($newPassword !== $confirmPassword) {
                $message = 'Konfirmasi password baru tidak sama.';
                $messageType = 'error';
            } elseif (password_verify($newPassword, $user['password_hash'])) {
                $message = 'Password baru harus berbeda dari password saat ini.';
                $messageType = 'error';
            } else {
                $hash = password_hash($newPassword, PASSWORD_DEFAULT);
                $pdo->prepare('UPDATE users SET password_hash = :password_hash WHERE id = :id')
                    ->execute(['password_hash' => $hash, 'id' => $userId]);
                $message = 'Password berhasil diganti.';
                $stmt->execute(['id' => $userId]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);
            }
        } elseif ($action === 'photo') {
            if (!isset($_FILES['profile_photo']) || $_FILES['profile_photo']['error'] !== UPLOAD_ERR_OK) {
                $message = 'Pilih foto profil yang valid untuk diunggah.';
                $messageType = 'error';
            } elseif ($_FILES['profile_photo']['size'] > 3 * 1024 * 1024) {
                $message = 'Ukuran foto maksimal 3 MB.';
                $messageType = 'error';
            } else {
                $tmp = $_FILES['profile_photo']['tmp_name'];
                $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
                $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

                if (!isset($allowed[$mime]) || @getimagesize($tmp) === false) {
                    $message = 'Format foto harus JPG, PNG, atau WEBP.';
                    $messageType = 'error';
                } else {
                    $uploadDir = __DIR__ . '/uploads/profile';
                    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
                        $message = 'Folder upload foto tidak dapat dibuat.';
                        $messageType = 'error';
                    } else {
                        $fileName = 'user_' . $userId . '_' . bin2hex(random_bytes(8)) . '.' . $allowed[$mime];
                        $target = $uploadDir . '/' . $fileName;
                        if (!move_uploaded_file($tmp, $target)) {
                            $message = 'Foto gagal disimpan. Periksa izin folder uploads.';
                            $messageType = 'error';
                        } else {
                            $relativePath = 'uploads/profile/' . $fileName;
                            $oldPhoto = $user['profile_photo'] ?? null;
                            $pdo->prepare('UPDATE users SET profile_photo = :photo WHERE id = :id')
                                ->execute(['photo' => $relativePath, 'id' => $userId]);

                            if ($oldPhoto && strpos($oldPhoto, 'uploads/profile/') === 0) {
                                $oldPath = __DIR__ . '/' . $oldPhoto;
                                if (is_file($oldPath)) {
                                    @unlink($oldPath);
                                }
                            }
                            $message = 'Foto profil berhasil diperbarui.';
                            $stmt->execute(['id' => $userId]);
                            $user = $stmt->fetch(PDO::FETCH_ASSOC);
                        }
                    }
                }
            }
        }
    }
}

$displayRole = ucwords(str_replace(['_', '-'], ' ', (string) $user['role']));
$photo = $user['profile_photo'] ?? '';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pengaturan Profil | AIM PSS</title>
    <link rel="icon" type="image/png" href="images/favicon.png">
    <link rel="stylesheet" href="css/profile.css?v=1.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
</head>
<body>
<div class="profile-page">
    <header class="profile-topbar">
        <a class="brand" href="dashboard.php"><span class="brand-mark">AIM</span><span><b>AIM PSS</b><small>Sales Management</small></span></a>
        <a class="back-link" href="dashboard.php">← Kembali ke Dashboard</a>
    </header>

    <main class="profile-container">
        <div class="page-heading">
            <span class="eyebrow">ACCOUNT SETTINGS</span>
            <h1>Pengaturan Profil</h1>
            <p>Kelola informasi pribadi, foto profil, dan keamanan akun Anda.</p>
        </div>

        <?php if ($message !== ''): ?>
            <div class="alert <?= h($messageType) ?>"><?= h($message) ?></div>
        <?php endif; ?>

        <section class="profile-hero">
            <div class="hero-avatar">
                <?php if ($photo): ?>
                    <img src="<?= h($photo) ?>" alt="Foto profil saat ini">
                <?php else: ?>
                    <?= h(initials((string) $user['full_name'])) ?>
                <?php endif; ?>
            </div>
            <div class="hero-info">
                <h2><?= h($user['full_name']) ?></h2>
                <p><?= h($user['username']) ?> <span>•</span> <?= h($displayRole) ?></p>
                <small>Foto profil JPG, PNG, atau WEBP. Maksimal 3 MB.</small>
            </div>
            <form class="photo-form" method="post" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_profile']) ?>">
                <input type="hidden" name="action" value="photo">
                <label class="upload-button">Ganti Foto<input type="file" name="profile_photo" accept="image/jpeg,image/png,image/webp" required></label>
                <button class="save-button" type="submit">Upload</button>
            </form>
        </section>

        <div class="settings-grid">
            <section class="settings-card">
                <div class="card-heading"><div class="heading-icon">♙</div><div><h2>Informasi Akun</h2><p>Perbarui nama dan username Anda.</p></div></div>
                <form method="post" class="settings-form">
                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_profile']) ?>">
                    <input type="hidden" name="action" value="profile">
                    <label>Nama Lengkap<input type="text" name="full_name" maxlength="150" value="<?= h($user['full_name']) ?>" required></label>
                    <label>Username<input type="text" name="username" minlength="3" maxlength="100" value="<?= h($user['username']) ?>" required></label>
                    <label>Role Akun<input type="text" value="<?= h($displayRole) ?>" disabled></label>
                    <button class="primary-button" type="submit">Simpan Perubahan</button>
                </form>
            </section>

            <section class="settings-card">
                <div class="card-heading"><div class="heading-icon lock">⌑</div><div><h2>Keamanan Password</h2><p>Gunakan password yang kuat dan unik.</p></div></div>
                <form method="post" class="settings-form">
                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_profile']) ?>">
                    <input type="hidden" name="action" value="password">
                    <label>Password Saat Ini<input type="password" name="current_password" autocomplete="current-password" required></label>
                    <label>Password Baru<input type="password" name="new_password" minlength="10" autocomplete="new-password" required><small>Minimal 10 karakter.</small></label>
                    <label>Konfirmasi Password Baru<input type="password" name="confirm_password" minlength="10" autocomplete="new-password" required></label>
                    <button class="primary-button" type="submit">Ganti Password</button>
                </form>
            </section>
        </div>
        <p class="security-note">Demi keamanan, perubahan password memerlukan password Anda saat ini.</p>
    </main>
</div>
</body>
</html>
