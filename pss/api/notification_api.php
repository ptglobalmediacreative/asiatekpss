<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (session_status() === PHP_SESSION_NONE) session_start();
function aim_reply(int $status, array $data): void { http_response_code($status); echo json_encode($data); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') aim_reply(405,['ok'=>false]);
$uid = (int)($_SESSION['user_id'] ?? 0);
$token = $_SESSION['csrf_notice'] ?? '';
if (!$uid || !$token || !hash_equals($token,(string)($_POST['csrf_token'] ?? ''))) aim_reply(403,['ok'=>false]);
try {
 require_once __DIR__.'/config/config.php';
 $aimDb = null;
 foreach ([$pdo ?? null,$conn ?? null,$db ?? null,$connection ?? null] as $candidate) if ($candidate instanceof PDO) { $aimDb=$candidate; break; }
 if (!$aimDb) throw new RuntimeException('PDO unavailable');
 $aimDb->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
 $action = $_POST['action'] ?? '';
 if ($action === 'read_all') { $q=$aimDb->prepare('UPDATE notifications SET read_at=CURRENT_TIMESTAMP WHERE user_id=? AND read_at IS NULL'); $q->execute([$uid]); }
 elseif ($action === 'read') { $id=(int)($_POST['id'] ?? 0); if ($id<1) aim_reply(400,['ok'=>false]); $q=$aimDb->prepare('UPDATE notifications SET read_at=CURRENT_TIMESTAMP WHERE user_id=? AND id=? AND read_at IS NULL'); $q->execute([$uid,$id]); }
 else aim_reply(400,['ok'=>false]);
 $q=$aimDb->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND read_at IS NULL'); $q->execute([$uid]);
 aim_reply(200,['ok'=>true,'unread'=>(int)$q->fetchColumn()]);
} catch (Throwable $e) { error_log('AIM notification API: '.$e->getMessage()); aim_reply(500,['ok'=>false]); }
