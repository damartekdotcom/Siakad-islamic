<?php
// Akademik & Nilai: periode (A01/H03), kurikulum & ruang (A03-A05, A09-A10), jadwal otomatis & bentrok (A07-A08),
// bobot & KKM (A11/A14/I06), input nilai (A12), rekap & peringkat (A13/G08), rapor (A15/E04, C13),
// jurnal mengajar + absensi per mapel (A16/E05), dokumen RPP (A17), kenaikan kelas & kelulusan (A18).
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/jadwal-otomatis.php';
require_role(['super_admin','admin_tu','operator','guru','siswa','orang_tua']);
require_feature_access('akademik');

$role = current_user()['role'] ?? '';
$isAdmin = has_role(AP_ADMIN_ROLES);
$isStaff = has_role(AP_STAFF_ROLES);
$isFamily = has_role(['siswa','orang_tua']);
$me = (int)current_user()['id'];
$myTeacher = ap_teacher_for_user($pdo);
$tab = (string)($_GET['tab'] ?? ($isFamily ? 'nilai_saya' : ($isAdmin ? 'periode' : 'nilai')));
$error = ''; $success = ap_flash();
$period = ap_selected_period($pdo);
$periodId = (int)($period['id'] ?? 0);

/** Guru hanya boleh mengelola mapel yang diampunya (bila kurikulum sudah menetapkan guru). */
function ak_can_teach(PDO $pdo, int $classId, int $subjectId): bool {
    if (has_role(AP_ADMIN_ROLES)) return true;
    $t = ap_teacher_for_user($pdo); if (!$t) return false;
    $st = $pdo->prepare('SELECT teacher_id FROM curriculum WHERE class_id=? AND subject_id=?'); $st->execute([$classId, $subjectId]); $tid = $st->fetchColumn();
    return $tid === false || $tid === null || (int)$tid === (int)$t['id'];
}

/* ---------------- Unduh dokumen ---------------- */
if (($_GET['download'] ?? '') === 'doc') {
    if (!$isStaff) { http_response_code(403); exit('Tidak diizinkan.'); }
    $st = $pdo->prepare('SELECT file_path, file_name FROM teaching_docs WHERE id=?'); $st->execute([(int)($_GET['id'] ?? 0)]); $d = $st->fetch();
    if (!$d || !$d['file_path']) { http_response_code(404); exit('Berkas tidak ditemukan.'); }
    ap_send_file($d['file_path'], $d['file_name']);
}

/* ---------------- Ekspor CSV rekap ---------------- */
if (($_GET['export'] ?? '') === 'rekap' && $isStaff) {
    $classId = (int)($_GET['class_id'] ?? 0);
    $subs = ap_subjects($pdo); $scores = ap_class_scores($pdo, $periodId, $classId); $rows = [];
    foreach (ap_students_in_class($pdo, $classId) as $s) {
        $line = [$s['nisn'], $s['full_name']]; $vals = [];
        foreach ($subs as $sub) { $f = $scores[(int)$s['id']][(int)$sub['id']]['final'] ?? null; $line[] = $f; if ($f !== null) $vals[] = $f; }
        $line[] = $vals ? round(array_sum($vals) / count($vals), 2) : null; $rows[] = $line;
    }
    ap_csv('rekap-nilai-' . $classId . '-' . ap_period_label($period), array_merge(['NISN', 'Nama'], array_column($subs, 'name'), ['Rata-rata']), $rows);
}

/* ---------------- Aksi ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        $adminOnly = ['period_save','period_activate','period_close','curriculum_save','curriculum_delete','class_meta','subject_meta','room_save','room_delete','weights_save','generate_schedule','promote'];
        if (in_array($action, $adminOnly, true) && !$isAdmin) throw new RuntimeException('Hanya admin/operator yang dapat melakukan aksi ini.');
        if ($action === 'period_save') {
            $year = trim((string)($_POST['academic_year'] ?? '')); $sem = $_POST['semester'] === 'Genap' ? 'Genap' : 'Ganjil';
            if (!preg_match('#^\d{4}/\d{4}$#', $year)) throw new RuntimeException('Format tahun ajaran: 2026/2027.');
            $pdo->prepare('INSERT INTO academic_periods (academic_year, semester, start_date, end_date) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE start_date=VALUES(start_date), end_date=VALUES(end_date)')
                ->execute([$year, $sem, ($_POST['start_date'] ?? '') ?: null, ($_POST['end_date'] ?? '') ?: null]);
            audit_log($pdo, 'period_saved', $year . ' ' . $sem); ap_go('akademik.php?tab=periode', 'Periode disimpan.');
        }
        if ($action === 'period_activate') {
            $pdo->exec('UPDATE academic_periods SET is_active=0');
            $pdo->prepare('UPDATE academic_periods SET is_active=1, is_closed=0 WHERE id=?')->execute([(int)$_POST['id']]);
            audit_log($pdo, 'period_activated', 'id=' . (int)$_POST['id']); ap_go('akademik.php?tab=periode', 'Periode aktif diganti. Input nilai dan jurnal memakai periode ini.');
        }
        if ($action === 'period_close') {
            $pdo->prepare('UPDATE academic_periods SET is_closed=1-is_closed WHERE id=?')->execute([(int)$_POST['id']]);
            ap_go('akademik.php?tab=periode', 'Status buka/tutup periode diperbarui. Periode tertutup tidak bisa diubah nilainya.');
        }
        if ($action === 'curriculum_save') {
            $cid = (int)$_POST['class_id']; $sid = (int)$_POST['subject_id'];
            if (!$cid || !$sid) throw new RuntimeException('Pilih kelas dan mata pelajaran.');
            $kkm = trim((string)($_POST['kkm'] ?? ''));
            $pdo->prepare('INSERT INTO curriculum (class_id, subject_id, teacher_id, hours_per_week, kkm) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE teacher_id=VALUES(teacher_id), hours_per_week=VALUES(hours_per_week), kkm=VALUES(kkm)')
                ->execute([$cid, $sid, ((int)($_POST['teacher_id'] ?? 0)) ?: null, max(1, min(20, (int)($_POST['hours_per_week'] ?? 2))), $kkm === '' ? null : max(0, min(100, (float)$kkm))]);
            if (!empty($_POST['copy_to_level'])) {
                // Salin ke semua kelas dengan tingkat yang sama (mis. semua kelas 7).
                $lv = $pdo->prepare('SELECT grade_level FROM classes WHERE id=?'); $lv->execute([$cid]); $level = (string)$lv->fetchColumn();
                if ($level !== '') {
                    $others = $pdo->prepare('SELECT id FROM classes WHERE grade_level=? AND id<>?'); $others->execute([$level, $cid]);
                    $ins = $pdo->prepare('INSERT IGNORE INTO curriculum (class_id, subject_id, hours_per_week, kkm) VALUES (?,?,?,?)');
                    foreach ($others->fetchAll(PDO::FETCH_COLUMN) as $o) $ins->execute([(int)$o, $sid, max(1, (int)$_POST['hours_per_week']), $kkm === '' ? null : (float)$kkm]);
                }
            }
            ap_go('akademik.php?tab=kurikulum&class_id=' . $cid, 'Struktur kurikulum disimpan.');
        }
        if ($action === 'curriculum_delete') {
            $pdo->prepare('DELETE FROM curriculum WHERE id=?')->execute([(int)$_POST['id']]);
            ap_go('akademik.php?tab=kurikulum&class_id=' . (int)$_POST['class_id'], 'Mapel dihapus dari kurikulum kelas.');
        }
        if ($action === 'class_meta') {
            $pdo->prepare('UPDATE classes SET grade_level=?, capacity=? WHERE id=?')->execute([trim((string)$_POST['grade_level']) ?: null, ((int)$_POST['capacity']) ?: null, (int)$_POST['class_id']]);
            ap_go('akademik.php?tab=kurikulum&class_id=' . (int)$_POST['class_id'], 'Tingkat & kapasitas kelas disimpan.');
        }
        if ($action === 'subject_meta') {
            $pdo->prepare('UPDATE subjects SET category=?, hours_per_week=? WHERE id=?')->execute([trim((string)$_POST['category']) ?: null, ((int)$_POST['hours_per_week']) ?: null, (int)$_POST['subject_id']]);
            ap_go('akademik.php?tab=kurikulum', 'Kategori & jam mapel disimpan.');
        }
        if ($action === 'room_save') {
            $name = trim((string)$_POST['name']); if ($name === '') throw new RuntimeException('Nama ruang wajib diisi.');
            $id = (int)($_POST['id'] ?? 0);
            if ($id) $pdo->prepare('UPDATE rooms SET name=?, room_type=?, capacity=?, notes=?, is_active=? WHERE id=?')->execute([$name, trim((string)$_POST['room_type']) ?: null, ((int)$_POST['capacity']) ?: null, trim((string)$_POST['notes']) ?: null, empty($_POST['is_active']) ? 0 : 1, $id]);
            else $pdo->prepare('INSERT INTO rooms (name, room_type, capacity, notes) VALUES (?,?,?,?)')->execute([$name, trim((string)$_POST['room_type']) ?: null, ((int)$_POST['capacity']) ?: null, trim((string)$_POST['notes']) ?: null]);
            ap_go('akademik.php?tab=ruang', 'Ruang disimpan.');
        }
        if ($action === 'room_delete') { $pdo->prepare('DELETE FROM rooms WHERE id=?')->execute([(int)$_POST['id']]); ap_go('akademik.php?tab=ruang', 'Ruang dihapus.'); }
        if ($action === 'weights_save') {
            $sum = 0;
            foreach (array_keys(AP_GRADE_KINDS) as $k) { $v = max(0, min(100, (int)($_POST['w_' . $k] ?? 0))); $sum += $v; ap_set($pdo, 'w_' . $k, (string)$v); }
            if ($sum <= 0) throw new RuntimeException('Minimal satu bobot harus lebih dari 0.');
            ap_set($pdo, 'kkm', (string)max(0, min(100, (float)$_POST['kkm'])));
            ap_set($pdo, 'rounding', (string)max(0, min(2, (int)$_POST['rounding'])));
            $pred = preg_replace('/\s+/', '', (string)$_POST['predicates']);
            if (!preg_match('/^([A-Za-z+\-]{1,3}:\d{1,3}(\.\d+)?,?)+$/', $pred)) throw new RuntimeException('Format predikat: A:90,B:80,C:70,D:0');
            ap_set($pdo, 'predicates', rtrim($pred, ','));
            ap_set($pdo, 'block_report_arrears', empty($_POST['block_report_arrears']) ? '0' : '1');
            ap_set($pdo, 'report_footer', mb_substr(trim((string)$_POST['report_footer']), 0, 500));
            foreach (['siswa','kelas','wali','rapor','guru'] as $t) ap_set($pdo, 'term_' . $t, mb_substr(trim((string)($_POST['term_' . $t] ?? '')), 0, 40));
            audit_log($pdo, 'grade_weights_saved', 'total=' . $sum); ap_go('akademik.php?tab=bobot', 'Pengaturan penilaian disimpan.' . ($sum !== 100 ? ' Catatan: total bobot ' . $sum . '%, nilai akhir dihitung proporsional.' : ''));
        }
        if ($action === 'grades_save') {
            $cid = (int)$_POST['class_id']; $sid = (int)$_POST['subject_id'];
            if (!$period || (int)$period['is_closed']) throw new RuntimeException('Periode tertutup. Buka periode dulu di tab Periode.');
            if (!ak_can_teach($pdo, $cid, $sid)) throw new RuntimeException('Anda bukan guru pengampu mapel ini di kelas tersebut.');
            $valid = array_column(ap_students_in_class($pdo, $cid), 'id');
            $up = $pdo->prepare('INSERT INTO grade_scores (period_id, student_id, subject_id, kind, seq, score, entered_by) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE score=VALUES(score), entered_by=VALUES(entered_by)');
            $del = $pdo->prepare('DELETE FROM grade_scores WHERE period_id=? AND student_id=? AND subject_id=? AND kind=? AND seq=?');
            $pdo->beginTransaction(); $n = 0;
            foreach ((array)($_POST['score'] ?? []) as $stuId => $kinds) {
                if (!in_array((int)$stuId, array_map('intval', $valid), true)) continue;
                foreach ((array)$kinds as $kind => $seqs) {
                    if (!isset(AP_GRADE_KINDS[$kind])) continue;
                    foreach ((array)$seqs as $seq => $val) {
                        $val = str_replace(',', '.', trim((string)$val)); $seq = max(1, min(30, (int)$seq));
                        if ($val === '') { $del->execute([$periodId, (int)$stuId, $sid, $kind, $seq]); continue; }
                        if (!is_numeric($val) || $val < 0 || $val > 100) throw new RuntimeException('Nilai harus angka 0-100.');
                        $up->execute([$periodId, (int)$stuId, $sid, $kind, $seq, (float)$val, $me]); $n++;
                    }
                }
            }
            $pdo->commit(); audit_log($pdo, 'grades_saved', "class=$cid subject=$sid period=$periodId n=$n");
            ap_go("akademik.php?tab=nilai&class_id=$cid&subject_id=$sid&period=$periodId&cols=" . (int)($_POST['cols'] ?? 3), "Nilai tersimpan ($n isian).");
        }
        if ($action === 'note_save') {
            $sid = (int)$_POST['student_id'];
            $pdo->prepare('INSERT INTO report_notes (period_id, student_id, homeroom_note, decision) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE homeroom_note=VALUES(homeroom_note), decision=VALUES(decision)')
                ->execute([$periodId, $sid, trim((string)$_POST['homeroom_note']) ?: null, trim((string)$_POST['decision']) ?: null]);
            ap_go("akademik.php?tab=rapor&student_id=$sid&period=$periodId", 'Catatan wali kelas disimpan.');
        }
        if ($action === 'journal_save') {
            $cid = (int)$_POST['class_id']; $sid = (int)$_POST['subject_id']; $date = (string)$_POST['journal_date'];
            if (!$cid || !$sid || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) throw new RuntimeException('Lengkapi tanggal, kelas, dan mapel.');
            if (!ak_can_teach($pdo, $cid, $sid)) throw new RuntimeException('Anda bukan guru pengampu mapel ini.');
            $topic = trim((string)$_POST['topic']); if ($topic === '') throw new RuntimeException('Materi/topik wajib diisi.');
            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO teaching_journals (period_id, journal_date, class_id, subject_id, user_id, meeting_no, topic, notes) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$periodId ?: null, $date, $cid, $sid, $me, ((int)$_POST['meeting_no']) ?: null, $topic, trim((string)$_POST['notes']) ?: null]);
            $jid = (int)$pdo->lastInsertId(); $abs = 0;
            $ins = $pdo->prepare('INSERT INTO journal_absences (journal_id, student_id, status) VALUES (?,?,?)');
            foreach ((array)($_POST['absent'] ?? []) as $stu => $status) {
                if (in_array($status, ['izin','sakit','alpa','terlambat'], true)) { $ins->execute([$jid, (int)$stu, $status]); $abs++; }
            }
            $pdo->commit(); ap_go('akademik.php?tab=jurnal', "Jurnal mengajar tersimpan ($abs siswa tidak hadir/terlambat).");
        }
        if ($action === 'journal_delete') {
            $st = $pdo->prepare('SELECT user_id FROM teaching_journals WHERE id=?'); $st->execute([(int)$_POST['id']]); $owner = (int)$st->fetchColumn();
            if (!$isAdmin && $owner !== $me) throw new RuntimeException('Hanya pembuat jurnal yang dapat menghapus.');
            $pdo->prepare('DELETE FROM journal_absences WHERE journal_id=?')->execute([(int)$_POST['id']]);
            $pdo->prepare('DELETE FROM teaching_journals WHERE id=?')->execute([(int)$_POST['id']]);
            ap_go('akademik.php?tab=jurnal', 'Jurnal dihapus.');
        }
        if ($action === 'doc_save') {
            if (!$isStaff) throw new RuntimeException('Tidak diizinkan.');
            $title = trim((string)$_POST['title']); if ($title === '') throw new RuntimeException('Judul dokumen wajib diisi.');
            $link = trim((string)($_POST['link_url'] ?? '')); if ($link !== '' && !filter_var($link, FILTER_VALIDATE_URL)) throw new RuntimeException('Tautan harus URL lengkap.');
            $file = [null, null, null];
            if (!empty($_FILES['doc_file']) && $_FILES['doc_file']['error'] !== UPLOAD_ERR_NO_FILE) $file = ap_store_upload($_FILES['doc_file'], 'docs', AP_DOC_MIMES, 15);
            if (!$file[0] && $link === '') throw new RuntimeException('Unggah berkas atau isi tautan.');
            $type = in_array($_POST['doc_type'] ?? '', ['Silabus','RPP','Modul Ajar','ATP','Prota/Prosem','Lainnya'], true) ? $_POST['doc_type'] : 'RPP';
            $pdo->prepare('INSERT INTO teaching_docs (subject_id, class_id, doc_type, title, file_path, file_name, link_url, uploaded_by) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([((int)$_POST['subject_id']) ?: null, ((int)$_POST['class_id']) ?: null, $type, $title, $file[0], $file[2], $link ?: null, $me]);
            ap_go('akademik.php?tab=dokumen', 'Dokumen tersimpan.');
        }
        if ($action === 'doc_delete') {
            $st = $pdo->prepare('SELECT uploaded_by, file_path FROM teaching_docs WHERE id=?'); $st->execute([(int)$_POST['id']]); $d = $st->fetch();
            if ($d && ($isAdmin || (int)$d['uploaded_by'] === $me)) { ap_delete_file($d['file_path']); $pdo->prepare('DELETE FROM teaching_docs WHERE id=?')->execute([(int)$_POST['id']]); }
            ap_go('akademik.php?tab=dokumen', 'Dokumen dihapus.');
        }
        if ($action === 'generate_schedule') {
            $classIds = array_map('intval', (array)($_POST['class_ids'] ?? []));
            if (!$classIds) throw new RuntimeException('Pilih minimal satu kelas.');
            $cfg = ['days' => array_values(array_intersect(AP_DAYS, (array)($_POST['days'] ?? []))), 'start' => (string)$_POST['start'], 'minutes' => max(20, min(90, (int)$_POST['minutes'])),
                'per_day' => max(1, min(14, (int)$_POST['per_day'])), 'breaks' => array_map('intval', array_filter(explode(',', (string)$_POST['breaks']))), 'break_minutes' => max(0, min(90, (int)$_POST['break_minutes']))];
            if (!$cfg['days'] || !preg_match('/^\d{2}:\d{2}$/', $cfg['start'])) throw new RuntimeException('Lengkapi hari dan jam mulai.');
            [$rows, $notes] = ap_generate_schedule($pdo, $classIds, $cfg);
            if (!$rows) throw new RuntimeException('Tidak ada jadwal yang disusun. Isi dulu kurikulum (mapel, jam/minggu, guru) untuk kelas tersebut.');
            $pdo->beginTransaction();
            $in = implode(',', $classIds);
            $pdo->exec("DELETE FROM schedules WHERE class_id IN ($in)");
            $ins = $pdo->prepare('INSERT INTO schedules (class_id, subject_id, teacher_name, day_name, start_time, end_time) VALUES (?,?,?,?,?,?)');
            foreach ($rows as $r) $ins->execute([$r['class_id'], $r['subject_id'], $r['teacher_name'] ?: '-', $r['day_name'], $r['start_time'], $r['end_time']]);
            $pdo->commit(); audit_log($pdo, 'schedule_generated', 'classes=' . $in . ' rows=' . count($rows));
            ap_go('akademik.php?tab=jadwal', 'Jadwal disusun: ' . count($rows) . ' sesi untuk ' . count($classIds) . ' kelas.' . ($notes ? ' Perhatian: ' . implode(' ', $notes) : ' Semua jam muat.'));
        }
        if ($action === 'promote') {
            $from = (int)$_POST['from_class']; $to = (int)($_POST['to_class'] ?? 0); $date = date('Y-m-d');
            $fromName = $pdo->prepare('SELECT name FROM classes WHERE id=?'); $fromName->execute([$from]); $fromName = (string)$fromName->fetchColumn();
            $toName = ''; if ($to) { $q = $pdo->prepare('SELECT name FROM classes WHERE id=?'); $q->execute([$to]); $toName = (string)$q->fetchColumn(); }
            $hist = $pdo->prepare('INSERT INTO student_history (student_id, event_type, from_class, to_class, event_date, notes, created_by) VALUES (?,?,?,?,?,?,?)');
            $pdo->beginTransaction(); $c = ['naik' => 0, 'tinggal' => 0, 'lulus' => 0];
            foreach ((array)($_POST['decision'] ?? []) as $sid => $dec) {
                $sid = (int)$sid;
                if ($dec === 'naik') { if (!$to) throw new RuntimeException('Pilih kelas tujuan untuk siswa yang naik kelas.'); $pdo->prepare('UPDATE students SET class_id=? WHERE id=? AND class_id=?')->execute([$to, $sid, $from]); $hist->execute([$sid, 'naik_kelas', $fromName, $toName, $date, ap_period_label($period), $me]); $c['naik']++; }
                elseif ($dec === 'lulus') { $pdo->prepare("UPDATE students SET status='lulus' WHERE id=? AND class_id=?")->execute([$sid, $from]); $hist->execute([$sid, 'lulus', $fromName, null, $date, ap_period_label($period), $me]); $pdo->prepare('INSERT IGNORE INTO alumni_tracer (student_id, graduation_year) VALUES (?,?)')->execute([$sid, (int)date('Y')]); $c['lulus']++; }
                elseif ($dec === 'tinggal') { $hist->execute([$sid, 'tinggal_kelas', $fromName, $fromName, $date, ap_period_label($period), $me]); $c['tinggal']++; }
            }
            $pdo->commit(); audit_log($pdo, 'promotion', json_encode($c));
            ap_go('akademik.php?tab=kenaikan&from_class=' . $from, "Proses selesai: {$c['naik']} naik kelas, {$c['tinggal']} tinggal kelas, {$c['lulus']} lulus.");
        }
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $ex instanceof RuntimeException ? $ex->getMessage() : 'Gagal memproses: ' . $ex->getMessage();
    }
}

/* ---------------- Rapor cetak (halaman sendiri) ---------------- */
if ($tab === 'rapor' && isset($_GET['print'])) {
    $sid = (int)($_GET['student_id'] ?? 0);
    if (!ap_can_see_student($pdo, $sid)) { http_response_code(403); exit('Tidak diizinkan.'); }
    if ($isFamily && ap_setting('block_report_arrears') === '1' && ap_student_arrears($pdo, $sid) > 0) { http_response_code(402); exit('Rapor belum dapat diunduh karena masih ada tagihan yang jatuh tempo. Silakan hubungi bagian keuangan sekolah.'); }
    require __DIR__ . '/includes/rapor-print.php';
    exit;
}

/* ---------------- Data untuk tampilan ---------------- */
$classes = ap_classes($pdo); $subjects = ap_subjects($pdo);
$tabs = [];
if ($isAdmin) $tabs += ['periode' => 'Periode', 'kurikulum' => 'Kurikulum', 'ruang' => 'Ruang', 'jadwal' => 'Jadwal otomatis', 'bobot' => 'Bobot & istilah'];
if ($isStaff) $tabs += ['nilai' => 'Input nilai', 'rekap' => 'Rekap & peringkat', 'rapor' => ap_term('rapor'), 'jurnal' => 'Jurnal mengajar', 'dokumen' => 'Silabus/RPP'];
if ($isAdmin) $tabs += ['kenaikan' => 'Kenaikan & kelulusan'];
if ($isFamily) $tabs += ['nilai_saya' => 'Nilai', 'rapor' => ap_term('rapor'), 'absen_mapel' => 'Absensi per mapel'];
if (!isset($tabs[$tab])) $tab = array_key_first($tabs);
$periodSelect = function () use ($pdo, $periodId) { return '<label>Periode<select name="period">' . ap_options(array_map(fn($p) => ['id' => $p['id'], 'name' => ap_period_label($p) . ($p['is_active'] ? ' (aktif)' : '')], ap_periods($pdo)), $periodId) . '</select></label>'; };

ap_page_start('Akademik & Nilai', 'AKADEMIK · ' . strtoupper(ap_period_label($period)), 'Periode, kurikulum, penilaian, ' . strtolower(ap_term('rapor')) . ', dan jurnal mengajar.');
echo ap_alerts($success, $error);
echo ap_tabs($tabs, $tab, 'akademik.php');

/* ===== Periode ===== */
if ($tab === 'periode'): $periods = ap_periods($pdo); ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Tambah / ubah periode</h2><p class="muted">Satu periode = satu semester dalam tahun ajaran. Data nilai, jurnal, dan rapor tersimpan per periode.</p></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="period_save">
<label>Tahun ajaran<input name="academic_year" placeholder="2026/2027" required pattern="\d{4}/\d{4}"></label>
<label>Semester<select name="semester"><option>Ganjil</option><option>Genap</option></select></label>
<label>Tanggal mulai<input type="date" name="start_date"></label><label>Tanggal selesai<input type="date" name="end_date"></label>
<div class="form-actions"><button class="btn primary">Simpan periode</button></div></form></section>
<section class="panel"><div class="table-wrap"><table class="data-table"><thead><tr><th>Periode</th><th>Mulai</th><th>Selesai</th><th>Status</th><th>Aksi</th></tr></thead><tbody>
<?php foreach ($periods as $p): ?><tr><td><strong><?=e(ap_period_label($p))?></strong></td><td><?=e(ap_date($p['start_date']))?></td><td><?=e(ap_date($p['end_date']))?></td>
<td><?=$p['is_active'] ? '<span class="ap-pill ok">Aktif</span>' : ''?> <?=$p['is_closed'] ? '<span class="ap-pill bad">Ditutup</span>' : '<span class="ap-pill">Terbuka</span>'?></td>
<td class="ap-actions"><?php if (!$p['is_active']): ?><form method="post" class="inline-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="period_activate"><input type="hidden" name="id" value="<?=(int)$p['id']?>"><button class="btn tiny primary">Jadikan aktif</button></form><?php endif; ?>
<form method="post" class="inline-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="period_close"><input type="hidden" name="id" value="<?=(int)$p['id']?>"><button class="btn tiny"><?=$p['is_closed'] ? 'Buka kembali' : 'Tutup periode'?></button></form></td></tr><?php endforeach; ?>
</tbody></table></div></section>

<?php /* ===== Kurikulum ===== */ elseif ($tab === 'kurikulum'):
$cid = (int)($_GET['class_id'] ?? ($classes[0]['id'] ?? 0)); $teachers = ap_teachers($pdo);
$cls = null; foreach ($classes as $c) if ((int)$c['id'] === $cid) $cls = $c;
$meta = $pdo->prepare('SELECT grade_level, capacity, homeroom_teacher, (SELECT COUNT(*) FROM students s WHERE s.class_id=c.id AND s.status=\'aktif\') AS total FROM classes c WHERE c.id=?'); $meta->execute([$cid]); $meta = $meta->fetch() ?: [];
$cur = $pdo->prepare('SELECT cu.*, sub.name AS subject_name, sub.category, t.full_name AS teacher_name FROM curriculum cu JOIN subjects sub ON sub.id=cu.subject_id LEFT JOIN teachers t ON t.id=cu.teacher_id WHERE cu.class_id=? ORDER BY sub.category, sub.name'); $cur->execute([$cid]); $cur = $cur->fetchAll(); ?>
<form class="ap-filter" method="get"><input type="hidden" name="tab" value="kurikulum"><label><?=e(ap_term('kelas'))?><select name="class_id" onchange="this.form.submit()"><?=ap_options($classes, $cid, 'id', 'label')?></select></label></form>
<?php if (!$classes): ?><div class="empty-state"><strong>Belum ada kelas</strong><p>Tambahkan kelas di menu Kelas & Jurusan.</p></div><?php else: ?>
<div class="ap-grid">
<section class="panel"><div class="panel-heading"><div><h2>Kelas <?=e($cls['label'] ?? '')?></h2><p class="muted">Wali kelas: <?=e($meta['homeroom_teacher'] ?? '-')?> · Siswa aktif: <?=(int)($meta['total'] ?? 0)?><?=!empty($meta['capacity']) ? ' / ' . (int)$meta['capacity'] : ''?></p></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="class_meta"><input type="hidden" name="class_id" value="<?=$cid?>">
<label>Tingkat (mis. 1, 7, 10)<input name="grade_level" value="<?=e($meta['grade_level'] ?? '')?>"></label><label>Kapasitas siswa<input type="number" name="capacity" min="0" value="<?=e($meta['capacity'] ?? '')?>"></label>
<div class="form-actions"><button class="btn tiny primary">Simpan</button></div></form></section>
<section class="panel"><div class="panel-heading"><div><h2>Tambah mapel ke kurikulum</h2><p class="muted">Menetapkan guru pengampu (plotting), jam per minggu, dan KKM khusus.</p></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="curriculum_save"><input type="hidden" name="class_id" value="<?=$cid?>">
<label>Mata pelajaran<select name="subject_id" required><?=ap_options($subjects, '', 'id', 'name', 'Pilih mapel')?></select></label>
<label>Guru pengampu<select name="teacher_id"><?=ap_options($teachers, '', 'id', 'name', '- belum ditentukan -')?></select></label>
<label>Jam per minggu (JP)<input type="number" name="hours_per_week" min="1" max="20" value="2"></label><label>KKM (kosong = bawaan <?=e(ap_setting('kkm'))?>)<input type="number" step="0.01" name="kkm" min="0" max="100"></label>
<label class="span-2"><span><input type="checkbox" name="copy_to_level" value="1"> Salin juga ke kelas lain dengan tingkat yang sama</span></label>
<div class="form-actions"><button class="btn primary">Simpan</button></div></form></section></div>
<section class="panel"><div class="panel-heading"><div><h2>Struktur kurikulum</h2><p class="muted">Total <?=array_sum(array_column($cur, 'hours_per_week'))?> JP per minggu.</p></div></div>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Mata pelajaran</th><th>Kategori</th><th>JP/minggu</th><th>Guru pengampu</th><th>KKM</th><th>Aksi</th></tr></thead><tbody>
<?php foreach ($cur as $r): ?><tr><td><?=e($r['subject_name'])?></td><td><?=e($r['category'] ?: '-')?></td><td><?=(int)$r['hours_per_week']?></td><td><?=e($r['teacher_name'] ?: '-')?></td><td><?=e($r['kkm'] ?? ap_setting('kkm'))?></td>
<td><form method="post" class="inline-form" onsubmit="return confirm('Hapus mapel ini dari kurikulum kelas?')"><?=ap_csrf_field()?><input type="hidden" name="action" value="curriculum_delete"><input type="hidden" name="id" value="<?=(int)$r['id']?>"><input type="hidden" name="class_id" value="<?=$cid?>"><button class="btn tiny danger-btn">Hapus</button></form></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$cur): ?><div class="empty-state"><strong>Kurikulum kelas ini masih kosong</strong></div><?php endif; ?></section>
<section class="panel"><div class="panel-heading"><div><h2>Kategori & jam mapel</h2><p class="muted">Kategori mis. Umum, Muatan Lokal, Keagamaan, Peminatan.</p></div></div>
<form method="post" class="ap-filter"><?=ap_csrf_field()?><input type="hidden" name="action" value="subject_meta"><label>Mapel<select name="subject_id"><?=ap_options($subjects, '', 'id', 'name')?></select></label><label>Kategori<input name="category" list="catList"></label><label>Jam/minggu standar<input type="number" name="hours_per_week" min="0" max="20"></label><button class="btn tiny primary">Simpan</button></form>
<datalist id="catList"><option>Umum</option><option>Muatan Lokal</option><option>Keagamaan</option><option>Peminatan</option><option>Kejuruan</option></datalist></section>
<?php endif; ?>

<?php /* ===== Ruang ===== */ elseif ($tab === 'ruang'): $rooms = $pdo->query('SELECT r.*, (SELECT COUNT(*) FROM schedules s WHERE s.room=r.name) AS used FROM rooms r ORDER BY r.name')->fetchAll(); ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Tambah ruang / laboratorium</h2></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="room_save"><label>Nama ruang<input name="name" required placeholder="R. 7A / Lab IPA"></label><label>Jenis<input name="room_type" list="roomTypes"></label><label>Kapasitas<input type="number" name="capacity" min="0"></label><label>Catatan<input name="notes"></label><div class="form-actions"><button class="btn primary">Simpan</button></div></form>
<datalist id="roomTypes"><option>Kelas</option><option>Laboratorium</option><option>Perpustakaan</option><option>Aula</option><option>Lapangan</option><option>Masjid/Musala</option></datalist></section>
<section class="panel"><div class="table-wrap"><table class="data-table"><thead><tr><th>Ruang</th><th>Jenis</th><th>Kapasitas</th><th>Sesi terjadwal/minggu</th><th>Status</th><th>Aksi</th></tr></thead><tbody>
<?php foreach ($rooms as $r): ?><tr><td><?=e($r['name'])?></td><td><?=e($r['room_type'])?></td><td><?=e($r['capacity'])?></td><td><?=(int)$r['used']?></td><td><?=$r['is_active'] ? '<span class="ap-pill ok">Tersedia</span>' : '<span class="ap-pill bad">Tidak tersedia</span>'?></td>
<td class="ap-actions"><form method="post" class="inline-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="room_save"><input type="hidden" name="id" value="<?=(int)$r['id']?>"><input type="hidden" name="name" value="<?=e($r['name'])?>"><input type="hidden" name="room_type" value="<?=e($r['room_type'])?>"><input type="hidden" name="capacity" value="<?=e($r['capacity'])?>"><input type="hidden" name="notes" value="<?=e($r['notes'])?>"><?php if (!$r['is_active']): ?><input type="hidden" name="is_active" value="1"><?php endif; ?><button class="btn tiny"><?=$r['is_active'] ? 'Tandai tidak tersedia' : 'Tandai tersedia'?></button></form>
<form method="post" class="inline-form" onsubmit="return confirm('Hapus ruang?')"><?=ap_csrf_field()?><input type="hidden" name="action" value="room_delete"><input type="hidden" name="id" value="<?=(int)$r['id']?>"><button class="btn tiny danger-btn">Hapus</button></form></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$rooms): ?><div class="empty-state"><strong>Belum ada ruang</strong></div><?php endif; ?></section>

<?php /* ===== Jadwal otomatis & bentrok ===== */ elseif ($tab === 'jadwal'): $conflicts = ap_all_schedule_conflicts($pdo); ?>
<section class="panel"><div class="panel-heading"><div><h2>Deteksi bentrok jadwal</h2><p class="muted">Memeriksa guru, ruang, dan kelas yang terjadwal di jam yang sama. Jadwal baru di menu Jadwal Pelajaran juga ditolak bila bentrok.</p></div></div>
<?php if ($conflicts): ?><div class="alert danger"><strong><?=count($conflicts)?> bentrok ditemukan:</strong><ul><?php foreach (array_slice($conflicts, 0, 50) as $c): ?><li><?=e($c)?></li><?php endforeach; ?></ul></div><?php else: ?><div class="alert success">Tidak ada bentrok pada jadwal saat ini.</div><?php endif; ?></section>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Susun jadwal otomatis</h2><p class="muted">Disusun dari Kurikulum (mapel, JP/minggu, guru). Jadwal lama kelas yang dipilih akan DIGANTI. Setelah itu jadwal tetap bisa diedit di menu Jadwal Pelajaran.</p></div></div>
<form method="post" class="data-form" onsubmit="return confirm('Jadwal lama kelas yang dipilih akan diganti. Lanjutkan?')"><?=ap_csrf_field()?><input type="hidden" name="action" value="generate_schedule">
<div class="span-2"><strong>Kelas</strong><div class="ap-actions"><?php foreach ($classes as $c): ?><label class="ap-pill"><input type="checkbox" name="class_ids[]" value="<?=(int)$c['id']?>"> <?=e($c['label'])?></label><?php endforeach; ?></div></div>
<div class="span-2"><strong>Hari sekolah</strong><div class="ap-actions"><?php foreach (AP_DAYS as $d): ?><label class="ap-pill"><input type="checkbox" name="days[]" value="<?=$d?>" <?=$d !== 'Sabtu' ? 'checked' : ''?>> <?=$d?></label><?php endforeach; ?></div></div>
<label>Jam masuk<input type="time" name="start" value="07:00" required></label><label>Menit per JP<input type="number" name="minutes" value="40" min="20" max="90"></label>
<label>JP per hari<input type="number" name="per_day" value="8" min="1" max="14"></label><label>Istirahat setelah JP ke- (pisahkan koma)<input name="breaks" value="4,6"></label>
<label>Lama istirahat (menit)<input type="number" name="break_minutes" value="20" min="0" max="90"></label>
<div class="form-actions"><button class="btn primary">Susun jadwal</button></div></form></section>

<?php /* ===== Bobot, KKM, predikat, istilah ===== */ elseif ($tab === 'bobot'): ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Rumus nilai akhir</h2><p class="muted">Nilai akhir = Σ (rata-rata tiap jenis × bobot) ÷ Σ bobot jenis yang sudah ada nilainya.</p></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="weights_save">
<?php foreach (AP_GRADE_KINDS as $k => $l): ?><label>Bobot <?=e($l)?> (%)<input type="number" name="w_<?=$k?>" min="0" max="100" value="<?=e(ap_setting('w_' . $k))?>"></label><?php endforeach; ?>
<label>KKM / batas tuntas bawaan<input type="number" step="0.01" name="kkm" value="<?=e(ap_setting('kkm'))?>"></label>
<label>Pembulatan (angka di belakang koma)<select name="rounding"><?php foreach ([0, 1, 2] as $r): ?><option value="<?=$r?>" <?=(int)ap_setting('rounding') === $r ? 'selected' : ''?>><?=$r?></option><?php endforeach; ?></select></label>
<label class="span-2">Predikat / huruf (huruf:nilai minimal)<input name="predicates" value="<?=e(ap_setting('predicates'))?>"></label>
<label class="span-2"><span><input type="checkbox" name="block_report_arrears" value="1" <?=ap_setting('block_report_arrears') === '1' ? 'checked' : ''?>> Siswa/orang tua tidak dapat mengunduh rapor bila ada tagihan lewat jatuh tempo (C13)</span></label>
<label class="span-2">Teks kaki rapor<textarea name="report_footer" rows="2"><?=e(ap_setting('report_footer'))?></textarea></label>
<div class="span-2"><h3>Istilah lembaga</h3><p class="muted">Dipakai pada menu tambahan, rapor, dan kartu.</p></div>
<?php foreach (['siswa' => 'Siswa / Peserta didik / Santri', 'kelas' => 'Kelas / Rombel / Halaqah', 'wali' => 'Wali kelas / Musyrif', 'rapor' => 'Rapor / Laporan hasil belajar', 'guru' => 'Guru / Ustadz'] as $k => $hint): ?><label>Istilah "<?=e(ucfirst($k))?>"<input name="term_<?=$k?>" value="<?=e(ap_term($k))?>" placeholder="<?=e($hint)?>"></label><?php endforeach; ?>
<div class="form-actions"><button class="btn primary">Simpan pengaturan</button></div></form></section>

<?php /* ===== Input nilai ===== */ elseif ($tab === 'nilai'):
$cid = (int)($_GET['class_id'] ?? 0); $sid = (int)($_GET['subject_id'] ?? 0); $cols = max(1, min(10, (int)($_GET['cols'] ?? 3)));
$mySubjects = $subjects; $myClasses = $classes;
if (!$isAdmin && $myTeacher) {
    $q = $pdo->prepare('SELECT DISTINCT class_id, subject_id FROM curriculum WHERE teacher_id=?'); $q->execute([(int)$myTeacher['id']]); $pairs = $q->fetchAll();
    if ($pairs) { $cIds = array_column($pairs, 'class_id'); $sIds = array_column($pairs, 'subject_id'); $myClasses = array_values(array_filter($classes, fn($c) => in_array($c['id'], $cIds))); $mySubjects = array_values(array_filter($subjects, fn($s) => in_array($s['id'], $sIds))); }
} ?>
<form class="ap-filter" method="get"><input type="hidden" name="tab" value="nilai"><?=$periodSelect()?>
<label><?=e(ap_term('kelas'))?><select name="class_id"><?=ap_options($myClasses, $cid, 'id', 'label', 'Pilih')?></select></label>
<label>Mapel<select name="subject_id"><?=ap_options($mySubjects, $sid, 'id', 'name', 'Pilih')?></select></label>
<label>Kolom harian/tugas<input type="number" name="cols" min="1" max="10" value="<?=$cols?>"></label><button class="btn primary">Tampilkan</button></form>
<?php if ($cid && $sid):
    $students = ap_students_in_class($pdo, $cid);
    $q = $pdo->prepare('SELECT g.student_id, g.kind, g.seq, g.score FROM grade_scores g JOIN students s ON s.id=g.student_id WHERE g.period_id=? AND g.subject_id=? AND s.class_id=?'); $q->execute([$periodId, $sid, $cid]);
    $vals = []; foreach ($q->fetchAll() as $r) { $vals[(int)$r['student_id']][$r['kind']][(int)$r['seq']] = rtrim(rtrim((string)$r['score'], '0'), '.'); }
    $kkm = ap_kkm($pdo, $cid, $sid); $locked = !$period || (int)$period['is_closed']; ?>
<section class="panel"><div class="panel-heading"><div><h2>Nilai <?=e(ap_period_label($period))?></h2><p class="muted">KKM <?=e($kkm)?> · Bobot H <?=e(ap_setting('w_harian'))?>% · T <?=e(ap_setting('w_tugas'))?>% · UTS <?=e(ap_setting('w_uts'))?>% · UAS <?=e(ap_setting('w_uas'))?>%. Kosongkan sel untuk menghapus nilai.</p></div></div>
<?php if ($locked): ?><div class="alert danger">Periode ini ditutup; nilai hanya bisa dilihat.</div><?php endif; ?>
<form method="post"><?=ap_csrf_field()?><input type="hidden" name="action" value="grades_save"><input type="hidden" name="class_id" value="<?=$cid?>"><input type="hidden" name="subject_id" value="<?=$sid?>"><input type="hidden" name="period_id" value="<?=$periodId?>"><input type="hidden" name="cols" value="<?=$cols?>">
<div class="table-wrap"><table class="data-table ap-table-tight"><thead><tr><th>Nama</th><?php for ($i = 1; $i <= $cols; $i++): ?><th>H<?=$i?></th><?php endfor; for ($i = 1; $i <= $cols; $i++): ?><th>T<?=$i?></th><?php endfor; ?><th>UTS</th><th>UAS</th><th>Akhir</th><th>Predikat</th></tr></thead><tbody>
<?php foreach ($students as $s): $v = $vals[(int)$s['id']] ?? []; $by = []; foreach ($v as $k => $arr) $by[$k] = array_map('floatval', array_values($arr)); $final = ap_final_score($by); ?>
<tr><td><?=e($s['full_name'])?></td>
<?php foreach (['harian' => $cols, 'tugas' => $cols, 'uts' => 1, 'uas' => 1] as $kind => $n) for ($i = 1; $i <= $n; $i++): ?><td><input class="ap-score" name="score[<?=(int)$s['id']?>][<?=$kind?>][<?=$i?>]" value="<?=e($v[$kind][$i] ?? '')?>" inputmode="decimal" <?=$locked ? 'disabled' : ''?>></td><?php endfor; ?>
<td><strong style="color:<?=$final !== null && $final < $kkm ? '#b91c1c' : 'inherit'?>"><?=e($final ?? '-')?></strong></td><td><?=e(ap_predicate($final))?></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php if (!$students): ?><div class="empty-state"><strong>Belum ada siswa aktif di kelas ini</strong></div><?php elseif (!$locked): ?><div class="form-actions" style="margin-top:12px"><button class="btn primary">Simpan nilai</button></div><?php endif; ?>
</form></section>
<?php endif; ?>

<?php /* ===== Rekap & peringkat ===== */ elseif ($tab === 'rekap'):
$cid = (int)($_GET['class_id'] ?? 0); ?>
<form class="ap-filter" method="get"><input type="hidden" name="tab" value="rekap"><?=$periodSelect()?><label><?=e(ap_term('kelas'))?><select name="class_id"><?=ap_options($classes, $cid, 'id', 'label', 'Pilih')?></select></label><button class="btn primary">Tampilkan</button>
<?php if ($cid): ?><a class="btn" href="akademik.php?tab=rekap&export=rekap&class_id=<?=$cid?>&period=<?=$periodId?>"><i class="fa-solid fa-file-excel"></i> Ekspor Excel</a><?php endif; ?></form>
<?php if ($cid):
    $q = $pdo->prepare('SELECT DISTINCT sub.id, sub.name FROM subjects sub LEFT JOIN curriculum cu ON cu.subject_id=sub.id AND cu.class_id=? LEFT JOIN grade_scores g ON g.subject_id=sub.id AND g.period_id=? WHERE cu.id IS NOT NULL OR g.id IS NOT NULL ORDER BY sub.name'); $q->execute([$cid, $periodId]); $subs = $q->fetchAll();
    $scores = ap_class_scores($pdo, $periodId, $cid); $rows = [];
    foreach (ap_students_in_class($pdo, $cid) as $s) { $vals = []; foreach ($subs as $sub) { $f = $scores[(int)$s['id']][(int)$sub['id']]['final'] ?? null; if ($f !== null) $vals[] = $f; } $rows[] = ['s' => $s, 'avg' => $vals ? array_sum($vals) / count($vals) : null, 'sum' => array_sum($vals)]; }
    usort($rows, fn($a, $b) => ($b['avg'] ?? -1) <=> ($a['avg'] ?? -1));
    $subAvg = []; foreach ($subs as $sub) { $v = array_filter(array_map(fn($r) => $scores[(int)$r['s']['id']][(int)$sub['id']]['final'] ?? null, $rows), fn($x) => $x !== null); $subAvg[$sub['name']] = $v ? round(array_sum($v) / count($v), 1) : 0; } ?>
<section class="panel"><div class="panel-heading"><div><h2>Nilai akhir & peringkat</h2><p class="muted">Merah = di bawah KKM.</p></div></div>
<div class="table-wrap"><table class="data-table ap-table-tight"><thead><tr><th>#</th><th>Nama</th><?php foreach ($subs as $sub): ?><th title="<?=e($sub['name'])?>"><?=e(mb_strimwidth($sub['name'], 0, 12, '…'))?></th><?php endforeach; ?><th>Jumlah</th><th>Rata-rata</th><th>Aksi</th></tr></thead><tbody>
<?php $rank = 0; foreach ($rows as $r): $rank++; ?><tr><td><?=$r['avg'] !== null ? $rank : '-'?></td><td><?=e($r['s']['full_name'])?></td>
<?php foreach ($subs as $sub): $f = $scores[(int)$r['s']['id']][(int)$sub['id']]['final'] ?? null; ?><td style="color:<?=$f !== null && $f < ap_kkm($pdo, $cid, (int)$sub['id']) ? '#b91c1c' : 'inherit'?>"><?=e($f ?? '-')?></td><?php endforeach; ?>
<td><?=e(round($r['sum'], 1))?></td><td><strong><?=e($r['avg'] !== null ? round($r['avg'], 2) : '-')?></strong></td><td><a class="btn tiny" href="akademik.php?tab=rapor&student_id=<?=(int)$r['s']['id']?>&period=<?=$periodId?>"><?=e(ap_term('rapor'))?></a></td></tr><?php endforeach; ?>
</tbody></table></div></section>
<section class="panel"><div class="panel-heading"><div><h2>Rata-rata kelas per mapel</h2></div></div><?=ap_bar_chart($subAvg)?></section>
<?php endif; ?>

<?php /* ===== Rapor ===== */ elseif ($tab === 'rapor'):
$visible = ap_visible_student_ids($pdo);
if ($visible !== null) { $in = $visible ? implode(',', array_map('intval', $visible)) : '0'; $choices = $pdo->query("SELECT s.id, CONCAT(s.full_name, ' (', COALESCE(c.name,'-'), ')') AS name FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.id IN ($in)")->fetchAll(); }
else { $cid = (int)($_GET['class_id'] ?? 0); $choices = $cid ? array_map(fn($s) => ['id' => $s['id'], 'name' => $s['full_name']], ap_students_in_class($pdo, $cid)) : []; }
$sid = (int)($_GET['student_id'] ?? ($choices[0]['id'] ?? 0)); ?>
<form class="ap-filter" method="get"><input type="hidden" name="tab" value="rapor"><?=$periodSelect()?>
<?php if ($visible === null): ?><label><?=e(ap_term('kelas'))?><select name="class_id" onchange="this.form.submit()"><?=ap_options($classes, (int)($_GET['class_id'] ?? 0), 'id', 'label', 'Pilih')?></select></label><?php endif; ?>
<label><?=e(ap_term('siswa'))?><select name="student_id"><?=ap_options($choices, $sid, 'id', 'name', 'Pilih')?></select></label><button class="btn primary">Tampilkan</button></form>
<?php if ($sid && ap_can_see_student($pdo, $sid)):
    $scores = ap_student_scores($pdo, $periodId, $sid);
    $note = $pdo->prepare('SELECT * FROM report_notes WHERE period_id=? AND student_id=?'); $note->execute([$periodId, $sid]); $note = $note->fetch() ?: [];
    $arrears = ap_student_arrears($pdo, $sid); $blocked = $isFamily && ap_setting('block_report_arrears') === '1' && $arrears > 0; ?>
<section class="panel"><div class="panel-heading"><div><h2><?=e(ap_term('rapor'))?> <?=e(ap_period_label($period))?></h2></div>
<?php if (!$blocked): ?><a class="btn primary" target="_blank" href="akademik.php?tab=rapor&print=1&student_id=<?=$sid?>&period=<?=$periodId?>"><i class="fa-solid fa-print"></i> Cetak / simpan PDF</a><?php endif; ?></div>
<?php if ($blocked): ?><div class="alert danger"><?=e(ap_term('rapor'))?> belum dapat diunduh karena ada tagihan jatuh tempo sebesar <?=e(rupiah($arrears))?>. Silakan selesaikan pembayaran di menu Keuangan.</div><?php endif; ?>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Mata pelajaran</th><th>Harian</th><th>Tugas</th><th>UTS</th><th>UAS</th><th>Nilai akhir</th><th>Predikat</th></tr></thead><tbody>
<?php foreach ($scores as $s): $avg = fn($k) => !empty($s['by'][$k]) ? round(array_sum($s['by'][$k]) / count($s['by'][$k]), 1) : '-'; ?><tr><td><?=e($s['name'])?></td><td><?=e($avg('harian'))?></td><td><?=e($avg('tugas'))?></td><td><?=e($avg('uts'))?></td><td><?=e($avg('uas'))?></td><td><strong><?=e($s['final'] ?? '-')?></strong></td><td><?=e(ap_predicate($s['final']))?></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$scores): ?><div class="empty-state"><strong>Belum ada nilai pada periode ini</strong></div><?php endif; ?>
<?php if ($isStaff): ?><form method="post" class="data-form" style="margin-top:14px"><?=ap_csrf_field()?><input type="hidden" name="action" value="note_save"><input type="hidden" name="student_id" value="<?=$sid?>"><input type="hidden" name="period_id" value="<?=$periodId?>">
<label class="span-2">Catatan <?=e(strtolower(ap_term('wali')))?><textarea name="homeroom_note" rows="2"><?=e($note['homeroom_note'] ?? '')?></textarea></label>
<label>Keputusan (semester genap)<input name="decision" value="<?=e($note['decision'] ?? '')?>" placeholder="Naik ke kelas ... / Lulus"></label><div class="form-actions"><button class="btn tiny primary">Simpan catatan</button></div></form>
<?php elseif (!empty($note['homeroom_note'])): ?><div class="notice-card"><div><strong>Catatan <?=e(strtolower(ap_term('wali')))?></strong><p><?=nl2br(e($note['homeroom_note']))?></p></div></div><?php endif; ?>
</section>
<?php endif; ?>

<?php /* ===== Jurnal mengajar ===== */ elseif ($tab === 'jurnal'):
$cid = (int)($_GET['class_id'] ?? 0); $students = $cid ? ap_students_in_class($pdo, $cid) : [];
$where = $isAdmin ? '1=1' : 'j.user_id=' . $me;
$journals = $pdo->query("SELECT j.*, c.name AS class_name, sub.name AS subject_name, u.name AS teacher, (SELECT COUNT(*) FROM journal_absences a WHERE a.journal_id=j.id) AS absent FROM teaching_journals j LEFT JOIN classes c ON c.id=j.class_id LEFT JOIN subjects sub ON sub.id=j.subject_id LEFT JOIN users u ON u.id=j.user_id WHERE $where ORDER BY j.journal_date DESC, j.id DESC LIMIT 100")->fetchAll(); ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Isi jurnal mengajar</h2><p class="muted">Pilih kelas untuk menandai siswa yang tidak hadir di jam pelajaran ini (absensi per mapel).</p></div></div>
<form method="get" class="ap-filter"><input type="hidden" name="tab" value="jurnal"><label><?=e(ap_term('kelas'))?><select name="class_id" onchange="this.form.submit()"><?=ap_options($classes, $cid, 'id', 'label', 'Pilih kelas')?></select></label></form>
<?php if ($cid): ?><form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="journal_save"><input type="hidden" name="class_id" value="<?=$cid?>">
<label>Tanggal<input type="date" name="journal_date" value="<?=date('Y-m-d')?>" required></label><label>Mapel<select name="subject_id" required><?=ap_options($subjects, '', 'id', 'name', 'Pilih')?></select></label>
<label>Pertemuan ke-<input type="number" name="meeting_no" min="1"></label><label>Materi / topik<input name="topic" required></label><label class="span-2">Catatan kegiatan<textarea name="notes" rows="2"></textarea></label>
<div class="span-2"><strong>Kehadiran</strong> <span class="muted">(biarkan "Hadir" untuk siswa yang hadir)</span><div class="table-wrap"><table class="data-table ap-table-tight"><tbody>
<?php foreach ($students as $s): ?><tr><td><?=e($s['full_name'])?></td><td><select name="absent[<?=(int)$s['id']?>]"><option value="">Hadir</option><option value="terlambat">Terlambat</option><option value="izin">Izin</option><option value="sakit">Sakit</option><option value="alpa">Alpa</option></select></td></tr><?php endforeach; ?>
</tbody></table></div></div><div class="form-actions"><button class="btn primary">Simpan jurnal</button></div></form><?php endif; ?></section>
<section class="panel"><div class="panel-heading"><div><h2>Riwayat jurnal</h2></div></div><div class="table-wrap"><table class="data-table"><thead><tr><th>Tanggal</th><th>Kelas</th><th>Mapel</th><th>Ke-</th><th>Materi</th><th>Tidak hadir</th><?php if ($isAdmin): ?><th>Guru</th><?php endif; ?><th></th></tr></thead><tbody>
<?php foreach ($journals as $j): ?><tr><td><?=e(ap_date($j['journal_date']))?></td><td><?=e($j['class_name'])?></td><td><?=e($j['subject_name'])?></td><td><?=e($j['meeting_no'])?></td><td><?=e($j['topic'])?><?php if ($j['notes']): ?><br><small class="muted"><?=e($j['notes'])?></small><?php endif; ?></td><td><?=(int)$j['absent']?></td><?php if ($isAdmin): ?><td><?=e($j['teacher'])?></td><?php endif; ?>
<td><form method="post" class="inline-form" onsubmit="return confirm('Hapus jurnal?')"><?=ap_csrf_field()?><input type="hidden" name="action" value="journal_delete"><input type="hidden" name="id" value="<?=(int)$j['id']?>"><button class="btn tiny danger-btn">Hapus</button></form></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$journals): ?><div class="empty-state"><strong>Belum ada jurnal</strong></div><?php endif; ?></section>

<?php /* ===== Dokumen silabus/RPP ===== */ elseif ($tab === 'dokumen'):
$docs = $pdo->query('SELECT d.*, sub.name AS subject_name, c.name AS class_name, u.name AS uploader FROM teaching_docs d LEFT JOIN subjects sub ON sub.id=d.subject_id LEFT JOIN classes c ON c.id=d.class_id LEFT JOIN users u ON u.id=d.uploaded_by ORDER BY sub.name, d.id DESC')->fetchAll(); ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Unggah silabus / RPP / modul ajar</h2><p class="muted">PDF, Word, Excel, PowerPoint, atau gambar, maks. 15 MB. Berkas tidak dapat dibuka publik.</p></div></div>
<form method="post" enctype="multipart/form-data" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="doc_save">
<label>Jenis<select name="doc_type"><option>Silabus</option><option selected>RPP</option><option>Modul Ajar</option><option>ATP</option><option>Prota/Prosem</option><option>Lainnya</option></select></label><label>Judul<input name="title" required></label>
<label>Mapel<select name="subject_id"><?=ap_options($subjects, '', 'id', 'name', 'Semua / umum')?></select></label><label><?=e(ap_term('kelas'))?><select name="class_id"><?=ap_options($classes, '', 'id', 'label', 'Semua kelas')?></select></label>
<label>Berkas<input type="file" name="doc_file"></label><label>atau tautan (Google Drive, dll.)<input name="link_url" placeholder="https://"></label><div class="form-actions"><button class="btn primary">Simpan</button></div></form></section>
<section class="panel"><div class="table-wrap"><table class="data-table"><thead><tr><th>Jenis</th><th>Judul</th><th>Mapel</th><th>Kelas</th><th>Pengunggah</th><th>Aksi</th></tr></thead><tbody>
<?php foreach ($docs as $d): ?><tr><td><span class="ap-pill info"><?=e($d['doc_type'])?></span></td><td><?=e($d['title'])?></td><td><?=e($d['subject_name'] ?: '-')?></td><td><?=e($d['class_name'] ?: 'Semua')?></td><td><?=e($d['uploader'])?></td>
<td class="ap-actions"><?php if ($d['file_path']): ?><a class="btn tiny primary" href="akademik.php?download=doc&id=<?=(int)$d['id']?>">Unduh</a><?php endif; ?><?php if ($d['link_url']): ?><a class="btn tiny" target="_blank" rel="noopener" href="<?=e($d['link_url'])?>">Buka tautan</a><?php endif; ?>
<?php if ($isAdmin || (int)$d['uploaded_by'] === $me): ?><form method="post" class="inline-form" onsubmit="return confirm('Hapus dokumen?')"><?=ap_csrf_field()?><input type="hidden" name="action" value="doc_delete"><input type="hidden" name="id" value="<?=(int)$d['id']?>"><button class="btn tiny danger-btn">Hapus</button></form><?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$docs): ?><div class="empty-state"><strong>Belum ada dokumen</strong></div><?php endif; ?></section>

<?php /* ===== Kenaikan kelas & kelulusan ===== */ elseif ($tab === 'kenaikan'):
$from = (int)($_GET['from_class'] ?? 0); $students = $from ? ap_students_in_class($pdo, $from) : []; $scores = $from ? ap_class_scores($pdo, $periodId, $from) : []; ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Proses kenaikan kelas & kelulusan</h2><p class="muted">Saran otomatis: naik/lulus bila tidak ada mapel di bawah KKM pada periode <?=e(ap_period_label($period))?>. Anda tetap bisa mengubah per siswa. Setiap perubahan tercatat di riwayat siswa.</p></div></div>
<form method="get" class="ap-filter"><input type="hidden" name="tab" value="kenaikan"><?=$periodSelect()?><label>Dari kelas<select name="from_class"><?=ap_options($classes, $from, 'id', 'label', 'Pilih')?></select></label><button class="btn primary">Tampilkan</button></form>
<?php if ($from): ?><form method="post" onsubmit="return confirm('Proses kenaikan/kelulusan untuk siswa yang dipilih?')"><?=ap_csrf_field()?><input type="hidden" name="action" value="promote"><input type="hidden" name="from_class" value="<?=$from?>"><input type="hidden" name="period_id" value="<?=$periodId?>">
<div class="ap-filter"><label>Kelas tujuan (untuk yang naik)<select name="to_class"><?=ap_options(array_filter($classes, fn($c) => (int)$c['id'] !== $from), '', 'id', 'label', 'Pilih kelas tujuan')?></select></label>
<label>Atur semua<select onchange="document.querySelectorAll('.dec').forEach(s=>s.value=this.value)"><option value="">-</option><option value="naik">Naik kelas</option><option value="lulus">Lulus</option><option value="tinggal">Tinggal kelas</option><option value="skip">Lewati</option></select></label></div>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Nama</th><th>Mapel di bawah KKM</th><th>Rata-rata</th><th>Keputusan</th></tr></thead><tbody>
<?php foreach ($students as $s): $below = 0; $vals = []; foreach (($scores[(int)$s['id']] ?? []) as $subId => $d) { if ($d['final'] === null) continue; $vals[] = $d['final']; if ($d['final'] < ap_kkm($pdo, $from, (int)$subId)) $below++; } ?>
<tr><td><?=e($s['full_name'])?></td><td><?=$below ? '<span class="ap-pill bad">' . $below . '</span>' : '<span class="ap-pill ok">0</span>'?></td><td><?=e($vals ? round(array_sum($vals) / count($vals), 2) : '-')?></td>
<td><select class="dec" name="decision[<?=(int)$s['id']?>]"><option value="naik" <?=$below === 0 ? 'selected' : ''?>>Naik kelas</option><option value="lulus">Lulus</option><option value="tinggal" <?=$below > 0 ? 'selected' : ''?>>Tinggal kelas</option><option value="skip">Lewati</option></select></td></tr><?php endforeach; ?>
</tbody></table></div><?php if ($students): ?><div class="form-actions" style="margin-top:12px"><button class="btn primary">Proses</button></div><?php endif; ?></form><?php endif; ?></section>

<?php /* ===== Siswa/ortu: nilai ===== */ elseif ($tab === 'nilai_saya'):
$ids = ap_visible_student_ids($pdo) ?? []; ?>
<form class="ap-filter" method="get"><input type="hidden" name="tab" value="nilai_saya"><?=$periodSelect()?><button class="btn primary">Tampilkan</button></form>
<?php if (!$ids): ?><div class="empty-state"><strong>Akun belum terhubung ke data <?=e(strtolower(ap_term('siswa')))?></strong><p>Hubungi admin sekolah.</p></div><?php endif; ?>
<?php foreach ($ids as $sid): $st = $pdo->prepare('SELECT s.full_name, c.name AS class_name, s.class_id FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.id=?'); $st->execute([$sid]); $stu = $st->fetch(); $scores = ap_student_scores($pdo, $periodId, $sid); ?>
<section class="panel"><div class="panel-heading"><div><h2><?=e($stu['full_name'] ?? '')?></h2><p class="muted"><?=e(ap_term('kelas'))?> <?=e($stu['class_name'] ?? '-')?> · <?=e(ap_period_label($period))?></p></div></div>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Mapel</th><th>Nilai akhir</th><th>Predikat</th><th>KKM</th><th>Status</th></tr></thead><tbody>
<?php foreach ($scores as $subId => $s): $kkm = ap_kkm($pdo, (int)($stu['class_id'] ?? 0), (int)$subId); ?><tr><td><?=e($s['name'])?></td><td><strong><?=e($s['final'] ?? '-')?></strong></td><td><?=e(ap_predicate($s['final']))?></td><td><?=e($kkm)?></td><td><?=$s['final'] === null ? '-' : ($s['final'] >= $kkm ? '<span class="ap-pill ok">Tuntas</span>' : '<span class="ap-pill bad">Belum tuntas</span>')?></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$scores): ?><div class="empty-state"><strong>Belum ada nilai</strong></div><?php endif; ?></section>
<?php endforeach; ?>

<?php /* ===== Siswa/ortu: absensi per mapel ===== */ elseif ($tab === 'absen_mapel'):
$ids = ap_visible_student_ids($pdo) ?? []; $in = $ids ? implode(',', array_map('intval', $ids)) : '0';
$rows = $pdo->query("SELECT s.full_name, sub.name AS subject_name, j.journal_date, j.topic, a.status FROM journal_absences a JOIN teaching_journals j ON j.id=a.journal_id JOIN students s ON s.id=a.student_id LEFT JOIN subjects sub ON sub.id=j.subject_id WHERE a.student_id IN ($in) ORDER BY j.journal_date DESC LIMIT 200")->fetchAll();
$sum = []; foreach ($rows as $r) $sum[$r['subject_name'] ?? '-'] = ($sum[$r['subject_name'] ?? '-'] ?? 0) + 1; ?>
<section class="panel"><div class="panel-heading"><div><h2>Ketidakhadiran per mata pelajaran</h2><p class="muted">Dicatat guru melalui jurnal mengajar.</p></div></div><?=ap_bar_chart($sum, ' kali')?></section>
<section class="panel"><div class="table-wrap"><table class="data-table"><thead><tr><th>Tanggal</th><th>Nama</th><th>Mapel</th><th>Materi</th><th>Status</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><td><?=e(ap_date($r['journal_date']))?></td><td><?=e($r['full_name'])?></td><td><?=e($r['subject_name'])?></td><td><?=e($r['topic'])?></td><td><span class="ap-pill warn"><?=e(ucfirst($r['status']))?></span></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$rows): ?><div class="empty-state"><strong>Tidak ada catatan ketidakhadiran</strong></div><?php endif; ?></section>
<?php endif;
ap_page_end();
