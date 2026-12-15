<?php

// AIM PSS - START SESSION
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// AIM PSS - LOAD CONFIGURATION

$configPath = __DIR__ . DIRECTORY_SEPARATOR
            . 'config' . DIRECTORY_SEPARATOR
            . 'config.php';

if (!is_file($configPath)) {
    http_response_code(500);

    exit(
        'CONFIG NOT FOUND. Path yang dicari: ' .
        htmlspecialchars($configPath, ENT_QUOTES, 'UTF-8')
    );
}

require_once $configPath;

// Pastikan koneksi PDO tersedia
if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(500);
    exit('Koneksi database PDO belum tersedia.');
}

// Lanjutkan session dan proses login

// Redirect jika sudah login
if (isset($_SESSION['user_id'])) {
    header('Location: dashboard.php');
    exit;
}

// CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$error = '';

// Simple login rate limit
if (!isset($_SESSION['login_attempts'])) {
    $_SESSION['login_attempts'] = 0;
}

if (!isset($_SESSION['login_locked_until'])) {
    $_SESSION['login_locked_until'] = 0;
}

$locked = time() < (int) $_SESSION['login_locked_until'];

if ($locked) {
    $remaining = (int) $_SESSION['login_locked_until'] - time();
    $minutes = max(1, (int) ceil($remaining / 60));
    $error = 'Terlalu banyak percobaan login. Silakan coba kembali dalam ' . $minutes . ' menit.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if ($locked) {
        $error = 'Terlalu banyak percobaan login. Silakan coba kembali nanti.';

    } elseif (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        $error = 'Sesi tidak valid. Silakan refresh halaman.';

    } else {

        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';

        if ($username === '' || $password === '') {

            $error = 'Username dan password wajib diisi.';

        } else {

            try {

                $sql = "SELECT
                            id,
                            username,
                            password_hash,
                            full_name,
                            role,
                            is_active
                        FROM users
                        WHERE username = :username
                        LIMIT 1";

                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    ':username' => $username
                ]);

                $user = $stmt->fetch();

                if (
                    $user &&
                    (int)$user['is_active'] === 1 &&
                    password_verify($password, $user['password_hash'])
                ) {

                    // Regenerate session ID
                    session_regenerate_id(true);

                    $_SESSION['user_id'] = $user['id'];
                    $_SESSION['username'] = $user['username'];
                    $_SESSION['full_name'] = $user['full_name'];
                    $_SESSION['role'] = $user['role'];

                    // Catat waktu login berhasil (UTC, ditampilkan sebagai WIB di users.php).
                    try {
                        $lastLoginStmt = $pdo->prepare(
                            'UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = :id'
                        );
                        $lastLoginStmt->execute(['id' => (int)$user['id']]);
                    } catch (PDOException $lastLoginError) {
                        // Jangan menghalangi login jika pencatatan belum tersedia.
                        error_log('AIM PSS Last Login Error: ' . $lastLoginError->getMessage());
                    }

                    // Reset login attempts
                    $_SESSION['login_attempts'] = 0;
                    $_SESSION['login_locked_until'] = 0;

                    // New CSRF token
                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                    header('Location: dashboard.php');
                    exit;

                } else {

                    $_SESSION['login_attempts']++;

                    if ($_SESSION['login_attempts'] >= 5) {
                        $_SESSION['login_locked_until'] = time() + 900;
                        $locked = true;
                    }

                    $error = 'Username atau password tidak sesuai.';

                }

            } catch (PDOException $e) {

                error_log('AIM PSS Login Error: ' . $e->getMessage());

                $error = 'Terjadi kesalahan sistem. Silakan coba kembali.';

            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Login | AIM PSS</title>

    <!-- FAVICON AIM -->
    <link rel="icon" type="image/png" href="images/logo.png">
    <link rel="shortcut icon" type="image/png" href="images/logo.png">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap"
          rel="stylesheet">

    <link rel="stylesheet" href="css/login.css?v=3.0">

</head>

<body>

<div class="login-wrapper">

    <!-- LEFT PANEL -->

    <div class="left-panel">

        <div class="company-footer">

            <h3>AIM PSS SYSTEM</h3>

            <p>
                Integrated Business & Sales Management
            </p>

        </div>

    </div>


    <!-- RIGHT PANEL -->

    <div class="right-panel">

        <div class="login-card">

            <div class="logo-wrapper">

                <img src="images/logo.png"
                     alt="AIM Logo">

            </div>

            <div class="welcome">

                <h2>Selamat Datang</h2>

                <p>
                    Silakan login untuk mengakses sistem.
                </p>

            </div>


            <?php if ($error !== ''): ?>

                <div class="error-message">
                    <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                </div>

            <?php endif; ?>


            <form method="POST" action="">

                <input type="hidden"
                       name="csrf_token"
                       value="<?= htmlspecialchars(
                           $_SESSION['csrf_token'],
                           ENT_QUOTES,
                           'UTF-8'
                       ) ?>">

                <div class="form-group">

                    <label for="username">Username</label>

                    <div class="input-wrapper">

                        <input
                            type="text"
                            id="username"
                            name="username"
                            placeholder="Masukkan username"
                            autocomplete="username"
                            maxlength="100"
                            required
                            autofocus
                        >

                    </div>

                </div>


                <div class="form-group">

                    <label for="password">Password</label>

                    <div class="input-wrapper">

                        <input
                            type="password"
                            id="password"
                            name="password"
                            class="password-input"
                            placeholder="Masukkan password"
                            autocomplete="current-password"
                            required
                        >

                        <button
                            type="button"
                            class="toggle-password"
                            id="togglePassword"
                        >
                            Lihat
                        </button>

                    </div>

                </div>


                <div class="form-options">

                    <label class="remember">

                        <input type="checkbox" name="remember">

                        Ingat saya

                    </label>

                    <a href="forgot-password.php"
                       class="forgot-password">

                        Lupa password?

                    </a>

                </div>


                <button
                    type="submit"
                    class="btn-login"
                    <?= $locked ? 'disabled' : '' ?>
                >

                    Login

                </button>

            </form>


            <div class="login-footer">

                &copy; <?= date('Y') ?>
                PT ASIATEK INDO MAKMUR

                <br>

                AIM PSS System. All Rights Reserved.

            </div>

        </div>

    </div>

</div>


<script>

// Show / Hide Password

const togglePassword = document.getElementById('togglePassword');
const passwordInput = document.getElementById('password');

togglePassword.addEventListener('click', function () {

    const isPassword = passwordInput.type === 'password';

    passwordInput.type = isPassword ? 'text' : 'password';

    togglePassword.textContent = isPassword ? 'Sembunyi' : 'Lihat';

});

</script>

</body>
</html>
