<?php
if(session_status() !== PHP_SESSION_ACTIVE) session_start();
if(empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }
require_once __DIR__.'/config/config.php';
date_default_timezone_set('Asia/Jakarta');
function act_h($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
$uid=(int)$_SESSION['user_id'];
$role=strtolower(trim(str_replace(['_','-'],' ',$_SESSION['role']??'')));
$all=in_array($role,['it support','direksi','admin'],true);
$delete=in_array($role,['it support','direksi'],true);
$roles=['leader'=>['sales manager','sales'],'sales manager'=>['sales']];
$visible=[$uid];
foreach($pdo->query('SELECT id, role FROM users') as $u){if(in_array(strtolower(trim(str_replace(['_','-'],' ',$u['role']))),$roles[$role]??[],true))$visible[]=(int)$u['id'];}
$visibility=$all?'1=1':'s.sales_id IN ('.implode(',', $visible).')';
if(empty($_SESSION['csrf_activity'])) $_SESSION['csrf_activity']=bin2hex(random_bytes(32));
function act_resequence(PDO $pdo){
 $rows=$pdo->query('SELECT id, created_at FROM sales_activities ORDER BY id FOR UPDATE')->fetchAll();
 $pdo->exec('UPDATE sales_activities SET activity_number=NULL');
 $stmt=$pdo->prepare('UPDATE sales_activities SET activity_number=? WHERE id=?');
 $roman=[1=>'I','II','III','IV','V','VI','VII','VIII','IX','X','XI','XII'];
 foreach($rows as $i=>$r){$d=new DateTimeImmutable($r['created_at']);$stmt->execute([sprintf('%05d/AIM-ACT/JKT/%s/%s',$i+1,$roman[(int)$d->format('n')],$d->format('Y')),$r['id']]);}
}
function act_mutate(PDO $pdo, callable $fn){
 if((int)$pdo->query("SELECT GET_LOCK('aim_sales_activity_sequence',15)")->fetchColumn()!==1) throw new RuntimeException('Sistem sibuk.');
 try{$pdo->beginTransaction();$fn();act_resequence($pdo);$pdo->commit();}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}finally{$pdo->query("SELECT RELEASE_LOCK('aim_sales_activity_sequence')");}
}
$base='SELECT s.*, a.company_name,a.business_type,a.business_sector,a.business_sector_other,a.city,a.customer_type,a.lead_source,a.pic_name,COALESCE(NULLIF(u.full_name,\'\'),u.username) AS sales_name FROM sales_activities s LEFT JOIN accounts a ON a.id=s.account_id LEFT JOIN users u ON u.id=s.sales_id';
function act_head($title){?><!DOCTYPE html><html lang="id"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=act_h($title)?> | AIM PSS</title><link rel="stylesheet" href="css/dashboard.css"><link rel="stylesheet" href="css/sidebar.css"><link rel="stylesheet" href="css/account-management.css"><link rel="stylesheet" href="css/sales-activity.css"></head><body><div class="app-shell"><?php include __DIR__.'/sidebar.php'; ?><main class="content user-management-content"><?php }
function act_end(){echo '</main></div></body></html>';}
