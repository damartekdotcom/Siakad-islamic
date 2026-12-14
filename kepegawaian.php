<?php
// Kepegawaian: dashboard guru (D07), data NIP/NUPTK & kartu pegawai (D01), riwayat jabatan/pendidikan (D02),
// beban mengajar (D03), absensi guru manual (D04, QR di absensi_qr.php), izin & cuti 2 tahap (D05/I05), penilaian kinerja (D06).
require_once __DIR__ . '/includes/bootstrap.php';
require_role(AP_STAFF_ROLES);
require_feature_access('kepegawaian');
require_once __DIR__ . '/includes/letters.php';

$isAdmin = has_role(['super_admin','admin_tu']);
$isHead = has_role(['super_admin']);
$me = (int)current_user()['id'];
$myT = ap_teacher_for_user($pdo);
$error = ''; $success = ap_flash();
$tab = (string)($_GET['tab'] ?? ($isAdmin ? 'data' : 'dashboard'));
$period = ap_active_period($pdo);
$leaveTypes = ['izin' => 'Izin', 'sakit' => 'Sakit', 'cuti' => 'Cuti tahunan', 'cuti_melahirkan' => 'Cuti melahirkan', 'dinas' => 'Dinas luar'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        $tid = (int)($_POST['teacher_id'] ?? 0);
        if (in_array($action, ['staff_save','history_save','history_delete','att_save','appraisal_save','indicators_save'], true) && !$isAdmin) throw new RuntimeException('Hanya admin/kepala sekolah.');
        if ($action === 'staff_save') {
            $pdo->prepare('UPDATE teachers SET nip=?, nuptk=?, employee_no=?, position=? WHERE id=?')->execute([trim((string)$_POST['nip']) ?: null, trim((string)$_POST['nuptk']) ?: null, trim((string)$_POST['employee_no']) ?: null, trim((string)$_POST['position']) ?: null, $tid]);
            ap_go('kepegawaian.php?tab=data', 'Data kepegawaian disimpan.');
        }
        if ($action === 'history_save') {
            $title = trim((string)$_POST['title']); if (!$tid || $title === '') throw new RuntimeException('Pilih pegawai dan isi jabatan/pendidikan.');
            $type = in_array($_POST['history_type'] ?? '', ['jabatan','pendidikan','pelatihan','sertifikasi'], true) ? $_POST['history_type'] : 'jabatan';
            $pdo->prepare('INSERT INTO staff_history (teacher_id, history_type, title, institution, year_start, year_end, notes) VALUES (?,?,?,?,?,?,?)')->execute([$tid, $type, $title, trim((string)$_POST['institution']) ?: null, ((int)$_POST['year_start']) ?: null, ((int)$_POST['year_end']) ?: null, trim((string)$_POST['notes']) ?: null]);
            ap_go('kepegawaian.php?tab=riwayat&teacher_id=' . $tid, 'Riwayat ditambahkan.');
        }
        if ($action === 'history_delete') { $pdo->prepare('DELETE FROM staff_history WHERE id=?')->execute([(int)$_POST['id']]); ap_go('kepegawaian.php?tab=riwayat&teacher_id=' . $tid, 'Riwayat dihapus.'); }
        if ($action === 'att_save') {
            $date = (string)$_POST['date']; if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) throw new RuntimeException('Tanggal tidak valid.');
            $up = $pdo->prepare("INSERT INTO staff_attendance (teacher_id, attendance_date, check_in, status, method, notes, recorded_by) VALUES (?,?,?,?,'manual',?,?) ON DUPLICATE KEY UPDATE status=VALUES(status), check_in=COALESCE(check_in, VALUES(check_in)), notes=VALUES(notes), recorded_by=VALUES(recorded_by)");
            $n = 0;
            foreach ((array)($_POST['status'] ?? []) as $t => $st) {
                if (!in_array($st, ['hadir','terlambat','izin','sakit','cuti','alpa','dinas'], true)) continue;
                $up->execute([(int)$t, $date, in_array($st, ['hadir','terlambat'], true) ? (($_POST['time'][$t] ?? '') ?: null) : null, $st, trim((string)($_POST['note'][$t] ?? '')) ?: null, $me]); $n++;
            }
            ap_go('kepegawaian.php?tab=absensi&date=' . $date, "Absensi $n pegawai disimpan.");
        }
        if ($action === 'self_checkin') {
            if (!$myT) throw new RuntimeException('Akun Anda belum terhubung ke data guru/staf.');
            $now = date('H:i:s'); $late = substr($now, 0, 5) > ap_setting('late_after');
            $st = $pdo->prepare('SELECT * FROM staff_attendance WHERE teacher_id=? AND attendance_date=CURDATE()'); $st->execute([$myT['id']]); $row = $st->fetch();
            if (($_POST['kind'] ?? '') === 'pulang') {
                if (!$row || !$row['check_in']) throw new RuntimeException('Belum absen masuk hari ini.');
                $pdo->prepare('UPDATE staff_attendance SET check_out=? WHERE id=?')->execute([$now, $row['id']]); ap_go('kepegawaian.php?tab=dashboard', 'Absen pulang tercatat ' . substr($now, 0, 5) . '.');
            }
            if ($row && $row['check_in']) throw new RuntimeException('Absen masuk hari ini sudah tercatat.');
            $pdo->prepare("INSERT INTO staff_attendance (teacher_id, attendance_date, check_in, status, method, recorded_by) VALUES (?,CURDATE(),?,?,'manual',?) ON DUPLICATE KEY UPDATE check_in=VALUES(check_in), status=VALUES(status)")->execute([$myT['id'], $now, $late ? 'terlambat' : 'hadir', $me]);
            ap_go('kepegawaian.php?tab=dashboard', 'Absen masuk tercatat ' . substr($now, 0, 5) . ($late ? ' (terlambat)' : '') . '.');
        }
        if ($action === 'leave_submit') {
            if (!$myT) throw new RuntimeException('Akun Anda belum terhubung ke data guru/staf. Hubungi admin.');
            $s = (string)$_POST['start_date']; $e2 = (string)$_POST['end_date']; $reason = trim((string)$_POST['reason']);
            if (!$s || !$e2 || $e2 < $s || $reason === '') throw new RuntimeException('Lengkapi tanggal (selesai ≥ mulai) dan alasan.');
            $type = isset($leaveTypes[$_POST['leave_type'] ?? '']) ? $_POST['leave_type'] : 'izin';
            $pdo->prepare('INSERT INTO staff_leaves (teacher_id, leave_type, start_date, end_date, reason) VALUES (?,?,?,?,?)')->execute([$myT['id'], $type, $s, $e2, $reason]);
            notify_admin($pdo, 'Pengajuan ' . $leaveTypes[$type] . ': ' . $myT['full_name'], ap_date($s) . ' s.d. ' . ap_date($e2) . ' · ' . $reason, 'cuti_guru');
            ap_go('kepegawaian.php?tab=izin', 'Pengajuan terkirim ke admin/TU untuk persetujuan tahap 1.');
        }
        if ($action === 'leave_decide') {
            $st = $pdo->prepare('SELECT l.*, t.user_id FROM staff_leaves l JOIN teachers t ON t.id=l.teacher_id WHERE l.id=?'); $st->execute([(int)$_POST['id']]); $lv = $st->fetch();
            if (!$lv) throw new RuntimeException('Pengajuan tidak ditemukan.');
            $ok = ($_POST['decision'] ?? '') === 'ok'; $note = trim((string)$_POST['note']) ?: null;
            if ($lv['status'] === 'diajukan' && has_role(['admin_tu','super_admin'])) {
                // Tahap 1: admin TU / atasan langsung. Kepala sekolah (super admin) boleh langsung memutuskan final.
                $final = $isHead && !empty($_POST['final']);
                $new = !$ok ? 'ditolak' : ($final ? 'disetujui' : 'disetujui_atasan');
                $pdo->prepare('UPDATE staff_leaves SET status=?, step1_by=?, step1_at=NOW(), decision_note=?' . ($final ? ', step2_by=?, step2_at=NOW()' : '') . ' WHERE id=?')->execute($final ? [$new, $me, $note, $me, $lv['id']] : [$new, $me, $note, $lv['id']]);
            } elseif ($lv['status'] === 'disetujui_atasan' && $isHead) {
                $new = $ok ? 'disetujui' : 'ditolak';
                $pdo->prepare('UPDATE staff_leaves SET status=?, step2_by=?, step2_at=NOW(), decision_note=COALESCE(?, decision_note) WHERE id=?')->execute([$new, $me, $note, $lv['id']]);
            } else throw new RuntimeException('Pengajuan ini menunggu persetujuan pihak lain.');
            if ($new === 'disetujui') {
                $map = ['izin' => 'izin', 'sakit' => 'sakit', 'dinas' => 'dinas']; $st2 = $map[$lv['leave_type']] ?? 'cuti';
                $ins = $pdo->prepare("INSERT INTO staff_attendance (teacher_id, attendance_date, status, method, notes, recorded_by) VALUES (?,?,?,'manual',?,?) ON DUPLICATE KEY UPDATE status=VALUES(status), notes=VALUES(notes)");
                for ($d = new DateTime($lv['start_date']), $end = new DateTime($lv['end_date']); $d <= $end; $d->modify('+1 day')) if ((int)$d->format('N') < 7) $ins->execute([$lv['teacher_id'], $d->format('Y-m-d'), $st2, 'Pengajuan #' . $lv['id'], $me]);
            }
            if ($lv['user_id']) ap_notify($pdo, (int)$lv['user_id'], 'Pengajuan ' . ($leaveTypes[$lv['leave_type']] ?? 'izin') . ': ' . str_replace('_', ' ', $new), (string)$note, 'kepegawaian.php?tab=izin');
            ap_go('kepegawaian.php?tab=izin', 'Keputusan disimpan: ' . str_replace('_', ' ', $new) . '.');
        }
        if ($action === 'indicators_save') { ap_set($pdo, 'appraisal_indicators', trim((string)$_POST['indicators'])); ap_go('kepegawaian.php?tab=kinerja', 'Indikator disimpan.'); }
        if ($action === 'appraisal_save') {
            $scores = []; foreach ((array)($_POST['score'] ?? []) as $k => $v) $scores[mb_substr((string)$k, 0, 80)] = max(0, min(100, (float)$v));
            if (!$tid || !$scores) throw new RuntimeException('Pilih pegawai dan isi skor.');
            $pdo->prepare('INSERT INTO staff_appraisals (teacher_id, period_id, scores_json, total, notes, assessed_by) VALUES (?,?,?,?,?,?)')->execute([$tid, $period['id'] ?? null, json_encode($scores, JSON_UNESCAPED_UNICODE), round(array_sum($scores) / count($scores), 2), trim((string)$_POST['notes']) ?: null, $me]);
            ap_go('kepegawaian.php?tab=kinerja', 'Penilaian kinerja disimpan.');
        }
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $ex instanceof RuntimeException ? $ex->getMessage() : 'Gagal memproses: ' . $ex->getMessage();
    }
}

/* Kartu pegawai (QR untuk absensi D04) */
if ($tab === 'kartu' && $isAdmin) {
    $school = $pdo->query('SELECT * FROM school_settings WHERE id=1')->fetch() ?: [];
    $rows = $pdo->query("SELECT * FROM teachers WHERE status='aktif' ORDER BY full_name")->fetchAll(); ?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><title>Kartu Pegawai</title><link rel="stylesheet" href="<?=e(asset_url('assets/css/app.css'))?>"><link rel="stylesheet" href="<?=e(asset_url('assets/css/akademik-plus.css'))?>"><style>body{background:#fff;padding:10px}.wrap{display:flex;flex-wrap:wrap;gap:8mm}</style></head><body>
<div class="ap-noprint"><button class="btn primary" onclick="window.print()">Cetak</button><button class="btn" onclick="history.back()">Kembali</button></div><div class="wrap">
<?php foreach ($rows as $t): $tok = ap_card_token($pdo, 'teachers', (int)$t['id']); $ph = $t['user_id'] ? user_photo((int)$t['user_id']) : null; ?><div class="ap-idcard"><div class="h"><?php if (!empty($school['school_logo'])): ?><img src="<?=e($school['school_logo'])?>" alt=""><?php endif; ?><span>KARTU PEGAWAI · <?=e(strtoupper((string)($school['school_name'] ?? '')))?></span></div>
<div class="b"><div class="ph"><?php if ($ph): ?><img src="<?=e($ph)?>" alt=""><?php else: ?><?=e(mb_strtoupper(mb_substr($t['full_name'], 0, 1)))?><?php endif; ?></div><div class="d"><b><?=e($t['full_name'])?></b><?=e($t['position'] ?: $t['subject'] ?: '-')?><br>NIP: <?=e($t['nip'] ?: '-')?><br>NUPTK: <?=e($t['nuptk'] ?: '-')?></div><div class="qr"><div data-qr="<?=e(ap_abs_url('kartu-verify.php?t=' . $tok))?>" data-size="70"></div></div></div><div class="f">Pindai QR untuk absensi & verifikasi</div></div><?php endforeach; ?>
</div><?=qr_scripts()?></body></html><?php exit;
}

$teachers = $pdo->query("SELECT id, full_name AS name FROM teachers WHERE status='aktif' ORDER BY full_name")->fetchAll();
$tabs = ['dashboard' => 'Dashboard saya', 'izin' => 'Izin & cuti'];
if ($isAdmin) $tabs = ['data' => 'Data pegawai', 'riwayat' => 'Riwayat', 'beban' => 'Beban mengajar', 'absensi' => 'Absensi pegawai', 'izin' => 'Izin & cuti', 'kinerja' => 'Penilaian kinerja', 'dashboard' => 'Dashboard saya'];
if (!isset($tabs[$tab])) $tab = array_key_first($tabs);
$pendingLeaves = (int)$pdo->query("SELECT COUNT(*) FROM staff_leaves WHERE status IN ('diajukan','disetujui_atasan')")->fetchColumn();
if ($isAdmin && $pendingLeaves) $tabs['izin'] .= " ($pendingLeaves)";

ap_page_start('Kepegawaian', 'KEPEGAWAIAN ' . strtoupper(ap_term('guru')) . ' & STAF', 'Data pegawai, absensi, izin/cuti, beban mengajar, dan kinerja.');
echo ap_alerts($success, $error);
echo ap_tabs($tabs, $tab, 'kepegawaian.php');

if ($tab === 'dashboard'):
    $days = [1 => 'Senin','Selasa','Rabu','Kamis','Jumat','Sabtu','Minggu']; $today = $days[(int)date('N')];
    $name = $myT['full_name'] ?? (current_user()['name'] ?? '');
    $sched = $pdo->prepare('SELECT s.start_time, s.end_time, s.room, c.name AS class_name, sub.name AS subject_name FROM schedules s LEFT JOIN classes c ON c.id=s.class_id LEFT JOIN subjects sub ON sub.id=s.subject_id WHERE s.day_name=? AND s.teacher_name=? ORDER BY s.start_time'); $sched->execute([$today, $name]); $sched = $sched->fetchAll();
    $att = null; if ($myT) { $q = $pdo->prepare('SELECT * FROM staff_attendance WHERE teacher_id=? AND attendance_date=CURDATE()'); $q->execute([$myT['id']]); $att = $q->fetch(); }
    $jToday = $pdo->prepare('SELECT COUNT(*) FROM teaching_journals WHERE user_id=? AND journal_date=CURDATE()'); $jToday->execute([$me]); $jToday = (int)$jToday->fetchColumn();
    $classesTaught = $myT ? $pdo->prepare('SELECT DISTINCT c.name FROM curriculum cu JOIN classes c ON c.id=cu.class_id WHERE cu.teacher_id=? ORDER BY c.name') : null; if ($classesTaught) { $classesTaught->execute([$myT['id']]); $classesTaught = $classesTaught->fetchAll(PDO::FETCH_COLUMN); }
    $homeroom = $pdo->prepare('SELECT name FROM classes WHERE homeroom_teacher=?'); $homeroom->execute([$name]); $homeroom = $homeroom->fetchAll(PDO::FETCH_COLUMN);
    $toGrade = $pdo->prepare('SELECT a.title, a.class_name, COUNT(sb.id) AS n FROM assignments a JOIN assignment_submissions sb ON sb.assignment_id=a.id AND sb.score IS NULL WHERE a.created_by=? GROUP BY a.id, a.title, a.class_name ORDER BY a.id DESC LIMIT 5'); $toGrade->execute([$me]); $toGrade = $toGrade->fetchAll(); ?>
<div class="ap-kpis"><div class="ap-kpi"><span>Jadwal hari ini (<?=e($today)?>)</span><strong><?=count($sched)?> sesi</strong></div><div class="ap-kpi"><span>Jurnal hari ini</span><strong><?=$jToday?></strong><small><?=$jToday < count($sched) ? 'Belum lengkap' : 'Lengkap'?></small></div><div class="ap-kpi"><span>Kelas yang diampu</span><strong><?=count($classesTaught ?: [])?></strong><small><?=e(implode(', ', array_slice($classesTaught ?: [], 0, 4)))?></small></div><div class="ap-kpi"><span><?=e(ap_term('wali'))?></span><strong><?=e($homeroom ? implode(', ', $homeroom) : '-')?></strong></div></div>
<div class="ap-grid"><section class="panel"><div class="panel-heading"><div><h2>Absensi saya hari ini</h2><p class="muted">Batas terlambat <?=e(ap_setting('late_after'))?>. Bisa juga dengan memindai kartu pegawai.</p></div></div>
<?php if (!$myT): ?><p class="muted">Akun belum terhubung ke Data Guru & Staff.</p><?php else: ?><p>Masuk: <strong><?=e($att['check_in'] ?? '-')?></strong> · Pulang: <strong><?=e($att['check_out'] ?? '-')?></strong> · Status: <?=e($att['status'] ?? 'belum absen')?></p>
<form method="post" class="ap-actions"><?=ap_csrf_field()?><input type="hidden" name="action" value="self_checkin"><?php if (empty($att['check_in'])): ?><button class="btn primary" name="kind" value="masuk">Absen masuk</button><?php elseif (empty($att['check_out'])): ?><button class="btn" name="kind" value="pulang">Absen pulang</button><?php endif; ?></form><?php endif; ?></section>
<section class="panel"><div class="panel-heading"><div><h2>Jadwal mengajar hari ini</h2></div><a class="text-link" href="akademik.php?tab=jurnal">Isi jurnal</a></div>
<?php if (!$sched): ?><p class="muted">Tidak ada jadwal hari ini.</p><?php endif; ?><?php foreach ($sched as $s): ?><div class="announcement-row"><span class="announcement-dot"></span><div><strong><?=e(substr($s['start_time'], 0, 5))?>–<?=e(substr($s['end_time'], 0, 5))?> · <?=e($s['subject_name'])?></strong><p><?=e(ap_term('kelas'))?> <?=e($s['class_name'])?><?=$s['room'] ? ' · ' . e($s['room']) : ''?></p></div></div><?php endforeach; ?></section>
<section class="panel"><div class="panel-heading"><div><h2>Tugas perlu dinilai</h2></div><a class="text-link" href="tugas.php">Buka</a></div><?php if (!$toGrade): ?><p class="muted">Tidak ada.</p><?php endif; ?><?php foreach ($toGrade as $t): ?><div class="announcement-row"><span class="announcement-dot"></span><div><strong><?=e($t['title'])?></strong><p><?=e($t['class_name'])?> · <?=(int)$t['n']?> belum dinilai</p></div></div><?php endforeach; ?></section></div>

<?php elseif ($tab === 'data'):
    $rows = $pdo->query('SELECT t.*, u.username, u.role FROM teachers t LEFT JOIN users u ON u.id=t.user_id ORDER BY t.status, t.full_name')->fetchAll(); ?>
<section class="panel"><div class="panel-heading"><div><h2>Data kepegawaian</h2><p class="muted">Biodata, akun, dan status pegawai diubah di menu Data Guru & Staff. Di sini: NIP, NUPTK, nomor pegawai, jabatan.</p></div><a class="btn" target="_blank" href="kepegawaian.php?tab=kartu"><i class="fa-solid fa-id-badge"></i> Cetak kartu pegawai (QR)</a></div>
<div class="table-wrap"><table class="data-table ap-table-tight"><thead><tr><th>Nama</th><th>Role</th><th>NIP</th><th>NUPTK</th><th>No. pegawai</th><th>Jabatan</th><th>Status</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $t): ?><tr><form method="post"><?=ap_csrf_field()?><input type="hidden" name="action" value="staff_save"><input type="hidden" name="teacher_id" value="<?=(int)$t['id']?>"><td><?=e($t['full_name'])?></td><td><?=e($t['role'])?></td>
<td><input name="nip" value="<?=e($t['nip'])?>" style="width:150px"></td><td><input name="nuptk" value="<?=e($t['nuptk'])?>" style="width:140px"></td><td><input name="employee_no" value="<?=e($t['employee_no'])?>" style="width:90px"></td><td><input name="position" value="<?=e($t['position'])?>" placeholder="Guru Mapel / Waka Kurikulum"></td><td><?=e($t['status'])?></td><td><button class="btn tiny primary">Simpan</button></td></form></tr><?php endforeach; ?>
</tbody></table></div></section>

<?php elseif ($tab === 'riwayat'):
    $tid = (int)($_GET['teacher_id'] ?? ($teachers[0]['id'] ?? 0));
    $hist = $pdo->prepare('SELECT * FROM staff_history WHERE teacher_id=? ORDER BY history_type, year_start DESC'); $hist->execute([$tid]); $hist = $hist->fetchAll(); ?>
<form class="ap-filter" method="get"><input type="hidden" name="tab" value="riwayat"><label>Pegawai<select name="teacher_id" onchange="this.form.submit()"><?=ap_options($teachers, $tid)?></select></label></form>
<section class="panel form-panel"><form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="history_save"><input type="hidden" name="teacher_id" value="<?=$tid?>">
<label>Jenis<select name="history_type"><option value="jabatan">Jabatan</option><option value="pendidikan">Pendidikan</option><option value="pelatihan">Pelatihan/diklat</option><option value="sertifikasi">Sertifikasi</option></select></label><label>Jabatan / jenjang / nama pelatihan<input name="title" required></label><label>Instansi / kampus<input name="institution"></label><label>Tahun mulai<input type="number" name="year_start"></label><label>Tahun selesai<input type="number" name="year_end"></label><label>Catatan / no. SK<input name="notes"></label><div class="form-actions"><button class="btn primary">Tambah riwayat</button></div></form></section>
<section class="panel"><div class="table-wrap"><table class="data-table"><thead><tr><th>Jenis</th><th>Keterangan</th><th>Instansi</th><th>Tahun</th><th>Catatan</th><th></th></tr></thead><tbody>
<?php foreach ($hist as $h): ?><tr><td><span class="ap-pill info"><?=e($h['history_type'])?></span></td><td><?=e($h['title'])?></td><td><?=e($h['institution'])?></td><td><?=e($h['year_start'])?>–<?=e($h['year_end'] ?: 'sekarang')?></td><td><?=e($h['notes'])?></td><td><form method="post" class="inline-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="history_delete"><input type="hidden" name="teacher_id" value="<?=$tid?>"><input type="hidden" name="id" value="<?=(int)$h['id']?>"><button class="btn tiny danger-btn">Hapus</button></form></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$hist): ?><div class="empty-state"><strong>Belum ada riwayat</strong></div><?php endif; ?></section>

<?php elseif ($tab === 'beban'):
    $rows = $pdo->query("SELECT t.full_name, (SELECT COUNT(*) FROM schedules s WHERE s.teacher_name=t.full_name) AS sesi, (SELECT COALESCE(SUM(TIME_TO_SEC(TIMEDIFF(s.end_time, s.start_time)))/60,0) FROM schedules s WHERE s.teacher_name=t.full_name) AS menit, (SELECT COUNT(DISTINCT s.class_id) FROM schedules s WHERE s.teacher_name=t.full_name) AS kelas, (SELECT COALESCE(SUM(cu.hours_per_week),0) FROM curriculum cu WHERE cu.teacher_id=t.id) AS jp FROM teachers t WHERE t.status='aktif' ORDER BY jp DESC, menit DESC")->fetchAll();
    $jpMin = 40; ?>
<section class="panel"><div class="panel-heading"><div><h2>Beban mengajar per minggu</h2><p class="muted">JP kurikulum = jam yang ditetapkan di Akademik > Kurikulum. Jam terjadwal dihitung dari Jadwal Pelajaran (nama guru harus sama dengan Data Guru).</p></div><a class="btn" href="laporan.php?tab=susun&source=beban">Ekspor</a></div>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Guru</th><th>JP kurikulum</th><th>Sesi terjadwal</th><th>Jam terjadwal</th><th>Jumlah kelas</th><th>Keterangan</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><td><?=e($r['full_name'])?></td><td><strong><?=(int)$r['jp']?></strong></td><td><?=(int)$r['sesi']?></td><td><?=e(round($r['menit'] / 60, 1))?> jam</td><td><?=(int)$r['kelas']?></td><td><?=(int)$r['jp'] >= 24 ? '<span class="ap-pill ok">≥ 24 JP</span>' : ((int)$r['jp'] > 0 ? '<span class="ap-pill warn">&lt; 24 JP</span>' : '<span class="ap-pill">Belum diplot</span>')?></td></tr><?php endforeach; ?>
</tbody></table></div></section>

<?php elseif ($tab === 'absensi'):
    $date = (string)($_GET['date'] ?? date('Y-m-d'));
    $rows = $pdo->prepare("SELECT t.id, t.full_name, a.check_in, a.check_out, a.status, a.method, a.notes FROM teachers t LEFT JOIN staff_attendance a ON a.teacher_id=t.id AND a.attendance_date=? WHERE t.status='aktif' ORDER BY t.full_name"); $rows->execute([$date]); $rows = $rows->fetchAll();
    $month = substr($date, 0, 7);
    $rec = $pdo->prepare("SELECT t.full_name, SUM(a.status IN ('hadir','terlambat')) h, SUM(a.status='terlambat') tl, SUM(a.status IN ('izin','sakit','cuti','dinas')) iz, SUM(a.status='alpa') al FROM teachers t LEFT JOIN staff_attendance a ON a.teacher_id=t.id AND DATE_FORMAT(a.attendance_date,'%Y-%m')=? WHERE t.status='aktif' GROUP BY t.id, t.full_name ORDER BY t.full_name"); $rec->execute([$month]); $rec = $rec->fetchAll(); ?>
<form class="ap-filter" method="get"><input type="hidden" name="tab" value="absensi"><label>Tanggal<input type="date" name="date" value="<?=e($date)?>"></label><button class="btn primary">Tampilkan</button><a class="btn" href="absensi_qr.php?mode=guru"><i class="fa-solid fa-qrcode"></i> Pindai kartu pegawai</a></form>
<section class="panel"><form method="post"><?=ap_csrf_field()?><input type="hidden" name="action" value="att_save"><input type="hidden" name="date" value="<?=e($date)?>">
<div class="table-wrap"><table class="data-table ap-table-tight"><thead><tr><th>Nama</th><th>Masuk</th><th>Pulang</th><th>Cara</th><th>Status</th><th>Jam (manual)</th><th>Catatan</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><td><?=e($r['full_name'])?></td><td><?=e($r['check_in'] ?? '-')?></td><td><?=e($r['check_out'] ?? '-')?></td><td><?=e($r['method'] ?? '-')?></td><td><select name="status[<?=(int)$r['id']?>]"><option value="">-</option><?php foreach (['hadir','terlambat','izin','sakit','cuti','dinas','alpa'] as $s): ?><option <?=$r['status'] === $s ? 'selected' : ''?>><?=$s?></option><?php endforeach; ?></select></td><td><input type="time" name="time[<?=(int)$r['id']?>]"></td><td><input name="note[<?=(int)$r['id']?>]" value="<?=e($r['notes'])?>"></td></tr><?php endforeach; ?>
</tbody></table></div><div class="form-actions" style="margin-top:12px"><button class="btn primary">Simpan absensi</button></div></form></section>
<section class="panel"><div class="panel-heading"><div><h2>Rekap bulan <?=e($month)?></h2></div></div><div class="table-wrap"><table class="data-table"><thead><tr><th>Nama</th><th>Hadir</th><th>Terlambat</th><th>Izin/sakit/cuti/dinas</th><th>Alpa</th></tr></thead><tbody><?php foreach ($rec as $r): ?><tr><td><?=e($r['full_name'])?></td><td><?=(int)$r['h']?></td><td><?=(int)$r['tl']?></td><td><?=(int)$r['iz']?></td><td><?=(int)$r['al']?></td></tr><?php endforeach; ?></tbody></table></div></section>

<?php elseif ($tab === 'izin'):
    $where = $isAdmin ? '1=1' : 'l.teacher_id=' . (int)($myT['id'] ?? 0);
    $rows = $pdo->query("SELECT l.*, t.full_name, u1.name AS s1, u2.name AS s2 FROM staff_leaves l JOIN teachers t ON t.id=l.teacher_id LEFT JOIN users u1 ON u1.id=l.step1_by LEFT JOIN users u2 ON u2.id=l.step2_by WHERE $where ORDER BY (l.status IN ('diajukan','disetujui_atasan')) DESC, l.id DESC LIMIT 200")->fetchAll(); ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Ajukan izin / cuti</h2><p class="muted">Alur: diajukan → disetujui admin TU/atasan → disetujui kepala sekolah. Setelah disetujui, absensi tanggal tersebut terisi otomatis.</p></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="leave_submit"><label>Jenis<select name="leave_type"><?php foreach ($leaveTypes as $k => $v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach; ?></select></label><label>Mulai<input type="date" name="start_date" required></label><label>Selesai<input type="date" name="end_date" required></label><label>Alasan<input name="reason" required></label><div class="form-actions"><button class="btn primary">Kirim</button></div></form></section>
<section class="panel"><div class="table-wrap"><table class="data-table"><thead><tr><th>Pegawai</th><th>Jenis</th><th>Tanggal</th><th>Alasan</th><th>Status</th><th>Tahap 1</th><th>Tahap 2</th><?php if ($isAdmin): ?><th>Keputusan</th><?php endif; ?></tr></thead><tbody>
<?php foreach ($rows as $r): $canAct = ($r['status'] === 'diajukan' && $isAdmin) || ($r['status'] === 'disetujui_atasan' && $isHead); ?><tr><td><?=e($r['full_name'])?></td><td><?=e($leaveTypes[$r['leave_type']] ?? $r['leave_type'])?></td><td><?=e(ap_date($r['start_date']))?> – <?=e(ap_date($r['end_date']))?></td><td><?=e($r['reason'])?></td>
<td><span class="ap-pill <?=['diajukan' => 'warn', 'disetujui_atasan' => 'info', 'disetujui' => 'ok', 'ditolak' => 'bad'][$r['status']]?>"><?=e(str_replace('_', ' ', $r['status']))?></span><?php if ($r['decision_note']): ?><br><small><?=e($r['decision_note'])?></small><?php endif; ?></td><td><?=e($r['s1'] ?: '-')?></td><td><?=e($r['s2'] ?: '-')?></td>
<?php if ($isAdmin): ?><td><?php if ($canAct): ?><form method="post" class="inline-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="leave_decide"><input type="hidden" name="id" value="<?=(int)$r['id']?>"><input name="note" placeholder="Catatan" style="width:110px"><?php if ($isHead && $r['status'] === 'diajukan'): ?><label class="ap-pill"><input type="checkbox" name="final" value="1" checked> final</label><?php endif; ?><button class="btn tiny primary" name="decision" value="ok">Setujui</button><button class="btn tiny danger-btn" name="decision" value="no">Tolak</button></form><?php endif; ?></td><?php endif; ?></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$rows): ?><div class="empty-state"><strong>Belum ada pengajuan</strong></div><?php endif; ?></section>

<?php elseif ($tab === 'kinerja'):
    $inds = array_values(array_filter(array_map('trim', explode("\n", ap_setting('appraisal_indicators')))));
    $rows = $pdo->query('SELECT a.*, t.full_name, u.name AS by_name FROM staff_appraisals a JOIN teachers t ON t.id=a.teacher_id LEFT JOIN users u ON u.id=a.assessed_by ORDER BY a.id DESC LIMIT 100')->fetchAll(); ?>
<div class="ap-grid"><section class="panel form-panel"><div class="panel-heading"><div><h2>Nilai kinerja pegawai</h2><p class="muted">Skor 0-100 per indikator, periode <?=e(ap_period_label($period))?>.</p></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="appraisal_save"><label class="span-2">Pegawai<select name="teacher_id" required><?=ap_options($teachers, '', 'id', 'name', 'Pilih')?></select></label>
<?php foreach ($inds as $i): ?><label><?=e($i)?><input type="number" name="score[<?=e($i)?>]" min="0" max="100" required></label><?php endforeach; ?><label class="span-2">Catatan & rekomendasi<textarea name="notes" rows="2"></textarea></label><div class="form-actions"><button class="btn primary">Simpan</button></div></form></section>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Indikator penilaian</h2><p class="muted">Satu indikator per baris, sesuaikan dengan kebijakan lembaga.</p></div></div><form method="post"><?=ap_csrf_field()?><input type="hidden" name="action" value="indicators_save"><textarea name="indicators" rows="8" style="width:100%"><?=e(implode("\n", $inds))?></textarea><button class="btn primary" style="margin-top:8px">Simpan indikator</button></form></section></div>
<section class="panel"><div class="table-wrap"><table class="data-table"><thead><tr><th>Tanggal</th><th>Pegawai</th><th>Rincian</th><th>Rata-rata</th><th>Penilai</th><th>Catatan</th></tr></thead><tbody>
<?php foreach ($rows as $r): $sc = json_decode((string)$r['scores_json'], true) ?: []; ?><tr><td><?=e(ap_date($r['created_at']))?></td><td><?=e($r['full_name'])?></td><td><small><?=e(implode(' · ', array_map(fn($k, $v) => "$k $v", array_keys($sc), $sc)))?></small></td><td><strong><?=e($r['total'])?></strong></td><td><?=e($r['by_name'])?></td><td><?=e($r['notes'])?></td></tr><?php endforeach; ?>
</tbody></table></div></section>
<?php endif;
ap_page_end();
