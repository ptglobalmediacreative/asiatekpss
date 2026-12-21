<?php
// Seluruh timestamp input account menggunakan zona waktu Indonesia Barat.
date_default_timezone_set('Asia/Jakarta');
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }
require_once __DIR__ . '/config/config.php';

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

/** Normalisasi nama perusahaan agar perbedaan kapital, tanda baca, dan urutan kata tidak mengelabui pemeriksaan. */
function companyNameTokens(string $name): array {
    $name = function_exists('mb_strtolower') ? mb_strtolower(trim($name), 'UTF-8') : strtolower(trim($name));
    $name = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name) ?? $name;
    $tokens = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $legalForms = ['pt', 'persero', 'perseroan', 'terbatas', 'cv', 'ud', 'tbk', 'inc', 'ltd'];
    $tokens = array_values(array_filter($tokens, static fn($token) => !in_array($token, $legalForms, true)));
    sort($tokens, SORT_STRING);
    return $tokens;
}

/**
 * Mencari nama yang sama atau sangat mirip.
 * Setiap kata hanya boleh dipasangkan satu kali; typo kecil seperti Putra/Putera tetap terdeteksi.
 */
function findSimilarCompany(PDO $pdo, string $companyName, int $excludeId = 0): ?string {
    $inputTokens = companyNameTokens($companyName);
    if (count($inputTokens) < 2) return null;

    $stmt = $pdo->prepare('SELECT id, company_name FROM accounts WHERE id <> :exclude_id');
    $stmt->execute(['exclude_id' => $excludeId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $row) {
        $existingName = trim((string)($row['company_name'] ?? ''));
        $existingTokens = companyNameTokens($existingName);
        if (count($existingTokens) < 2) continue;

        $matched = 0;
        $used = [];
        foreach ($inputTokens as $inputToken) {
            $bestIndex = -1;
            $bestScore = 0.0;
            foreach ($existingTokens as $index => $existingToken) {
                if (isset($used[$index])) continue;
                similar_text($inputToken, $existingToken, $percent);
                $score = ($inputToken === $existingToken) ? 100.0 : $percent;
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestIndex = $index;
                }
            }
            // Ambang 78% menangkap variasi ejaan pendek seperti Putra dan Putera.
            if ($bestIndex >= 0 && $bestScore >= 78.0) {
                $used[$bestIndex] = true;
                $matched++;
            }
        }

        $coverage = $matched / max(count($inputTokens), count($existingTokens));
        if ($matched >= 2 && $coverage >= 0.75) {
            return $existingName;
        }
    }
    return null;
}

/**
 * Susun ulang Customer ID berdasarkan urutan primary key yang tetap.
 * Primary key accounts.id tidak diubah agar relasi ke tabel lain tetap aman.
 * Nilai sementara dipakai agar unique index customer_id tidak bentrok saat renumber.
 */
function resequenceCustomerIds(PDO $pdo): void {
    $rows = $pdo->query('SELECT id FROM accounts ORDER BY id ASC FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN);
    $pdo->exec("UPDATE accounts SET customer_id = CONCAT('__AIM_TMP__', id)");
    $update = $pdo->prepare('UPDATE accounts SET customer_id = :customer_id WHERE id = :id');
    foreach ($rows as $index => $accountId) {
        $customerCode = 'CUS/AIM - ' . str_pad((string)($index + 1), 6, '0', STR_PAD_LEFT);
        $update->execute(['customer_id' => $customerCode, 'id' => (int)$accountId]);
    }
}

function acquireCustomerIdLock(PDO $pdo): void {
    $stmt = $pdo->query("SELECT GET_LOCK('aim_accounts_customer_id_sequence', 15)");
    if ((int)$stmt->fetchColumn() !== 1) {
        throw new RuntimeException('Sistem sedang memproses Customer ID. Silakan coba kembali.');
    }
}

function releaseCustomerIdLock(PDO $pdo): void {
    try { $pdo->query("SELECT RELEASE_LOCK('aim_accounts_customer_id_sequence')"); } catch (Throwable $e) {}
}

$fullName = $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User';
$roleName = $_SESSION['role'] ?? 'User';
$profilePhoto = null;
try {
    $photoStmt = $pdo->prepare('SELECT profile_photo FROM users WHERE id = :id LIMIT 1');
    $photoStmt->execute(['id' => $_SESSION['user_id']]);
    $profilePhoto = $photoStmt->fetchColumn() ?: null;
} catch (Throwable $e) {}
function accountInitials(string $name): string {
    $parts = preg_split('/\s+/', trim($name));
    return strtoupper(substr($parts[0] ?? 'U', 0, 1) . (count($parts) > 1 ? substr((string) end($parts), 0, 1) : ''));
}
$initials = accountInitials((string)$fullName);
$displayRole = ucwords(str_replace(['_', '-'], ' ', (string)$roleName));

// Hak input dan visibilitas account berdasarkan matriks role AIM.
$currentUserId = (int)$_SESSION['user_id'];
$normalizedRole = strtolower(trim(str_replace(['_', '-'], ' ', (string)$roleName)));
$isSalesRole = ($normalizedRole === 'sales');
$fullAccessRoles = ['it support', 'direksi', 'admin'];
$canViewAllAccounts = in_array($normalizedRole, $fullAccessRoles, true);
$canDeleteAccounts = in_array($normalizedRole, ['it support', 'direksi'], true);
$canAssignSales = in_array($normalizedRole, ['it support', 'direksi', 'admin', 'leader', 'sales manager'], true);
$currentUserLabel = (string)$fullName;
$assignableUsers = [];
$allowedAssigneeIds = [];
$allowedAssignmentRoles = [];

// Role yang boleh dipilih untuk penugasan oleh masing-masing role login.
$assignmentRoleMatrix = [
    'it support'    => ['sales', 'sales manager', 'direksi', 'leader', 'admin'],
    'direksi'       => ['sales', 'sales manager', 'direksi', 'leader', 'admin'],
    'admin'         => ['sales', 'sales manager', 'direksi', 'leader'],
    'leader'        => ['sales manager', 'sales'],
    'sales manager' => ['sales'],
    'sales'         => [],
];
$allowedAssignmentRoles = $assignmentRoleMatrix[$normalizedRole] ?? [];
try {
    $userRows = $pdo->query("SELECT id, full_name, username, role FROM users ORDER BY full_name ASC, username ASC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($userRows as $u) {
        $uRole = strtolower(trim(str_replace(['_', '-'], ' ', (string)($u['role'] ?? ''))));
        $u['display_name'] = trim((string)($u['full_name'] ?? '')) ?: (string)($u['username'] ?? ('User #' . $u['id']));
        $uid = (int)$u['id'];
        if ($uid === $currentUserId) $currentUserLabel = $u['display_name'];

        // Pengguna sendiri selalu dapat dipilih oleh IT Support, Direksi, Leader, Sales Manager, dan Sales.
        $isSelfAllowed = ($uid === $currentUserId && $normalizedRole !== 'admin');
        if ($isSelfAllowed || in_array($uRole, $allowedAssignmentRoles, true)) {
            $assignableUsers[$uid] = $u;
            $allowedAssigneeIds[] = $uid;
        }
    }
} catch (Throwable $e) {
    $fallback = ['id'=>$currentUserId, 'display_name'=>$currentUserLabel, 'role'=>$roleName];
    if ($normalizedRole !== 'admin') {
        $assignableUsers[$currentUserId] = $fallback;
        $allowedAssigneeIds[] = $currentUserId;
    }
}
$allowedAssigneeIds = array_values(array_unique(array_map('intval', $allowedAssigneeIds)));
$defaultAssigneeId = $currentUserId;
if ($normalizedRole === 'admin' && !empty($allowedAssigneeIds)) {
    $defaultAssigneeId = (int)$allowedAssigneeIds[0];
}


if (empty($_SESSION['csrf_accounts'])) $_SESSION['csrf_accounts'] = bin2hex(random_bytes(32));
$businessTypes = ['PT','CV','UD','Perorangan'];
$customerTypes = ['Reseller','KAC','Reguler'];
$sectors = ['Pertambangan','Perkebunan','Kontruksi','Quarry','Kehutanan','Rental','Lainnya'];
$leadSources = ['Call','Chat','Meeting','Canvasing','Referensi','Website'];
$success = ''; $error = ''; $openModal = '';
$old = [
    'company_name'=>'','business_type'=>'','customer_type'=>'','business_sector'=>'','business_sector_other'=>'',
    'business_type_detail'=>'','city'=>'','province'=>'','annual_purchase_potential'=>'','current_supplier'=>'',
    'lead_source'=>'','reference_name'=>'','assigned_to'=>(string)$defaultAssigneeId,
    'full_address'=>'','pic_name'=>'','pic_phone'=>'','pic_email'=>'','npwp'=>''
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['form_action'] ?? 'create');
    $id = (int)($_POST['account_id'] ?? 0);
    foreach ($old as $key => $_) $old[$key] = trim((string)($_POST[$key] ?? ''));
    $token = (string)($_POST['csrf_token'] ?? '');
    $openModal = $action === 'update' ? 'edit' : 'create';
    $isDeleteAction = ($action === 'delete');
    $postedAssignee = $canAssignSales ? (int)($_POST['assigned_to'] ?? $defaultAssigneeId) : $currentUserId;
    if (!$canAssignSales) $postedAssignee = $currentUserId;
    $old['assigned_to'] = (string)$postedAssignee;


    if (!hash_equals($_SESSION['csrf_accounts'], $token)) {
        $error = 'Sesi formulir tidak valid. Muat ulang halaman dan coba kembali.';
    } elseif ($isDeleteAction) {
        if (!$canDeleteAccounts) {
            $error = 'Hanya IT Support dan Direksi yang dapat menghapus account.';
        } elseif ($id < 1) {
            $error = 'Data account yang akan dihapus tidak valid.';
        } else {
            $lockAcquired = false;
            try {
                acquireCustomerIdLock($pdo);
                $lockAcquired = true;
                $pdo->beginTransaction();
                $fileStmt = $pdo->prepare('SELECT npwp_file FROM accounts WHERE id = :id LIMIT 1 FOR UPDATE');
                $fileStmt->execute(['id' => $id]);
                $npwpFile = $fileStmt->fetchColumn();
                $deleteStmt = $pdo->prepare('DELETE FROM accounts WHERE id = :id');
                $deleteStmt->execute(['id' => $id]);
                if ($deleteStmt->rowCount() > 0) {
                    resequenceCustomerIds($pdo);
                    $pdo->commit();
                    if ($npwpFile && basename((string)$npwpFile) === (string)$npwpFile) {
                        $npwpPath = __DIR__ . '/uploads/npwp/' . $npwpFile;
                        if (is_file($npwpPath)) @unlink($npwpPath);
                    }
                    $success = 'Data account berhasil dihapus dan Customer ID sudah dirapikan kembali.';
                } else {
                    $pdo->rollBack();
                    $error = 'Data account tidak ditemukan atau sudah dihapus.';
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = 'Data account gagal dihapus. Periksa relasi database terlebih dahulu.';
            } finally {
                if ($lockAcquired) releaseCustomerIdLock($pdo);
            }
        }
    } elseif (!$canViewAllAccounts && empty($allowedAssigneeIds)) {
        $error = 'Role Anda belum memiliki hak akses ke Account Management.';
    } elseif (!$canViewAllAccounts && $action === 'update' && $id > 0) {
        if (empty($allowedAssigneeIds)) {
            $error = 'Role Anda tidak memiliki akses untuk mengubah account.';
        } else {
            $placeholders = implode(',', array_fill(0, count($allowedAssigneeIds), '?'));
            $ownershipCheck = $pdo->prepare('SELECT id FROM accounts WHERE id = ? AND assigned_to IN (' . $placeholders . ') LIMIT 1');
            $ownershipCheck->execute(array_merge([$id], $allowedAssigneeIds));
            if (!$ownershipCheck->fetchColumn()) $error = 'Anda tidak memiliki akses untuk mengubah account ini.';
        }
    }
    if ($error === '' && $canAssignSales && !in_array($postedAssignee, $allowedAssigneeIds, true)) {
        $error = 'Pilihan penanggung jawab account tidak valid untuk role Anda.';
    }
    if ($error === '' && !$isDeleteAction) {
        if (in_array('', array_intersect_key($old, array_flip(['company_name','business_type','customer_type','business_sector','business_type_detail','city','province','annual_purchase_potential','current_supplier','lead_source','full_address','pic_name','pic_phone','pic_email'])), true)) {
            $error = 'Mohon lengkapi semua kolom wajib.';
        } elseif (!in_array($old['business_type'], $businessTypes, true) || !in_array($old['customer_type'], $customerTypes, true) || !in_array($old['business_sector'], $sectors, true)) {
            $error = 'Pilihan kategori tidak valid.';
        } elseif ($old['business_sector'] === 'Lainnya' && $old['business_sector_other'] === '') {
            $error = 'Mohon isi nama sektor usaha lainnya.';
        } elseif (!in_array($old['lead_source'], $leadSources, true)) {
            $error = 'Mohon pilih Lead Source yang valid.';
        } elseif ($old['lead_source'] === 'Referensi' && $old['reference_name'] === '') {
            $error = 'Mohon isi Nama Referensi.';
        } elseif (!filter_var($old['pic_email'], FILTER_VALIDATE_EMAIL)) {
            $error = 'Format Email PIC tidak valid.';
        } elseif (!preg_match('/^[0-9+() .-]{8,20}$/', $old['pic_phone'])) {
            $error = 'Nomor HP PIC tidak valid.';
        } elseif ($action === 'update' && $id < 1) {
            $error = 'Data account yang akan diperbarui tidak valid.';
        }
    }
    if ($error === '' && !$isDeleteAction) {
        try {
            $duplicateCompany = findSimilarCompany($pdo, $old['company_name'], $action === 'update' ? $id : 0);
            if ($duplicateCompany !== null) {
                $error = 'Nama Perusahaan sudah ada yang terdaftar atau terindikasi sama dengan: ' . $duplicateCompany . '. Periksa kembali nama perusahaan sebelum menyimpan.';
            }
        } catch (Throwable $e) {
            $error = 'Nama Perusahaan belum dapat divalidasi. Silakan coba kembali.';
        }
    }

    if ($error === '' && !$isDeleteAction) {
        $uploadName = null;
        try {
            if (isset($_FILES['npwp_file']) && $_FILES['npwp_file']['error'] !== UPLOAD_ERR_NO_FILE) {
                if ($_FILES['npwp_file']['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Upload file NPWP gagal. Coba kembali.');
                if ($_FILES['npwp_file']['size'] > 5 * 1024 * 1024) throw new RuntimeException('Ukuran file NPWP maksimal 5 MB.');
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = $finfo->file($_FILES['npwp_file']['tmp_name']);
                $allowed = ['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png'];
                if (!isset($allowed[$mime])) throw new RuntimeException('File NPWP hanya boleh PDF, JPG, atau PNG.');
                $dir = __DIR__ . '/uploads/npwp';
                if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('Folder upload NPWP tidak dapat dibuat.');
                $uploadName = 'npwp_' . bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
                if (!move_uploaded_file($_FILES['npwp_file']['tmp_name'], $dir . '/' . $uploadName)) throw new RuntimeException('File NPWP tidak berhasil disimpan.');
            }
            $params = $old;
            if ($action === 'update') {
                $sql = 'UPDATE accounts SET company_name=:company_name,business_type=:business_type,customer_type=:customer_type,business_sector=:business_sector,business_sector_other=:business_sector_other,business_type_detail=:business_type_detail,city=:city,province=:province,annual_purchase_potential=:annual_purchase_potential,current_supplier=:current_supplier,assigned_to=:assigned_to,lead_source=:lead_source,reference_name=:reference_name,full_address=:full_address,pic_name=:pic_name,pic_phone=:pic_phone,pic_email=:pic_email,npwp=:npwp';
                if ($uploadName !== null) { $sql .= ',npwp_file=:npwp_file'; $params['npwp_file'] = $uploadName; }
                $sql .= ' WHERE id=:id'; $params['id'] = $id; $params['assigned_to'] = $postedAssignee;
                $pdo->prepare($sql)->execute($params);
                $success = 'Data account berhasil diperbarui.';
            } else {
                $lockAcquired = false;
                try {
                    acquireCustomerIdLock($pdo);
                    $lockAcquired = true;
                    $pdo->beginTransaction();
                    $params['npwp_file'] = $uploadName;
                    $params['created_by'] = $currentUserId; $params['assigned_to'] = $postedAssignee;
                    $params['created_at'] = date('Y-m-d H:i:s'); // Waktu input pertama dalam WIB.
                    $sql = 'INSERT INTO accounts (company_name,business_type,customer_type,business_sector,business_sector_other,business_type_detail,city,province,annual_purchase_potential,current_supplier,lead_source,reference_name,full_address,pic_name,pic_phone,pic_email,npwp,npwp_file,created_by,assigned_to,created_at) VALUES (:company_name,:business_type,:customer_type,:business_sector,:business_sector_other,:business_type_detail,:city,:province,:annual_purchase_potential,:current_supplier,:lead_source,:reference_name,:full_address,:pic_name,:pic_phone,:pic_email,:npwp,:npwp_file,:created_by,:assigned_to,:created_at)';
                    $pdo->prepare($sql)->execute($params);
                    $newAccountId = (int)$pdo->lastInsertId();
                    resequenceCustomerIds($pdo);
                    $codeStmt = $pdo->prepare('SELECT customer_id FROM accounts WHERE id = :id LIMIT 1');
                    $codeStmt->execute(['id' => $newAccountId]);
                    $customerCode = (string)$codeStmt->fetchColumn();
                    $pdo->commit();
                    $success = 'Account baru berhasil ditambahkan. Customer ID: ' . $customerCode;
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                } finally {
                    if ($lockAcquired) releaseCustomerIdLock($pdo);
                }
            }
            $old = array_fill_keys(array_keys($old), '');
            $openModal = '';
        } catch (Throwable $e) {
            $error = $e instanceof RuntimeException ? $e->getMessage() : 'Data account gagal disimpan. Pastikan SQL database sudah dijalankan.';
        }
    }
}

try {
    $accountSql = "SELECT a.*, COALESCE(NULLIF(u.full_name, ''), u.username) AS assigned_sales_name, u.username AS assigned_sales_username
                   FROM accounts a LEFT JOIN users u ON u.id = a.assigned_to";
    if ($canViewAllAccounts) {
        $accounts = $pdo->query($accountSql . " ORDER BY a.created_at DESC, a.id DESC")->fetchAll(PDO::FETCH_ASSOC);
    } elseif (!empty($allowedAssigneeIds)) {
        $placeholders = implode(',', array_fill(0, count($allowedAssigneeIds), '?'));
        $stmtAccounts = $pdo->prepare($accountSql . " WHERE a.assigned_to IN (" . $placeholders . ") ORDER BY a.created_at DESC, a.id DESC");
        $stmtAccounts->execute($allowedAssigneeIds);
        $accounts = $stmtAccounts->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $accounts = [];
    }
} catch (Throwable $e) {
    $accounts = [];
    $error = $error ?: 'Tabel accounts belum tersedia. Jalankan file SQL migration terlebih dahulu.';
}
$totalAccounts = count($accounts);
$accountSummary = array_fill_keys($customerTypes, 0);
foreach ($accounts as $account) {
    $type = (string)($account['customer_type'] ?? '');
    if (isset($accountSummary[$type])) $accountSummary[$type]++;
}


// Opsi filter sektor hanya diambil dari sektor yang benar-benar sudah tersimpan.
$availableSectors = [];
foreach ($accounts as $account) {
    $sectorValue = trim((string)($account['business_sector'] ?? ''));
    if ($sectorValue !== '' && !in_array($sectorValue, $availableSectors, true)) {
        $availableSectors[] = $sectorValue;
    }
}

?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Account Management | AIM PSS</title>
    <link rel="icon" type="image/png" href="images/favicon.png">
    <link rel="stylesheet" href="css/dashboard.css?v=4.0">
    <link rel="stylesheet" href="css/sidebar.css?v=3.0">
    <link rel="stylesheet" href="css/account-management.css?v=5.0">
<link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
</head>
<body class="account-management-page">
<div class="app-shell">
    <?php include __DIR__ . '/sidebar.php'; ?>
<main class="content user-management-content">
            <div class="um-heading am-heading">
                <div>
                    
                    <h1>Account Management</h1>
                    <p>Kelola data perusahaan, klasifikasi customer, dan informasi PIC.</p>
                </div>
            </div>
            <?php if ($success): ?><div class="um-notice success"><?= h($success) ?></div><?php endif; ?>
            <?php if ($error): ?><div class="um-notice error"><?= h($error) ?></div><?php endif; ?>

            <div class="am-summary" aria-label="Ringkasan Account Management">
                <?php foreach (['Total Account'=>$totalAccounts] + $accountSummary as $label => $count):
                    $filter = $label === 'Total Account' ? '' : $label; ?>
                    <button type="button" class="am-stat <?= h($filter === '' ? 'total' : strtolower($filter)) ?>" data-account-stat="<?= h($filter) ?>" aria-pressed="<?= $filter === '' ? 'true' : 'false' ?>">
                        <span><?= h($label) ?></span>
                        <strong><?= number_format($count, 0, ',', '.') ?></strong>
                        <small><?= $filter === '' ? 'Semua account' : 'Lihat account' ?></small>
                    </button>
                <?php endforeach; ?>
            </div>
            <section class="um-users-card am-panel">
                <div class="am-panel-heading">
                    <div><h2>Daftar Account Management</h2><p>Data customer sesuai hak akses Anda · Waktu WIB</p></div>
                    <button type="button" class="am-reset" id="resetAccountFilters">Reset Filter</button>
                </div>
                <div class="um-toolbar am-toolbar">
                    <div class="um-toolbar-left">
                        <label class="um-search"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="10.5" cy="10.5" r="6.5"/><path d="m16 16 5 5"/></svg><input type="search" id="accountSearch" aria-label="Cari account" placeholder="Cari perusahaan, PIC..."></label>
                        <select id="customerFilter" class="um-filter" aria-label="Filter tipe customer">
                            <option value="">Semua Tipe Customer</option>
                            <?php foreach ($customerTypes as $v): ?><option value="<?= h($v) ?>"><?= h($v) ?></option><?php endforeach; ?>
                        </select>
                        <select id="sectorFilter" class="um-filter" aria-label="Filter sektor usaha">
                            <option value="">Semua Sektor</option>
                            <?php foreach ($availableSectors as $v): ?><option value="<?= h($v) ?>"><?= h($v) ?></option><?php endforeach; ?>
                        </select>
                        <div class="month-filter-compact" id="monthFilterWrap">
                            <label id="accountMonthLabel" for="monthFilter">Pilih Bulan</label>
                            <input type="month" id="monthFilter" class="month-filter-input" aria-label="Pilih Bulan" title="Pilih Bulan" placeholder="YYYY-MM">
                            <button type="button" id="clearMonthFilter" class="month-filter-clear" aria-label="Hapus filter bulan" title="Tampilkan semua bulan" hidden>×</button>
                            <svg class="am-calendar" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4m8-4v4M3 10h18"/></svg>
                        </div>
                    </div>
                    <div class="um-toolbar-right">
                        <button type="button" class="um-export" id="exportAccounts"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v13m-5-5 5 5 5-5M4 16v4h16v-4"/></svg> Export</button>
                        <button type="button" class="um-primary" id="openCreateModal"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg> Add Account</button>
                    </div>
                </div>

                <div class="um-table-wrap">
                    <table class="um-table account-table" id="accountsTable">
                        <thead><tr>
                            <th>No</th><th>Customer ID</th><th>Tanggal Input</th><th>Nama Perusahaan</th><th>Tipe Customer</th><th>Sektor Usaha</th><th>Jenis Usaha</th><th>Kota</th><th>Provinsi</th><th class="um-action-head">Aksi</th>
                        </tr></thead>
                        <tbody id="accountsTableBody">
                        <?php if (!$accounts): ?>
                            <tr><td colspan="10" class="um-empty">Belum ada data account.</td></tr>
                        <?php else: foreach ($accounts as $i => $a):
                            $searchText = strtolower(implode(' ', [$a['customer_id'] ?? '', $a['company_name'] ?? '', $a['pic_name'] ?? '', $a['city'] ?? '', $a['pic_email'] ?? '', $a['pic_phone'] ?? '', $a['business_type_detail'] ?? '', $a['business_sector_other'] ?? '', $a['province'] ?? '', $a['annual_purchase_potential'] ?? '', $a['current_supplier'] ?? '', $a['lead_source'] ?? '', $a['reference_name'] ?? '']));
                        ?>
                            <?php
                                $accountCreatedAt = trim((string)($a['created_at'] ?? ''));
                                $accountMonth = '';
                                $accountCreatedLabel = '-';
                                if ($accountCreatedAt !== '' && $accountCreatedAt !== '0000-00-00 00:00:00') {
                                    try {
                                        $accountCreatedDate = new DateTimeImmutable($accountCreatedAt, new DateTimeZone('Asia/Jakarta'));
                                        $accountMonth = $accountCreatedDate->format('Y-m');
                                        $accountCreatedLabel = $accountCreatedDate->format('d-m-Y H:i') . ' WIB';
                                    } catch (Throwable $e) {}
                                }
                            ?>
                            <tr data-search="<?= h($searchText) ?>" data-customer="<?= h($a['customer_type']) ?>" data-sector="<?= h($a['business_sector']) ?>" data-month="<?= h($accountMonth) ?>">
                                <td><?= $i + 1 ?></td>
                                <td><span class="customer-id-badge"><?= h($a['customer_id'] ?? '-') ?></span></td>
                                <td><?= h($accountCreatedLabel) ?></td>
                                <td><div class="um-person"><strong><?= h($a['company_name'] . ', ' . $a['business_type']) ?></strong></div></td>
                                <td><span class="um-role am-type <?= h(strtolower($a['customer_type'])) ?>"><?= h($a['customer_type']) ?></span></td>
                                <td><?= h($a['business_sector'] === 'Lainnya' && !empty($a['business_sector_other']) ? 'Lainnya: ' . $a['business_sector_other'] : $a['business_sector']) ?></td>
                                <td><?= h($a['business_type_detail']) ?></td>
                                <td><?= h($a['city']) ?></td>
                                <td><?= h($a['province'] ?? '') ?></td>
                                <td class="um-action-cell">
                                    <div class="um-row-actions">
                                        <button type="button" class="um-icon-action js-edit-account" title="Edit" aria-label="Edit account" data-account='<?= h(json_encode($a, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG)) ?>'> <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m14 5 5 5M4 20l4.5-1 12-12a2 2 0 0 0 0-3l-.5-.5a2 2 0 0 0-3 0l-12 12L4 20Z"/></svg></button>
                                        <button type="button" class="um-icon-action am-detail-action js-detail-account" title="Detail" aria-label="Detail account" data-account='<?= h(json_encode($a, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG)) ?>'> <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg></button>
                                        <?php if ($canDeleteAccounts): ?>
                                            <form method="post" class="inline-delete-form" onsubmit="return confirm('Hapus account ini? Data yang dihapus tidak dapat dikembalikan.');">
                                                <input type="hidden" name="form_action" value="delete">
                                                <input type="hidden" name="account_id" value="<?= (int)$a['id'] ?>">
                                                <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_accounts']) ?>">
                                                <button type="submit" class="um-icon-action am-delete-action" title="Hapus" aria-label="Hapus account"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7M14 10v7"/></svg></button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>

                <div class="um-table-footer">
                    <div class="um-rows-control">Baris per halaman
                        <select id="rowsPerPage" aria-label="Baris per halaman"><option>10</option><option>25</option><option>50</option></select>
                        <span id="rowCount" aria-live="polite"><?= number_format($totalAccounts) ?> account</span>
                    </div>
                    <div class="um-pagination" id="accountPagination" aria-label="Halaman account"></div>
                </div>
            </section>
        </main>
    </div>
</div>

<div class="um-modal-backdrop" id="createModal" hidden>
    <section class="um-modal-card" role="dialog" aria-modal="true" aria-labelledby="createModalTitle">
        <div class="um-card-title um-form-heading">
            <div><h2 id="createModalTitle">Tambah Account Baru</h2><p>Lengkapi informasi perusahaan dan PIC.</p></div>
            <button type="button" class="am-modal-close js-close-modal" aria-label="Tutup">×</button>
        </div>
        <form method="post" enctype="multipart/form-data" class="account-form" autocomplete="off" novalidate>
            <input type="hidden" name="form_action" value="create">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_accounts']) ?>">
            <div class="am-form-body">
            <?php if ($error && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_action'] ?? 'create') === 'create'): ?><div class="um-notice error" role="alert"><?= h($error) ?></div><?php endif; ?>
            <div class="account-validation-warning" role="alert" aria-live="polite" hidden></div>
            <section class="am-form-section">
                <h3>Informasi Perusahaan</h3>
                <div class="um-form-grid">
                <div class="customer-id-info um-full"><span>Customer ID</span><strong>Otomatis dibuat setelah account disimpan</strong></div>
                <label class="um-full">Sales <em>*</em><?php if ($canAssignSales): ?><select name="assigned_to" id="create_assigned_to" required><?php foreach ($assignableUsers as $u): ?><option value="<?= (int)$u['id'] ?>" <?= (int)$u['id']===(int)($old['assigned_to'] ?: $defaultAssigneeId)?'selected':'' ?>><?= h($u['display_name']) ?><?= (int)$u['id']===$currentUserId?' (Saya)':'' ?><?= ' — ' . h(ucwords(str_replace(['_', '-'], ' ', (string)($u['role'] ?? 'User')))) ?></option><?php endforeach; ?></select><?php else: ?><input value="<?= h($currentUserLabel) ?>" readonly><input type="hidden" name="assigned_to" value="<?= $currentUserId ?>"><?php endif; ?></label>
                <label class="um-full">Nama Perusahaan <em>*</em><input name="company_name" maxlength="180" required value="<?= h($old['company_name']) ?>" placeholder="Contoh : Asiatek Indo Makmur "></label>
                <label>Badan Usaha <em>*</em><select name="business_type" required><option value="">Pilih Badan Usaha</option><?php foreach ($businessTypes as $v): ?><option value="<?= h($v) ?>" <?= $old['business_type']===$v?'selected':'' ?>><?= h($v) ?></option><?php endforeach; ?></select></label>
                <label>Tipe Customer <em>*</em><select name="customer_type" required><option value="">Pilih Tipe Customer</option><?php foreach ($customerTypes as $v): ?><option value="<?= h($v) ?>" <?= $old['customer_type']===$v?'selected':'' ?>><?= h($v) ?></option><?php endforeach; ?></select></label>
                <label>Sektor Usaha <em>*</em><select name="business_sector" id="create_business_sector" required><option value="">Pilih Sektor Usaha</option><?php foreach ($sectors as $v): ?><option value="<?= h($v) ?>" <?= $old['business_sector']===$v?'selected':'' ?>><?= h($v) ?></option><?php endforeach; ?></select></label>
                <label class="account-sector-other-field" id="createSectorOtherWrap" hidden>Sebutkan Sektor Usaha <em>*</em><input name="business_sector_other" id="create_business_sector_other" maxlength="120" value="<?= h($old['business_sector_other']) ?>" placeholder="Contoh : Industri manufaktur"></label>
                <label>Jenis Usaha <em>*</em><input name="business_type_detail" maxlength="150" required value="<?= h($old['business_type_detail']) ?>" placeholder="Contoh : Kontraktor tambang"></label>
                <label>Kota <em>*</em><input name="city" maxlength="100" required value="<?= h($old['city']) ?>" placeholder="Nama kota"></label>
                <label>Provinsi <em>*</em><input name="province" maxlength="100" required value="<?= h($old['province']) ?>" placeholder="Nama provinsi"></label>
                <label class="um-full">Alamat Lengkap <em>*</em><textarea name="full_address" rows="2" required placeholder="Alamat lengkap perusahaan"><?= h($old['full_address']) ?></textarea></label>
                </div>
            </section>
            <section class="am-form-section">
                <h3>Potensi &amp; Sumber Customer</h3>
                <div class="um-form-grid">
                <label>Potensi Pembelian Tahunan <em>*</em><input name="annual_purchase_potential" maxlength="120" required value="<?= h($old['annual_purchase_potential']) ?>" placeholder="Potensi Pembelian Tahunan"></label>
                <label>Kompetitor Saat Ini <em>*</em><input name="current_supplier" maxlength="180" required value="<?= h($old['current_supplier']) ?>" placeholder="Nama kompetitor saat ini"></label>
                <label>Lead Source <em>*</em><select name="lead_source" id="create_lead_source" required><option value="">Pilih Lead Source</option><?php foreach ($leadSources as $v): ?><option value="<?= h($v) ?>" <?= $old['lead_source']===$v?'selected':'' ?>><?= h($v) ?></option><?php endforeach; ?></select></label>
                <label id="createReferenceNameWrap" hidden>Nama Referensi <em>*</em><input name="reference_name" id="create_reference_name" maxlength="180" value="<?= h($old['reference_name']) ?>" placeholder="Masukkan nama pemberi referensi"></label>
                </div>
            </section>
            <section class="am-form-section">
                <h3>Informasi Person in Charge (PIC)</h3>
                <div class="um-form-grid">
                <label>Nama PIC <em>*</em><input name="pic_name" maxlength="150" required value="<?= h($old['pic_name']) ?>" placeholder="Nama PIC"></label>
                <label>Nomor HP PIC <em>*</em><input name="pic_phone" maxlength="20" required value="<?= h($old['pic_phone']) ?>" placeholder="08xxxxxxxxxx"></label>
                <label class="um-full">Email PIC <em>*</em><input type="email" name="pic_email" maxlength="150" required value="<?= h($old['pic_email']) ?>" placeholder="pic@perusahaan.com"></label>
                </div>
            </section>
            <section class="am-form-section">
                <h3>Dokumen Perusahaan <small>(Opsional)</small></h3>
                <div class="um-form-grid">
                <label class="account-npwp-field">NPWP <span class="um-inline-note">(Optional)</span><input name="npwp" maxlength="40" value="<?= h($old['npwp']) ?>" placeholder="Nomor NPWP"></label>
                <label class="account-upload-field">Upload NPWP <input type="file" name="npwp_file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"><small>PDF/JPG/PNG, maks. 5 MB</small></label>
                </div>
            </section>
            </div>
            <div class="um-actions"><span><em>*</em> Wajib diisi</span><div class="am-footer-buttons"><button type="button" class="am-cancel js-close-modal">Batal</button><button type="submit" class="um-primary">Simpan Account</button></div></div>
        </form>
    </section>
</div>

<div class="um-modal-backdrop" id="editModal" hidden>
    <section class="um-modal-card" role="dialog" aria-modal="true" aria-labelledby="editModalTitle">
        <div class="um-card-title um-form-heading">
            <div><h2 id="editModalTitle">Edit Account</h2><p>Perbarui informasi perusahaan dan PIC.</p></div>
            <button type="button" class="am-modal-close js-close-modal" aria-label="Tutup">×</button>
        </div>
        <form method="post" enctype="multipart/form-data" class="account-form" autocomplete="off" novalidate id="editAccountForm">
            <input type="hidden" name="form_action" value="update">
            <input type="hidden" name="account_id" id="edit_account_id">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_accounts']) ?>">
            <div class="am-form-body">
            <?php if ($error && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_action'] ?? 'create') === 'update'): ?><div class="um-notice error" role="alert"><?= h($error) ?></div><?php endif; ?>
            <div class="account-validation-warning" role="alert" aria-live="polite" hidden></div>
            <section class="am-form-section">
                <h3>Informasi Perusahaan</h3>
                <div class="um-form-grid">
                <label class="um-full">Nama Perusahaan <em>*</em><input name="company_name" id="edit_company_name" maxlength="180" required></label>
                <label class="um-full">Sales <em>*</em><?php if ($canAssignSales): ?><select name="assigned_to" id="edit_assigned_to" required><?php foreach ($assignableUsers as $u): ?><option value="<?= (int)$u['id'] ?>"><?= h($u['display_name']) ?><?= (int)$u['id']===$currentUserId?' (Saya)':'' ?><?= ' — ' . h(ucwords(str_replace(['_', '-'], ' ', (string)($u['role'] ?? 'User')))) ?></option><?php endforeach; ?></select><?php else: ?><input id="edit_assigned_to_label" value="<?= h($currentUserLabel) ?>" readonly><input type="hidden" name="assigned_to" id="edit_assigned_to" value="<?= $currentUserId ?>"><?php endif; ?></label>
                <label>Badan Usaha <em>*</em><select name="business_type" id="edit_business_type" required><option value="">Pilih Badan Usaha</option><?php foreach ($businessTypes as $v): ?><option value="<?= h($v) ?>"><?= h($v) ?></option><?php endforeach; ?></select></label>
                <label>Tipe Customer <em>*</em><select name="customer_type" id="edit_customer_type" required><option value="">Pilih Tipe Customer</option><?php foreach ($customerTypes as $v): ?><option value="<?= h($v) ?>"><?= h($v) ?></option><?php endforeach; ?></select></label>
                <label>Sektor Usaha <em>*</em><select name="business_sector" id="edit_business_sector" required><option value="">Pilih Sektor Usaha</option><?php foreach ($sectors as $v): ?><option value="<?= h($v) ?>"><?= h($v) ?></option><?php endforeach; ?></select></label>
                <label class="account-sector-other-field" id="editSectorOtherWrap" hidden>Sebutkan Sektor Usaha <em>*</em><input name="business_sector_other" id="edit_business_sector_other" maxlength="120" placeholder="Contoh : Industri manufaktur"></label>
                <label>Jenis Usaha <em>*</em><input name="business_type_detail" id="edit_business_type_detail" maxlength="150" required></label>
                <label>Kota <em>*</em><input name="city" id="edit_city" maxlength="100" required></label>
                <label>Provinsi <em>*</em><input name="province" id="edit_province" maxlength="100" required placeholder="Nama provinsi"></label>
                <label class="um-full">Alamat Lengkap <em>*</em><textarea name="full_address" id="edit_full_address" rows="2" required></textarea></label>
                </div>
            </section>
            <section class="am-form-section">
                <h3>Potensi &amp; Sumber Customer</h3>
                <div class="um-form-grid">
                <label>Potensi Pembelian Tahunan <em>*</em><input name="annual_purchase_potential" id="edit_annual_purchase_potential" maxlength="120" required placeholder="Potensi Pembelian Per Tahun"></label>
                <label>Kompetitor Saat Ini <em>*</em><input name="current_supplier" id="edit_current_supplier" maxlength="180" required placeholder="Nama Kompetitor Saat Ini"></label>
                <label>Lead Source <em>*</em><select name="lead_source" id="edit_lead_source" required><option value="">Pilih Lead Source</option><?php foreach ($leadSources as $v): ?><option value="<?= h($v) ?>"><?= h($v) ?></option><?php endforeach; ?></select></label>
                <label id="editReferenceNameWrap" hidden>Nama Referensi <em>*</em><input name="reference_name" id="edit_reference_name" maxlength="180" placeholder="Masukkan nama pemberi referensi"></label>
                </div>
            </section>
            <section class="am-form-section">
                <h3>Informasi Person in Charge (PIC)</h3>
                <div class="um-form-grid">
                <label>Nama PIC <em>*</em><input name="pic_name" id="edit_pic_name" maxlength="150" required></label>
                <label>Nomor HP PIC <em>*</em><input name="pic_phone" id="edit_pic_phone" maxlength="20" required></label>
                <label class="um-full">Email PIC <em>*</em><input type="email" name="pic_email" id="edit_pic_email" maxlength="150" required></label>
                </div>
            </section>
            <section class="am-form-section">
                <h3>Dokumen Perusahaan <small>(Opsional)</small></h3>
                <div class="um-form-grid">
                <label class="account-npwp-field">NPWP <span class="um-inline-note">(Optional)</span><input name="npwp" id="edit_npwp" maxlength="40"></label>
                <label class="account-upload-field">Upload NPWP <input type="file" name="npwp_file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"><small>PDF/JPG/PNG, maks. 5 MB</small></label>
                </div>
            </section>
            </div>
            <div class="um-actions"><span>Kosongkan upload jika dokumen tidak diganti.</span><div class="am-footer-buttons"><button type="button" class="am-cancel js-close-modal">Batal</button><button type="submit" class="um-primary">Simpan Perubahan</button></div></div>
        </form>
    </section>
</div>

<div class="um-modal-backdrop" id="detailModal" hidden>
    <section class="um-modal-card um-detail-modal" role="dialog" aria-modal="true" aria-labelledby="detailModalTitle">
        <div class="um-card-title um-form-heading">
            <div><h2 id="detailModalTitle">Detail Account</h2><p>Informasi lengkap perusahaan dan PIC.</p></div>
            <button type="button" class="am-modal-close js-close-modal" aria-label="Tutup">×</button>
        </div>
        <div class="am-form-body" id="detailAccountContent"></div>
        <div class="um-actions am-detail-footer"><button type="button" class="am-cancel js-close-modal">Tutup</button></div>
    </section>
</div>

<script>
(function () {
const modalIds = ['createModal','editModal','detailModal'];
    const modals = modalIds.map(id => document.getElementById(id));
    let previousFocus = null;
    function openModal(modal) {
        if (!modal) return;
        previousFocus = document.activeElement;
        modal.hidden = false;
        document.body.classList.add('um-modal-open');
        const body = modal.querySelector('.am-form-body');
        if (body) body.scrollTop = 0;
        modal.querySelector('.am-modal-close')?.focus();
    }
    function closeModal(modal) {
        if (!modal || modal.hidden) return;
        modal.hidden = true;
        if (!modals.some(m => !m.hidden)) document.body.classList.remove('um-modal-open');
        previousFocus?.focus();
    }

    // Validasi di dalam modal: tampilkan warning dan arahkan pengguna ke kolom yang belum lengkap.
    document.querySelectorAll('.account-form').forEach(form => {
        const warning = form.querySelector('.account-validation-warning');
        form.addEventListener('submit', event => {
            form.querySelectorAll('.field-invalid').forEach(el => el.classList.remove('field-invalid'));
            if (!form.checkValidity()) {
                event.preventDefault();
                const invalidFields = Array.from(form.querySelectorAll('input, select, textarea'))
                    .filter(el => el.willValidate && !el.checkValidity());
                invalidFields.forEach(el => el.classList.add('field-invalid'));
                if (warning) {
                    warning.hidden = false;
                    warning.innerHTML = '<strong>Data belum lengkap.</strong> Mohon periksa kolom bertanda * dan lengkapi semua data wajib sebelum menyimpan.';
                }
                const firstInvalid = invalidFields[0];
                if (firstInvalid) {
                    firstInvalid.scrollIntoView({behavior:'smooth', block:'center'});
                    window.setTimeout(() => firstInvalid.reportValidity(), 250);
                }
                return;
            }
            if (warning) warning.hidden = true;
        });
        form.querySelectorAll('input, select, textarea').forEach(field => {
            field.addEventListener('input', () => {
                if (field.checkValidity()) field.classList.remove('field-invalid');
                if (warning && !form.querySelector('.field-invalid') && form.checkValidity()) warning.hidden = true;
            });
            field.addEventListener('change', () => {
                if (field.checkValidity()) field.classList.remove('field-invalid');
                if (warning && !form.querySelector('.field-invalid') && form.checkValidity()) warning.hidden = true;
            });
        });
    });
    document.getElementById('openCreateModal')?.addEventListener('click', () => openModal(document.getElementById('createModal')));
    document.querySelectorAll('.js-close-modal').forEach(b => b.addEventListener('click', () => closeModal(b.closest('.um-modal-backdrop'))));
    modals.forEach(m => m.addEventListener('click', e => { if (e.target === m) closeModal(m); }));
    document.addEventListener('keydown', e => {
        const activeModal = modals.find(m => !m.hidden);
        if (!activeModal) return;
        if (e.key === 'Escape') { closeModal(activeModal); return; }
        if (e.key === 'Tab') {
            const controls = Array.from(activeModal.querySelectorAll('button, a[href], input, select, textarea'))
                .filter(el => !el.disabled && el.tabIndex >= 0 && el.getClientRects().length > 0);
            if (!controls.length) return;
            const first = controls[0], last = controls[controls.length - 1];
            if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
        }
    });

    const tbody = document.getElementById('accountsTableBody');
    const allRows = tbody ? Array.from(tbody.querySelectorAll('tr[data-search]')) : [];
    const search = document.getElementById('accountSearch');
    const customer = document.getElementById('customerFilter');
    const sector = document.getElementById('sectorFilter');
    const month = document.getElementById('monthFilter');
    const monthWrap = document.getElementById('monthFilterWrap');
    const clearMonthFilter = document.getElementById('clearMonthFilter');
    const monthLabel = document.getElementById('accountMonthLabel');
    if (month.type !== 'month') monthWrap.classList.add('am-month-fallback');
    const syncMonthFilterState = () => {
        const value = month.value;
        const valid = /^\d{4}-\d{2}$/.test(value) && Number(value.slice(5)) >= 1 && Number(value.slice(5)) <= 12;
        monthWrap.classList.toggle('has-value', Boolean(value));
        clearMonthFilter.hidden = !value;
        monthLabel.textContent = valid
            ? new Intl.DateTimeFormat('id-ID', {month:'short', year:'numeric', timeZone:'UTC'}).format(new Date(value + '-01T00:00:00Z'))
            : 'Pilih Bulan';
    };
    month?.addEventListener('input', () => {
        syncMonthFilterState();
        page = 1;
        render();
    });
    clearMonthFilter?.addEventListener('click', () => {
        month.value = '';
        syncMonthFilterState();
        page = 1;
        render();
    });
    syncMonthFilterState();
    const pageSize = document.getElementById('rowsPerPage');
    const pagination = document.getElementById('accountPagination');
    const rowCount = document.getElementById('rowCount');
    let page = 1;
    const stats = Array.from(document.querySelectorAll('[data-account-stat]'));
    const reset = document.getElementById('resetAccountFilters');
    stats.forEach(button => button.addEventListener('click', () => {
        customer.value = button.dataset.accountStat;
        page = 1;
        render();
    }));
    reset.addEventListener('click', () => {
        search.value = ''; customer.value = ''; sector.value = ''; month.value = '';
        syncMonthFilterState(); page = 1; render();
    });
    const filtered = () => allRows.filter(r =>
        (!search.value.trim() || r.dataset.search.includes(search.value.toLowerCase().trim())) &&
        (!customer.value || r.dataset.customer === customer.value) &&
        (!sector.value || r.dataset.sector === sector.value) &&
        (!month.value || r.dataset.month === month.value)
    );
    function render() {
        const rows = filtered(), size = Number(pageSize.value || 10), pages = Math.max(1, Math.ceil(rows.length / size));
        page = Math.min(page, pages);
        const visible = new Set(rows.slice((page - 1) * size, page * size));
        allRows.forEach(r => r.hidden = !visible.has(r));
        tbody.querySelector('.um-empty-row')?.remove();
        if (!rows.length && allRows.length > 0) {
            const tr = document.createElement('tr'); tr.className = 'um-empty-row';
            tr.innerHTML = '<td colspan="10" class="um-empty">Tidak ada account yang cocok dengan filter.</td>';
            tbody.appendChild(tr);
        }
        const start = rows.length ? (page - 1) * size + 1 : 0;
        const end = Math.min(page * size, rows.length);
        rowCount.textContent = `${start}–${end} dari ${rows.length} account`;
        stats.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.accountStat === customer.value)));
        pagination.innerHTML = '';
        const add = (label, target, disabled, active) => {
            const b = document.createElement('button'); b.type = 'button'; b.textContent = label;
            b.disabled = disabled;
            if (active) { b.className = 'active'; b.setAttribute('aria-current','page'); }
            b.setAttribute('aria-label', label === '‹' ? 'Halaman sebelumnya' : label === '›' ? 'Halaman berikutnya' : 'Halaman ' + label);
            b.addEventListener('click', () => { page = target; render(); }); pagination.appendChild(b);
        };
        add('‹', page - 1, page <= 1, false);
        const pageNumbers = [...new Set([1, ...Array.from({length:5}, (_,i)=>page+i-2).filter(n=>n>1 && n<pages), pages])].sort((a,b)=>a-b);
        let previous = 0;
        pageNumbers.forEach(n => {
            if (previous && n > previous + 1) { const dots = document.createElement('span'); dots.textContent = '…'; pagination.appendChild(dots); }
            add(String(n), n, false, n === page); previous = n;
        });
        add('›', page + 1, page >= pages, false);
    }
    [search, customer, sector, pageSize].forEach(el => {
        el.addEventListener('input', () => { page = 1; render(); });
        el.addEventListener('change', () => { page = 1; render(); });
    });

    const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]));
    const fields = [
        ['Customer ID','customer_id'],['Tanggal Input','created_at_display'],['Sales','assigned_sales_name'],['Nama Perusahaan, Badan Usaha','company_business_type'],['Tipe Customer','customer_type'],
        ['Sektor Usaha','business_sector'],['Jenis Usaha','business_type_detail'],['Kota','city'],
        ['Provinsi','province'],['Potensi Pembelian Tahunan','annual_purchase_potential'],['Kompetitor Saat Ini','current_supplier'],['Lead Source','lead_source'],
        ['Alamat Lengkap','full_address'],['Nama PIC','pic_name'],['Nomor HP PIC','pic_phone'],
        ['Email PIC','pic_email'],['NPWP','npwp']
    ];
    document.querySelectorAll('.js-detail-account').forEach(btn => btn.addEventListener('click', () => {
        const a = JSON.parse(btn.dataset.account || '{}');
        let createdAtDisplay = '-';
        if (a.created_at) { const m = String(a.created_at).match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); if (m) createdAtDisplay = `${m[3]}-${m[2]}-${m[1]} ${m[4]}:${m[5]} WIB`; }
        const detailAccount = {...a, created_at_display: createdAtDisplay, company_business_type: [a.company_name, a.business_type].filter(Boolean).join(', ')};
        const visibleFields = fields.slice();
        if (a.lead_source === 'Referensi') {
            const leadIndex = visibleFields.findIndex(([label]) => label === 'Lead Source');
            visibleFields.splice(leadIndex + 1, 0, ['Nama Referensi','reference_name']);
        }
        if (a.business_sector === 'Lainnya') {
            const sectorIndex = visibleFields.findIndex(([label]) => label === 'Sektor Usaha');
            visibleFields.splice(sectorIndex + 1, 0, ['Sektor Usaha Lainnya','business_sector_other']);
        }
        const groups = [
            ['Informasi Perusahaan', ['created_at_display','assigned_sales_name','company_business_type','customer_type','business_sector','business_sector_other','business_type_detail','city','province','full_address']],
            ['Potensi & Sumber Customer',['annual_purchase_potential','current_supplier','lead_source','reference_name']],
            ['Informasi PIC',['pic_name','pic_phone','pic_email']],
            ['Dokumen Perusahaan',['npwp']]
        ];
        const detailRow = (label, value) => `<div class="am-detail-row"><dt>${esc(label)}</dt><dd>${value}</dd></div>`;
        document.getElementById('detailAccountContent').innerHTML =
            `<div class="am-detail-identity"><span>Customer ID</span><strong>${esc(a.customer_id || '—')}</strong></div>` +
            groups.map(([title, keys]) => `<section class="am-form-section"><h3>${esc(title)}</h3><dl class="am-detail-list">` +
                visibleFields.filter(([label,key]) => keys.includes(key)).map(([label,key]) => detailRow(label,esc(detailAccount[key] || '—'))).join('') +
                (title === 'Dokumen Perusahaan' ? detailRow('Dokumen NPWP',a.npwp_file ? `<a class="um-document-link" href="uploads/npwp/${encodeURIComponent(a.npwp_file)}" target="_blank" rel="noopener">Lihat Dokumen NPWP</a>` : '—') : '') +
                '</dl></section>').join('');
        openModal(document.getElementById('detailModal'));
    }));

    function setupOtherSector(selectId, wrapId, inputId) {
        const select = document.getElementById(selectId);
        const wrap = document.getElementById(wrapId);
        const input = document.getElementById(inputId);
        if (!select || !wrap || !input) return;
        const sync = () => {
            const show = select.value === 'Lainnya';
            wrap.hidden = !show;
            input.required = show;
            if (!show) input.value = '';
        };
        select.addEventListener('change', sync);
        sync();
    }
    setupOtherSector('create_business_sector', 'createSectorOtherWrap', 'create_business_sector_other');
    setupOtherSector('edit_business_sector', 'editSectorOtherWrap', 'edit_business_sector_other');
    function setupReferenceSource(selectId, wrapId, inputId) {
        const select = document.getElementById(selectId);
        const wrap = document.getElementById(wrapId);
        const input = document.getElementById(inputId);
        if (!select || !wrap || !input) return;
        const sync = () => {
            const show = select.value === 'Referensi';
            wrap.hidden = !show;
            input.required = show;
            if (!show) input.value = '';
        };
        select.addEventListener('change', sync);
        sync();
    }
    setupReferenceSource('create_lead_source', 'createReferenceNameWrap', 'create_reference_name');
    setupReferenceSource('edit_lead_source', 'editReferenceNameWrap', 'edit_reference_name');

    document.querySelectorAll('.js-edit-account').forEach(btn => btn.addEventListener('click', () => {
        const a = JSON.parse(btn.dataset.account || '{}');
        document.getElementById('edit_account_id').value = a.id || '';
        ['company_name','business_type','customer_type','business_sector','business_sector_other','business_type_detail','city','province','annual_purchase_potential','current_supplier','lead_source','reference_name','assigned_to','full_address','pic_name','pic_phone','pic_email','npwp'].forEach(key => {
            document.getElementById('edit_' + key).value = a[key] || '';
        });
        document.getElementById('edit_business_sector').dispatchEvent(new Event('change'));
        document.getElementById('edit_lead_source').dispatchEvent(new Event('change'));
        openModal(document.getElementById('editModal'));
    }));

    document.getElementById('exportAccounts')?.addEventListener('click', () => {
        const headers = ['Customer ID','Tanggal Input (WIB)','Nama Perusahaan, Badan Usaha','Tipe Customer','Sektor Usaha','Sektor Usaha Lainnya','Jenis Usaha','Kota','Provinsi','Potensi Pembelian Tahunan','Kompetitor Saat Ini','Lead Source','Nama Referensi','Sales','Alamat Lengkap','Nama PIC','Nomor HP PIC','Email PIC','NPWP'];
        const keys = ['customer_id','created_at','company_business_type','customer_type','business_sector','business_sector_other','business_type_detail','city','province','annual_purchase_potential','current_supplier','lead_source','reference_name','assigned_sales_name','full_address','pic_name','pic_phone','pic_email','npwp'];
        const csv = [headers, ...filtered().map(r => { const a = JSON.parse(r.querySelector('.js-detail-account').dataset.account || '{}'); return keys.map(k => k === 'company_business_type' ? [a.company_name, a.business_type].filter(Boolean).join(', ') : (a[k] || '')); })]
            .map(row => row.map(v => {
                let cell = String(v ?? '');
                if (/^[\t\r\n]|^\s*[=+@-]/.test(cell)) cell = "'" + cell;
                return '"' + cell.replace(/"/g, '""') + '"';
            }).join(',')).join('\r\n');
        const url = URL.createObjectURL(new Blob(['\ufeff' + csv], {type:'text/csv;charset=utf-8;'}));
        const a = document.createElement('a'); a.href = url; a.download = 'aim-pss-accounts.csv'; a.click(); URL.revokeObjectURL(url);
    });
    render();

    if (document.querySelector('.um-notice.error') && <?= json_encode($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['form_action'] ?? 'create') === 'create')) ?>) openModal(document.getElementById('createModal'));
    if (document.querySelector('.um-notice.error') && <?= json_encode($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['form_action'] ?? '') === 'update')) ?>) {
        const posted = <?= json_encode(array_intersect_key($_POST, array_flip(['account_id','company_name','business_type','customer_type','business_sector','business_sector_other','business_type_detail','city','province','annual_purchase_potential','current_supplier','lead_source','reference_name','assigned_to','full_address','pic_name','pic_phone','pic_email','npwp','lead_source','reference_name','assigned_to'])), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
        document.getElementById('edit_account_id').value = posted.account_id || '';
        Object.keys(posted).forEach(key => { const el = document.getElementById('edit_' + key); if (el) el.value = posted[key] || ''; });
        document.getElementById('edit_business_sector').dispatchEvent(new Event('change'));
        document.getElementById('edit_lead_source').dispatchEvent(new Event('change'));
        openModal(document.getElementById('editModal'));
    }
})();
</script>
</body>
</html>
