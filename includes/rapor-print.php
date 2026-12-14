<?php
// Rapor siap cetak (A15/E04). Dipanggil dari akademik.php?tab=rapor&print=1 dengan $sid, $period, $periodId.
$school = $pdo->query('SELECT * FROM school_settings WHERE id=1')->fetch() ?: [];
$st = $pdo->prepare('SELECT s.*, c.name AS class_name, c.homeroom_teacher, c.id AS cid FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.id=?');
$st->execute([$sid]); $stu = $st->fetch();
if (!$stu) { http_response_code(404); exit('Siswa tidak ditemukan.'); }
$scores = ap_student_scores($pdo, $periodId, $sid);
$note = $pdo->prepare('SELECT * FROM report_notes WHERE period_id=? AND student_id=?'); $note->execute([$periodId, $sid]); $note = $note->fetch() ?: [];
$att = ['sakit' => 0, 'izin' => 0, 'alpa' => 0];
if ($period && $period['start_date'] && $period['end_date']) {
    $q = $pdo->prepare("SELECT status, COUNT(*) n FROM attendance WHERE student_id=? AND attendance_date BETWEEN ? AND ? AND status IN ('sakit','izin','alpa') GROUP BY status");
    $q->execute([$sid, $period['start_date'], $period['end_date']]);
} else {
    $q = $pdo->prepare("SELECT status, COUNT(*) n FROM attendance WHERE student_id=? AND status IN ('sakit','izin','alpa') GROUP BY status"); $q->execute([$sid]);
}
foreach ($q->fetchAll() as $r) $att[$r['status']] = (int)$r['n'];
$rec = $pdo->prepare("SELECT record_type, title, level_category FROM student_records WHERE student_id=? AND record_type='prestasi' ORDER BY record_date DESC LIMIT 5"); $rec->execute([$sid]); $achievements = $rec->fetchAll();
$ek = $pdo->prepare("SELECT e.name FROM extracurricular_members m JOIN extracurriculars e ON e.id=m.extracurricular_id WHERE m.student_id=? AND m.status='aktif'"); $ek->execute([$sid]); $ekskul = $ek->fetchAll(PDO::FETCH_COLUMN);
$cid = (int)($stu['cid'] ?? 0);
?><!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=e(ap_term('rapor'))?> <?=e($stu['full_name'])?></title>
<link rel="stylesheet" href="<?=e(asset_url('assets/css/akademik-plus.css'))?>"><style>body{background:#eef1f5;margin:0}.ap-print{box-shadow:0 2px 12px #0002;margin-top:10px}</style></head><body>
<div class="ap-noprint"><button onclick="window.print()" style="padding:10px 16px;border:0;border-radius:8px;background:#2563eb;color:#fff;cursor:pointer">Cetak / Simpan PDF</button><button onclick="history.back()" style="padding:10px 16px;border:1px solid #ccc;border-radius:8px;background:#fff;cursor:pointer">Kembali</button></div>
<div class="ap-print">
<div class="kop"><?php if (!empty($school['school_logo'])): ?><img src="<?=e($school['school_logo'])?>" alt="Logo"><?php endif; ?><div class="t"><h1><?=e($school['school_name'] ?? '')?></h1><div><?=e($school['school_address'] ?? '')?></div><div><?=e(implode(' · ', array_filter([$school['school_phone'] ?? '', $school['school_email'] ?? '', $school['school_website'] ?? ''])))?></div></div></div>
<h2><?=e(strtoupper(ap_term('rapor')))?></h2>
<table class="noborder"><tr><td style="width:22%">Nama</td><td>: <strong><?=e($stu['full_name'])?></strong></td><td style="width:22%"><?=e(ap_term('kelas'))?></td><td>: <?=e($stu['class_name'])?></td></tr>
<tr><td>NISN / NIS</td><td>: <?=e($stu['nisn'])?> / <?=e($stu['nis'])?></td><td>Tahun ajaran / Semester</td><td>: <?=e($period['academic_year'] ?? '')?> / <?=e($period['semester'] ?? '')?></td></tr></table>
<h3>A. Nilai Akademik</h3>
<table><thead><tr><th style="width:5%">No</th><th>Mata Pelajaran</th><th style="width:9%">KKM</th><th style="width:11%">Nilai</th><th style="width:10%">Predikat</th><th style="width:16%">Keterangan</th></tr></thead><tbody>
<?php $i = 0; $sum = 0; $n = 0; foreach ($scores as $subId => $s): $i++; $kkm = ap_kkm($pdo, $cid, (int)$subId); if ($s['final'] !== null) { $sum += $s['final']; $n++; } ?>
<tr><td style="text-align:center"><?=$i?></td><td><?=e($s['name'])?></td><td style="text-align:center"><?=e($kkm)?></td><td style="text-align:center"><strong><?=e($s['final'] ?? '-')?></strong></td><td style="text-align:center"><?=e(ap_predicate($s['final']))?></td><td><?=$s['final'] === null ? '-' : ($s['final'] >= $kkm ? 'Tuntas' : 'Belum tuntas')?></td></tr>
<?php endforeach; ?>
<tr><td colspan="3" style="text-align:right"><strong>Rata-rata</strong></td><td style="text-align:center"><strong><?=$n ? e(round($sum / $n, 2)) : '-'?></strong></td><td colspan="2"></td></tr></tbody></table>
<h3>B. Ekstrakurikuler & Prestasi</h3>
<table><tbody><tr><td style="width:30%">Ekstrakurikuler</td><td><?=e($ekskul ? implode(', ', $ekskul) : '-')?></td></tr>
<tr><td>Prestasi</td><td><?=e($achievements ? implode('; ', array_map(fn($a) => $a['title'] . ($a['level_category'] ? ' (' . $a['level_category'] . ')' : ''), $achievements)) : '-')?></td></tr></tbody></table>
<h3>C. Ketidakhadiran</h3>
<table style="width:50%"><tbody><tr><td>Sakit</td><td><?=$att['sakit']?> hari</td></tr><tr><td>Izin</td><td><?=$att['izin']?> hari</td></tr><tr><td>Tanpa keterangan</td><td><?=$att['alpa']?> hari</td></tr></tbody></table>
<h3>D. Catatan <?=e(ap_term('wali'))?></h3>
<table><tbody><tr><td style="height:50px;vertical-align:top"><?=nl2br(e($note['homeroom_note'] ?? ''))?></td></tr><?php if (!empty($note['decision'])): ?><tr><td><strong>Keputusan:</strong> <?=e($note['decision'])?></td></tr><?php endif; ?></tbody></table>
<div class="sign"><div>Orang Tua/Wali<div class="sp"></div>(..............................)</div>
<div><?=e($school['school_address'] ? explode(',', (string)$school['school_address'])[0] : '')?>, <?=e(date('d/m/Y'))?><br><?=e(ap_term('wali'))?><div class="sp"></div><strong><?=e($stu['homeroom_teacher'] ?: '(..............................)')?></strong></div>
<div>Mengetahui,<br>Kepala Sekolah<div class="sp"></div><strong><?=e($school['principal_name'] ?: '(..............................)')?></strong></div></div>
<?php if (ap_setting('report_footer') !== ''): ?><p style="font-size:11px;margin-top:18px"><?=nl2br(e(ap_setting('report_footer')))?></p><?php endif; ?>
</div></body></html>
