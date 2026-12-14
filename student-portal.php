<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_login();
if (!has_role(['siswa','orang_tua'])) redirect('dashboard.php');
$user = current_user();
$student = null;
try {
    $stmt = $pdo->prepare('SELECT s.*, c.name AS class_name FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.user_id=? LIMIT 1');
    $stmt->execute([$user['id']]);
    $student = $stmt->fetch();
    if (!$student && !empty($user['username'])) {
        $stmt = $pdo->prepare('SELECT s.*, c.name AS class_name FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.nisn=? LIMIT 1');
        $stmt->execute([$user['username']]);
        $student = $stmt->fetch();
    }
} catch(Throwable $e) {}
$studentId = $student['id'] ?? 0;
$attendanceCount = 0; $gradeAvg = null; $savingBalance = 0.0; $cbtInvites = []; $upcoming = []; $materials = []; $assignments = []; $announcements = []; $schedules = [];
if ($studentId) {
    try {$st=$pdo->prepare("SELECT COUNT(*) FROM attendance WHERE student_id=? AND status IN ('hadir','terlambat')");$st->execute([$studentId]);$attendanceCount=(int)$st->fetchColumn();}catch(Throwable $e){}
    try {$st=$pdo->prepare("SELECT AVG(score) FROM grades WHERE student_id=?");$st->execute([$studentId]);$v=$st->fetchColumn();$gradeAvg=$v!==null?(float)$v:null;}catch(Throwable $e){}
    // Undangan ujian CBT yang belum selesai dikerjakan.
    try {$st=$pdo->prepare("SELECT e.id,e.title,e.subject_name,e.duration_minutes,a.status AS attempt_status FROM cbt_invites i JOIN exams e ON e.id=i.exam_id LEFT JOIN cbt_attempts a ON a.exam_id=e.id AND a.student_id=i.student_id WHERE i.student_id=? AND e.status IN ('terjadwal','berlangsung') AND (a.status IS NULL OR a.status<>'submitted') ORDER BY e.start_at IS NULL, e.start_at");$st->execute([$studentId]);$cbtInvites=$st->fetchAll();}catch(Throwable $e){}
    // Saldo tabungan = kredit (setor) - debet (tarik).
    try {$st=$pdo->prepare("SELECT COALESCE(SUM(CASE WHEN transaction_type='setor' THEN amount ELSE -amount END),0) FROM savings WHERE student_id=?");$st->execute([$studentId]);$savingBalance=(float)$st->fetchColumn();}catch(Throwable $e){}
}
try {$schedules=$pdo->query("SELECT s.day_name,s.start_time,s.end_time,sub.name AS subject_name,s.teacher_name,s.room FROM schedules s LEFT JOIN subjects sub ON sub.id=s.subject_id ORDER BY FIELD(s.day_name,'Senin','Selasa','Rabu','Kamis','Jumat','Sabtu'),s.start_time LIMIT 5")->fetchAll();}catch(Throwable $e){}
try {$materials=$pdo->query("SELECT title,subject_name,class_name,description,image_path,created_at FROM materials ORDER BY id DESC LIMIT 4")->fetchAll();}catch(Throwable $e){}
try {$assignments=$pdo->query("SELECT title,subject_name,due_date,status FROM assignments ORDER BY due_date ASC LIMIT 4")->fetchAll();}catch(Throwable $e){}
try {$announcements=$pdo->query("SELECT title,body,created_at FROM announcements WHERE audience IN ('semua','siswa') ORDER BY id DESC LIMIT 3")->fetchAll();}catch(Throwable $e){}
$pageTitle='Portal Siswa';
require __DIR__ . '/views/student-header.php';
?>
<div class="student-hero"><div class="hero-top"><div><span class="hero-kicker">PORTAL PELAJAR</span><h1>Hai, <?=e($student['full_name'] ?? $user['name'])?>! 👋</h1><p>Siap belajar dan meraih prestasi hari ini?</p></div><a href="profile.php" title="Ganti foto profil"><?=avatar_html((int)$user['id'], $student['full_name'] ?? $user['name'], 'student-avatar')?></a></div><div class="student-id-row"><span><i class="fa-solid fa-id-card"></i> <?=e($student['nisn'] ?? $user['username'])?></span><span><i class="fa-solid fa-school"></i> <?=e($student['class_name'] ?? 'Kelas belum diatur')?></span><span><i class="fa-solid fa-money-bill-wave"></i> <a href="savings.php" title="Buku tabungan" style="color:inherit"><?=e(rupiah($savingBalance))?></a></span></div></div>
<button type="button" class="pwa-install" data-pwa-install><img src="<?=e(asset_url('assets/icons/icon-192.png'))?>" alt=""> Pasang aplikasi <?=e(PWA_APP_NAME)?> di layar utama HP</button>
<button type="button" class="pwa-install" data-pwa-permissions><img src="<?=e(asset_url('assets/icons/icon-192.png'))?>" alt=""> Izin akses aplikasi (lokasi, kamera, notifikasi)</button>
<?php if ($cbtInvites): ?><a href="cbt.php" class="announcement-card" style="margin-top:14px;border:1px solid #c7d7fe;background:#eef4ff"><span class="announcement-symbol"><i class="fa-solid fa-laptop-file"></i></span><div><strong>Undangan ujian CBT (<?=count($cbtInvites)?>)</strong><p><?=e(implode(' · ', array_map(fn($x) => $x['title'] . ($x['attempt_status'] === 'locked' ? ' (terkunci)' : ''), $cbtInvites)))?></p><small>Ketuk untuk membuka daftar ujian</small></div></a><?php endif; ?>
<section class="student-stats"><a href="#jadwal" class="student-stat"><span class="mini-stat-icon blue"><i class="fa-regular fa-calendar-check"></i></span><small>Kehadiran</small><strong><?=$attendanceCount?> <em>hari</em></strong></a><a href="#nilai" class="student-stat"><span class="mini-stat-icon violet"><i class="fa-solid fa-chart-line"></i></span><small>Rata-rata nilai</small><strong><?=$gradeAvg===null?'—':number_format($gradeAvg,1,',','.')?></strong></a><a href="#tugas" class="student-stat"><span class="mini-stat-icon orange"><i class="fa-solid fa-list-check"></i></span><small>Tugas aktif</small><strong><?=count($assignments)?></strong></a></section>
<section class="student-section" id="menu"><div class="student-section-heading"><div><h2>Menu belajar</h2><p>Semua yang kamu perlukan</p></div></div><div class="student-app-grid">
<a href="#jadwal"><span class="app-icon tint-blue"><i class="fa-regular fa-calendar-days"></i></span><b>Jadwal</b></a>
<a href="quiz.php"><span class="app-icon tint-purple"><i class="fa-solid fa-list-check"></i></span><b>Soal & Remidi</b></a>
<a href="#tugas"><span class="app-icon tint-orange"><i class="fa-solid fa-file-pen"></i></span><b>Tugas</b></a>
<a href="cbt.php"><span class="app-icon tint-green"><i class="fa-solid fa-laptop"></i></span><b>Ujian CBT</b></a>
<a href="#nilai"><span class="app-icon tint-pink"><i class="fa-solid fa-chart-column"></i></span><b>Nilai</b></a>
<a href="module.php?m=attendance"><span class="app-icon tint-cyan"><i class="fa-solid fa-camera-retro"></i></span><b>Presensi</b></a>
<a href="module.php?m=payments"><span class="app-icon tint-yellow"><i class="fa-solid fa-wallet"></i></span><b>Keuangan</b></a>
<a href="module.php?m=library"><span class="app-icon tint-slate"><i class="fa-solid fa-book"></i></span><b>Perpustakaan</b></a>
<a href="ibadah.php"><span class="app-icon tint-green"><i class="fa-solid fa-mosque"></i></span><b>Ibadah</b></a>
<a href="ibadah.php?v=hafalan"><span class="app-icon tint-purple"><i class="fa-solid fa-book-quran"></i></span><b>Hafalan</b></a>
</div></section>
<section class="student-section" id="jadwal"><div class="student-section-heading"><div><h2>Jadwal pelajaran</h2><p>Jadwal yang tersedia di sekolah</p></div><a href="module.php?m=schedules">Lihat semua</a></div>
<?php if (!$schedules): ?><div class="student-empty">Jadwal belum ditambahkan oleh sekolah.</div><?php else: foreach($schedules as $s): ?><div class="schedule-item"><div class="schedule-time"><?=e(substr($s['start_time'],0,5))?><small><?=e(substr($s['end_time'],0,5))?></small></div><div class="schedule-bar"></div><div class="schedule-info"><strong><?=e($s['subject_name'] ?? 'Mata pelajaran')?></strong><small><?=e($s['teacher_name'] ?? 'Guru belum diatur')?> · <?=e($s['room'] ?? 'Ruang belum diatur')?></small></div><span class="day-pill"><?=e($s['day_name'])?></span></div><?php endforeach; endif; ?>
</section>
<section class="student-section" id="materi"><div class="student-section-heading"><div><h2>Materi terbaru</h2><p>Lanjutkan proses belajarmu</p></div><a href="module.php?m=materials">Semua materi</a></div>
<?php if (!$materials): ?><div class="student-empty">Belum ada materi yang dibagikan guru.</div><?php else: foreach($materials as $m): ?><div class="content-row"><?php if(!empty($m['image_path'])):?><img src="<?=e($m['image_path'])?>" alt="Gambar materi" style="width:76px;height:64px;object-fit:cover;border-radius:10px;margin-right:10px"><?php else:?><span class="content-icon"><i class="fa-solid fa-file-lines"></i></span><?php endif;?><div><strong><?=e($m['title'])?></strong><small><?=e($m['subject_name'] ?? 'Umum')?> · <?=e($m['class_name'] ?? 'Semua kelas')?></small><small><?=e(mb_strimwidth(strip_tags((string)($m['description']??'')),0,110,'…'))?></small></div><i class="fa-solid fa-chevron-right row-arrow"></i></div><?php endforeach; endif; ?>
</section>
<section class="student-section" id="tugas"><div class="student-section-heading"><div><h2>Tugas sekolah</h2><p>Perhatikan tenggat pengumpulan</p></div><a href="module.php?m=assignments">Semua tugas</a></div>
<?php if (!$assignments): ?><div class="student-empty">Tidak ada tugas yang ditampilkan saat ini.</div><?php else: foreach($assignments as $a): ?><div class="content-row"><span class="content-icon task-icon"><i class="fa-solid fa-clipboard-list"></i></span><div><strong><?=e($a['title'])?></strong><small><?=e($a['subject_name'] ?? 'Umum')?> · Tenggat: <?=e($a['due_date'] ? date('d M Y H:i',strtotime($a['due_date'])) : 'Belum ditentukan')?></small></div><span class="status-pill"><?=e($a['status'])?></span></div><?php endforeach; endif; ?>
</section>
<section class="student-section" id="nilai"><div class="student-section-heading"><div><h2>Nilai akademik</h2><p>Ringkasan nilai yang sudah tersedia</p></div><a href="module.php?m=grades">Lihat nilai</a></div>
<?php
$studentGrades=[];
if($studentId){try{$st=$pdo->prepare('SELECT subject_name,assessment_name,score,semester FROM grades WHERE student_id=? ORDER BY id DESC LIMIT 5');$st->execute([$studentId]);$studentGrades=$st->fetchAll();}catch(Throwable $e){}}
?>
<?php if (!$studentGrades): ?><div class="student-empty">Nilai belum diterbitkan atau akun belum terhubung ke data siswa.</div><?php else: foreach($studentGrades as $g): ?><div class="grade-row"><div><strong><?=e($g['subject_name'])?></strong><small><?=e($g['assessment_name'])?> · <?=e($g['semester'] ?? '')?></small></div><b><?=e(number_format((float)$g['score'],1,',','.'))?></b></div><?php endforeach; endif; ?>
</section>
<?php if ($student): $bio = [
    'Tempat, tgl lahir' => implode(', ', array_filter([(string)($student['birth_place'] ?? ''), !empty($student['birth_date']) ? date('d/m/Y', strtotime($student['birth_date'])) : ''], 'strlen')),
    'Jenis kelamin' => ($student['gender'] ?? '') === 'L' ? 'Laki-laki' : (($student['gender'] ?? '') === 'P' ? 'Perempuan' : ''),
    'Golongan darah' => (string)($student['blood_type'] ?? ''),
    'Nama ayah' => (string)($student['father_name'] ?? ''),
    'Nama ibu' => (string)($student['mother_name'] ?? ''),
]; ?>
<section class="student-section" id="biodata"><div class="student-section-heading"><div><h2>Biodata siswa</h2><p>Hubungi admin sekolah bila ada data yang keliru</p></div></div>
<?php foreach ($bio as $label => $value): ?><div class="grade-row"><div><small><?=e($label)?></small><strong><?=e($value !== '' ? $value : '—')?></strong></div></div><?php endforeach; ?>
</section>
<?php endif; ?>
<section class="student-section" id="pengumuman"><div class="student-section-heading"><div><h2>Info sekolah</h2><p>Pengumuman terbaru</p></div><a href="module.php?m=announcements">Semua info</a></div>
<?php if (!$announcements): ?><div class="student-empty">Belum ada pengumuman baru.</div><?php else: foreach($announcements as $a): ?><div class="announcement-card"><span class="announcement-symbol"><i class="fa-solid fa-bullhorn"></i></span><div><strong><?=e($a['title'])?></strong><p><?=e(mb_strimwidth(strip_tags($a['body']),0,130,'…'))?></p><small><?=e(date('d M Y',strtotime($a['created_at'])))?></small></div></div><?php endforeach; endif; ?>
</section>
<?php require __DIR__ . '/views/footer.php'; ?>
