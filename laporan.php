<?php
// Laporan & statistik: dashboard pimpinan (G01), statistik siswa (G02), grafik kehadiran & peringatan dini (G03/G09),
// nilai per kelas (G08), ujian: daftar hadir & analisis per soal (F08/F09), log aktivitas (G10),
// laporan susun sendiri + ekspor Excel/PDF (G04-G07, I11).
require_once __DIR__ . '/includes/bootstrap.php';
require_role(['super_admin','admin_tu','operator','guru','guru_bk','bendahara']);
require_feature_access('laporan');

$isAdmin = has_role(['super_admin','admin_tu','operator']);
$tab = (string)($_GET['tab'] ?? ($isAdmin ? 'pimpinan' : 'kehadiran'));
$classes = ap_classes($pdo);
$period = ap_selected_period($pdo);
$export = !empty($_GET['export']);

/* ---------------- Sumber laporan susun sendiri ---------------- */
function lp_sources(PDO $pdo): array {
    $custom = [];
    try { foreach ($pdo->query('SELECT id, label FROM student_field_defs WHERE is_active=1 ORDER BY sort_order, id')->fetchAll() as $f) $custom['cf' . $f['id']] = [$f['label'], '(SELECT v.value FROM student_field_values v WHERE v.student_id=s.id AND v.field_id=' . (int)$f['id'] . ')']; } catch (Throwable $e) {}
    return [
        'siswa' => ['Data siswa', 'FROM students s LEFT JOIN classes c ON c.id=s.class_id', 's.full_name', array_merge([
            'nisn' => ['NISN', 's.nisn'], 'nis' => ['NIS', 's.nis'], 'nama' => ['Nama', 's.full_name'], 'kelas' => ['Kelas', 'c.name'], 'jurusan' => ['Jurusan', 'c.major'], 'jk' => ['L/P', 's.gender'],
            'tempat_lahir' => ['Tempat lahir', 's.birth_place'], 'tgl_lahir' => ['Tanggal lahir', 's.birth_date'], 'goldar' => ['Gol. darah', 's.blood_type'], 'ayah' => ['Nama ayah', 's.father_name'],
            'pekerjaan_ayah' => ['Pekerjaan ayah', 's.father_job'], 'ibu' => ['Nama ibu', 's.mother_name'], 'pekerjaan_ibu' => ['Pekerjaan ibu', 's.mother_job'], 'hp_ortu' => ['HP ortu', 's.parent_phone'],
            'alamat' => ['Alamat', 's.address'], 'email' => ['Email', 's.email'], 'tahun_masuk' => ['Tahun masuk', 's.entry_year'], 'status' => ['Status', 's.status'],
            'poin' => ['Poin pelanggaran', "(SELECT COALESCE(SUM(r.points),0) FROM student_records r WHERE r.student_id=s.id AND r.record_type='pelanggaran')"],
            'tunggakan' => ['Tunggakan (Rp)', "(SELECT COALESCE(SUM(i.amount-i.discount-i.paid_amount),0) FROM invoices i WHERE i.student_id=s.id AND i.status<>'lunas')"],
        ], $custom), ['class' => 's.class_id', 'status' => 's.status']],
        'guru' => ['Data guru & staf', 'FROM teachers t LEFT JOIN users u ON u.id=t.user_id', 't.full_name', [
            'nama' => ['Nama', 't.full_name'], 'nip' => ['NIP', 't.nip'], 'nuptk' => ['NUPTK', 't.nuptk'], 'jabatan' => ['Jabatan', 't.position'], 'mapel' => ['Mapel', 't.subject'], 'jk' => ['L/P', 't.gender'],
            'pendidikan' => ['Pendidikan', 't.education'], 'hp' => ['HP', 't.phone'], 'role' => ['Role', 'u.role'], 'status' => ['Status', 't.status'],
            'jp' => ['JP/minggu', '(SELECT COALESCE(SUM(cu.hours_per_week),0) FROM curriculum cu WHERE cu.teacher_id=t.id)'],
        ], ['status' => 't.status']],
        'tagihan' => ['Tagihan siswa', 'FROM invoices i JOIN students s ON s.id=i.student_id LEFT JOIN classes c ON c.id=s.class_id LEFT JOIN fee_types f ON f.id=i.fee_type_id', 'c.name, s.full_name', [
            'no' => ['No. tagihan', 'i.invoice_no'], 'nama' => ['Siswa', 's.full_name'], 'kelas' => ['Kelas', 'c.name'], 'jenis' => ['Jenis', 'f.name'], 'periode' => ['Periode', 'i.period_label'],
            'tagihan' => ['Tagihan', 'i.amount'], 'potongan' => ['Potongan', 'i.discount'], 'dibayar' => ['Dibayar', 'i.paid_amount'], 'sisa' => ['Sisa', 'i.amount-i.discount-i.paid_amount'], 'jatuh_tempo' => ['Jatuh tempo', 'i.due_date'], 'status' => ['Status', 'i.status'],
        ], ['class' => 's.class_id', 'status' => 'i.status']],
        'beban' => ['Beban mengajar', "FROM teachers t WHERE t.status='aktif'", 't.full_name', [
            'nama' => ['Guru', 't.full_name'], 'jp' => ['JP kurikulum', '(SELECT COALESCE(SUM(cu.hours_per_week),0) FROM curriculum cu WHERE cu.teacher_id=t.id)'],
            'sesi' => ['Sesi terjadwal', '(SELECT COUNT(*) FROM schedules sc WHERE sc.teacher_name=t.full_name)'], 'kelas' => ['Jumlah kelas', '(SELECT COUNT(DISTINCT sc.class_id) FROM schedules sc WHERE sc.teacher_name=t.full_name)'],
        ], []],
    ];
}

/* ---------------- Ekspor/olah data ---------------- */
if ($tab === 'susun' && (!empty($_GET['run']) || $export)) {
    $src = lp_sources($pdo)[$_GET['source'] ?? 'siswa'] ?? lp_sources($pdo)['siswa'];
    $cols = array_values(array_intersect(array_keys($src[3]), (array)($_GET['cols'] ?? array_slice(array_keys($src[3]), 0, 5))));
    if (!$cols) $cols = array_slice(array_keys($src[3]), 0, 5);
    $where = []; $args = [];
    if (!empty($_GET['class_id']) && isset($src[4]['class'])) { $where[] = $src[4]['class'] . '=?'; $args[] = (int)$_GET['class_id']; }
    if (($_GET['status'] ?? '') !== '' && isset($src[4]['status'])) { $where[] = $src[4]['status'] . '=?'; $args[] = (string)$_GET['status']; }
    $sql = 'SELECT ' . implode(', ', array_map(fn($c) => $src[3][$c][1] . ' AS `' . $c . '`', $cols)) . ' ' . $src[1] . ($where ? (str_contains($src[1], ' WHERE ') ? ' AND ' : ' WHERE ') . implode(' AND ', $where) : '') . ' ORDER BY ' . $src[2] . ' LIMIT 5000';
    $st = $pdo->prepare($sql); $st->execute($args); $reportRows = $st->fetchAll(); $reportHead = array_map(fn($c) => $src[3][$c][0], $cols);
    if ($export) ap_csv('laporan-' . ($_GET['source'] ?? 'siswa') . '-' . date('Ymd'), $reportHead, $reportRows);
}
if ($tab === 'log' && $export && $isAdmin) {
    $st = $pdo->prepare('SELECT l.created_at, u.name, u.role, l.action, l.detail, l.ip_address FROM audit_logs l LEFT JOIN users u ON u.id=l.user_id WHERE DATE(l.created_at) BETWEEN ? AND ? ORDER BY l.id DESC LIMIT 20000');
    $st->execute([(string)($_GET['from'] ?? date('Y-m-01')), (string)($_GET['to'] ?? date('Y-m-d'))]);
    ap_csv('log-aktivitas', ['Waktu', 'Pengguna', 'Role', 'Aksi', 'Detail', 'IP'], $st->fetchAll());
}
if ($tab === 'kehadiran' && $export) {
    $cid = (int)($_GET['class_id'] ?? 0); $month = (string)($_GET['month'] ?? date('Y-m'));
    $st = $pdo->prepare("SELECT s.nisn, s.full_name, SUM(a.status='hadir'), SUM(a.status='terlambat'), SUM(a.status='izin'), SUM(a.status='sakit'), SUM(a.status='alpa') FROM students s LEFT JOIN attendance a ON a.student_id=s.id AND DATE_FORMAT(a.attendance_date,'%Y-%m')=? WHERE s.status='aktif'" . ($cid ? ' AND s.class_id=?' : '') . ' GROUP BY s.id, s.nisn, s.full_name ORDER BY s.full_name');
    $st->execute($cid ? [$month, $cid] : [$month]); ap_csv("kehadiran-$month", ['NISN', 'Nama', 'Hadir', 'Terlambat', 'Izin', 'Sakit', 'Alpa'], $st->fetchAll());
}

$tabs = [];
if ($isAdmin || has_role(['bendahara'])) $tabs['pimpinan'] = 'Dashboard pimpinan';
$tabs += ['statistik' => 'Statistik siswa', 'kehadiran' => 'Kehadiran & peringatan dini', 'nilai' => 'Nilai per kelas', 'ujian' => 'Ujian: hadir & analisis soal', 'susun' => 'Laporan susun sendiri'];
if ($isAdmin) $tabs['log'] = 'Log aktivitas';
if (!isset($tabs[$tab])) $tab = array_key_first($tabs);

ap_page_start('Laporan & Statistik', 'LAPORAN', 'Ringkasan angka lembaga, grafik, dan ekspor Excel/PDF.');
echo ap_tabs($tabs, $tab, 'laporan.php');

if ($tab === 'pimpinan'):
    $q = fn($sql, $a = []) => (function () use ($pdo, $sql, $a) { $st = $pdo->prepare($sql); $st->execute($a); return $st->fetchColumn(); })();
    $students = (int)$q("SELECT COUNT(*) FROM students WHERE status='aktif'"); $teachers = (int)$q("SELECT COUNT(*) FROM teachers WHERE status='aktif'");
    $present = (int)$q("SELECT COUNT(*) FROM attendance WHERE attendance_date=CURDATE() AND status IN ('hadir','terlambat')");
    $staffPresent = (int)$q("SELECT COUNT(*) FROM staff_attendance WHERE attendance_date=CURDATE() AND status IN ('hadir','terlambat')");
    $incomeMonth = (float)$q("SELECT COALESCE(SUM(amount),0) FROM payments WHERE status='verified' AND DATE_FORMAT(paid_at,'%Y-%m')=DATE_FORMAT(CURDATE(),'%Y-%m')");
    $expenseMonth = (float)$q("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE DATE_FORMAT(expense_date,'%Y-%m')=DATE_FORMAT(CURDATE(),'%Y-%m')");
    $arrears = (float)$q("SELECT COALESCE(SUM(amount-discount-paid_amount),0) FROM invoices WHERE status<>'lunas' AND due_date<CURDATE()");
    $pending = (int)$q("SELECT (SELECT COUNT(*) FROM payments WHERE status='pending')+(SELECT COUNT(*) FROM student_leaves WHERE status='diajukan')+(SELECT COUNT(*) FROM staff_leaves WHERE status IN ('diajukan','disetujui_atasan'))+(SELECT COUNT(*) FROM letter_requests WHERE status='diajukan')+(SELECT COUNT(*) FROM admissions WHERE status='draft')");
    $avgGrade = $period ? $q('SELECT AVG(score) FROM grade_scores WHERE period_id=?', [$period['id']]) : null;
    $trend = []; $st = $pdo->query("SELECT attendance_date d, SUM(status IN ('hadir','terlambat')) p, COUNT(*) n FROM attendance WHERE attendance_date>=DATE_SUB(CURDATE(), INTERVAL 14 DAY) GROUP BY attendance_date ORDER BY attendance_date");
    foreach ($st->fetchAll() as $r) $trend[date('d/m', strtotime($r['d']))] = $r['n'] ? round($r['p'] / $r['n'] * 100, 1) : 0;
    $income = []; $st = $pdo->query("SELECT DATE_FORMAT(paid_at,'%Y-%m') k, SUM(amount) t FROM payments WHERE status='verified' AND paid_at>=DATE_SUB(CURDATE(), INTERVAL 6 MONTH) GROUP BY k ORDER BY k");
    foreach ($st->fetchAll() as $r) $income[$r['k']] = (int)$r['t']; ?>
<div class="ap-kpis">
<div class="ap-kpi"><span><?=e(ap_term('siswa'))?> aktif</span><strong><?=number_format($students, 0, ',', '.')?></strong></div>
<div class="ap-kpi"><span><?=e(ap_term('guru'))?> & staf aktif</span><strong><?=$teachers?></strong></div>
<div class="ap-kpi"><span>Hadir hari ini (siswa)</span><strong><?=$students ? round($present / $students * 100) : 0?>%</strong><small><?=$present?> dari <?=$students?></small></div>
<div class="ap-kpi"><span>Hadir hari ini (pegawai)</span><strong><?=$staffPresent?>/<?=$teachers?></strong></div>
<div class="ap-kpi"><span>Pemasukan bulan ini</span><strong><?=e(rupiah($incomeMonth))?></strong><small>Pengeluaran <?=e(rupiah($expenseMonth))?></small></div>
<div class="ap-kpi"><span>Tunggakan lewat tempo</span><strong><?=e(rupiah($arrears))?></strong></div>
<div class="ap-kpi"><span>Rata-rata nilai <?=e(ap_period_label($period))?></span><strong><?=$avgGrade !== null && $avgGrade !== false ? e(round((float)$avgGrade, 1)) : '-'?></strong></div>
<div class="ap-kpi"><span>Menunggu persetujuan</span><strong><?=$pending?></strong><small>bukti bayar, cuti, surat, PPDB</small></div></div>
<div class="ap-grid"><section class="panel"><div class="panel-heading"><div><h2>Tren kehadiran siswa 14 hari</h2></div></div><?=ap_bar_chart($trend, '%')?></section>
<section class="panel"><div class="panel-heading"><div><h2>Pemasukan 6 bulan terakhir</h2></div></div><?=ap_bar_chart($income)?></section></div>

<?php elseif ($tab === 'statistik'):
    $byClass = array_column($pdo->query("SELECT COALESCE(c.name,'Tanpa kelas') k, COUNT(*) n FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.status='aktif' GROUP BY k ORDER BY k")->fetchAll(), 'n', 'k');
    $byYear = array_column($pdo->query("SELECT COALESCE(entry_year, YEAR(created_at)) k, COUNT(*) n FROM students GROUP BY k ORDER BY k DESC LIMIT 10")->fetchAll(), 'n', 'k');
    $byGender = array_column($pdo->query("SELECT CASE gender WHEN 'L' THEN 'Laki-laki' WHEN 'P' THEN 'Perempuan' ELSE 'Belum diisi' END k, COUNT(*) n FROM students WHERE status='aktif' GROUP BY k")->fetchAll(), 'n', 'k');
    $byStatus = array_column($pdo->query("SELECT status k, COUNT(*) n FROM students GROUP BY status")->fetchAll(), 'n', 'k');
    $byLevel = array_column($pdo->query("SELECT COALESCE(NULLIF(c.grade_level,''),'-') k, COUNT(*) n FROM students s JOIN classes c ON c.id=s.class_id WHERE s.status='aktif' GROUP BY k ORDER BY k")->fetchAll(), 'n', 'k'); ?>
<div class="ap-grid"><section class="panel"><div class="panel-heading"><div><h2>Per kelas</h2></div></div><?=ap_bar_chart($byClass, ' siswa')?></section>
<section class="panel"><div class="panel-heading"><div><h2>Per angkatan (tahun masuk)</h2></div></div><?=ap_bar_chart($byYear, ' siswa')?></section>
<section class="panel"><div class="panel-heading"><div><h2>Jenis kelamin</h2></div></div><?=ap_bar_chart($byGender, ' siswa')?></section>
<section class="panel"><div class="panel-heading"><div><h2>Status</h2></div></div><?=ap_bar_chart($byStatus, ' siswa')?></section>
<section class="panel"><div class="panel-heading"><div><h2>Per tingkat</h2></div></div><?=ap_bar_chart($byLevel, ' siswa')?></section></div>

<?php elseif ($tab === 'kehadiran'):
    $cid = (int)($_GET['class_id'] ?? 0); $month = (string)($_GET['month'] ?? date('Y-m'));
    $byClass = []; $st = $pdo->prepare("SELECT c.name k, SUM(a.status IN ('hadir','terlambat')) p, COUNT(a.id) n FROM classes c JOIN students s ON s.class_id=c.id LEFT JOIN attendance a ON a.student_id=s.id AND DATE_FORMAT(a.attendance_date,'%Y-%m')=? GROUP BY c.id, c.name ORDER BY c.name"); $st->execute([$month]);
    foreach ($st->fetchAll() as $r) $byClass[$r['k']] = $r['n'] ? round($r['p'] / $r['n'] * 100, 1) : 0;
    $byMonth = []; $st = $pdo->query("SELECT DATE_FORMAT(attendance_date,'%Y-%m') k, SUM(status IN ('hadir','terlambat')) p, COUNT(*) n FROM attendance WHERE attendance_date>=DATE_SUB(CURDATE(), INTERVAL 6 MONTH) GROUP BY k ORDER BY k");
    foreach ($st->fetchAll() as $r) $byMonth[$r['k']] = $r['n'] ? round($r['p'] / $r['n'] * 100, 1) : 0;
    $warn = $pdo->prepare("SELECT s.id, s.full_name, c.name AS class_name, s.parent_phone, SUM(a.status='alpa') al, SUM(a.status='terlambat') tl, SUM(a.status IN ('izin','sakit')) iz FROM students s LEFT JOIN classes c ON c.id=s.class_id JOIN attendance a ON a.student_id=s.id AND DATE_FORMAT(a.attendance_date,'%Y-%m')=? WHERE s.status='aktif'" . ($cid ? ' AND s.class_id=?' : '') . " GROUP BY s.id, s.full_name, c.name, s.parent_phone HAVING al>=3 OR tl>=5 OR iz>=6 ORDER BY al DESC, tl DESC");
    $warn->execute($cid ? [$month, $cid] : [$month]); $warn = $warn->fetchAll(); ?>
<form class="ap-filter" method="get"><input type="hidden" name="tab" value="kehadiran"><label><?=e(ap_term('kelas'))?><select name="class_id"><?=ap_options($classes, $cid, 'id', 'label', 'Semua')?></select></label><label>Bulan<input type="month" name="month" value="<?=e($month)?>"></label><button class="btn primary">Tampilkan</button><a class="btn" href="laporan.php?tab=kehadiran&export=1&class_id=<?=$cid?>&month=<?=e($month)?>">Ekspor Excel</a><button type="button" class="btn" onclick="window.print()">Cetak / PDF</button></form>
<div class="ap-grid"><section class="panel"><div class="panel-heading"><div><h2>% hadir per kelas (<?=e($month)?>)</h2></div></div><?=ap_bar_chart($byClass, '%')?></section><section class="panel"><div class="panel-heading"><div><h2>Tren bulanan</h2></div></div><?=ap_bar_chart($byMonth, '%')?></section></div>
<section class="panel"><div class="panel-heading"><div><h2>Peringatan dini</h2><p class="muted">Siswa dengan ≥3 alpa, ≥5 terlambat, atau ≥6 izin/sakit pada bulan ini.</p></div></div><div class="table-wrap"><table class="data-table"><thead><tr><th>Nama</th><th>Kelas</th><th>Alpa</th><th>Terlambat</th><th>Izin/sakit</th><th>Tindak lanjut</th></tr></thead><tbody>
<?php foreach ($warn as $w): ?><tr><td><?=e($w['full_name'])?></td><td><?=e($w['class_name'])?></td><td><?=(int)$w['al']?></td><td><?=(int)$w['tl']?></td><td><?=(int)$w['iz']?></td><td><?php if ($w['parent_phone']): ?><a class="btn tiny" target="_blank" href="<?=e(ap_wa_link($w['parent_phone'], "Assalamu'alaikum. Kami informasikan kehadiran " . $w['full_name'] . ' bulan ini: ' . (int)$w['al'] . ' alpa, ' . (int)$w['tl'] . ' terlambat. Mohon perhatian dan dapat menghubungi wali kelas. Terima kasih.'))?>"><i class="fa-brands fa-whatsapp"></i> Hubungi ortu</a><?php endif; ?> <a class="btn tiny" href="kesiswaan.php?tab=catatan">Catat BK</a></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$warn): ?><div class="empty-state"><strong>Tidak ada siswa dalam kategori peringatan</strong></div><?php endif; ?></section>

<?php elseif ($tab === 'nilai'):
    $rows = []; if ($period) { $st = $pdo->prepare('SELECT c.id, c.name, AVG(g.score) avg_score, COUNT(DISTINCT g.student_id) n FROM grade_scores g JOIN students s ON s.id=g.student_id JOIN classes c ON c.id=s.class_id WHERE g.period_id=? GROUP BY c.id, c.name ORDER BY c.name'); $st->execute([$period['id']]); $rows = $st->fetchAll(); }
    $bySubject = []; if ($period) { $st = $pdo->prepare('SELECT sub.name k, AVG(g.score) v FROM grade_scores g JOIN subjects sub ON sub.id=g.subject_id WHERE g.period_id=? GROUP BY sub.name ORDER BY v'); $st->execute([$period['id']]); foreach ($st->fetchAll() as $r) $bySubject[$r['k']] = round((float)$r['v'], 1); } ?>
<form class="ap-filter" method="get"><input type="hidden" name="tab" value="nilai"><label>Periode<select name="period"><?=ap_options(array_map(fn($p) => ['id' => $p['id'], 'name' => ap_period_label($p)], ap_periods($pdo)), $period['id'] ?? '')?></select></label><button class="btn primary">Tampilkan</button></form>
<div class="ap-grid"><section class="panel"><div class="panel-heading"><div><h2>Rata-rata per kelas</h2><p class="muted">Peringkat siswa per kelas ada di Akademik > Rekap & peringkat.</p></div></div>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Kelas</th><th>Siswa bernilai</th><th>Rata-rata</th><th></th></tr></thead><tbody><?php foreach ($rows as $r): ?><tr><td><?=e($r['name'])?></td><td><?=(int)$r['n']?></td><td><strong><?=e(round((float)$r['avg_score'], 2))?></strong></td><td><a class="btn tiny" href="akademik.php?tab=rekap&class_id=<?=(int)$r['id']?>&period=<?=(int)($period['id'] ?? 0)?>">Peringkat</a></td></tr><?php endforeach; ?></tbody></table></div></section>
<section class="panel"><div class="panel-heading"><div><h2>Rata-rata per mapel (terendah dahulu)</h2></div></div><?=ap_bar_chart($bySubject)?></section></div>

<?php elseif ($tab === 'ujian'):
    try { cbt_ensure_schema($pdo); } catch (Throwable $e) {}
    $exams = $pdo->query("SELECT id, CONCAT(title, ' — ', COALESCE(class_name,''), ' (', status, ')') AS name FROM exams ORDER BY id DESC LIMIT 200")->fetchAll();
    $eid = (int)($_GET['exam_id'] ?? ($exams[0]['id'] ?? 0)); ?>
<form class="ap-filter" method="get"><input type="hidden" name="tab" value="ujian"><label>Ujian<select name="exam_id" onchange="this.form.submit()"><?=ap_options($exams, $eid)?></select></label><button type="button" class="btn" onclick="window.print()">Cetak daftar hadir / analisis</button></form>
<?php if ($eid):
    $ex = $pdo->prepare('SELECT * FROM exams WHERE id=?'); $ex->execute([$eid]); $ex = $ex->fetch();
    $att = $pdo->prepare("SELECT s.full_name, s.nisn, c.name AS class_name, a.status, a.started_at, a.submitted_at, a.score, a.lock_count FROM cbt_invites i JOIN students s ON s.id=i.student_id LEFT JOIN classes c ON c.id=s.class_id LEFT JOIN cbt_attempts a ON a.exam_id=i.exam_id AND a.student_id=i.student_id WHERE i.exam_id=? ORDER BY c.name, s.full_name"); $att->execute([$eid]); $att = $att->fetchAll();
    $qs = $pdo->prepare('SELECT * FROM cbt_questions WHERE exam_id=? ORDER BY id'); $qs->execute([$eid]); $qs = $qs->fetchAll();
    $ans = $pdo->prepare("SELECT ans.question_id, ans.answer, ans.is_correct, ans.points_awarded FROM cbt_answers ans JOIN cbt_attempts a ON a.id=ans.attempt_id WHERE a.exam_id=? AND a.status='submitted'"); $ans->execute([$eid]);
    $stat = []; foreach ($ans->fetchAll() as $a) { $q = (int)$a['question_id']; $stat[$q]['n'] = ($stat[$q]['n'] ?? 0) + 1; if ((int)$a['is_correct'] === 1) $stat[$q]['ok'] = ($stat[$q]['ok'] ?? 0) + 1; $stat[$q]['opt'][strtolower((string)$a['answer'])] = ($stat[$q]['opt'][strtolower((string)$a['answer'])] ?? 0) + 1; $stat[$q]['pts'] = ($stat[$q]['pts'] ?? 0) + (float)$a['points_awarded']; }
    $done = array_filter($att, fn($a) => $a['status'] === 'submitted'); ?>
<section class="panel"><div class="panel-heading"><div><h2>Daftar hadir: <?=e($ex['title'] ?? '')?></h2><p class="muted"><?=e(($ex['subject_name'] ?? '') . ' · ' . ($ex['start_at'] ?? 'jadwal belum diatur') . ' · ' . (int)($ex['duration_minutes'] ?? 0) . ' menit')?> · Hadir/mengerjakan <?=count(array_filter($att, fn($a) => $a['status']))?> dari <?=count($att)?> peserta.</p></div></div>
<div class="table-wrap"><table class="data-table ap-table-tight"><thead><tr><th>No</th><th>Nama</th><th>NISN</th><th>Kelas</th><th>Status</th><th>Mulai</th><th>Selesai</th><th>Pelanggaran tab</th><th>Nilai</th><th>Paraf</th></tr></thead><tbody>
<?php $i = 0; foreach ($att as $a): $i++; ?><tr><td><?=$i?></td><td><?=e($a['full_name'])?></td><td><?=e($a['nisn'])?></td><td><?=e($a['class_name'])?></td><td><?=e(['submitted' => 'Selesai', 'in_progress' => 'Mengerjakan', 'locked' => 'Terkunci'][$a['status']] ?? 'Tidak hadir')?></td><td><?=e($a['started_at'] ? date('H:i', strtotime($a['started_at'])) : '-')?></td><td><?=e($a['submitted_at'] ? date('H:i', strtotime($a['submitted_at'])) : '-')?></td><td><?=(int)$a['lock_count']?></td><td><?=e($a['score'] ?? '-')?></td><td style="min-width:70px"></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$att): ?><div class="empty-state"><strong>Belum ada peserta diundang</strong></div><?php endif; ?></section>
<section class="panel"><div class="panel-heading"><div><h2>Analisis per soal</h2><p class="muted">Dari <?=count($done)?> peserta yang selesai. Tingkat kesukaran: mudah ≥70% benar, sedang 30-69%, sukar &lt;30%. Sebaran jawaban membantu menilai pengecoh.</p></div></div>
<div class="table-wrap"><table class="data-table ap-table-tight"><thead><tr><th>No</th><th>Soal</th><th>Jenis</th><th>Kunci</th><th>% benar</th><th>Kategori</th><th>Sebaran jawaban (PG)</th></tr></thead><tbody>
<?php $i = 0; foreach ($qs as $q): $i++; $s = $stat[(int)$q['id']] ?? []; $n = $s['n'] ?? 0; $pct = $q['type'] === 'pg' ? ($n ? round(($s['ok'] ?? 0) / $n * 100) : null) : ($n ? round(($s['pts'] ?? 0) / ($n * max(0.01, (float)$q['points'])) * 100) : null); ?>
<tr><td><?=$i?></td><td><?=e(mb_strimwidth(strip_tags((string)$q['question_text']), 0, 90, '…'))?></td><td><?=e($q['type'])?></td><td><?=e(strtoupper((string)$q['correct_option']))?></td><td><?=$pct === null ? '-' : $pct . '%'?></td>
<td><?=$pct === null ? '-' : ($pct >= 70 ? '<span class="ap-pill ok">Mudah</span>' : ($pct >= 30 ? '<span class="ap-pill warn">Sedang</span>' : '<span class="ap-pill bad">Sukar</span>'))?></td>
<td><?php if ($q['type'] === 'pg'): foreach (CBT_OPTIONS as $o): if ($q['option_' . $o] === null || $q['option_' . $o] === '') continue; ?><span class="ap-pill <?=$o === strtolower((string)$q['correct_option']) ? 'ok' : ''?>"><?=strtoupper($o)?>: <?=(int)($s['opt'][$o] ?? 0)?></span> <?php endforeach; endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div></section>
<?php endif; ?>

<?php elseif ($tab === 'susun'):
    $sources = lp_sources($pdo); $srcKey = isset($sources[$_GET['source'] ?? '']) ? $_GET['source'] : 'siswa'; $src = $sources[$srcKey];
    $chosen = (array)($_GET['cols'] ?? array_slice(array_keys($src[3]), 0, 5)); ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Susun laporan sendiri</h2><p class="muted">Pilih sumber, kolom, dan filter. Hasil bisa diunduh Excel atau dicetak/PDF. Cocok untuk format laporan yang diminta dinas atau yayasan.</p></div></div>
<form method="get" class="data-form"><input type="hidden" name="tab" value="susun"><input type="hidden" name="run" value="1">
<label>Sumber data<select name="source" onchange="this.form.run.value='';this.form.submit()"><?php foreach ($sources as $k => $s): ?><option value="<?=$k?>" <?=$k === $srcKey ? 'selected' : ''?>><?=e($s[0])?></option><?php endforeach; ?></select></label>
<?php if (isset($src[4]['class'])): ?><label><?=e(ap_term('kelas'))?><select name="class_id"><?=ap_options($classes, (int)($_GET['class_id'] ?? 0), 'id', 'label', 'Semua')?></select></label><?php endif; ?>
<?php if (isset($src[4]['status'])): ?><label>Status<input name="status" value="<?=e($_GET['status'] ?? '')?>" placeholder="mis. aktif / lunas / belum_bayar"></label><?php endif; ?>
<div class="span-2"><strong>Kolom</strong><div class="ap-actions"><?php foreach ($src[3] as $k => [$label]): ?><label class="ap-pill"><input type="checkbox" name="cols[]" value="<?=e($k)?>" <?=in_array($k, $chosen, true) ? 'checked' : ''?>> <?=e($label)?></label><?php endforeach; ?></div></div>
<div class="form-actions ap-actions"><button class="btn primary">Tampilkan</button><button class="btn" name="export" value="1">Unduh Excel</button><button type="button" class="btn" onclick="window.print()">Cetak / PDF</button></div></form></section>
<?php if (isset($reportRows)): ?><section class="panel"><div class="panel-heading"><div><h2><?=e($src[0])?> (<?=count($reportRows)?> baris)</h2></div></div><div class="table-wrap"><table class="data-table ap-table-tight"><thead><tr><?php foreach ($reportHead as $h): ?><th><?=e($h)?></th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($reportRows as $r): ?><tr><?php foreach ($r as $v): ?><td><?=e($v)?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div></section><?php endif; ?>

<?php elseif ($tab === 'log'):
    $from = (string)($_GET['from'] ?? date('Y-m-d', strtotime('-7 days'))); $to = (string)($_GET['to'] ?? date('Y-m-d')); $qtext = trim((string)($_GET['q'] ?? ''));
    $st = $pdo->prepare('SELECT l.*, u.name, u.role FROM audit_logs l LEFT JOIN users u ON u.id=l.user_id WHERE DATE(l.created_at) BETWEEN ? AND ?' . ($qtext !== '' ? ' AND (l.action LIKE ? OR l.detail LIKE ? OR u.name LIKE ?)' : '') . ' ORDER BY l.id DESC LIMIT 500');
    $st->execute($qtext !== '' ? [$from, $to, "%$qtext%", "%$qtext%", "%$qtext%"] : [$from, $to]); $rows = $st->fetchAll(); ?>
<form class="ap-filter" method="get"><input type="hidden" name="tab" value="log"><label>Dari<input type="date" name="from" value="<?=e($from)?>"></label><label>Sampai<input type="date" name="to" value="<?=e($to)?>"></label><label>Cari<input name="q" value="<?=e($qtext)?>" placeholder="aksi / pengguna / detail"></label><button class="btn primary">Tampilkan</button><a class="btn" href="laporan.php?tab=log&export=1&from=<?=e($from)?>&to=<?=e($to)?>">Ekspor Excel</a></form>
<section class="panel"><div class="table-wrap"><table class="data-table ap-table-tight"><thead><tr><th>Waktu</th><th>Pengguna</th><th>Aksi</th><th>Detail</th><th>IP</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><td><?=e($r['created_at'])?></td><td><?=e($r['name'] ?: '-')?><br><small class="muted"><?=e($r['role'])?></small></td><td><?=e($r['action'])?></td><td><?=e(mb_strimwidth((string)$r['detail'], 0, 160, '…'))?></td><td><?=e($r['ip_address'])?></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$rows): ?><div class="empty-state"><strong>Tidak ada aktivitas pada rentang ini</strong></div><?php endif; ?></section>
<?php endif;
ap_page_end();
