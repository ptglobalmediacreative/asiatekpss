
<?php
/**
 * =====================================================
 * AIM CRM - DATABASE CONFIGURATION
 * PT ASIATEK INDO MAKMUR
 * =====================================================
 */

// Mencegah akses langsung melalui browser
if (
    PHP_SAPI !== 'cli' &&
    isset($_SERVER['SCRIPT_FILENAME']) &&
    realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)
) {
    http_response_code(403);
    exit('Access Denied');
}

// ==========================================
// DATABASE CONFIGURATION
// ==========================================

define('DB_HOST', 'localhost');
define('DB_NAME', 'u429834259_asiatekpss');
define('DB_USER', 'u429834259_asiatekpss');
define('DB_PASS', 'Asiatekpss22');

// ==========================================
// APPLICATION CONFIGURATION
// ==========================================

define('APP_NAME', 'AIM CRM');
define('APP_URL', 'https://asiatek.site/pss');

// Timezone
date_default_timezone_set('Asia/Jakarta');

// ==========================================
// DATABASE CONNECTION - PDO
// ==========================================

try {

    $dsn = "mysql:host=" . DB_HOST .
           ";dbname=" . DB_NAME .
           ";charset=utf8mb4";

    $pdo = new PDO($dsn, DB_USER, DB_PASS, [

        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,

        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,

        PDO::ATTR_EMULATE_PREPARES => false,

        PDO::ATTR_PERSISTENT => false

    ]);

} catch (PDOException $e) {

    error_log(
        'AIM CRM Database Error: ' . $e->getMessage()
    );

    http_response_code(500);

    exit(
        'Terjadi gangguan koneksi database. Silakan hubungi administrator.'
    );

}
