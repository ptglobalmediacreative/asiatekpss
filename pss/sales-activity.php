<?php
require __DIR__.'/activity_common.php';
$error='';$accounts=[];$rows=[];
// Jenis prospek selalu mengikuti jenis aktivitas terakhir berdasarkan waktu input.
$prospectByType = [
    'Perkenalan' => 'Suspect',
    'Visit/Meeting' => 'Suspect',
    'Prospecting' => 'Prospect',
    'Negosiasi' => 'Hot Prospect',
    'Kontrak' => 'Hot Prospect',
    'Delivery Order' => 'Deal',
    'After Sales' => 'Deal',
];
try{
 $q=$pdo->prepare('SELECT id,company_name,business_type,business_sector,business_sector_other,customer_type,city,lead_source FROM accounts WHERE assigned_to=? ORDER BY company_name');$q->execute([$uid]);$accounts=$q->fetchAll();
 if($_SERVER['REQUEST_METHOD']==='POST'){
  if(!hash_equals($_SESSION['csrf_activity'],(string)($_POST['csrf']??''))) throw new RuntimeException('Sesi tidak valid.');
  $action=$_POST['action']??'';$id=(int)($_POST['id']??0);
  act_mutate($pdo,function()use($pdo,$action,$id,$uid,$delete){
   if($action==='add'){$q=$pdo->prepare('SELECT id FROM accounts WHERE id=? AND assigned_to=? FOR UPDATE');$q->execute([$id,$uid]);if(!$q->fetchColumn())throw new RuntimeException('Account tidak tersedia untuk Anda.');$q=$pdo->prepare('INSERT INTO sales_activities(account_id,sales_id,created_at,last_activity,prospect_type) VALUES(?,?,?,?,?)');$now=date('Y-m-d H:i:s');$q->execute([$id,$uid,$now,$now,'Suspect']);}
   elseif($action==='delete'&&$delete){$q=$pdo->prepare('DELETE FROM sales_activities WHERE id=?');$q->execute([$id]);}else throw new RuntimeException('Aksi tidak diizinkan.');
  });header('Location: sales-activity.php');exit;
 }
 // Ambil aktivitas terakhir berdasarkan urutan input, sama dengan halaman detail.
 $today=(new DateTimeImmutable('now',new DateTimeZone('Asia/Jakarta')))->format('Y-m-d');
 $sql='SELECT parent_activity.*, latest_log.status AS latest_log_status, latest_log.due_date AS latest_due_date, latest_log.activity_type AS latest_activity_type FROM ('.$base.' WHERE '.$visibility.') AS parent_activity LEFT JOIN sales_activity_logs AS latest_log ON latest_log.id=(SELECT l.id FROM sales_activity_logs l WHERE l.activity_id=parent_activity.id ORDER BY l.created_at DESC,l.id DESC LIMIT 1) ORDER BY parent_activity.id DESC';
 $rows=$pdo->query($sql)->fetchAll();
 foreach($rows as &$row){
  $row['prospect_type']=$prospectByType[$row['latest_activity_type'] ?? ''] ?? 'Suspect';
  $row['status']=$row['latest_log_status']==='Complete'?'Complete':(!empty($row['latest_due_date']) && $row['latest_due_date']<$today?'Overdue':'Pending');
 }
 unset($row);
}catch(Throwable $e){error_log('AIM activity: '.$e->getMessage());$error=$e instanceof PDOException?'Data aktivitas belum tersedia. Periksa migrasi database.':$e->getMessage();}
$prospects=['Suspect','Prospect','Hot Prospect','Deal','Lost Deal'];
$statuses=['Pending'=>'Pending','Overdue'=>'Overdue','Complete'=>'Complete']; $salesOptions=[];
foreach($rows as $r){
 $status=(string)($r['status']??''); if($status!=='') $statuses[$status]=$status;
 $salesOptions[(int)$r['sales_id']]=trim((string)($r['sales_name']??'')) ?: 'User #'.(int)$r['sales_id'];
}
natcasesort($salesOptions);
$summary=['Pending'=>0,'Overdue'=>0,'Complete'=>0];foreach($rows as $row){$summary[$row['status']]++;}
act_head('Sales Activity');
?>

<div class="act-page">
<div class="um-heading act-heading"><h1>Sales Activity</h1><p>Kelola aktivitas dan perkembangan prospek customer.</p></div>
<?php if($error):?><div class="um-notice error"><?=act_h($error)?></div><?php endif;?>
<div class="act-summary" aria-label="Ringkasan aktivitas">
<?php foreach(['Total Activity'=>count($rows)]+$summary as $label=>$count):?><button type="button" class="act-stat <?=act_h(strtolower(explode(' ',$label)[0]))?>" data-stat="<?=act_h($label==='Total Activity'?'':$label)?>" aria-pressed="<?=$label==='Total Activity'?'true':'false'?>"><span><?=act_h($label)?></span><strong><?=number_format($count,0,',','.')?></strong><small><?=$label==='Total Activity'?'Semua aktivitas':'Lihat aktivitas'?></small></button><?php endforeach;?>
</div><section class="um-users-card act-panel"><div class="act-panel-heading"><div><h2>Daftar Sales Activity</h2><p>Jenis prospek dan status mengikuti aktivitas terakhir · WIB</p></div><button type="button" class="act-reset" id="resetFilters">Reset Filter</button></div><div class="um-toolbar act-toolbar"><div class="act-filters"><label class="um-search"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m16 16 5 5"/></svg><input id="search" type="search" aria-label="Cari aktivitas" placeholder="Cari aktivitas atau perusahaan..."></label>
<div class="act-month"><label for="activityMonth" id="activityMonthLabel">Pilih Bulan</label><input type="month" id="activityMonth" aria-label="Pilih Bulan"><button type="button" id="clearActivityMonth" aria-label="Hapus filter bulan" title="Hapus filter bulan">×</button></div>
<select class="um-filter" id="prospectFilter" aria-label="Filter prospek"><option value="">Semua Prospek</option><?php foreach($prospects as $v):?><option value="<?=act_h($v)?>"><?=act_h($v)?></option><?php endforeach;?></select>
<select class="um-filter" id="statusFilter" aria-label="Filter status"><option value="">Semua Status</option><?php foreach($statuses as $v):?><option value="<?=act_h($v)?>"><?=act_h($v)?></option><?php endforeach;?></select>
<select class="um-filter" id="salesFilter" aria-label="Filter Sales"><option value="">Semua Sales</option><?php foreach($salesOptions as $sid=>$name):?><option value="<?=$sid?>"><?=act_h($name)?></option><?php endforeach;?></select>
</div><button class="um-primary" onclick="document.getElementById('add').showModal()">＋ Add Activity</button></div>
<div class="um-table-wrap"><table class="um-table act-table"><thead><tr><?php foreach(['Activity Number','Nama Perusahaan','Sektor Usaha','Kota','Tipe Customer','Lead Source','Jenis Prospek','Status','Nama PIC','Last Activity','Sales','Aksi'] as $h):?><th><?=act_h($h)?></th><?php endforeach;?></tr></thead><tbody id="activityRows">
<?php foreach($rows as $r):?><tr data-activity-row data-month="<?=act_h(substr((string)$r['created_at'],0,7))?>" data-prospect="<?=act_h($r['prospect_type'])?>" data-status="<?=act_h($r['status'])?>" data-sales="<?=(int)$r['sales_id']?>"><td><a class="customer-id-badge" href="detailaktivitas.php?id=<?=(int)$r['id']?>"><?=act_h($r['activity_number'])?></a></td><td><?=act_h($r['company_name'].', '.$r['business_type'])?></td><?php foreach(['business_sector','city','customer_type','lead_source','prospect_type','status','pic_name','last_activity','sales_name'] as $k):?><td><?php if($k==='status'):?><span class="act-sync-status <?=act_h(strtolower($r['status']))?>"><?=act_h($r['status'])?></span><?php else:?><?=act_h($k==='last_activity'&&$r[$k]?$r[$k].' WIB':($r[$k]??'—'))?><?php endif;?></td><?php endforeach;?><td><div class="um-row-actions"><a class="um-text-detail" href="detailaktivitas.php?id=<?=(int)$r['id']?>">Detail</a><?php if($delete):?><form method="post" onsubmit="return confirm('Hapus aktivitas ini? Nomor akan disusun ulang.')"><input type="hidden" name="csrf" value="<?=act_h($_SESSION['csrf_activity'])?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?=(int)$r['id']?>"><button class="delete-text-action">Hapus</button></form><?php endif;?></div></td></tr><?php endforeach;?>
<tr id="activityEmpty" <?= $rows ? 'hidden' : '' ?>><td colspan="12" class="um-empty"><?= $rows ? 'Tidak ada aktivitas yang sesuai filter.' : 'Belum ada aktivitas.' ?></td></tr></tbody></table></div><div class="um-table-footer"><span id="activityCount" aria-live="polite"><?=count($rows)?> dari <?=count($rows)?> activities</span></div></section>
<dialog id="add" class="act-dialog"><div class="um-form-heading"><div><h2>Add Activity</h2><p>Data customer otomatis mengikuti Account Management.</p></div><button type="button" class="act-close" aria-label="Tutup" onclick="this.closest('dialog').close()">×</button></div><form method="post"><input type="hidden" name="csrf" value="<?=act_h($_SESSION['csrf_activity'])?>"><input type="hidden" name="action" value="add"><div class="act-form-body"><section class="act-form-section"><h3>Informasi Customer</h3><div class="um-form-grid"><label class="um-full">Activity Number<input readonly value="Otomatis saat disimpan"></label><label class="um-full">Account Management<select name="id" id="account" required><option value="">Pilih Account</option><?php foreach($accounts as $a):?><option value="<?=(int)$a['id']?>" data-info="<?=act_h(json_encode($a))?>"><?=act_h($a['company_name'].', '.$a['business_type'])?></option><?php endforeach;?></select></label><?php foreach(['business_type'=>'Badan Usaha','business_sector'=>'Sektor Usaha','customer_type'=>'Tipe Customer','city'=>'Kota','lead_source'=>'Lead Source'] as $k=>$v):?><label><?=act_h($v)?><input readonly id="<?=act_h($k)?>"></label><?php endforeach;?><label>Sales<input readonly value="<?=act_h($_SESSION['full_name']??$_SESSION['username']??'')?>"></label></div></section></div><div class="um-actions"><button type="button" class="um-close-form" onclick="document.getElementById('add').close()">Batal</button><button class="um-primary">Simpan Activity</button></div></form></dialog>
<script>document.getElementById('account').addEventListener('change',function(){const a=JSON.parse(this.selectedOptions[0].dataset.info||'{}');for(const k of ['business_type','business_sector','customer_type','city','lead_source'])document.getElementById(k).value=a[k]||'';});const filters=['search','activityMonth','prospectFilter','statusFilter','salesFilter'].map(id=>document.getElementById(id));
const activityRows=Array.from(document.querySelectorAll('#activityRows [data-activity-row]'));
function applyActivityFilters(){
 const [search,month,prospect,status,sales]=filters.map(el=>el.value);
 const monthLabel=document.getElementById("activityMonthLabel");
 monthLabel.textContent=month ? new Intl.DateTimeFormat("id-ID",{month:"short",year:"numeric",timeZone:"UTC"}).format(new Date(month+"-01T00:00:00Z")) : "Pilih Bulan";
 document.getElementById("clearActivityMonth").hidden=!month;
 document.querySelectorAll('[data-stat]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.stat===status)));
 let count=0;
 for(const r of activityRows){
  const match=r.textContent.toLowerCase().includes(search.trim().toLowerCase()) && (!month||r.dataset.month===month) && (!prospect||r.dataset.prospect===prospect) && (!status||r.dataset.status===status) && (!sales||r.dataset.sales===sales);
  r.hidden=!match;if(match)count++;
 }
 document.getElementById('activityEmpty').hidden=count!==0;
 document.getElementById('activityCount').textContent=count+' dari '+activityRows.length+' activities';
}
filters.forEach(el=>{el.addEventListener('input',applyActivityFilters);el.addEventListener('change',applyActivityFilters);});
document.getElementById('clearActivityMonth').addEventListener('click',()=>{filters[1].value='';applyActivityFilters();});
document.querySelectorAll('[data-stat]').forEach(b=>b.addEventListener('click',()=>{filters[3].value=b.dataset.stat;applyActivityFilters();}));
document.getElementById('resetFilters').addEventListener('click',()=>{filters.forEach(el=>el.value='');applyActivityFilters();});
applyActivityFilters();</script>
</div>
<?php act_end(); ?>
