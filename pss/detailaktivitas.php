<?php
require __DIR__ . '/activity_common.php';
date_default_timezone_set('Asia/Jakarta');

$id = (int) ($_GET['id'] ?? 0);
$q = $pdo->prepare($base . ' WHERE s.id=? AND ' . $visibility);
$q->execute([$id]);
$r = $q->fetch();
if (!$r) {
    http_response_code(404);
    exit('Aktivitas tidak ditemukan atau akses ditolak.');
}

$q = $pdo->prepare('SELECT pic_phone FROM accounts WHERE id=?');
$q->execute([$r['account_id']]);
$mobile = $q->fetchColumn();
// Mapping yang sama dengan Sales Activity dan SQL backfill.
$prospectByType = [
    'Perkenalan' => 'Suspect',
    'Visit/Meeting' => 'Suspect',
    'Prospecting' => 'Prospect',
    'Negosiasi' => 'Hot Prospect',
    'Kontrak' => 'Hot Prospect',
    'Delivery Order' => 'Deal',
    'After Sales' => 'Deal',
];
$types = array_keys($prospectByType);
$canWrite = $all || (int) $r['sales_id'] === $uid || in_array((int) $r['sales_id'], $visible, true);
$err = '';
$success = $_SESSION['activity_log_flash'] ?? '';
unset($_SESSION['activity_log_flash']);
$retryAction = '';
$retryId = 0;

function logval($key) {
    return is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
}
function logdate($v) {
    if ($v === '') return null;
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v) {
        throw new InvalidArgumentException('Tanggal tidak valid.');
    }
    return $v;
}
function logfmt($v, $format = 'd-m-Y H:i') {
    return $v ? date($format, strtotime($v)) : '—';
}
function logtext($value) {
    return act_h($value === null || $value === '' ? '—' : (string) $value);
}
function loghidden($action, $id = 0) {
    ?>
    <input type="hidden" name="csrf" value="<?= act_h($_SESSION['csrf_activity']) ?>">
    <input type="hidden" name="action" value="<?= act_h($action) ?>">
    <input type="hidden" name="log_id" value="<?= (int) $id ?>">
    <?php
}
function adBytes($bytes) {
    return $bytes >= 1048576 ? number_format($bytes / 1048576, 1, ',', '.') . ' MB' :
        max(1, ceil($bytes / 1024)) . ' KB';
}
function adMimeTypes() {
    return [
        'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'],
        'png' => ['image/png'], 'webp' => ['image/webp'],
        'pdf' => ['application/pdf'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation']
    ];
}

/* Validate uploaded files before opening the database transaction.
   Office Open XML containers are checked without extracting archive contents. */
function adValidateUploads() {
    if (!isset($_FILES['result_files'])) return [];
    $f = $_FILES['result_files'];
    if (!is_array($f['name'] ?? null)) {
        throw new InvalidArgumentException('Format unggahan tidak valid.');
    }
    $files = [];
    $total = 0;
    $allowed = adMimeTypes();
    foreach ($f['name'] as $i => $rawName) {
        $error = $f['error'][$i] ?? UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_NO_FILE) continue;
        if ($error !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Upload gagal. Periksa ukuran file dan batas upload pada hosting.');
        }
        if (count($files) >= 3) {
            throw new InvalidArgumentException('Maksimal 3 lampiran per aktivitas.');
        }
        $tmp = $f['tmp_name'][$i] ?? '';
        if (!is_string($rawName) || !is_string($tmp) || !is_uploaded_file($tmp)) {
            throw new InvalidArgumentException('File unggahan tidak valid.');
        }
        $size = filesize($tmp);
        if ($size === false || $size < 1 || $size > 5 * 1024 * 1024) {
            throw new InvalidArgumentException('Setiap lampiran maksimal 5 MB dan tidak boleh kosong.');
        }
        $total += $size;
        if ($total > 12 * 1024 * 1024) {
            throw new InvalidArgumentException('Total ukuran lampiran maksimal 12 MB.');
        }
        $name = basename(str_replace('\\', '/', $rawName));
        $name = preg_replace('/[\x00-\x1F\x7F]/', '', $name);
        if (!$name || strlen($name) > 240 || !preg_match('//u', $name)) {
            throw new InvalidArgumentException('Nama file tidak valid atau terlalu panjang. Silakan ubah nama file.');
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!isset($allowed[$ext])) {
            throw new InvalidArgumentException('Gunakan JPG, PNG, WEBP, PDF, DOCX, XLSX atau PPTX.');
        }
        if (!class_exists('finfo')) throw new InvalidArgumentException('Ekstensi PHP fileinfo belum aktif.');
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);

        $officeParts = ['docx' => 'word/document.xml', 'xlsx' => 'xl/workbook.xml', 'pptx' => 'ppt/presentation.xml'];
        if (isset($officeParts[$ext])) {
            if (!class_exists('ZipArchive')) {
                throw new InvalidArgumentException('Aktifkan ekstensi PHP zip untuk mengunggah dokumen Office.');
            }
            if (!in_array($mime, array_merge($allowed[$ext], ['application/zip', 'application/x-zip-compressed']), true)) {
                throw new InvalidArgumentException('Isi dokumen tidak sesuai dengan tipe file.');
            }
            $zip = new ZipArchive();
            if ($zip->open($tmp) !== true) {
                throw new InvalidArgumentException('Dokumen Office tidak valid.');
            }
            $valid = $zip->locateName('[Content_Types].xml') !== false
                && $zip->locateName($officeParts[$ext]) !== false;
            // Reject embedded VBA projects in files advertised as non-macro documents.
            for ($n = 0; $valid && $n < $zip->numFiles; $n++) {
                if (preg_match('~(?:^|/)vbaProject\.bin$~i', (string) $zip->getNameIndex($n))) $valid = false;
            }
            $zip->close();
            if (!$valid) throw new InvalidArgumentException('Dokumen Office tidak sesuai format atau mengandung macro.');
            $mime = $allowed[$ext][0];
        } elseif (!in_array($mime, $allowed[$ext], true)) {
            throw new InvalidArgumentException('Isi file tidak sesuai dengan tipe yang diizinkan.');
        } elseif (strpos($mime, 'image/') === 0) {
            $img = @getimagesize($tmp);
            if (!$img || ($img['mime'] ?? '') !== $mime) {
                throw new InvalidArgumentException('File foto tidak valid.');
            }
        }
        $files[] = ['name' => $name, 'mime' => $mime, 'size' => $size, 'tmp' => $tmp];
    }
    return $files;
}

/* Lampiran tidak memiliki URL publik. Setiap download memeriksa hak akses
   aktivitas induk di atas dan relasi lampiran dengan aktivitas yang diminta. */
if (isset($_GET['attachment'])) {
    $aid = (int) $_GET['attachment'];
    try {
        $q = $pdo->prepare('SELECT a.file_name,a.file_size,a.mime_type,a.file_content
            FROM sales_activity_attachments a
            INNER JOIN sales_activity_logs l ON l.id=a.log_id
            WHERE a.id=? AND l.activity_id=?');
        $q->execute([$aid, $id]);
        $file = $q->fetch();
        if (!$file) { http_response_code(404); exit('Lampiran tidak ditemukan.'); }
        $filename = $file['file_name'];
        $fallback = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?: 'lampiran';
        session_write_close();
        header('Content-Type: application/octet-stream');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        header('Content-Disposition: attachment; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
        header('Content-Length: ' . (int) $file['file_size']);
        echo $file['file_content'];
        exit;
    } catch (Throwable $e) {
        error_log('Activity attachment download: ' . $e->getMessage());
        http_response_code(500);
        exit('Lampiran tidak dapat diunduh.');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!$_POST && !empty($_SERVER['CONTENT_LENGTH'])) {
            throw new InvalidArgumentException('Ukuran permintaan terlalu besar. Periksa batas post_max_size hosting, lalu coba lagi.');
        }
        if (!$canWrite || !hash_equals($_SESSION['csrf_activity'], logval('csrf'))) {
            throw new InvalidArgumentException('Akses atau sesi tidak valid.');
        }
        $action = logval('action');
        $logId = (int) ($_POST['log_id'] ?? 0);
        $retryAction = $action;
        $retryId = $logId;
        $now = date('Y-m-d H:i:s');
        $uploads = $action === 'complete' ? adValidateUploads() : [];

        $pdo->beginTransaction();
        $lock = $pdo->prepare('SELECT s.id FROM sales_activities s WHERE s.id=? AND ' . $visibility . ' FOR UPDATE');
        $lock->execute([$id]);
        if (!$lock->fetchColumn()) throw new InvalidArgumentException('Aktivitas tidak tersedia.');
        if ($action === 'add') {
            $subject = logval('subject');
            $type = logval('activity_type');
            $time = logval('activity_time');
            $location = logval('location');
            $pic = logval('contact_person');
            $position = logval('contact_position');
            foreach ([$subject, $location, $pic, $position] as $field) {
                if ($field === '' || (function_exists('mb_strlen') ? mb_strlen($field, 'UTF-8') : strlen($field)) > 255) {
                    throw new InvalidArgumentException('Lengkapi semua kolom wajib (maksimal 255 karakter).');
                }
            }
            if (!in_array($type, $types, true) || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time)) {
                throw new InvalidArgumentException('Jenis aktivitas atau waktu tidak valid.');
            }
            // Request Quotation hanya berlaku untuk Prospecting.
            // Tipe lain selalu disimpan NULL, walaupun nilai dikirim lewat POST.
            $requestQuotation = null;
            if ($type === 'Prospecting') {
                $requestQuotation = logval('request_quotation');
                if (!in_array($requestQuotation, ['Yes', 'No'], true)) {
                    throw new InvalidArgumentException('Pilih Request Quotation (Yes / No) untuk aktivitas Prospecting.');
                }
            }
            $pdo->prepare('INSERT INTO sales_activity_logs
                (activity_id,sales_id,created_at,subject,activity_type,request_quotation,activity_time,location,contact_person,contact_position,description,due_date)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')->execute([
                $id, $uid, $now, $subject, $type, $requestQuotation, $time, $location, $pic, $position,
                logval('description'), logdate(logval('due_date'))
            ]);
            $flash = 'Aktivitas berhasil ditambahkan.';
        } elseif ($action === 'complete') {
            $stmt = $pdo->prepare("UPDATE sales_activity_logs
                SET status='Complete',result=?,customer_needs=?,competitor_info=?,next_action=?,followup_deadline=?,completed_at=?
                WHERE id=? AND activity_id=? AND status<>'Complete'");
            $stmt->execute([
                logval('result'), logval('customer_needs'), logval('competitor_info'),
                logval('next_action'), logdate(logval('followup_deadline')), $now, $logId, $id
            ]);
            if (!$stmt->rowCount()) throw new InvalidArgumentException('Aktivitas tidak ditemukan atau sudah Complete.');
            if ($uploads) {
                $insert = $pdo->prepare('INSERT INTO sales_activity_attachments
                    (log_id,file_name,mime_type,file_size,file_content,uploaded_by,uploaded_at)
                    VALUES (?,?,?,?,?,?,?)');
                foreach ($uploads as $file) {
                    $data = file_get_contents($file['tmp']);
                    if ($data === false || strlen($data) !== $file['size']) {
                        throw new InvalidArgumentException('Lampiran tidak dapat dibaca. Silakan unggah ulang.');
                    }
                    $insert->bindValue(1, $logId, PDO::PARAM_INT);
                    $insert->bindValue(2, $file['name'], PDO::PARAM_STR);
                    $insert->bindValue(3, $file['mime'], PDO::PARAM_STR);
                    $insert->bindValue(4, $file['size'], PDO::PARAM_INT);
                    $insert->bindValue(5, $data, PDO::PARAM_LOB);
                    $insert->bindValue(6, $uid, PDO::PARAM_INT);
                    $insert->bindValue(7, $now, PDO::PARAM_STR);
                    $insert->execute();
                    unset($data);
                }
            }
            $flash = 'Aktivitas berhasil di-complete' . ($uploads ? ' dengan ' . count($uploads) . ' lampiran.' : '.');
        } elseif ($action === 'delete' && $delete) {
            // ON DELETE CASCADE pada tabel attachment ikut membersihkan lampiran.
            $stmt = $pdo->prepare('DELETE FROM sales_activity_logs WHERE id=? AND activity_id=?');
            $stmt->execute([$logId, $id]);
            if (!$stmt->rowCount()) throw new InvalidArgumentException('Aktivitas tidak ditemukan.');
            $flash = 'Aktivitas berhasil dihapus.';
        } else {
            throw new InvalidArgumentException('Aksi tidak diizinkan.');
        }
        // Sinkronkan prospek dari log terakhir, bukan dari log yang baru di-complete.
        // Lock induk di atas menjaga perubahan log dan prospek dalam satu transaksi.
        $latest = $pdo->prepare('SELECT activity_type FROM sales_activity_logs
            WHERE activity_id=? ORDER BY created_at DESC,id DESC LIMIT 1 FOR UPDATE');
        $latest->execute([$id]);
        $latestType = (string) $latest->fetchColumn();
        $prospectType = $prospectByType[$latestType] ?? 'Suspect';
        $pdo->prepare('UPDATE sales_activities SET prospect_type=?, last_activity=COALESCE(
            (SELECT MAX(COALESCE(completed_at,created_at)) FROM sales_activity_logs WHERE activity_id=?),created_at)
            WHERE id=?')->execute([$prospectType, $id, $id]);
        $pdo->commit();
        $_SESSION['activity_log_flash'] = $flash;
        header('Location: detailaktivitas.php?id=' . $id);
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Activity log: ' . $e->getMessage());
        $err = $e instanceof InvalidArgumentException ? $e->getMessage() :
            'Gagal menyimpan aktivitas. Periksa migrasi SQL, batas ukuran upload dan pengaturan database.';
    }
}

$logs = [];
$currentProspect = $r['prospect_type'] ?? 'Suspect';
$attachments = [];
$attachmentsReady = true;
$logsReady = true;
$summary = ['Pending' => 0, 'Overdue' => 0, 'Complete' => 0];
try {
    $q = $pdo->prepare("SELECT l.*, COALESCE(NULLIF(u.full_name,''),u.username) AS sales_name
        FROM sales_activity_logs l LEFT JOIN users u ON u.id=l.sales_id
        WHERE l.activity_id=? ORDER BY l.created_at DESC,l.id DESC");
    $q->execute([$id]);
    $logs = $q->fetchAll();
    $currentProspect = $prospectByType[$logs[0]['activity_type'] ?? ''] ?? 'Suspect';
    foreach ($logs as &$log) {
        $log['status'] = $log['status'] === 'Complete' ? 'Complete' :
            (!empty($log['due_date']) && $log['due_date'] < date('Y-m-d') ? 'Overdue' : 'Pending');
        $summary[$log['status']]++;
    }
    unset($log);
} catch (Throwable $e) {
    $logsReady = false;
    $err = 'Tabel riwayat belum dapat dimuat. Periksa migrasi sales_activity_logs.';
    error_log($e->getMessage());
}
try {
    // Ambil metadata saja agar daftar aktivitas tetap ringan; BLOB hanya dibaca saat download.
    $q = $pdo->prepare('SELECT a.id,a.log_id,a.file_name,a.mime_type,a.file_size
        FROM sales_activity_attachments a JOIN sales_activity_logs l ON l.id=a.log_id
        WHERE l.activity_id=? ORDER BY a.id');
    $q->execute([$id]);
    foreach ($q->fetchAll() as $file) $attachments[(int) $file['log_id']][] = $file;
} catch (Throwable $e) {
    $attachmentsReady = false;
    error_log('Activity attachment metadata: ' . $e->getMessage());
}

function adRetry($action, $logId, $field) {
    global $retryAction, $retryId;
    return $retryAction === $action && $retryId === (int) $logId ? act_h(logval($field)) : '';
}
function adIcon($kind) {
    $paths = [
        'back' => '<path d="m12 19-7-7 7-7M5 12h14"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'eye' => '<path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/>',
        'check' => '<circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/>',
        'trash' => '<path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7M14 10v7"/>',
        'clip' => '<path d="m21.4 11.6-8.5 8.5a5 5 0 0 1-7.1-7.1l9.2-9.2a3.5 3.5 0 0 1 5 5l-9.2 9.2a2 2 0 0 1-2.8-2.8l8.5-8.5"/>',
        'upload' => '<path d="M12 16V3m-5 5 5-5 5 5M4 16v4a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-4"/>',
        'download' => '<path d="M12 3v13m-5-5 5 5 5-5M4 16v4a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-4"/>',
        'file' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zm0 0v6h6M8 13h8m-8 4h8"/>',
        'image' => '<rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8" cy="8" r="1.5"/><path d="m3 17 5-5 4 4 4-6 5 7"/>',
        'close' => '<path d="m6 6 12 12M18 6 6 18"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'alert' => '<path d="M12 8v5m0 4h.01M10.3 3.7 2.4 18a2 2 0 0 0 1.8 3h15.6a2 2 0 0 0 1.8-3L13.7 3.7a2 2 0 0 0-3.4 0Z"/>',
        'list' => '<rect x="5" y="3" width="14" height="18" rx="2"/><path d="M9 8h6m-6 4h6m-6 4h4"/>'
    ];
    return '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">' . ($paths[$kind] ?? '') . '</svg>';
}
act_head('Detail Aktivitas');
?>
<style>
/* Detail Aktivitas — independent styles, scoped to this page. */
.ad-page {
    --ad-ink:#24272e;--ad-muted:#69707d;--ad-line:#cbd0d8;--ad-soft:#f3f5f7;
    --ad-dark:#242529;--ad-gold:#a57b25;--ad-gold-light:#f8f0dd;
    color:var(--ad-ink);min-width:0;font-size:13px;line-height:1.55;
}
.ad-page *, .ad-page *::before,.ad-page *::after {box-sizing:border-box}
.ad-page svg {width:18px;height:18px;flex:none;vertical-align:middle}
.ad-page h1,.ad-page h2,.ad-page h3,.ad-page p {margin:0}
.ad-page button,.ad-page input,.ad-page select,.ad-page textarea {font:inherit}
.ad-page button {cursor:pointer}.ad-page button:disabled,.ad-page input:disabled {cursor:not-allowed;opacity:.65}
.ad-page :is(button,a,input,select,textarea):focus-visible {outline:2px solid #a57b25;outline-offset:3px}
.ad-page .ad-page-heading {display:flex;justify-content:space-between;align-items:center;gap:16px;margin:0 0 22px}
.ad-page .ad-page-heading h1 {font-size:clamp(22px,2.4vw,30px);font-weight:750;letter-spacing:-.6px;color:var(--ad-ink)}
.ad-page .ad-page-heading p {font-size:13px;color:var(--ad-muted);margin-top:5px}
.ad-button {display:inline-flex;align-items:center;justify-content:center;gap:8px;padding:10px 15px;min-height:42px;border:1px solid #aeb5bf;border-radius:8px;background:#fff;color:var(--ad-ink);font-weight:650!important;text-decoration:none;white-space:nowrap;line-height:1.3}
.ad-button:hover {background:#f2f4f7;border-color:#808894}.ad-button.ad-primary{background:#e3bf6b;color:#29251c;border-color:#c7a04c}
.ad-button.ad-primary:hover{background:#d9ad4d;border-color:#af842e}.ad-button.ad-green{background:#247448;color:white;border-color:#247448}
.ad-button.ad-green:hover{background:#185e38}.ad-button.ad-danger {color:#b42318}
.ad-card {background:#fff;border:1px solid var(--ad-line);border-radius:13px;margin-bottom:20px;box-shadow:0 2px 6px #1f29370a;min-width:0;overflow:hidden}
.ad-card-header {display:flex;justify-content:space-between;align-items:center;gap:16px;padding:20px 24px;border-bottom:1px solid #dce0e6}
.ad-card-header h2 {font-size:16px;font-weight:750;color:var(--ad-ink)}
.ad-card-header p {font-size:12px;color:var(--ad-muted);margin-top:3px}
.ad-customer-body {padding:20px 24px 24px}
.ad-identity {display:flex;align-items:center;justify-content:space-between;gap:16px;background:var(--ad-dark);border:1px solid #3c3b36;border-left:4px solid #d5af55;border-radius:9px;padding:16px 20px;margin-bottom:18px}
.ad-identity span {display:block;color:#d9d1be;font-size:11px;font-weight:600;margin-bottom:5px}
.ad-identity strong {color:#f5d78d;font-size:clamp(15px,2vw,19px);letter-spacing:.2px;overflow-wrap:anywhere}
.ad-identity svg {color:#e1bc64;width:25px;height:25px}
.ad-company-grid {margin:0;padding:0;border:1px solid var(--ad-line);border-radius:9px;overflow:hidden}
.ad-field {display:grid;grid-template-columns:minmax(150px,25%) minmax(0,1fr);min-height:48px;border-bottom:1px solid var(--ad-line);margin:0}
.ad-field:last-child {border-bottom:0}
.ad-field dt,.ad-field dd {display:flex;align-items:center;min-width:0;margin:0;padding:12px 16px;overflow-wrap:anywhere}
.ad-field dt {background:#eef1f4;color:#4a515d;font-weight:650;border-right:1px solid var(--ad-line)}
.ad-field dd {background:white;color:#24272e;font-weight:500}
.ad-field:first-child dd {font-size:14px;font-weight:750}
.ad-summary {display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:20px}
.ad-stat {display:flex;align-items:center;gap:12px;border:1px solid var(--ad-line);border-radius:11px;background:#fff;padding:16px;min-width:0}
.ad-stat-icon {width:40px;height:40px;display:grid;place-items:center;background:#edf0f3;color:#495564;border-radius:9px;flex:none}
.ad-stat.pending .ad-stat-icon {background:#fff0d1;color:#91600b}.ad-stat.overdue .ad-stat-icon {background:#fde9e7;color:#b42318}.ad-stat.complete .ad-stat-icon {background:#e5f4eb;color:#237447}
.ad-stat span {display:block;font-size:12px;color:var(--ad-muted);font-weight:600}
.ad-stat strong {display:block;font-size:23px;line-height:1.15;margin-top:3px;font-weight:750;font-variant-numeric:tabular-nums}
.ad-table-scroll {overflow:auto;max-width:100%;scrollbar-width:thin;scrollbar-color:#b4b9c2 #eef1f4}
.ad-table {border-collapse:separate;border-spacing:0;min-width:1360px;width:100%;table-layout:fixed;color:var(--ad-ink)}
.ad-table th,.ad-table td {padding:12px 13px;vertical-align:middle;text-align:left;line-height:1.5;white-space:normal;overflow-wrap:anywhere;border-right:1px solid #d9dde3;border-bottom:1px solid #d9dde3}
.ad-table th {background:var(--ad-dark);color:#fff;font-size:12px;font-weight:650;border-right-color:#45464c;border-bottom:2px solid #d3ad54}
.ad-table td {font-size:13px;background:#fff}
.ad-table tr:nth-child(even) td {background:#f5f7f9}.ad-table tbody tr:hover td{background:#fdf7eb}
.ad-table tr:last-child td {border-bottom:none}.ad-table :is(th,td):last-child {border-right:0;text-align:center}
.ad-table :is(th,td):nth-child(1) {width:140px}.ad-table :is(th,td):nth-child(2) {width:210px}.ad-table :is(th,td):nth-child(3) {width:135px}.ad-table :is(th,td):nth-child(4) {width:85px;text-align:center}
.ad-table :is(th,td):nth-child(5) {width:165px}.ad-table :is(th,td):nth-child(6) {width:160px}.ad-table :is(th,td):nth-child(7) {width:112px;text-align:center}.ad-table :is(th,td):nth-child(8) {width:108px;text-align:center}.ad-table :is(th,td):nth-child(9) {width:125px}.ad-table :is(th,td):nth-child(10) {width:125px}
.ad-table td:nth-child(2) {font-weight:650}.ad-secondary{display:block;font-size:11px;font-weight:500;color:var(--ad-muted);margin-top:3px}
.ad-table .ad-paper-note{display:inline-flex;align-items:center;gap:4px;margin-top:6px;color:#77705e;font-size:11px;font-weight:600}
.ad-paper-note svg{width:13px;height:13px}
.ad-table .ad-empty {text-align:center;padding:48px 20px;color:var(--ad-muted);font-size:14px}
.ad-table .ad-empty svg {display:block;margin:0 auto 10px;width:30px;height:30px;color:#a3aab4}
.ad-table-footer {border-top:1px solid #dce0e6;padding:12px 20px;font-size:12px;color:var(--ad-muted);background:#fff}
.ad-status {display:inline-flex;align-items:center;justify-content:center;gap:6px;padding:5px 9px;font-size:11px;font-weight:700;border:1px solid #d8bd7c;background:#fff3d6;color:#825604;border-radius:30px;white-space:nowrap}
.ad-status::before {content:'';width:6px;height:6px;border-radius:50%;background:currentColor;flex:none}
.ad-status.complete{background:#e9f6ed;color:#216b43;border-color:#a6d0b4}.ad-status.overdue{background:#fff0ef;color:#ad2a22;border-color:#e4b2ae}
.ad-actions {display:flex;justify-content:center;align-items:center;gap:5px}
.ad-actions form {margin:0;display:flex}
.ad-icon-action{display:inline-grid;place-items:center;width:35px;height:35px;padding:0;border-radius:7px;border:1px solid #c9b47d;background:#fff9ec;color:#926a17;flex:none}
.ad-icon-action:hover {background:#f2e2ba}.ad-icon-action.ad-complete{border-color:#a6d0b4;background:#edf8f0;color:#217045}
.ad-icon-action.ad-complete:hover {background:#d9efdf}.ad-icon-action.ad-delete{border-color:#e4b2ae;background:#fff3f2;color:#b42318}
.ad-icon-action.ad-delete:hover{background:#f8deda}
.ad-notice {margin-bottom:16px;padding:13px 16px;border-radius:8px;border:1px solid #e0ba76;background:#fff8e7;color:#765008;overflow-wrap:anywhere}
.ad-notice.error{background:#fff1f0;border-color:#dba9a5;color:#a52a23}.ad-notice.success{background:#ecf8ef;border-color:#9cc8ac;color:#216840}
.ad-page .ad-dialog {position:fixed;margin:auto;padding:0;border:1px solid #b1b7c0;border-radius:15px;background:var(--ad-soft);color:var(--ad-ink);width:min(840px,calc(100% - 30px));max-height:91vh;max-height:91dvh;box-shadow:0 24px 90px #12131866;overflow:hidden}
.ad-page .ad-dialog[open] {display:flex;flex-direction:column}
.ad-dialog::backdrop {background:#17191db3;backdrop-filter:blur(3px)}
.ad-dialog-header {display:flex;flex:none;gap:14px;align-items:flex-start;justify-content:space-between;background:var(--ad-dark);border-bottom:3px solid #cda74f;color:white;padding:20px 24px}
.ad-dialog-header h2 {color:white;font-size:20px;font-weight:750;letter-spacing:-.25px}
.ad-dialog-header p {margin-top:5px;color:#d5d6da;font-size:12px}
.ad-close {display:grid;place-items:center;width:35px;height:35px;flex:none;background:#ffffff12;border:1px solid #ffffff35;color:white;border-radius:8px;padding:0}
.ad-close:hover {background:#ffffff25}
.ad-page .ad-dialog form {margin:0;padding:0;display:flex;flex-direction:column;flex:1;min-height:0}
.ad-dialog-body {overflow:auto;overscroll-behavior:contain;padding:20px 24px;min-height:0;flex:1}
.ad-form-section {border:1px solid #b9c0ca;background:#fff;border-radius:10px;padding:19px;margin:0 0 16px;box-shadow:0 1px 3px #29272508}
.ad-form-section:last-child {margin-bottom:0}
.ad-form-section h3 {font-size:15px;font-weight:750;color:var(--ad-ink);border-bottom:1px solid #d3d8df;padding-bottom:12px;margin-bottom:17px}
.ad-form-grid {display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px 18px}
.ad-form-grid .ad-full {grid-column:1/-1}
.ad-form-grid label {display:block;font-weight:650;font-size:13px;line-height:1.45;min-width:0}
.ad-form-grid label em {color:#b42318;font-style:normal}
.ad-form-grid label.ad-quotation-field[hidden] {display:none!important}
.ad-table .ad-quotation-text {display:block;font-size:11px;font-weight:550;color:var(--ad-muted);margin-top:4px}
.ad-table .ad-quotation-text.is-yes {color:#216b43;font-weight:650}
.ad-form-grid :is(input,select,textarea) {display:block;width:100%;min-width:0;border:1px solid #929ca9;border-radius:7px;background:#fff;color:var(--ad-ink);font-size:13px;font-weight:400;min-height:44px;padding:10px 12px;margin-top:7px;box-shadow:none}
.ad-form-grid textarea{min-height:105px;resize:vertical;line-height:1.6}
.ad-form-grid :is(input,select,textarea):hover {border-color:#657082}
.ad-form-grid :is(input,select,textarea):focus{border-color:#a57b25;outline:2px solid #cfae5d55;outline-offset:1px}
.ad-form-grid input[readonly]{background:#edf0f3;color:#56606d;border-color:#b9c0ca}
.ad-form-grid ::placeholder{color:#767e8a;opacity:1}
.ad-subject {background:#faf3e2;border:1px solid #d7c090;border-left:4px solid #bc9340;border-radius:8px;padding:13px 15px;margin-bottom:16px;overflow-wrap:anywhere}
.ad-subject span{font-size:11px;display:block;color:#7c683e;font-weight:650;margin-bottom:4px}
.ad-subject strong{font-size:14px}
.ad-dialog-footer {flex:none;display:flex;align-items:center;justify-content:space-between;gap:14px;background:#fff;border-top:1px solid #b9c0ca;padding:16px 24px}
.ad-dialog-footer small {color:var(--ad-muted);font-size:12px}.ad-footer-buttons{display:flex;align-items:center;gap:9px}
.ad-upload {border:1.5px dashed #a7afb9;border-radius:9px;background:#f7f8fa;padding:18px;text-align:center;position:relative}
.ad-upload:hover {background:#fffaf0;border-color:#b08b3f}
.ad-upload-icon{display:grid;place-items:center;width:42px;height:42px;background:#f0e5cb;color:#98721e;border-radius:10px;margin:0 auto 10px}
.ad-upload label{font-size:14px;font-weight:700;display:block}.ad-upload p{color:var(--ad-muted);font-size:12px;margin-top:4px}
.ad-upload input[type=file] {display:block;width:min(100%,430px);margin:13px auto 0;padding:8px;background:#fff;border:1px solid #aeb5bf;border-radius:7px;font-size:12px;color:#4b5361}
.ad-upload input::file-selector-button{background:#fff8e8;border:1px solid #cfb46f;border-radius:5px;padding:7px 10px;color:#775b20;margin-right:9px;cursor:pointer;font:inherit;font-weight:650}
.ad-upload-feedback{font-size:12px;color:var(--ad-muted);margin-top:8px}
.ad-upload-feedback.invalid{color:#b42318;font-weight:600}
.ad-selected-files{list-style:none;padding:0;margin:10px 0 0;display:grid;gap:7px}
.ad-selected-files:empty{display:none}.ad-selected-files li{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:9px 12px;border:1px solid #d4d9df;border-radius:7px;background:white;font-size:12px;overflow-wrap:anywhere}
.ad-selected-files li span:last-child{white-space:nowrap;color:var(--ad-muted);flex:none}
.ad-detail-grid {display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.ad-detail-item {min-width:0;padding:12px 14px;background:#f7f8fa;border:1px solid #cbd0d8;border-radius:8px}
.ad-detail-item.ad-full{grid-column:1/-1}.ad-detail-item dt{font-size:11px;font-weight:650;color:#5b6370;margin:0 0 6px}
.ad-detail-item dd {margin:0;color:#252932;font-size:13px;font-weight:550;white-space:pre-wrap;overflow-wrap:anywhere}
.ad-file-list {display:grid;gap:8px}
.ad-file {display:flex;align-items:center;gap:11px;border:1px solid #cbd0d8;border-radius:8px;padding:11px 12px;background:#f7f9fb}
.ad-file-icon {display:grid;place-items:center;width:36px;height:36px;flex:none;border:1px solid #d9c48e;color:#8b6b27;background:#fff5df;border-radius:7px}
.ad-file-info{flex:1;min-width:0;overflow-wrap:anywhere}.ad-file-info strong{font-size:13px;display:block}.ad-file-info small{font-size:11px;color:var(--ad-muted);display:block;margin-top:2px}
.ad-file .ad-button{font-size:12px;padding:8px 11px;min-height:35px}.ad-file .ad-button svg{width:15px;height:15px}
.ad-no-file {font-size:13px;color:var(--ad-muted)}
body:has(.ad-page .ad-dialog[open]) {overflow:hidden}
@media(max-width:900px){.ad-summary{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:600px){
    .ad-page .ad-page-heading{align-items:flex-start}.ad-page .ad-page-heading p{font-size:12px}
    .ad-button{font-size:12px;padding:9px 11px}.ad-card-header{padding:16px;flex-wrap:wrap}
    .ad-customer-body{padding:14px}.ad-field{grid-template-columns:minmax(100px,40%) minmax(0,1fr)}
    .ad-field dt,.ad-field dd{padding:11px 9px;font-size:12px}.ad-field:first-child dd{font-size:13px}
    .ad-identity{padding:13px}.ad-stat{padding:12px;gap:8px}.ad-stat-icon{width:34px;height:34px}.ad-stat strong{font-size:21px}
    .ad-dialog-header,.ad-dialog-body{padding:15px}.ad-dialog-header h2{font-size:17px}
    .ad-page .ad-dialog{width:calc(100% - 18px);max-height:94dvh}.ad-form-section{padding:14px}
    .ad-form-grid,.ad-detail-grid{grid-template-columns:1fr}.ad-dialog-footer{padding:12px 15px;align-items:stretch;flex-direction:column}
    .ad-footer-buttons{justify-content:flex-end}.ad-upload{padding:13px}.ad-file{flex-wrap:wrap}.ad-file .ad-button{margin-left:auto}
}
</style>
<div class="ad-page">
    <div class="ad-page-heading">
        <div><h1>Detail Aktivitas</h1><p>Informasi customer dan riwayat aktivitas sales.</p></div>
        <a class="ad-button" href="sales-activity.php"><?= adIcon('back') ?> Kembali</a>
    </div>
    <?php if ($err): ?><div class="ad-notice error" role="alert"><?= act_h($err) ?></div><?php endif; ?>
    <?php if ($success): ?><div class="ad-notice success" role="status"><?= act_h($success) ?></div><?php endif; ?>
    <?php if (!$attachmentsReady): ?><div class="ad-notice" role="alert">Fitur lampiran belum tersedia. Jalankan file migrasi SQL lampiran terlebih dahulu.</div><?php endif; ?>

    <section class="ad-card">
        <div class="ad-card-header"><h2>Informasi Aktivitas</h2></div>
        <div class="ad-customer-body">
            <div class="ad-identity">
                <div><span>Activity Number</span><strong><?= logtext($r['activity_number']) ?></strong></div>
                <?= adIcon('list') ?>
            </div>
            <dl class="ad-company-grid">
                <?php foreach (['company_name'=>'Nama Perusahaan','business_type'=>'Badan Usaha','business_sector'=>'Sektor Usaha','pic_name'=>'Nama PIC','mobile'=>'Contact Mobile','sales_name'=>'Sales'] as $key => $label): ?>
                <div class="ad-field">
                    <dt><?= act_h($label) ?></dt>
                    <dd><?= logtext($key === 'mobile' ? ($mobile ?: null) : ($r[$key] ?? null)) ?></dd>
                </div>
                <?php endforeach; ?>
                <div class="ad-field">
                    <dt>Jenis Prospek</dt>
                    <dd><?= logtext($currentProspect) ?></dd>
                </div>
            </dl>
        </div>
    </section>

    <div class="ad-summary" aria-label="Ringkasan riwayat aktivitas">
        <?php foreach (['Total'=>count($logs)] + $summary as $label => $count):
            $kind = ['Total'=>'list','Pending'=>'clock','Overdue'=>'alert','Complete'=>'check'][$label]; ?>
        <div class="ad-stat <?= act_h(strtolower($label)) ?>">
            <div class="ad-stat-icon"><?= adIcon($kind) ?></div>
            <div><span><?= act_h($label) ?></span><strong><?= $logsReady ? (int) $count : '—' ?></strong></div>
        </div>
        <?php endforeach; ?>
    </div>

    <section class="ad-card">
        <div class="ad-card-header">
            <div><h2>Daftar Aktivitas</h2><p><?= count($logs) ?> aktivitas tercatat · Waktu WIB</p></div>
            <?php if ($canWrite && $logsReady): ?><button class="ad-button ad-primary" type="button" data-ad-open="addLog"><?= adIcon('plus') ?> Tambah Aktivitas</button><?php endif; ?>
        </div>
        <div class="ad-table-scroll">
            <table class="ad-table">
                <thead><tr><?php foreach (['Tanggal Input','Subject','Jenis Aktivitas','Waktu','Lokasi','PIC Ditemui/Dihubungi','Due Date','Status','Sales','Aksi'] as $h): ?><th scope="col"><?= act_h($h) ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php if (!$logs): ?><tr><td colspan="10" class="ad-empty"><?= adIcon('list') ?><?= $logsReady ? 'Belum ada aktivitas.' : 'Data aktivitas tidak dapat dimuat.' ?></td></tr><?php endif; ?>
                <?php foreach ($logs as $l): $lid = (int) $l['id']; $files = $attachments[$lid] ?? []; ?>
                    <tr>
                        <td><?= logfmt($l['created_at'], 'd-m-Y') ?><span class="ad-secondary"><?= logfmt($l['created_at'], 'H:i') ?> WIB</span></td>
                        <td><?= logtext($l['subject']) ?><?php if ($files): ?><span class="ad-paper-note"><?= adIcon('clip') ?> <?= count($files) ?> lampiran</span><?php endif; ?></td>
                        <td><?= logtext($l['activity_type']) ?><?php if ($l['activity_type'] === 'Prospecting'): ?><span class="ad-quotation-text <?= ($l['request_quotation'] ?? null) === 'Yes' ? 'is-yes' : '' ?>">Request Quotation: <?= logtext($l['request_quotation'] ?? 'Belum diisi') ?></span><?php endif; ?></td>
                        <td><?= logtext(substr((string) $l['activity_time'], 0, 5)) ?> WIB</td>
                        <td><?= logtext($l['location']) ?></td>
                        <td><?= logtext($l['contact_person']) ?><?php if (!empty($l['contact_position'])): ?><span class="ad-secondary"><?= act_h($l['contact_position']) ?></span><?php endif; ?></td>
                        <td><?= logfmt($l['due_date'], 'd-m-Y') ?></td>
                        <td><span class="ad-status <?= act_h(strtolower($l['status'])) ?>"><?= act_h($l['status']) ?></span></td>
                        <td><?= logtext($l['sales_name']) ?></td>
                        <td><div class="ad-actions">
                            <button type="button" class="ad-icon-action" title="Detail" aria-label="Detail aktivitas" data-ad-open="detail<?= $lid ?>"><?= adIcon('eye') ?></button>
                            <?php if ($canWrite && $l['status'] !== 'Complete'): ?><button type="button" class="ad-icon-action ad-complete" title="Complete" aria-label="Complete aktivitas" data-ad-open="complete<?= $lid ?>"><?= adIcon('check') ?></button><?php endif; ?>
                            <?php if ($delete): ?><form method="post" onsubmit="return confirm('Hapus aktivitas beserta lampirannya?')"><?php loghidden('delete', $lid); ?><button type="submit" class="ad-icon-action ad-delete" title="Hapus" aria-label="Hapus aktivitas"><?= adIcon('trash') ?></button></form><?php endif; ?>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="ad-table-footer"><?= count($logs) ?> aktivitas · Terbaru ditampilkan lebih dulu</div>
    </section>

    <?php if ($canWrite && $logsReady): ?>
    <dialog class="ad-dialog" id="addLog" aria-labelledby="add-title">
        <div class="ad-dialog-header"><div><h2 id="add-title">Tambah Aktivitas</h2><p>Catat informasi dan jadwal aktivitas customer.</p></div><button type="button" class="ad-close" aria-label="Tutup" data-ad-close><?= adIcon('close') ?></button></div>
        <form method="post">
            <?php loghidden('add'); ?>
            <div class="ad-dialog-body">
                <?php if ($retryAction === 'add' && $err): ?><div class="ad-notice error" role="alert"><?= act_h($err) ?></div><?php endif; ?>
                <section class="ad-form-section"><h3>Informasi Aktivitas</h3>
                    <div class="ad-form-grid">
                        <label>Tanggal Input<input readonly value="<?= act_h(date('d-m-Y H:i') . ' WIB') ?>"></label>
                        <label>Subject <em>*</em><input name="subject" required maxlength="255" placeholder="Contoh: Visit customer" value="<?= adRetry('add',0,'subject') ?>"></label>
                        <label>Jenis Aktivitas <em>*</em><select id="adActivityType" name="activity_type" required><option value="">Pilih jenis aktivitas</option><?php foreach ($types as $t): ?><option value="<?= act_h($t) ?>" <?= $retryAction === 'add' && logval('activity_type') === $t ? 'selected' : '' ?>><?= act_h($t) ?></option><?php endforeach; ?></select></label>
                        <label>Waktu (WIB) <em>*</em><input type="time" name="activity_time" required value="<?= adRetry('add',0,'activity_time') ?>"></label>
                        <?php $showQuotation = $retryAction === 'add' && logval('activity_type') === 'Prospecting'; ?>
                        <label id="adQuotationField" class="ad-full ad-quotation-field" <?= $showQuotation ? '' : 'hidden' ?>>
                            Request Quotation <em>*</em>
                            <select id="adRequestQuotation" name="request_quotation" <?= $showQuotation ? 'required' : 'disabled' ?>>
                                <option value="">Pilih Yes atau No</option>
                                <?php foreach (['Yes', 'No'] as $answer): ?>
                                    <option value="<?= act_h($answer) ?>" <?= $showQuotation && logval('request_quotation') === $answer ? 'selected' : '' ?>><?= act_h($answer) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="ad-full">Lokasi <em>*</em><input name="location" required maxlength="255" value="<?= adRetry('add',0,'location') ?>" placeholder="Alamat atau lokasi aktivitas"></label>
                        <label>PIC Ditemui/Dihubungi <em>*</em><input name="contact_person" required maxlength="255" value="<?= adRetry('add',0,'contact_person') ?>" placeholder="Nama PIC"></label>
                        <label>Jabatan <em>*</em><input name="contact_position" required maxlength="255" value="<?= adRetry('add',0,'contact_position') ?>" placeholder="Contoh: Purchasing Manager"></label>
                    </div>
                </section>
                <section class="ad-form-section"><h3>Catatan &amp; Jadwal</h3>
                    <div class="ad-form-grid">
                        <label class="ad-full">Deskripsi<textarea name="description" placeholder="Tuliskan catatan aktivitas..."><?= adRetry('add',0,'description') ?></textarea></label>
                        <label>Due Date<input type="date" name="due_date" value="<?= adRetry('add',0,'due_date') ?>"></label>
                    </div>
                </section>
            </div>
            <div class="ad-dialog-footer"><small>* Wajib diisi</small><div class="ad-footer-buttons"><button type="button" class="ad-button" data-ad-close>Batal</button><button type="submit" class="ad-button ad-primary">Simpan Aktivitas</button></div></div>
        </form>
    </dialog>
    <?php endif; ?>

    <?php foreach ($logs as $l): $lid = (int) $l['id']; $files = $attachments[$lid] ?? []; ?>
    <dialog class="ad-dialog" id="detail<?= $lid ?>" aria-labelledby="detail-title<?= $lid ?>">
        <div class="ad-dialog-header"><div><h2 id="detail-title<?= $lid ?>">Detail Isi Aktivitas</h2><p><?= logtext($l['subject']) ?></p></div><button type="button" class="ad-close" aria-label="Tutup" data-ad-close><?= adIcon('close') ?></button></div>
        <div class="ad-dialog-body">
            <section class="ad-form-section"><h3>Informasi Aktivitas</h3>
                <dl class="ad-detail-grid">
                    <?php foreach (['created_at'=>'Tanggal Input','status'=>'Status','subject'=>'Subject','activity_type'=>'Jenis Aktivitas','activity_time'=>'Waktu','location'=>'Lokasi','contact_person'=>'PIC Ditemui/Dihubungi','contact_position'=>'Jabatan','due_date'=>'Due Date','sales_name'=>'Sales','description'=>'Deskripsi'] as $k => $label): ?>
                    <div class="ad-detail-item <?= $k === 'description' ? 'ad-full' : '' ?>"><dt><?= act_h($label) ?></dt><dd><?php
                        if ($k === 'status') { ?><span class="ad-status <?= act_h(strtolower($l['status'])) ?>"><?= act_h($l['status']) ?></span><?php }
                        elseif ($k === 'created_at') echo logfmt($l[$k]) . ' WIB';
                        elseif ($k === 'activity_time') echo logtext(substr((string) $l[$k],0,5)) . ' WIB';
                        elseif ($k === 'due_date') echo logfmt($l[$k], 'd-m-Y');
                        else echo logtext($l[$k] ?? null);
                    ?></dd></div>
                    <?php if ($k === 'activity_type' && $l['activity_type'] === 'Prospecting'): ?>
                    <div class="ad-detail-item"><dt>Request Quotation</dt><dd><?= logtext($l['request_quotation'] ?? 'Belum diisi') ?></dd></div>
                    <?php endif; ?>
                    <?php endforeach; ?>
                </dl>
            </section>
            <?php if ($l['status'] === 'Complete'): ?>
            <section class="ad-form-section"><h3>Hasil &amp; Evaluasi</h3>
                <dl class="ad-detail-grid">
                    <?php foreach (['result'=>'Result','customer_needs'=>'Permasalahan/Kebutuhan Customer','competitor_info'=>'Informasi Kompetitor','next_action'=>'Next Action','followup_deadline'=>'Deadline Follow Up','completed_at'=>'Tanggal Complete'] as $k => $label): ?>
                    <div class="ad-detail-item <?= in_array($k,['followup_deadline','completed_at'],true) ? '' : 'ad-full' ?>"><dt><?= act_h($label) ?></dt><dd><?php
                        if ($k === 'followup_deadline') echo logfmt($l[$k], 'd-m-Y');
                        elseif ($k === 'completed_at') echo $l[$k] ? logfmt($l[$k]) . ' WIB' : '—';
                        else echo logtext($l[$k] ?? null);
                    ?></dd></div>
                    <?php endforeach; ?>
                </dl>
            </section>
            <section class="ad-form-section"><h3>Lampiran Hasil Aktivitas<?= $files ? ' (' . count($files) . ')' : '' ?></h3>
                <?php if (!$attachmentsReady): ?><p class="ad-no-file">Data lampiran belum dapat dimuat.</p>
                <?php elseif (!$files): ?><p class="ad-no-file">Tidak ada foto atau dokumen yang dilampirkan.</p>
                <?php else: ?><div class="ad-file-list">
                    <?php foreach ($files as $file): $isImage = strpos($file['mime_type'], 'image/') === 0; ?>
                    <div class="ad-file">
                        <span class="ad-file-icon"><?= adIcon($isImage ? 'image' : 'file') ?></span>
                        <div class="ad-file-info"><strong><?= act_h($file['file_name']) ?></strong><small><?= act_h(strtoupper(pathinfo($file['file_name'],PATHINFO_EXTENSION))) ?> · <?= adBytes((int) $file['file_size']) ?></small></div>
                        <a class="ad-button" href="detailaktivitas.php?id=<?= $id ?>&amp;attachment=<?= (int) $file['id'] ?>"><?= adIcon('download') ?> Unduh</a>
                    </div>
                    <?php endforeach; ?>
                </div><?php endif; ?>
            </section>
            <?php endif; ?>
        </div>
        <div class="ad-dialog-footer"><small></small><div class="ad-footer-buttons"><button type="button" class="ad-button" data-ad-close>Tutup</button></div></div>
    </dialog>

    <?php if ($canWrite && $l['status'] !== 'Complete'): ?>
    <dialog class="ad-dialog" id="complete<?= $lid ?>" aria-labelledby="complete-title<?= $lid ?>">
        <div class="ad-dialog-header"><div><h2 id="complete-title<?= $lid ?>">Complete Aktivitas</h2><p>Dokumentasikan hasil aktivitas dan rencana tindak lanjut.</p></div><button type="button" class="ad-close" aria-label="Tutup" data-ad-close><?= adIcon('close') ?></button></div>
        <form method="post" enctype="multipart/form-data" class="ad-complete-form">
            <?php loghidden('complete', $lid); ?>
            <div class="ad-dialog-body">
                <?php if ($retryAction === 'complete' && $retryId === $lid && $err): ?><div class="ad-notice error" role="alert"><?= act_h($err) ?> Pilih ulang lampiran jika diperlukan.</div><?php endif; ?>
                <div class="ad-subject"><span>Subject aktivitas</span><strong><?= logtext($l['subject']) ?></strong></div>
                <section class="ad-form-section"><h3>Hasil &amp; Evaluasi</h3>
                    <div class="ad-form-grid">
                        <?php foreach (['result'=>'Result','customer_needs'=>'Permasalahan/Kebutuhan Customer','competitor_info'=>'Informasi Kompetitor'] as $k => $label): ?>
                        <label class="ad-full"><?= act_h($label) ?><textarea name="<?= $k ?>" placeholder="Tuliskan <?= act_h(strtolower($label)) ?>..."><?= adRetry('complete',$lid,$k) ?></textarea></label>
                        <?php endforeach; ?>
                    </div>
                </section>
                <section class="ad-form-section"><h3>Lampiran Hasil Aktivitas</h3>
                    <?php if ($attachmentsReady): ?>
                    <div class="ad-upload">
                        <span class="ad-upload-icon"><?= adIcon('upload') ?></span>
                        <label for="resultFiles<?= $lid ?>">Upload foto atau dokumen</label>
                        <p>JPG, JPEG, PNG, WEBP, PDF, DOCX, XLSX, PPTX</p>
                        <input id="resultFiles<?= $lid ?>" type="file" name="result_files[]" multiple accept=".jpg,.jpeg,.png,.webp,.pdf,.docx,.xlsx,.pptx" aria-describedby="fileHelp<?= $lid ?>">
                        <p id="fileHelp<?= $lid ?>">Opsional · Maks. 3 file · 5 MB per file · 12 MB total</p>
                    </div>
                    <p class="ad-upload-feedback" aria-live="polite"></p>
                    <ul class="ad-selected-files" aria-label="File terpilih"></ul>
                    <?php else: ?><div class="ad-notice">Jalankan migrasi SQL lampiran untuk mengaktifkan upload.</div><?php endif; ?>
                </section>
                <section class="ad-form-section"><h3>Rencana Tindak Lanjut</h3>
                    <div class="ad-form-grid">
                        <label class="ad-full">Next Action<textarea name="next_action" placeholder="Tuliskan langkah berikutnya..."><?= adRetry('complete',$lid,'next_action') ?></textarea></label>
                        <label>Deadline Follow Up<input type="date" name="followup_deadline" value="<?= adRetry('complete',$lid,'followup_deadline') ?>"></label>
                    </div>
                </section>
            </div>
            <div class="ad-dialog-footer"><small>Status akan berubah menjadi Complete.</small><div class="ad-footer-buttons"><button type="button" class="ad-button" data-ad-close>Batal</button><button type="submit" class="ad-button ad-green"><?= adIcon('check') ?> Complete Aktivitas</button></div></div>
        </form>
    </dialog>
    <?php endif; endforeach; ?>
</div>
<script>
(() => {
    const page = document.querySelector('.ad-page');
    if (!page) return;

    // Kolom hanya aktif dan wajib jika Jenis Aktivitas = Prospecting.
    const activityType = document.getElementById('adActivityType');
    const quotationField = document.getElementById('adQuotationField');
    const quotationSelect = document.getElementById('adRequestQuotation');
    if (activityType && quotationField && quotationSelect) {
        const syncQuotation = () => {
            const isProspecting = activityType.value === 'Prospecting';
            quotationField.hidden = !isProspecting;
            quotationSelect.disabled = !isProspecting;
            quotationSelect.required = isProspecting;
            if (!isProspecting) quotationSelect.value = '';
        };
        activityType.addEventListener('change', syncQuotation);
        syncQuotation();
    }

    page.addEventListener('click', event => {
        const opener = event.target.closest('[data-ad-open]');
        if (opener) {
            const dialog = document.getElementById(opener.dataset.adOpen);
            if (dialog && !dialog.open) dialog.showModal();
        }
        const closer = event.target.closest('[data-ad-close]');
        if (closer) closer.closest('dialog').close();
    });
    page.querySelectorAll('.ad-complete-form').forEach(form => {
        const input = form.querySelector('input[type="file"]');
        if (!input) return;
        const feedback = form.querySelector('.ad-upload-feedback');
        const list = form.querySelector('.ad-selected-files');
        const max = 5 * 1024 * 1024;
        const totalMax = 12 * 1024 * 1024;
        const validExt = /\.(jpe?g|png|webp|pdf|docx|xlsx|pptx)$/i;
        function validate() {
            const files = Array.from(input.files || []);
            let message = '';
            let total = files.reduce((sum, file) => sum + file.size, 0);
            if (files.length > 3) message = 'Maksimal 3 file.';
            else if (files.some(file => !validExt.test(file.name))) message = 'Ada tipe file yang tidak diizinkan.';
            else if (files.some(file => !file.size || file.size > max)) message = 'Setiap file harus berisi data dan maksimal 5 MB.';
            else if (total > totalMax) message = 'Total lampiran maksimal 12 MB.';
            input.setCustomValidity(message);
            feedback.textContent = message || (files.length ? files.length + ' file dipilih · ' + (total / 1048576).toFixed(2) + ' MB' : '');
            feedback.classList.toggle('invalid', Boolean(message));
            list.replaceChildren();
            files.forEach(file => {
                const li = document.createElement('li');
                const name = document.createElement('span');
                const size = document.createElement('span');
                name.textContent = file.name;
                size.textContent = file.size >= 1048576 ? (file.size / 1048576).toFixed(1) + ' MB' : Math.ceil(file.size / 1024) + ' KB';
                li.append(name, size);
                list.append(li);
            });
            return !message;
        }
        input.addEventListener('change', validate);
        form.addEventListener('submit', event => {
            if (!validate()) { event.preventDefault(); input.reportValidity(); }
        });
    });
    <?php if ($err && $retryAction === 'add'): ?>
    document.getElementById('addLog')?.showModal();
    <?php elseif ($err && $retryAction === 'complete'): ?>
    document.getElementById('complete<?= $retryId ?>')?.showModal();
    <?php endif; ?>
})();
</script>
<?php act_end(); ?>
