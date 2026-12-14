<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_login();
$user = current_user();
if (($user['role'] ?? '') === 'siswa') redirect('student-portal.php');
$counts = [];
foreach ([
    'Siswa' => 'SELECT COUNT(*) FROM students',
    'Guru & Staff' => 'SELECT COUNT(*) FROM teachers',
    'Kelas' => 'SELECT COUNT(*) FROM classes',
    'Pengumuman' => 'SELECT COUNT(*) FROM announcements'
] as $label => $sql) {
    try { $counts[$label] = (int)$pdo->query($sql)->fetchColumn(); } catch (Throwable $e) { $counts[$label] = 0; }
}
$recent = $pdo->query('SELECT title, audience, created_at FROM announcements ORDER BY created_at DESC LIMIT 5')->fetchAll();
require __DIR__ . '/views/header.php';
?>
<section class="welcome-row"><div><p class="eyebrow">DASHBOARD SEKOLAH</p><h1>Halo, <?=e($user['name'])?> 👋</h1><p class="muted">Berikut ringkasan aktivitas dan akses yang tersedia untuk akun Anda.</p></div><div class="date-chip"><i class="fa-regular fa-calendar"></i> <?=e(date('d M Y'))?></div></section>
<div class="stat-grid">
<?php $icons=['Siswa'=>'fa-user-graduate','Guru & Staff'=>'fa-chalkboard-user','Kelas'=>'fa-school','Pengumuman'=>'fa-bullhorn']; $colors=['Siswa'=>'blue','Guru & Staff'=>'purple','Kelas'=>'green','Pengumuman'=>'orange']; foreach($counts as $label=>$count): ?>
<div class="stat-card"><div class="stat-icon <?=e($colors[$label])?>"><i class="fa-solid <?=e($icons[$label])?>"></i></div><div><span class="stat-label"><?=e($label)?></span><strong><?=number_format($count,0,',','.')?></strong><small>Data terdaftar</small></div></div>
<?php endforeach; ?>
</div>
<div class="dashboard-grid"><section class="panel"><div class="panel-heading"><div><h2>Akses cepat</h2><p class="muted">Pilih modul untuk mulai bekerja.</p></div></div><div class="quick-grid">
<?php foreach (array_slice(nav_items(),1,8) as $item): ?><a class="quick-link" href="<?=e($item[1])?>"><span class="quick-icon"><i class="fa-solid <?=e($item[2])?>"></i></span><span><?=e($item[0])?></span><i class="fa-solid fa-arrow-up-right-from-square arrow"></i></a><?php endforeach; ?>
</div></section><section class="panel"><div class="panel-heading"><div><h2>Pengumuman terbaru</h2><p class="muted">Informasi sekolah terkini.</p></div><a href="module.php?m=announcements" class="text-link">Lihat semua</a></div>
<?php if (!$recent): ?><div class="empty-state"><div class="empty-icon"><i class="fa-regular fa-bell"></i></div><strong>Belum ada pengumuman</strong><p>Pengumuman yang dibuat akan muncul di sini.</p></div><?php else: foreach($recent as $r): ?><div class="announcement-row"><span class="announcement-dot"></span><div><strong><?=e($r['title'])?></strong><p><?=e(ucwords(str_replace('_',' ',$r['audience'])))?> · <?=e(date('d M Y',strtotime($r['created_at'])))?></p></div></div><?php endforeach; endif; ?>
</section></div>
<section class="notice-card"><div class="notice-icon"><i class="fa-solid fa-circle-info"></i></div><div><strong>Fondasi aplikasi versi awal</strong><p>Modul utama sudah disiapkan dalam navigasi. Beberapa fitur masih berupa halaman awal dan perlu dikembangkan sebelum dipakai untuk operasional sekolah.</p></div></section>
<?php require __DIR__ . '/views/footer.php'; ?>
