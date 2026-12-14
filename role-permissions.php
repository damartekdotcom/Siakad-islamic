<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_role(['super_admin']);
$pageTitle = 'Hak Akses Fitur per Peran';
$roles = ['guru'=>'Guru','staff'=>'Staf','guru_bk'=>'Guru BK','bendahara'=>'Bendahara'];
$features = [
'dashboard'=>'Dashboard','schedules'=>'Jadwal Pelajaran','attendance'=>'Presensi','materials'=>'LMS & Materi','quiz'=>'Soal Pilihan Ganda','assignments'=>'Tugas','exams'=>'Ujian CBT','grades'=>'Nilai & e-Raport','counseling'=>'Bimbingan Konseling','payments'=>'Tagihan & Pembayaran','savings'=>'Tabungan Siswa','library'=>'Perpustakaan','extracurriculars'=>'Ekstrakurikuler','announcements'=>'Berita & Pengumuman','letters'=>'Arsip Surat & Disposisi'
];
// Fitur tambahan (akademik-plus): bawaannya tercentang; batas peran tetap dijaga oleh masing-masing halaman.
$apFeatures = function_exists('ap_feature_labels') ? ap_feature_labels() : [];
$features += $apFeatures;
// Fitur yang tidak aktif di layanan sekolah ini tidak ditampilkan.
$features = array_filter($features, fn($k) => tenant_feature_key_enabled((string)$k), ARRAY_FILTER_USE_KEY);
$defaults = [
'guru'=>['dashboard','schedules','attendance','materials','quiz','assignments','exams','grades','library','extracurriculars','announcements','letters'],
'staff'=>['dashboard','attendance','announcements','letters'],
'guru_bk'=>['dashboard','attendance','counseling','announcements','letters'],
'bendahara'=>['dashboard','payments','savings','announcements','letters']
];
foreach ($defaults as $r => $keys) $defaults[$r] = array_merge($keys, array_keys($apFeatures));
$error='';$success='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
 verify_csrf();
 try {
  $pdo->beginTransaction();
  foreach ($roles as $role=>$label) foreach ($features as $key=>$feature) {
   $allowed = isset($_POST['perm'][$role][$key]) ? 1 : 0;
   $st=$pdo->prepare('INSERT INTO role_permissions (role_name,feature_key,allowed) VALUES (?,?,?) ON DUPLICATE KEY UPDATE allowed=VALUES(allowed)');
   $st->execute([$role,$key,$allowed]);
  }
  $pdo->commit(); audit_log($pdo,'role_permissions_updated','Matriks akses guru, staf, guru BK, bendahara'); $success='Hak akses berhasil disimpan.';
 } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack();$error='Gagal menyimpan hak akses: '.$e->getMessage(); }
}
$current=[];
try { foreach($pdo->query('SELECT role_name,feature_key,allowed FROM role_permissions')->fetchAll() as $r) $current[$r['role_name']][$r['feature_key']]=(int)$r['allowed']; } catch(Throwable $e) {}
require __DIR__.'/views/header.php';
?>
<section class="panel"><div class="panel-heading"><div><h2>Hak Akses Fitur per Peran</h2><p class="muted">Centang fitur yang boleh dibuka oleh masing-masing peran. Pembatasan berlaku pada menu dan akses halaman langsung.</p></div></div>
<?php if($success):?><div class="notice success"><?=e($success)?></div><?php endif;?><?php if($error):?><div class="notice error"><?=e($error)?></div><?php endif;?>
<form method="post"><input type="hidden" name="_csrf" value="<?=e(csrf_token())?>"><div class="table-wrap"><table class="data-table"><thead><tr><th>Fitur</th><?php foreach($roles as $label):?><th><?=e($label)?></th><?php endforeach;?></tr></thead><tbody>
<?php foreach($features as $key=>$label):?><tr><td><?=e($label)?></td><?php foreach($roles as $role=>$roleLabel):$checked=array_key_exists($key,$current[$role]??[])?($current[$role][$key]===1):in_array($key,$defaults[$role]??[],true);?><td><label class="permission-check"><input type="checkbox" name="perm[<?=e($role)?>][<?=e($key)?>]" value="1" <?=$checked?'checked':''?> aria-label="<?=e($roleLabel.' - '.$label)?>"></label></td><?php endforeach;?></tr><?php endforeach;?>
</tbody></table></div><div class="form-actions"><button class="btn primary"><i class="fa-solid fa-floppy-disk"></i> Simpan Hak Akses</button></div></form></section>
<?php require __DIR__.'/views/footer.php'; ?>
