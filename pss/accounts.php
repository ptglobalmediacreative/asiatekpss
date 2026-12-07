<?php
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }
require_once __DIR__ . '/config/config.php';

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
$fullName = $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User';
$roleName = $_SESSION['role'] ?? 'User';
$profilePhoto = null;
try {
    $st=$pdo->prepare('SELECT profile_photo FROM users WHERE id=:id LIMIT 1');
    $st->execute(['id'=>$_SESSION['user_id']]); $profilePhoto=$st->fetchColumn() ?: null;
} catch(Throwable $e) {}
if (empty($_SESSION['csrf_accounts'])) $_SESSION['csrf_accounts']=bin2hex(random_bytes(32));

$businessTypes=['PT','CV','UD','Perorangan'];
$customerTypes=['Reseller','KAC','Reguler'];
$sectors=['Pertambangan','Perkebunan','Kontruksi','Quarry','Kehutanan','Rental','Lainnya'];
$success=''; $error=''; $showModal=false;
$old=[
 'company_name'=>'','business_type'=>'','customer_type'=>'','business_sector'=>'',
 'business_type_detail'=>'','city'=>'','full_address'=>'','pic_name'=>'',
 'pic_phone'=>'','pic_email'=>'','npwp'=>''
];

if ($_SERVER['REQUEST_METHOD']==='POST') {
    $action=(string)($_POST['form_action']??'create');
    $id=(int)($_POST['account_id']??0);
    foreach($old as $k=>$v) $old[$k]=trim((string)($_POST[$k]??''));
    $token=(string)($_POST['csrf_token']??'');
    $showModal=true;
    if(!hash_equals($_SESSION['csrf_accounts'],$token)) $error='Sesi formulir tidak valid. Muat ulang halaman.';
    elseif($old['company_name']==='' || $old['business_type']==='' || $old['customer_type']==='' || $old['business_sector']==='' || $old['business_type_detail']==='' || $old['city']==='' || $old['full_address']==='' || $old['pic_name']==='' || $old['pic_phone']==='' || $old['pic_email']==='') $error='Mohon lengkapi semua kolom wajib.';
    elseif(!in_array($old['business_type'],$businessTypes,true) || !in_array($old['customer_type'],$customerTypes,true) || !in_array($old['business_sector'],$sectors,true)) $error='Pilihan kategori tidak valid.';
    elseif(!filter_var($old['pic_email'],FILTER_VALIDATE_EMAIL)) $error='Format Email PIC tidak valid.';
    elseif(!preg_match('/^[0-9+() .-]{8,20}$/',$old['pic_phone'])) $error='Nomor HP PIC tidak valid.';
    else {
        $uploadName=null;
        try {
            if(isset($_FILES['npwp_file']) && $_FILES['npwp_file']['error']!==UPLOAD_ERR_NO_FILE) {
                if($_FILES['npwp_file']['error']!==UPLOAD_ERR_OK) throw new RuntimeException('Upload file NPWP gagal. Coba kembali.');
                if($_FILES['npwp_file']['size']>5*1024*1024) throw new RuntimeException('Ukuran file NPWP maksimal 5 MB.');
                $finfo=new finfo(FILEINFO_MIME_TYPE); $mime=$finfo->file($_FILES['npwp_file']['tmp_name']);
                $allowed=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png'];
                if(!isset($allowed[$mime])) throw new RuntimeException('File NPWP hanya boleh PDF, JPG, atau PNG.');
                $dir=__DIR__.'/uploads/npwp';
                if(!is_dir($dir) && !mkdir($dir,0750,true) && !is_dir($dir)) throw new RuntimeException('Folder upload NPWP tidak dapat dibuat.');
                $uploadName='npwp_'.bin2hex(random_bytes(16)).'.'.$allowed[$mime];
                if(!move_uploaded_file($_FILES['npwp_file']['tmp_name'],$dir.'/'.$uploadName)) throw new RuntimeException('File NPWP tidak berhasil disimpan.');
            }
            $params=$old;
            if($action==='update' && $id>0) {
                $sql='UPDATE accounts SET company_name=:company_name,business_type=:business_type,customer_type=:customer_type,business_sector=:business_sector,business_type_detail=:business_type_detail,city=:city,full_address=:full_address,pic_name=:pic_name,pic_phone=:pic_phone,pic_email=:pic_email,npwp=:npwp';
                if($uploadName!==null) {$sql.=',npwp_file=:npwp_file';$params['npwp_file']=$uploadName;}
                $sql.=' WHERE id=:id';$params['id']=$id;
                $pdo->prepare($sql)->execute($params);
                $success='Data account berhasil diperbarui.'; $showModal=false;
            } else {
                $params['npwp_file']=$uploadName;
                $sql='INSERT INTO accounts (company_name,business_type,customer_type,business_sector,business_type_detail,city,full_address,pic_name,pic_phone,pic_email,npwp,npwp_file,created_by) VALUES (:company_name,:business_type,:customer_type,:business_sector,:business_type_detail,:city,:full_address,:pic_name,:pic_phone,:pic_email,:npwp,:npwp_file,:created_by)';
                $params['created_by']=(int)$_SESSION['user_id'];
                $pdo->prepare($sql)->execute($params);
                $success='Account baru berhasil ditambahkan.'; $showModal=false;
            }
            $old=array_fill_keys(array_keys($old),'');
        } catch(Throwable $e) {
            $error=$e instanceof RuntimeException?$e->getMessage():'Data account gagal disimpan. Pastikan SQL database sudah dijalankan.';
        }
    }
}
try {
 $accounts=$pdo->query('SELECT * FROM accounts ORDER BY created_at DESC, id DESC')->fetchAll(PDO::FETCH_ASSOC);
} catch(Throwable $e) { $accounts=[]; $error=$error ?: 'Tabel accounts belum tersedia. Jalankan file SQL migration terlebih dahulu.'; }

$editId=isset($_GET['edit'])?(int)$_GET['edit']:0;
$detailId=isset($_GET['detail'])?(int)$_GET['detail']:0;
$editAccount=null; $detailAccount=null;
if($editId){foreach($accounts as $a)if((int)$a['id']===$editId){$editAccount=$a;break;}}
if($detailId){foreach($accounts as $a)if((int)$a['id']===$detailId){$detailAccount=$a;break;}}
if($editAccount){$old=array_merge($old,$editAccount);$showModal=false;}
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Account Management | AIM PSS</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="css/sidebar.css?v=1.0"><link rel="stylesheet" href="css/account-management.css?v=1.0">
</head>
<body>
<div class="app-shell">
 <?php include __DIR__.'/sidebar.php'; ?>
 <div class="main-area">
  <header class="topbar">
   <div class="topbar-left"><button class="menu-toggle" id="menuToggle" type="button" aria-label="Buka menu">☰</button><span class="topbar-section-title">AIM PSS <span>/</span> Account Management</span></div>
   <div class="topbar-right">
    <a class="profile-trigger" href="profile.php">
     <?php if($profilePhoto): ?><img src="<?=h('uploads/profile/'.$profilePhoto)?>" alt="Profile"><?php else: ?><span class="profile-avatar"><?=h(strtoupper(substr($fullName,0,1)))?></span><?php endif; ?>
     <span class="profile-info"><b><?=h($fullName)?></b><span><?=h($roleName)?></span></span><span class="profile-chevron">⌄</span>
    </a>
   </div>
  </header>
  <main class="content am-content">
   <div class="am-heading"><div><span class="am-kicker">CUSTOMER DATABASE</span><h1>Account Management</h1><p>Kelola data perusahaan, klasifikasi customer, dan informasi PIC.</p></div></div>
   <?php if($success): ?><div class="am-alert success"><?=h($success)?></div><?php endif; ?>
   <?php if($error): ?><div class="am-alert error"><?=h($error)?></div><?php endif; ?>
   <section class="am-card">
    <div class="am-toolbar">
     <label class="am-search"><span>⌕</span><input id="accountSearch" type="search" placeholder="Cari perusahaan, PIC, kota..."></label>
     <div class="am-toolbar-actions"><select id="customerFilter"><option value="">Semua Tipe Customer</option><?php foreach($customerTypes as $v):?><option><?=h($v)?></option><?php endforeach;?></select><select id="sectorFilter"><option value="">Semua Sektor</option><?php foreach($sectors as $v):?><option><?=h($v)?></option><?php endforeach;?></select><button class="am-export" type="button" id="exportAccounts">Export</button><button class="am-add" type="button" id="openAccountModal">＋ Add Account</button></div>
    </div>
    <div class="am-table-wrap"><table class="am-table"><thead><tr><th>No</th><th>Nama Perusahaan</th><th>Badan Usaha</th><th>Tipe Customer</th><th>Sektor Usaha</th><th>Kota</th><th>Nama PIC</th><th>Nomor HP PIC</th><th>Aksi</th></tr></thead><tbody id="accountRows">
    <?php foreach($accounts as $i=>$a):?><tr data-search="<?=h(strtolower($a['company_name'].' '.$a['pic_name'].' '.$a['city'].' '.$a['pic_email']))?>" data-customer="<?=h($a['customer_type'])?>" data-sector="<?=h($a['business_sector'])?>"><td><?=($i+1)?></td><td class="am-company"><?=h($a['company_name'])?></td><td><?=h($a['business_type'])?></td><td><?=h($a['customer_type'])?></td><td><?=h($a['business_sector'])?></td><td><?=h($a['city'])?></td><td><?=h($a['pic_name'])?></td><td><?=h($a['pic_phone'])?></td><td><div class="am-actions"><button type="button" class="am-detail" data-account='<?=h(json_encode($a,JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP|JSON_HEX_TAG))?>'>Detail</button><button type="button" class="am-edit" data-account='<?=h(json_encode($a,JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP|JSON_HEX_TAG))?>'>Edit</button></div></td></tr><?php endforeach;?>
    <?php if(!$accounts):?><tr><td colspan="9" class="am-empty">Belum ada data account.</td></tr><?php endif;?>
    </tbody></table></div>
    <div class="am-footer"><span id="accountCount"><?=count($accounts)?> account</span><span>Data Account AIM PSS</span></div>
   </section>
  </main>
 </div>
</div>

<div class="am-overlay" id="accountModal" <?=($showModal||$editAccount)?'':'hidden'?>>
 <section class="am-modal" role="dialog" aria-modal="true" aria-labelledby="accountModalTitle">
  <div class="am-modal-head"><div><span class="am-kicker"><?= $editAccount?'UPDATE ACCOUNT':'NEW CUSTOMER'?></span><h2 id="accountModalTitle"><?= $editAccount?'Edit Account':'Tambah Account Baru'?></h2><p>Lengkapi informasi perusahaan dan PIC di bawah ini.</p></div><button type="button" class="am-close" data-close>✕</button></div>
  <form method="post" enctype="multipart/form-data" id="accountForm">
   <input type="hidden" name="form_action" value="<?= $editAccount?'update':'create'?>"><input type="hidden" name="account_id" value="<?=h($editAccount['id']??'')?>"><input type="hidden" name="csrf_token" value="<?=h($_SESSION['csrf_accounts'])?>">
   <div class="am-form-grid">
    <label class="am-wide">Nama Perusahaan <em>*</em><input name="company_name" maxlength="180" required value="<?=h($old['company_name'])?>" placeholder="Contoh: PT. Elang Global"></label>
    <label>Badan Usaha <em>*</em><select name="business_type" required><option value="">Pilih Badan Usaha</option><?php foreach($businessTypes as $v):?><option value="<?=h($v)?>" <?=$old['business_type']===$v?'selected':''?>><?=h($v)?></option><?php endforeach;?></select></label>
    <label>Tipe Customer <em>*</em><select name="customer_type" required><option value="">Pilih Tipe Customer</option><?php foreach($customerTypes as $v):?><option value="<?=h($v)?>" <?=$old['customer_type']===$v?'selected':''?>><?=h($v)?></option><?php endforeach;?></select></label>
    <label>Sektor Usaha <em>*</em><select name="business_sector" required><option value="">Pilih Sektor Usaha</option><?php foreach($sectors as $v):?><option value="<?=h($v)?>" <?=$old['business_sector']===$v?'selected':''?>><?=h($v)?></option><?php endforeach;?></select></label>
    <label>Jenis Usaha <em>*</em><input name="business_type_detail" maxlength="150" required value="<?=h($old['business_type_detail'])?>" placeholder="Contoh: Kontraktor tambang"></label>
    <label>Kota <em>*</em><input name="city" maxlength="100" required value="<?=h($old['city'])?>" placeholder="Nama kota"></label>
    <label class="am-wide">Alamat Lengkap <em>*</em><textarea name="full_address" rows="2" required placeholder="Alamat lengkap perusahaan"><?=h($old['full_address'])?></textarea></label>
    <div class="am-section-title am-wide">Informasi Person in Charge (PIC)</div>
    <label>Nama PIC <em>*</em><input name="pic_name" maxlength="150" required value="<?=h($old['pic_name'])?>" placeholder="Nama PIC"></label>
    <label>Nomor HP PIC <em>*</em><input name="pic_phone" maxlength="20" required value="<?=h($old['pic_phone'])?>" placeholder="08xxxxxxxxxx"></label>
    <label class="am-wide">Email PIC <em>*</em><input type="email" name="pic_email" maxlength="150" required value="<?=h($old['pic_email'])?>" placeholder="pic@perusahaan.com"></label>
    <div class="am-section-title am-wide">Dokumen Perusahaan <span>(Opsional)</span></div>
    <label>NPWP <span class="am-optional">Opsional</span><input name="npwp" maxlength="40" value="<?=h($old['npwp'])?>" placeholder="Nomor NPWP"></label>
    <label>Upload NPWP <span class="am-optional">Opsional · PDF/JPG/PNG, maks. 5 MB</span><input type="file" name="npwp_file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"></label>
   </div>
   <div class="am-form-actions"><span><em>*</em> Wajib diisi. NPWP tidak wajib.</span><button class="am-add" type="submit"><?= $editAccount?'Simpan Perubahan':'Simpan Account'?></button></div>
  </form>
 </section>
</div>

<?php if($detailAccount):?>
<div class="am-overlay" id="detailModal">
 <section class="am-modal am-detail-modal" role="dialog" aria-modal="true"><div class="am-modal-head"><div><span class="am-kicker">CUSTOMER PROFILE</span><h2>Detail Account</h2><p>Informasi lengkap perusahaan dan PIC.</p></div><button type="button" class="am-close" data-close>✕</button></div>
 <div class="am-detail-grid">
 <?php $labels=['company_name'=>'Nama Perusahaan','business_type'=>'Badan Usaha','customer_type'=>'Tipe Customer','business_sector'=>'Sektor Usaha','business_type_detail'=>'Jenis Usaha','city'=>'Kota','full_address'=>'Alamat Lengkap','pic_name'=>'Nama PIC','pic_phone'=>'Nomor HP PIC','pic_email'=>'Email PIC','npwp'=>'NPWP']; foreach($labels as $key=>$label):?><div class="am-detail-item <?=in_array($key,['full_address'],true)?'am-wide':''?>"><span><?=h($label)?></span><strong><?=nl2br(h($detailAccount[$key]?:'-'))?></strong></div><?php endforeach;?>
 <div class="am-detail-item am-wide"><span>Upload NPWP</span><?php if(!empty($detailAccount['npwp_file'])):?><a href="<?=h('uploads/npwp/'.$detailAccount['npwp_file'])?>" target="_blank" rel="noopener">Lihat Dokumen NPWP</a><?php else:?><strong>-</strong><?php endif;?></div>
 </div></section>
</div>
<?php endif;?>
<script src="js/sidebar.js?v=1.0"></script>
<script>
(()=>{
 const modal=document.getElementById('accountModal'),open=document.getElementById('openAccountModal');
 const close=el=>{el.hidden=true;document.body.classList.remove('am-lock');};
 const show=el=>{el.hidden=false;document.body.classList.add('am-lock');};
 if(open)open.addEventListener('click',()=>show(modal));
 document.querySelectorAll('[data-close]').forEach(b=>b.addEventListener('click',()=>close(b.closest('.am-overlay'))));
 document.querySelectorAll('.am-overlay').forEach(o=>o.addEventListener('click',e=>{if(e.target===o)close(o);}));
 document.querySelectorAll('.am-edit').forEach(b=>b.addEventListener('click',()=>{const a=JSON.parse(b.dataset.account);const u=new URL(location.href);u.searchParams.set('edit',a.id);location.href=u.toString();}));
 document.querySelectorAll('.am-detail').forEach(b=>b.addEventListener('click',()=>{const a=JSON.parse(b.dataset.account);const u=new URL(location.href);u.searchParams.set('detail',a.id);location.href=u.toString();}));
 const q=document.getElementById('accountSearch'),cf=document.getElementById('customerFilter'),sf=document.getElementById('sectorFilter'),rows=[...document.querySelectorAll('#accountRows tr[data-search]')];
 function filter(){let n=0;rows.forEach(r=>{const ok=(!q.value||r.dataset.search.includes(q.value.toLowerCase()))&&(!cf.value||r.dataset.customer===cf.value)&&(!sf.value||r.dataset.sector===sf.value);r.hidden=!ok;if(ok)n++;});document.getElementById('accountCount').textContent=n+' account';}
 [q,cf,sf].forEach(x=>x.addEventListener('input',filter));
 document.getElementById('exportAccounts').addEventListener('click',()=>{const data=[['Nama Perusahaan','Badan Usaha','Tipe Customer','Sektor Usaha','Jenis Usaha','Kota','Alamat Lengkap','Nama PIC','Nomor HP PIC','Email PIC','NPWP'],...rows.filter(r=>!r.hidden).map(r=>{const a=JSON.parse(r.querySelector('.am-detail').dataset.account);return ['company_name','business_type','customer_type','business_sector','business_type_detail','city','full_address','pic_name','pic_phone','pic_email','npwp'].map(k=>a[k]||'');})];const csv=data.map(r=>r.map(v=>'"'+String(v).replace(/"/g,'""')+'"').join(',')).join('\r\n');const url=URL.createObjectURL(new Blob(['\ufeff'+csv],{type:'text/csv;charset=utf-8'}));const a=document.createElement('a');a.href=url;a.download='aim-pss-account.csv';a.click();URL.revokeObjectURL(url);});
 if(!modal.hidden)document.body.classList.add('am-lock');
 document.addEventListener('keydown',e=>{if(e.key==='Escape')document.querySelectorAll('.am-overlay:not([hidden])').forEach(close);});
})();
</script>
</body></html>
