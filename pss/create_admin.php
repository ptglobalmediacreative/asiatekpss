<?php
// TEMPORARY: jalankan sekali, lalu HAPUS file ini dari hosting.
$configPath = __DIR__ . '/config/config.php';
if (!is_file($configPath)) { http_response_code(500); exit('Config tidak ditemukan.'); }
require_once $configPath;
if (!isset($pdo) || !($pdo instanceof PDO)) { http_response_code(500); exit('PDO tidak tersedia.'); }

$username = 'admin';
$password = 'AIMadmin#2026!';
$fullName = 'Administrator AIM';
$role = 'admin';

try {
    $check = $pdo->prepare('SELECT id FROM users WHERE username = :username LIMIT 1');
    $check->execute([':username' => $username]);
    if ($check->fetch()) {
        exit('Username admin sudah ada. Tidak ada perubahan. Hapus file create_admin.php dari hosting.');
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $insert = $pdo->prepare(
        'INSERT INTO users (username, password_hash, full_name, role, is_active)
         VALUES (:username, :password_hash, :full_name, :role, 1)'
    );
    $insert->execute([
        ':username' => $username,
        ':password_hash' => $hash,
        ':full_name' => $fullName,
        ':role' => $role
    ]);

    echo '<h2>Akun admin berhasil dibuat.</h2>';
    echo '<p>Username: <b>admin</b></p>';
    echo '<p>Password sementara: <b>AIMadmin#2026!</b></p>';
    echo '<p>Role: <b>admin</b></p>';
    echo '<p style="color:red"><b>Segera hapus file create_admin.php dari hosting setelah proses ini.</b></p>';
    echo '<a href="login.php">Buka halaman login</a>';
} catch (PDOException $e) {
    error_log('AIM PSS Create Admin Error: ' . $e->getMessage());
    http_response_code(500);
    exit('Gagal membuat admin. Periksa struktur tabel users dan error log.');
}
