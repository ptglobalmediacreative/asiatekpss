<?php
// AIM PSS - Logout
// Mengakhiri sesi login dan mengarahkan pengguna kembali ke halaman login.

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// Kosongkan seluruh data session.
$_SESSION = [];

// Hapus cookie session dari browser jika session menggunakan cookie.
if (ini_get('session.use_cookies')) {
    $cookieParams = session_get_cookie_params();

    setcookie(
        session_name(),
        '',
        time() - 42000,
        $cookieParams['path'],
        $cookieParams['domain'],
        $cookieParams['secure'],
        $cookieParams['httponly']
    );
}

// Hancurkan session di server.
session_destroy();

// Kembali ke halaman login.
header('Location: login.php');
exit;
