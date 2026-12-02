<?php

/**
 * =====================================================
 * AIM CRM - LOGIN PAGE
 * PT ASIATEK INDO MAKMUR
 * =====================================================
 */

// Session security
$isHttps = !empty($_SERVER['HTTPS']) &&
           $_SERVER['HTTPS'] !== 'off';

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax'
]);

session_start();

// Load database configuration
$configPath = __DIR__ . '/config/config.php';

if (!file_exists($configPath)) {
    http_response_code(500);
    exit('File konfigurasi database tidak ditemukan. Periksa folder pss/config/config.php.');
}

require_once $configPath;

if (!isset($pdo) || !($pdo instanceof PDO)) {
    error_log('AIM CRM: Variabel koneksi $pdo tidak ditemukan dari config.php.');
    http_response_code(500);
    exit('Koneksi database belum tersedia. Periksa config/config.php.');
}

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

                error_log('AIM CRM Login Error: ' . $e->getMessage());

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

    <title>Login | AIM CRM</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap"
          rel="stylesheet">

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Inter', sans-serif;
            min-height: 100vh;
            background: #0d2340;
            overflow-x: hidden;
        }

        .login-wrapper {
            min-height: 100vh;
            display: grid;
            grid-template-columns: 1.15fr 0.85fr;
        }

        /* LEFT SIDE */

        .left-panel {
            position: relative;
            min-height: 100vh;
            background:
                linear-gradient(
                    90deg,
                    rgba(5, 25, 50, 0.25),
                    rgba(5, 25, 50, 0.05)
                ),
                url('images/bglogin.png');

            background-size: cover;
            background-position: center;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            padding: 55px;
            color: white;
        }

        .left-panel::before {
            content: "";
            position: absolute;
            inset: 0;
            background: linear-gradient(
                180deg,
                rgba(5, 25, 50, 0.65),
                rgba(5, 25, 50, 0.05) 60%,
                rgba(5, 25, 50, 0.45)
            );
        }

        .company-brand,
        .company-footer {
            position: relative;
            z-index: 2;
        }

        .company-brand img {
            width: 270px;
            max-width: 100%;
            object-fit: contain;
        }

        .company-brand h2 {
            font-size: 17px;
            font-weight: 700;
            margin-top: 12px;
            letter-spacing: 1px;
        }

        .gold-line {
            width: 250px;
            max-width: 80%;
            height: 3px;
            background: #d9ae46;
            margin-top: 22px;
        }

        .company-footer h3 {
            font-size: 16px;
            color: #f4d17c;
            letter-spacing: 2px;
            margin-bottom: 8px;
        }

        .company-footer p {
            font-size: 13px;
            color: #e0e8f1;
        }

        /* RIGHT SIDE */

        .right-panel {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 45px;
            background: #f5f7fb;
        }

        .login-card {
            width: 100%;
            max-width: 460px;
            background: #ffffff;
            padding: 48px 42px;
            border-radius: 20px;
            box-shadow: 0 15px 50px rgba(17, 35, 65, 0.10);
        }

        .logo-wrapper {
            text-align: center;
            margin-bottom: 25px;
        }

        .logo-wrapper img {
            width: 175px;
            max-width: 100%;
            height: auto;
            object-fit: contain;
        }

        .logo-wrapper h1 {
            color: #112b50;
            font-size: 36px;
            font-weight: 800;
            margin-top: 15px;
            letter-spacing: 1px;
        }

        .welcome {
            text-align: center;
            margin-bottom: 35px;
        }

        .welcome h2 {
            color: #142b4c;
            font-size: 27px;
            font-weight: 700;
            margin-bottom: 9px;
        }

        .welcome p {
            color: #718096;
            font-size: 14px;
            line-height: 1.6;
        }

        /* FORM */

        .form-group {
            margin-bottom: 20px;
        }

        .form-group label {
            display: block;
            color: #243b5c;
            font-size: 13px;
            font-weight: 600;
            margin-bottom: 9px;
        }

        .input-wrapper {
            position: relative;
        }

        .input-wrapper input {
            width: 100%;
            height: 55px;
            padding: 0 17px;
            border: 1px solid #dce3ed;
            border-radius: 11px;
            outline: none;
            background: #fbfcfe;
            font-family: inherit;
            font-size: 14px;
            color: #172d4d;
            transition: 0.2s;
        }

        .input-wrapper input:focus {
            border-color: #c49a36;
            background: #fff;
            box-shadow: 0 0 0 3px rgba(196,154,54,0.12);
        }

        .input-wrapper input::placeholder {
            color: #a1adbd;
        }

        .password-input {
            padding-right: 48px !important;
        }

        .toggle-password {
            position: absolute;
            right: 15px;
            top: 50%;
            transform: translateY(-50%);
            border: none;
            background: none;
            color: #8491a3;
            cursor: pointer;
            font-size: 12px;
            font-weight: 600;
        }

        .form-options {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin: 22px 0 28px;
            gap: 10px;
        }

        .remember {
            display: flex;
            align-items: center;
            gap: 8px;
            color: #40536f;
            font-size: 13px;
        }

        .remember input {
            accent-color: #bd9130;
            width: 16px;
            height: 16px;
        }

        .forgot-password {
            color: #bd9130;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
        }

        .forgot-password:hover {
            text-decoration: underline;
        }

        /* BUTTON */

        .btn-login {
            width: 100%;
            height: 55px;
            border: none;
            border-radius: 11px;
            background: linear-gradient(
                135deg,
                #e4bc55,
                #bd8b25
            );
            color: #ffffff;
            font-size: 16px;
            font-weight: 700;
            font-family: inherit;
            cursor: pointer;
            box-shadow: 0 6px 15px rgba(189,139,37,0.25);
            transition: 0.25s;
        }

        .btn-login:hover {
            transform: translateY(-2px);
            box-shadow: 0 9px 20px rgba(189,139,37,0.35);
        }

        .btn-login:active {
            transform: scale(0.99);
        }

        .error-message {
            background: #fff0f0;
            color: #c0392b;
            padding: 13px 15px;
            border-radius: 9px;
            margin-bottom: 20px;
            font-size: 13px;
            line-height: 1.5;
            border: 1px solid #f5cccc;
        }

        .login-footer {
            text-align: center;
            margin-top: 32px;
            color: #9aa5b5;
            font-size: 11px;
            line-height: 1.7;
        }

        /* RESPONSIVE */

        @media (max-width: 900px) {

            .login-wrapper {
                grid-template-columns: 1fr;
            }

            .left-panel {
                min-height: 300px;
                padding: 30px;
                background-position: center;
            }

            .company-brand img {
                width: 180px;
            }

            .company-footer {
                display: none;
            }

            .right-panel {
                min-height: auto;
                padding: 35px 20px;
            }

            .login-card {
                max-width: 500px;
            }
        }

        @media (max-width: 480px) {

            .left-panel {
                min-height: 220px;
                padding: 25px;
            }

            .company-brand img {
                width: 150px;
            }

            .company-brand h2 {
                font-size: 13px;
            }

            .right-panel {
                padding: 25px 15px;
            }

            .login-card {
                padding: 35px 23px;
                border-radius: 15px;
            }

            .welcome h2 {
                font-size: 23px;
            }

            .logo-wrapper h1 {
                font-size: 30px;
            }
        }
    </style>
</head>

<body>

<div class="login-wrapper">

    <!-- LEFT PANEL -->

    <div class="left-panel">

        <div class="company-brand">

            <img src="images/logo.png"
                 alt="AIM Logo">

            <h2>PT ASIATEK INDO MAKMUR</h2>

            <div class="gold-line"></div>

        </div>

        <div class="company-footer">

            <h3>AIM CRM SYSTEM</h3>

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

                <h1>CRM</h1>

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

                AIM CRM System. All Rights Reserved.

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
