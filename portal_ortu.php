<?php
// Portal orang tua (E08): pantau semua anak dalam satu akun — kehadiran, nilai, tagihan, mutabaah & hafalan,
// catatan prestasi/pelanggaran, tugas, dan pengumuman. Akun ortu dihubungkan admin di Kesiswaan > Akun orang tua.
require_once __DIR__ . '/includes/bootstrap.php';
require_role(['orang_tua','super_admin','admin_tu']);
require_feature_access('portal_ortu');

$ids = ap_visible_student_ids($pdo);
if ($ids === null) { // admin melihat pratinjau portal untuk satu siswa
    $ids = !empty($_GET['preview']) ? [(int)$_GET['preview']] : [];
}
$children = [];
foreach ($ids as $id) { $st = $pdo->prepare('SELECT s.*, c.name AS class_name FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.id=?'); $st->execute([$id]); if ($r = $st->fetch()) $children[(int)$r['id']] = $r; }
$sel = (int)($_GET['anak'] ?? array_key_first($children) ?? 0);
$child = $children[$sel] ?? null;
$period = ap_active_period($pdo);

ap_page_start('Portal Orang Tua', 'PANTAU PUTRA-PUTRI', 'Kehadiran, nilai, tagihan, ibadah, dan informasi sekolah dalam satu tempat.');
if (!$children): ?>
<section class="panel"><div class="empty-state"><div class="empty-icon"><i class="fa-solid fa-people-roof"></i></div><strong>Akun belum terhubung ke data anak</strong><p>Hubungi admin/TU sekolah agar akun Anda dihubungkan ke data <?=e(strtolower(ap_term('siswa')))?> (menu Kesiswaan > Akun orang tua).</p></div></section>
<?php ap_page_end(); exit; endif;

$sid = (int)$child['id'];
$today = date('Y-m-d'); $month = date('Y-m');
$att = $pdo->prepare('SELECT * FROM attendance WHERE student_id=? AND attendance_date=?'); $att->execute([$sid, $today]); $att = $att->fetch();
$attM = $pdo->prepare("SELECT status, COUNT(*) n FROM attendance WHERE student_id=? AND DATE_FORMAT(attendance_date,'%Y-%m')=? GROUP BY status"); $attM->execute([$sid, $month]); $attM = array_column($attM->fetchAll(), 'n', 'status');
$recentAbs = $pdo->prepare("SELECT attendance_date, status, notes, sick_reason FROM attendance WHERE student_id=? AND status IN ('izin','sakit','alpa','terlambat') ORDER BY attendance_date DESC LIMIT 5"); $recentAbs->execute([$sid]); $recentAbs = $recentAbs->fetchAll();
$scores = $period ? ap_student_scores($pdo, (int)$period['id'], $sid) : [];
$inv = $pdo->prepare("SELECT i.*, f.name AS fee_name FROM invoices i LEFT JOIN fee_types f ON f.id=i.fee_type_id WHERE i.student_id=? AND i.status<>'lunas' ORDER BY i.due_date"); $inv->execute([$sid]); $inv = $inv->fetchAll();
$due = array_sum(array_map('ap_invoice_balance', $inv));
$rec = $pdo->prepare('SELECT * FROM student_records WHERE student_id=? ORDER BY record_date DESC LIMIT 5'); $rec->execute([$sid]); $rec = $rec->fetchAll();
$tasks = $pdo->prepare("SELECT a.id, a.title, a.subject_name, a.due_date, sb.submitted_at, sb.score FROM assignments a LEFT JOIN assignment_submissions sb ON sb.assignment_id=a.id AND sb.student_id=? WHERE a.class_name=? AND a.status='aktif' ORDER BY a.due_date DESC LIMIT 6"); $tasks->execute([$sid, (string)$child['class_name']]); $tasks = $tasks->fetchAll();
$ann = $pdo->query("SELECT title, body, created_at FROM announcements WHERE audience IN ('semua','orang_tua') ORDER BY id DESC LIMIT 4")->fetchAll();
$ibadah = null; $hafalan = null;
if (tenant_feature_key_enabled('ibadah')) {
    try { ibadah_ensure_schema($pdo); $ibadah = ibadah_stats(ibadah_days($pdo, $sid, date('Y-m-d', strtotime('-6 days')), $today)); $hafalan = hafalan_progress($pdo, $sid); } catch (Throwable $e) {}
}
$statusPill = fn($s) => '<span class="ap-pill ' . (['hadir' => 'ok', 'terlambat' => 'warn', 'izin' => 'info', 'sakit' => 'info', 'alpa' => 'bad'][$s] ?? '') . '">' . e(ucfirst((string)$s)) . '</span>';
?>
<?php if (count($children) > 1): ?><div class="ap-card-grid" style="margin-bottom:14px"><?php foreach ($children as $c): ?><a class="ap-child <?=(int)$c['id'] === $sid ? 'on' : ''?>" href="portal_ortu.php?anak=<?=(int)$c['id']?>"><?=avatar_html($c['user_id'] ? (int)$c['user_id'] : null, $c['full_name'])?><div><strong><?=e($c['full_name'])?></strong><br><small class="muted"><?=e(ap_term('kelas'))?> <?=e($c['class_name'] ?: '-')?></small></div></a><?php endforeach; ?></div><?php endif; ?>
<div class="ap-kpis">
<div class="ap-kpi"><span>Kehadiran hari ini</span><strong><?=$att ? $statusPill($att['status']) : '<span class="ap-pill">Belum tercatat</span>'?></strong><small><?=$att && $att['check_in'] ? 'Masuk ' . e(substr($att['check_in'], 0, 5)) : ''?><?=$att && $att['check_out'] ? ' · Pulang ' . e(substr($att['check_out'], 0, 5)) : ''?></small></div>
<div class="ap-kpi"><span>Bulan ini</span><strong><?=(int)(($attM['hadir'] ?? 0) + ($attM['terlambat'] ?? 0))?> hadir</strong><small><?=(int)($attM['izin'] ?? 0)?> izin · <?=(int)($attM['sakit'] ?? 0)?> sakit · <?=(int)($attM['alpa'] ?? 0)?> alpa</small></div>
<div class="ap-kpi"><span>Rata-rata nilai (<?=e(ap_period_label($period))?>)</span><strong><?php $f = array_filter(array_column($scores, 'final'), fn($v) => $v !== null); echo $f ? e(round(array_sum($f) / count($f), 1)) : '-'; ?></strong></div>
<div class="ap-kpi"><span>Tagihan belum lunas</span><strong><?=e(rupiah($due))?></strong><small><a class="text-link" href="keuangan.php?tab=saya">Lihat & bayar</a></small></div>
</div>
<div class="ap-grid">
<section class="panel"><div class="panel-heading"><div><h2>Nilai <?=e(ap_period_label($period))?></h2></div><a class="text-link" href="akademik.php?tab=rapor&student_id=<?=$sid?>"><?=e(ap_term('rapor'))?></a></div>
<?php if (!$scores): ?><p class="muted">Belum ada nilai.</p><?php endif; ?><table class="data-table ap-table-tight"><tbody><?php foreach ($scores as $s): ?><tr><td><?=e($s['name'])?></td><td><strong><?=e($s['final'] ?? '-')?></strong></td><td><?=e(ap_predicate($s['final']))?></td></tr><?php endforeach; ?></tbody></table></section>
<section class="panel"><div class="panel-heading"><div><h2>Catatan ketidakhadiran</h2></div><a class="text-link" href="akademik.php?tab=absen_mapel">Per mapel</a></div>
<?php if (!$recentAbs): ?><p class="muted">Tidak ada catatan.</p><?php endif; ?><?php foreach ($recentAbs as $a): ?><div class="announcement-row"><span class="announcement-dot"></span><div><strong><?=e(ap_date($a['attendance_date']))?></strong> <?=$statusPill($a['status'])?><p><?=e($a['sick_reason'] ?: $a['notes'] ?: '')?></p></div></div><?php endforeach; ?></section>
<?php if ($ibadah !== null): ?><section class="panel"><div class="panel-heading"><div><h2>Mutabaah 7 hari terakhir</h2><p class="muted">Diisi <?=e(strtolower(ap_term('siswa')))?> setiap hari di aplikasi.</p></div></div>
<div class="ap-kpis"><div class="ap-kpi"><span>Shalat wajib</span><strong><?=(int)$ibadah['shalat_done']?>/<?=(int)$ibadah['shalat_total']?></strong><small>tepat waktu <?=(int)$ibadah['ontime_pct']?>%</small></div><div class="ap-kpi"><span>Tilawah</span><strong><?=(int)$ibadah['tilawah_pages']?> hlm</strong></div><div class="ap-kpi"><span>Hari terisi</span><strong><?=(int)$ibadah['filled_days']?>/7</strong></div></div>
<?php if ($hafalan): ?><p><strong>Hafalan:</strong> <?=e($hafalan['pages'])?> halaman (± <?=e($hafalan['juz_equiv'])?> juz)<?=$hafalan['last'] ? ' · terakhir ' . e(hafalan_label($hafalan['last'])) : ''?></p><?php endif; ?></section><?php endif; ?>
<section class="panel"><div class="panel-heading"><div><h2>Tugas</h2></div></div><?php if (!$tasks): ?><p class="muted">Tidak ada tugas aktif.</p><?php endif; ?>
<?php foreach ($tasks as $t): ?><div class="announcement-row"><span class="announcement-dot"></span><div><strong><?=e($t['title'])?></strong> <?=$t['submitted_at'] ? '<span class="ap-pill ok">Dikumpulkan</span>' : ($t['due_date'] && $t['due_date'] < date('Y-m-d H:i:s') ? '<span class="ap-pill bad">Terlambat</span>' : '<span class="ap-pill warn">Belum</span>')?><p><?=e($t['subject_name'])?> · tenggat <?=e($t['due_date'] ? date('d/m H:i', strtotime($t['due_date'])) : '-')?><?=$t['score'] !== null ? ' · nilai ' . e($t['score']) : ''?></p></div></div><?php endforeach; ?></section>
<section class="panel"><div class="panel-heading"><div><h2>Prestasi & catatan sikap</h2></div></div><?php if (!$rec): ?><p class="muted">Belum ada catatan.</p><?php endif; ?>
<?php foreach ($rec as $r): ?><div class="announcement-row"><span class="announcement-dot"></span><div><strong><?=e($r['title'])?></strong> <span class="ap-pill <?=$r['record_type'] === 'prestasi' ? 'ok' : 'bad'?>"><?=e($r['record_type'])?></span><p><?=e(ap_date($r['record_date']))?> · <?=e($r['level_category'])?></p></div></div><?php endforeach; ?></section>
<section class="panel"><div class="panel-heading"><div><h2>Pengumuman sekolah</h2></div></div><?php if (!$ann): ?><p class="muted">Belum ada pengumuman.</p><?php endif; ?>
<?php foreach ($ann as $a): ?><div class="announcement-row"><span class="announcement-dot"></span><div><strong><?=e($a['title'])?></strong><p><?=e(mb_strimwidth((string)$a['body'], 0, 140, '…'))?> · <?=e(ap_date($a['created_at']))?></p></div></div><?php endforeach; ?></section>
</div>
<section class="panel"><div class="panel-heading"><div><h2>Layanan</h2></div></div><div class="quick-grid">
<a class="quick-link" href="kesiswaan.php?tab=cuti"><span class="quick-icon"><i class="fa-solid fa-envelope-open-text"></i></span><span>Ajukan izin/cuti</span></a>
<a class="quick-link" href="kesiswaan.php?tab=surat"><span class="quick-icon"><i class="fa-solid fa-file-signature"></i></span><span>Ajukan surat</span></a>
<a class="quick-link" href="keuangan.php?tab=saya"><span class="quick-icon"><i class="fa-solid fa-wallet"></i></span><span>Tagihan & bukti bayar</span></a>
<a class="quick-link" href="kesiswaan.php?tab=kartu"><span class="quick-icon"><i class="fa-solid fa-id-card"></i></span><span>Kartu <?=e(strtolower(ap_term('siswa')))?></span></a>
<a class="quick-link" href="notifikasi.php"><span class="quick-icon"><i class="fa-solid fa-bell"></i></span><span>Notifikasi (<?=ap_unread_count($pdo)?>)</span></a></div></section>
<?php ap_page_end();
