<?php
// Kesiswaan: prestasi & pelanggaran (B08), mutasi/pindah kelas (B12), cuti & mengundurkan diri (B13), alumni & tracer (B14),
// profil lengkap: data ortu/wali (B06), riwayat pendidikan (B05), field tambahan (I03), riwayat (B12),
// akun orang tua ↔ anak (E08), kartu pelajar QR (B15), ekstrakurikuler (B09), pengajuan surat online (E07).
require_once __DIR__ . '/includes/bootstrap.php';
require_role(['super_admin','admin_tu','operator','guru','guru_bk','siswa','orang_tua']);
require_feature_access('kesiswaan');
require_once __DIR__ . '/includes/letters.php';

$isAdmin = has_role(AP_ADMIN_ROLES);
$isStaff = has_role(AP_STAFF_ROLES);
$isFamily = has_role(['siswa','orang_tua']);
$canRecord = has_role(['super_admin','admin_tu','operator','guru','guru_bk']);
$me = (int)current_user()['id'];
$error = ''; $success = ap_flash();
$tab = (string)($_GET['tab'] ?? ($isFamily ? 'catatan' : 'catatan'));
$myIds = ap_visible_student_ids($pdo);

function ks_student(PDO $pdo, int $id): ?array {
    $st = $pdo->prepare('SELECT s.*, c.name AS class_name FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.id=?'); $st->execute([$id]); return $st->fetch() ?: null;
}
function ks_history(PDO $pdo, int $sid, string $type, ?string $from, ?string $to, string $note): void {
    $pdo->prepare('INSERT INTO student_history (student_id, event_type, from_class, to_class, event_date, notes, created_by) VALUES (?,?,?,?,?,?,?)')->execute([$sid, $type, $from, $to, date('Y-m-d'), $note ?: null, (int)current_user()['id']]);
}
$historyLabels = ['naik_kelas' => 'Naik kelas', 'tinggal_kelas' => 'Tinggal kelas', 'pindah_kelas' => 'Pindah kelas', 'mutasi_masuk' => 'Mutasi masuk', 'mutasi_keluar' => 'Mutasi keluar', 'lulus' => 'Lulus', 'cuti' => 'Cuti', 'mengundurkan_diri' => 'Mengundurkan diri', 'aktif_kembali' => 'Aktif kembali'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        $sid = (int)($_POST['student_id'] ?? 0);
        if ($action === 'record_save') {
            if (!$canRecord) throw new RuntimeException('Tidak diizinkan.');
            $type = $_POST['record_type'] === 'pelanggaran' ? 'pelanggaran' : 'prestasi';
            $title = trim((string)$_POST['title']); if (!$sid || $title === '') throw new RuntimeException('Pilih siswa dan isi keterangan.');
            $pdo->prepare('INSERT INTO student_records (student_id, record_type, record_date, title, level_category, points, notes, created_by) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$sid, $type, ($_POST['record_date'] ?? '') ?: date('Y-m-d'), $title, trim((string)$_POST['level_category']) ?: null, (int)$_POST['points'], trim((string)$_POST['notes']) ?: null, $me]);
            if (!empty($_POST['notify'])) ap_notify_student_and_parents($pdo, $sid, ($type === 'prestasi' ? 'Prestasi baru: ' : 'Catatan pelanggaran: ') . $title, trim((string)$_POST['notes']), 'kesiswaan.php?tab=catatan');
            ap_go('kesiswaan.php?tab=catatan', 'Catatan ' . $type . ' disimpan.');
        }
        if ($action === 'record_delete') {
            if (!$canRecord) throw new RuntimeException('Tidak diizinkan.');
            $pdo->prepare('DELETE FROM student_records WHERE id=?')->execute([(int)$_POST['id']]); ap_go('kesiswaan.php?tab=catatan', 'Catatan dihapus.');
        }
        if ($action === 'move_class') {
            if (!$isAdmin) throw new RuntimeException('Hanya admin.');
            $s = ks_student($pdo, $sid); if (!$s) throw new RuntimeException('Siswa tidak ditemukan.');
            $to = (int)$_POST['to_class']; $q = $pdo->prepare('SELECT name FROM classes WHERE id=?'); $q->execute([$to]); $toName = (string)$q->fetchColumn();
            if ($toName === '') throw new RuntimeException('Pilih kelas tujuan.');
            $pdo->prepare('UPDATE students SET class_id=? WHERE id=?')->execute([$to, $sid]);
            ks_history($pdo, $sid, 'pindah_kelas', $s['class_name'], $toName, trim((string)$_POST['notes']));
            audit_log($pdo, 'student_moved', $s['full_name'] . ' -> ' . $toName); ap_go('kesiswaan.php?tab=mutasi', 'Siswa dipindahkan ke ' . $toName . '.');
        }
        if ($action === 'mutation') {
            if (!$isAdmin) throw new RuntimeException('Hanya admin.');
            $s = ks_student($pdo, $sid); if (!$s) throw new RuntimeException('Siswa tidak ditemukan.');
            $kind = (string)$_POST['kind']; $note = trim((string)$_POST['notes']);
            if ($kind === 'mutasi_keluar') { $pdo->prepare("UPDATE students SET status='pindah' WHERE id=?")->execute([$sid]); if ($s['user_id']) $pdo->prepare('UPDATE users SET is_active=0 WHERE id=?')->execute([$s['user_id']]); }
            elseif ($kind === 'aktif_kembali') { $pdo->prepare("UPDATE students SET status='aktif' WHERE id=?")->execute([$sid]); if ($s['user_id']) $pdo->prepare('UPDATE users SET is_active=1 WHERE id=?')->execute([$s['user_id']]); }
            elseif ($kind !== 'mutasi_masuk') throw new RuntimeException('Jenis mutasi tidak valid.');
            ks_history($pdo, $sid, $kind, $s['class_name'], null, $note);
            audit_log($pdo, 'student_' . $kind, $s['full_name']); ap_go('kesiswaan.php?tab=mutasi', 'Mutasi dicatat.');
        }
        if ($action === 'leave_submit') {
            if (!ap_can_see_student($pdo, $sid)) throw new RuntimeException('Siswa tidak ditemukan.');
            $type = $_POST['leave_type'] === 'mengundurkan_diri' ? 'mengundurkan_diri' : 'cuti';
            $reason = trim((string)$_POST['reason']); if ($reason === '') throw new RuntimeException('Alasan wajib diisi.');
            $pdo->prepare('INSERT INTO student_leaves (student_id, leave_type, reason, start_date, end_date, submitted_by) VALUES (?,?,?,?,?,?)')
                ->execute([$sid, $type, $reason, ($_POST['start_date'] ?? '') ?: null, ($_POST['end_date'] ?? '') ?: null, $me]);
            notify_admin($pdo, 'Pengajuan ' . str_replace('_', ' ', $type), 'Pengajuan baru untuk siswa id ' . $sid . ': ' . mb_strimwidth($reason, 0, 120, '…'), 'kesiswaan');
            ap_go('kesiswaan.php?tab=cuti', 'Pengajuan terkirim. Status bisa dipantau di halaman ini.');
        }
        if ($action === 'leave_decide') {
            if (!$isAdmin) throw new RuntimeException('Hanya admin.');
            $q = $pdo->prepare('SELECT * FROM student_leaves WHERE id=?'); $q->execute([(int)$_POST['id']]); $lv = $q->fetch(); if (!$lv) throw new RuntimeException('Pengajuan tidak ditemukan.');
            $ok = ($_POST['decision'] ?? '') === 'disetujui';
            $pdo->prepare('UPDATE student_leaves SET status=?, decision_note=?, decided_by=?, decided_at=NOW() WHERE id=?')->execute([$ok ? 'disetujui' : 'ditolak', trim((string)$_POST['decision_note']) ?: null, $me, $lv['id']]);
            if ($ok) {
                $s = ks_student($pdo, (int)$lv['student_id']);
                $pdo->prepare('UPDATE students SET status=? WHERE id=?')->execute([$lv['leave_type'] === 'cuti' ? 'nonaktif' : 'keluar', $lv['student_id']]);
                ks_history($pdo, (int)$lv['student_id'], $lv['leave_type'], $s['class_name'] ?? null, null, $lv['reason']);
            }
            ap_notify_student_and_parents($pdo, (int)$lv['student_id'], 'Pengajuan ' . str_replace('_', ' ', $lv['leave_type']) . ($ok ? ' disetujui' : ' ditolak'), (string)($_POST['decision_note'] ?? ''), 'kesiswaan.php?tab=cuti');
            ap_go('kesiswaan.php?tab=cuti', 'Keputusan disimpan.');
        }
        if ($action === 'alumni_save') {
            if (!$isAdmin) throw new RuntimeException('Hanya admin.');
            $act = in_array($_POST['activity'] ?? '', ['kuliah','kerja','wirausaha','mondok','lainnya'], true) ? $_POST['activity'] : null;
            $pdo->prepare('INSERT INTO alumni_tracer (student_id, graduation_year, activity, institution, phone, notes) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE graduation_year=VALUES(graduation_year), activity=VALUES(activity), institution=VALUES(institution), phone=VALUES(phone), notes=VALUES(notes)')
                ->execute([$sid, ((int)$_POST['graduation_year']) ?: null, $act, trim((string)$_POST['institution']) ?: null, trim((string)$_POST['phone']) ?: null, trim((string)$_POST['notes']) ?: null]);
            ap_go('kesiswaan.php?tab=alumni', 'Data alumni disimpan.');
        }
        if ($action === 'profile_save') {
            if (!$isAdmin) throw new RuntimeException('Hanya admin.');
            $f = fn($k, $n = 150) => mb_substr(trim((string)($_POST[$k] ?? '')), 0, $n) ?: null;
            $pdo->prepare('UPDATE students SET nis=?, father_name=?, father_job=?, father_phone=?, mother_name=?, mother_job=?, mother_phone=?, guardian_name=?, guardian_relation=?, guardian_job=?, guardian_phone=?, parent_phone=?, address=?, entry_year=? WHERE id=?')
                ->execute([$f('nis', 30), $f('father_name'), $f('father_job', 100), $f('father_phone', 30), $f('mother_name'), $f('mother_job', 100), $f('mother_phone', 30), $f('guardian_name'), $f('guardian_relation', 40), $f('guardian_job', 100), $f('guardian_phone', 30), $f('parent_phone', 30), $f('address', 1000), ((int)($_POST['entry_year'] ?? 0)) ?: null, $sid]);
            $up = $pdo->prepare('INSERT INTO student_field_values (student_id, field_id, value) VALUES (?,?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)');
            foreach ((array)($_POST['custom'] ?? []) as $fid => $val) $up->execute([$sid, (int)$fid, mb_substr(trim((string)$val), 0, 500)]);
            audit_log($pdo, 'student_profile_updated', 'id=' . $sid); ap_go('kesiswaan.php?tab=profil&student_id=' . $sid, 'Profil siswa disimpan.');
        }
        if ($action === 'edu_save') {
            if (!$isAdmin) throw new RuntimeException('Hanya admin.');
            $name = trim((string)$_POST['school_name']); if ($name === '') throw new RuntimeException('Nama sekolah wajib diisi.');
            $pdo->prepare('INSERT INTO student_education (student_id, level, school_name, year_in, year_out, notes) VALUES (?,?,?,?,?,?)')->execute([$sid, trim((string)$_POST['level']) ?: '-', $name, ((int)$_POST['year_in']) ?: null, ((int)$_POST['year_out']) ?: null, trim((string)$_POST['notes']) ?: null]);
            ap_go('kesiswaan.php?tab=profil&student_id=' . $sid, 'Riwayat pendidikan ditambahkan.');
        }
        if ($action === 'edu_delete') {
            if (!$isAdmin) throw new RuntimeException('Hanya admin.');
            $pdo->prepare('DELETE FROM student_education WHERE id=? AND student_id=?')->execute([(int)$_POST['id'], $sid]); ap_go('kesiswaan.php?tab=profil&student_id=' . $sid, 'Riwayat dihapus.');
        }
        if ($action === 'field_save') {
            if (!$isAdmin) throw new RuntimeException('Hanya admin.');
            $label = trim((string)$_POST['label']); if ($label === '') throw new RuntimeException('Nama field wajib diisi.');
            $type = in_array($_POST['field_type'] ?? '', ['text','number','date','select'], true) ? $_POST['field_type'] : 'text';
            $pdo->prepare('INSERT INTO student_field_defs (label, field_type, options, sort_order) VALUES (?,?,?,?)')->execute([$label, $type, trim((string)$_POST['options']) ?: null, (int)$_POST['sort_order']]);
            ap_go('kesiswaan.php?tab=field', 'Field tambahan dibuat.');
        }
        if ($action === 'field_toggle') {
            if (!$isAdmin) throw new RuntimeException('Hanya admin.');
            $pdo->prepare('UPDATE student_field_defs SET is_active=1-is_active WHERE id=?')->execute([(int)$_POST['id']]); ap_go('kesiswaan.php?tab=field', 'Status field diperbarui.');
        }
        if ($action === 'parent_create' || $action === 'parent_link') {
            if (!$isAdmin) throw new RuntimeException('Hanya admin.');
            if (!ks_student($pdo, $sid)) throw new RuntimeException('Pilih siswa.');
            $pdo->beginTransaction();
            if ($action === 'parent_create') {
                $name = trim((string)$_POST['name']); $username = trim((string)$_POST['username']); $pw = (string)$_POST['password'];
                if ($name === '' || $username === '' || strlen($pw) < 8) throw new RuntimeException('Nama, username, dan kata sandi (min. 8 karakter) wajib diisi.');
                $q = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username=?'); $q->execute([$username]); if ($q->fetchColumn()) throw new RuntimeException('Username sudah dipakai.');
                $pdo->prepare("INSERT INTO users (name, username, password, role, is_active, approval_status) VALUES (?,?,?,'orang_tua',1,'approved')")->execute([$name, $username, password_hash($pw, PASSWORD_DEFAULT)]);
                $uid = (int)$pdo->lastInsertId();
            } else {
                $q = $pdo->prepare("SELECT id FROM users WHERE username=? AND role='orang_tua'"); $q->execute([trim((string)$_POST['username'])]); $uid = (int)$q->fetchColumn();
                if (!$uid) throw new RuntimeException('Akun orang tua dengan username tersebut tidak ditemukan.');
            }
            $pdo->prepare('INSERT IGNORE INTO parent_students (user_id, student_id, relation) VALUES (?,?,?)')->execute([$uid, $sid, trim((string)($_POST['relation'] ?? '')) ?: null]);
            $pdo->commit(); audit_log($pdo, 'parent_linked', "user=$uid student=$sid"); ap_go('kesiswaan.php?tab=ortu', 'Akun orang tua terhubung. Orang tua dapat login dan membuka Portal Orang Tua.');
        }
        if ($action === 'parent_unlink') {
            if (!$isAdmin) throw new RuntimeException('Hanya admin.');
            $pdo->prepare('DELETE FROM parent_students WHERE id=?')->execute([(int)$_POST['id']]); ap_go('kesiswaan.php?tab=ortu', 'Tautan dihapus.');
        }
        if ($action === 'ekskul_save') {
            if (!$isAdmin) throw new RuntimeException('Hanya admin.');
            $name = trim((string)$_POST['name']); if ($name === '') throw new RuntimeException('Nama ekstrakurikuler wajib diisi.');
            $id = (int)($_POST['id'] ?? 0);
            $vals = [$name, trim((string)$_POST['coach']) ?: null, trim((string)$_POST['schedule_text']) ?: null, ($_POST['status'] ?? 'aktif') === 'nonaktif' ? 'nonaktif' : 'aktif'];
            if ($id) $pdo->prepare('UPDATE extracurriculars SET name=?, coach=?, schedule_text=?, status=? WHERE id=?')->execute(array_merge($vals, [$id]));
            else $pdo->prepare('INSERT INTO extracurriculars (name, coach, schedule_text, status) VALUES (?,?,?,?)')->execute($vals);
            ap_go('kesiswaan.php?tab=ekskul', 'Ekstrakurikuler disimpan.');
        }
        if ($action === 'ekskul_join') {
            if (!ap_can_see_student($pdo, $sid)) throw new RuntimeException('Siswa tidak ditemukan.');
            $pdo->prepare("INSERT IGNORE INTO extracurricular_members (extracurricular_id, student_id, status) VALUES (?,?,?)")->execute([(int)$_POST['extracurricular_id'], $sid, $isAdmin ? 'aktif' : 'diajukan']);
            ap_go('kesiswaan.php?tab=ekskul', $isAdmin ? 'Anggota ditambahkan.' : 'Pendaftaran terkirim, menunggu persetujuan pembina/admin.');
        }
        if ($action === 'ekskul_member') {
            if (!$isAdmin && !has_role(['guru'])) throw new RuntimeException('Tidak diizinkan.');
            $st = in_array($_POST['status'] ?? '', ['aktif','keluar'], true) ? $_POST['status'] : 'aktif';
            $pdo->prepare('UPDATE extracurricular_members SET status=? WHERE id=?')->execute([$st, (int)$_POST['id']]); ap_go('kesiswaan.php?tab=ekskul', 'Status anggota diperbarui.');
        }
        if ($action === 'letter_request') {
            if (!ap_can_see_student($pdo, $sid)) throw new RuntimeException('Siswa tidak ditemukan.');
            $purpose = trim((string)$_POST['purpose']); if ($purpose === '') throw new RuntimeException('Keperluan wajib diisi.');
            $pdo->prepare('INSERT INTO letter_requests (student_id, requested_by, template_id, purpose) VALUES (?,?,?,?)')->execute([$sid, $me, ((int)$_POST['template_id']) ?: null, mb_substr($purpose, 0, 255)]);
            notify_admin($pdo, 'Pengajuan surat online', current_user()['name'] . ' mengajukan surat: ' . $purpose, 'surat');
            ap_go('kesiswaan.php?tab=surat', 'Pengajuan surat terkirim.');
        }
        if ($action === 'letter_request_update') {
            if (!has_role(LETTER_MANAGERS)) throw new RuntimeException('Tidak diizinkan.');
            $q = $pdo->prepare('SELECT * FROM letter_requests WHERE id=?'); $q->execute([(int)$_POST['id']]); $rq = $q->fetch(); if (!$rq) throw new RuntimeException('Pengajuan tidak ditemukan.');
            $status = in_array($_POST['status'] ?? '', ['diajukan','diproses','selesai','ditolak'], true) ? $_POST['status'] : 'diproses';
            $letterId = null; $num = trim((string)($_POST['letter_number'] ?? ''));
            if ($num !== '') { $l = $pdo->prepare('SELECT id FROM letters WHERE number=? LIMIT 1'); $l->execute([$num]); $letterId = $l->fetchColumn() ?: null; if (!$letterId) throw new RuntimeException('Nomor surat tidak ditemukan di Arsip Surat.'); }
            $pdo->prepare('UPDATE letter_requests SET status=?, admin_note=?, letter_id=COALESCE(?, letter_id) WHERE id=?')->execute([$status, trim((string)$_POST['admin_note']) ?: null, $letterId, $rq['id']]);
            ap_notify_student_and_parents($pdo, (int)$rq['student_id'], 'Pengajuan surat: ' . $status, trim((string)$_POST['admin_note']), 'kesiswaan.php?tab=surat');
            ap_go('kesiswaan.php?tab=surat', 'Status pengajuan diperbarui.');
        }
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $ex instanceof RuntimeException ? $ex->getMessage() : 'Gagal memproses: ' . $ex->getMessage();
    }
}

/* ---------------- Kartu pelajar cetak ---------------- */
if ($tab === 'kartu' && isset($_GET['print'])) {
    $ids = [];
    if ($myIds !== null) $ids = $myIds;
    elseif (!empty($_GET['student_id'])) $ids = [(int)$_GET['student_id']];
    elseif (!empty($_GET['class_id'])) $ids = array_map(fn($s) => (int)$s['id'], ap_students_in_class($pdo, (int)$_GET['class_id']));
    $school = $pdo->query('SELECT * FROM school_settings WHERE id=1')->fetch() ?: [];
    $cards = [];
    foreach ($ids as $id) { $s = ks_student($pdo, $id); if ($s) { $s['token'] = ap_card_token($pdo, 'students', $id); $s['photo'] = $s['user_id'] ? user_photo((int)$s['user_id']) : null; $cards[] = $s; } }
    ?><!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Kartu <?=e(ap_term('siswa'))?></title><link rel="stylesheet" href="<?=e(asset_url('assets/css/app.css'))?>"><link rel="stylesheet" href="<?=e(asset_url('assets/css/akademik-plus.css'))?>"><style>body{background:#fff;padding:10px}.wrap{display:flex;flex-wrap:wrap;gap:8mm}</style></head><body>
<div class="ap-noprint"><button class="btn primary" onclick="window.print()">Cetak</button><button class="btn" onclick="history.back()">Kembali</button></div><div class="wrap">
<?php foreach ($cards as $s): ?><div class="ap-idcard"><div class="h"><?php if (!empty($school['school_logo'])): ?><img src="<?=e($school['school_logo'])?>" alt=""><?php endif; ?><span>KARTU <?=e(strtoupper(ap_term('siswa')))?> · <?=e(strtoupper((string)($school['school_name'] ?? '')))?></span></div>
<div class="b"><div class="ph"><?php if ($s['photo']): ?><img src="<?=e($s['photo'])?>" alt=""><?php else: ?><?=e(mb_strtoupper(mb_substr($s['full_name'], 0, 1)))?><?php endif; ?></div>
<div class="d"><b><?=e($s['full_name'])?></b>NISN: <?=e($s['nisn'] ?: '-')?><br>NIS: <?=e($s['nis'] ?: '-')?><br><?=e(ap_term('kelas'))?>: <?=e($s['class_name'] ?: '-')?><br>TTL: <?=e(trim(($s['birth_place'] ?? '') . ', ' . ap_date($s['birth_date']), ', '))?></div>
<div class="qr"><div data-qr="<?=e(ap_abs_url('kartu-verify.php?t=' . $s['token']))?>" data-size="70"></div></div></div><div class="f">Pindai QR untuk verifikasi & absensi · <?=e($school['school_website'] ?? '')?></div></div><?php endforeach; ?>
</div><?=qr_scripts()?></body></html><?php
    exit;
}

/* ---------------- Tampilan ---------------- */
$classes = ap_classes($pdo);
$tabs = ['catatan' => 'Prestasi & pelanggaran'];
if ($isAdmin) $tabs += ['profil' => 'Profil lengkap', 'mutasi' => 'Mutasi & riwayat'];
$tabs += ['cuti' => 'Cuti / mengundurkan diri'];
if ($isAdmin) $tabs += ['alumni' => 'Alumni & tracer', 'ortu' => 'Akun orang tua', 'field' => 'Field tambahan'];
$tabs += ['kartu' => 'Kartu ' . strtolower(ap_term('siswa')), 'ekskul' => 'Ekstrakurikuler', 'surat' => 'Pengajuan surat'];
if (!isset($tabs[$tab])) $tab = 'catatan';
$scopeSql = $myIds === null ? '1=1' : ('s.id IN (' . ($myIds ? implode(',', array_map('intval', $myIds)) : '0') . ')');
$allStudents = $pdo->query("SELECT s.id, CONCAT(s.full_name, ' — ', COALESCE(c.name,'tanpa kelas'), IF(s.status<>'aktif', CONCAT(' (', s.status, ')'), '')) AS name FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE $scopeSql ORDER BY s.full_name LIMIT 2000")->fetchAll();
$studentPicker = fn($name = 'student_id', $sel = '') => '<label>' . e(ap_term('siswa')) . '<input list="stuList" class="stu-pick" data-target="' . $name . '" placeholder="Ketik nama..." autocomplete="off"><input type="hidden" name="' . $name . '" value="' . e($sel) . '"></label>';

ap_page_start('Kesiswaan', 'KESISWAAN', 'Catatan, mutasi, cuti, alumni, orang tua, kartu, ekstrakurikuler, dan pengajuan surat.');
echo ap_alerts($success, $error);
echo ap_tabs($tabs, $tab, 'kesiswaan.php');
echo '<datalist id="stuList">'; foreach ($allStudents as $s) echo '<option data-id="' . (int)$s['id'] . '" value="' . e($s['name']) . '">'; echo '</datalist>';

if ($tab === 'catatan'):
    $rows = $pdo->query("SELECT r.*, s.full_name, c.name AS class_name, u.name AS by_name FROM student_records r JOIN students s ON s.id=r.student_id LEFT JOIN classes c ON c.id=s.class_id LEFT JOIN users u ON u.id=r.created_by WHERE $scopeSql ORDER BY r.record_date DESC, r.id DESC LIMIT 300")->fetchAll();
    $points = $pdo->query("SELECT s.full_name, SUM(CASE WHEN r.record_type='pelanggaran' THEN r.points ELSE 0 END) AS minus, SUM(CASE WHEN r.record_type='prestasi' THEN r.points ELSE 0 END) AS plus FROM student_records r JOIN students s ON s.id=r.student_id WHERE $scopeSql GROUP BY s.id, s.full_name ORDER BY minus DESC LIMIT 10")->fetchAll(); ?>
<?php if ($canRecord): ?><section class="panel form-panel"><div class="panel-heading"><div><h2>Catat prestasi / pelanggaran</h2><p class="muted">Poin pelanggaran dijumlahkan untuk pemantauan BK. Centang notifikasi untuk mengabari siswa & orang tua.</p></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="record_save"><?=$studentPicker()?>
<label>Jenis<select name="record_type"><option value="prestasi">Prestasi</option><option value="pelanggaran">Pelanggaran</option></select></label>
<label>Tanggal<input type="date" name="record_date" value="<?=date('Y-m-d')?>"></label><label>Keterangan<input name="title" required placeholder="Juara 1 MTQ / Terlambat masuk"></label>
<label>Tingkat / kategori<input name="level_category" placeholder="Kabupaten / Ringan"></label><label>Poin<input type="number" name="points" value="0"></label>
<label class="span-2">Catatan<textarea name="notes" rows="2"></textarea></label><label class="span-2"><span><input type="checkbox" name="notify" value="1" checked> Kirim notifikasi ke siswa & orang tua</span></label>
<div class="form-actions"><button class="btn primary">Simpan</button></div></form></section><?php endif; ?>
<?php if ($points && $isStaff): ?><section class="panel"><div class="panel-heading"><div><h2>Poin pelanggaran tertinggi</h2></div></div><?=ap_bar_chart(array_column(array_filter($points, fn($p) => $p['minus'] > 0), 'minus', 'full_name'), ' poin')?></section><?php endif; ?>
<section class="panel"><div class="table-wrap"><table class="data-table"><thead><tr><th>Tanggal</th><th>Nama</th><th>Jenis</th><th>Keterangan</th><th>Tingkat</th><th>Poin</th><?php if ($canRecord): ?><th></th><?php endif; ?></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><td><?=e(ap_date($r['record_date']))?></td><td><?=e($r['full_name'])?><br><small class="muted"><?=e($r['class_name'])?></small></td><td><span class="ap-pill <?=$r['record_type'] === 'prestasi' ? 'ok' : 'bad'?>"><?=e(ucfirst($r['record_type']))?></span></td><td><?=e($r['title'])?><?php if ($r['notes']): ?><br><small class="muted"><?=e($r['notes'])?></small><?php endif; ?></td><td><?=e($r['level_category'])?></td><td><?=(int)$r['points']?></td>
<?php if ($canRecord): ?><td><form method="post" class="inline-form" onsubmit="return confirm('Hapus catatan?')"><?=ap_csrf_field()?><input type="hidden" name="action" value="record_delete"><input type="hidden" name="id" value="<?=(int)$r['id']?>"><button class="btn tiny danger-btn">Hapus</button></form></td><?php endif; ?></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$rows): ?><div class="empty-state"><strong>Belum ada catatan</strong></div><?php endif; ?></section>

<?php elseif ($tab === 'profil'):
    $sid = (int)($_GET['student_id'] ?? 0); $s = $sid ? ks_student($pdo, $sid) : null;
    $fields = $pdo->query('SELECT * FROM student_field_defs WHERE is_active=1 ORDER BY sort_order, id')->fetchAll(); ?>
<form method="get" class="ap-filter"><input type="hidden" name="tab" value="profil"><?=$studentPicker('student_id', (string)$sid)?><button class="btn primary">Buka profil</button></form>
<?php if ($s): $vals = []; $q = $pdo->prepare('SELECT field_id, value FROM student_field_values WHERE student_id=?'); $q->execute([$sid]); foreach ($q->fetchAll() as $v) $vals[(int)$v['field_id']] = $v['value'];
    $edu = $pdo->prepare('SELECT * FROM student_education WHERE student_id=? ORDER BY year_in'); $edu->execute([$sid]); $edu = $edu->fetchAll();
    $hist = $pdo->prepare('SELECT h.*, u.name AS by_name FROM student_history h LEFT JOIN users u ON u.id=h.created_by WHERE h.student_id=? ORDER BY h.event_date DESC, h.id DESC'); $hist->execute([$sid]); $hist = $hist->fetchAll();
    $txt = fn($k, $label, $type = 'text') => '<label>' . e($label) . '<input type="' . $type . '" name="' . $k . '" value="' . e($s[$k] ?? '') . '"></label>'; ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2><?=e($s['full_name'])?></h2><p class="muted"><?=e(ap_term('kelas'))?> <?=e($s['class_name'] ?: '-')?> · NISN <?=e($s['nisn'] ?: '-')?> · Status <?=e($s['status'])?>. Biodata dasar diubah di menu Data Siswa.</p></div><a class="btn" target="_blank" href="kesiswaan.php?tab=kartu&print=1&student_id=<?=$sid?>"><i class="fa-solid fa-id-card"></i> Kartu</a></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="profile_save"><input type="hidden" name="student_id" value="<?=$sid?>">
<?=$txt('nis', 'NIS')?><?=$txt('entry_year', 'Tahun masuk', 'number')?><label class="span-2">Alamat<textarea name="address" rows="2"><?=e($s['address'])?></textarea></label>
<div class="span-2"><h3>Data orang tua / wali</h3></div>
<?=$txt('father_name', 'Nama ayah')?><?=$txt('father_job', 'Pekerjaan ayah')?><?=$txt('father_phone', 'HP ayah', 'tel')?><?=$txt('mother_name', 'Nama ibu')?><?=$txt('mother_job', 'Pekerjaan ibu')?><?=$txt('mother_phone', 'HP ibu', 'tel')?>
<?=$txt('guardian_name', 'Nama wali')?><?=$txt('guardian_relation', 'Hubungan wali')?><?=$txt('guardian_job', 'Pekerjaan wali')?><?=$txt('guardian_phone', 'HP wali', 'tel')?><?=$txt('parent_phone', 'HP utama untuk notifikasi (WA)', 'tel')?>
<?php if ($fields): ?><div class="span-2"><h3>Data tambahan</h3></div><?php foreach ($fields as $f): $v = $vals[(int)$f['id']] ?? ''; ?><label><?=e($f['label'])?>
<?php if ($f['field_type'] === 'select'): ?><select name="custom[<?=(int)$f['id']?>]"><option value=""></option><?php foreach (array_map('trim', explode(',', (string)$f['options'])) as $o): ?><option <?=$o === $v ? 'selected' : ''?>><?=e($o)?></option><?php endforeach; ?></select>
<?php else: ?><input type="<?=e($f['field_type'])?>" name="custom[<?=(int)$f['id']?>]" value="<?=e($v)?>"><?php endif; ?></label><?php endforeach; endif; ?>
<div class="form-actions"><button class="btn primary">Simpan profil</button></div></form></section>
<div class="ap-grid"><section class="panel"><div class="panel-heading"><div><h2>Riwayat pendidikan</h2></div></div>
<table class="data-table ap-table-tight"><tbody><?php foreach ($edu as $ed): ?><tr><td><?=e($ed['level'])?></td><td><?=e($ed['school_name'])?></td><td><?=e($ed['year_in'])?>–<?=e($ed['year_out'])?></td><td><form method="post" class="inline-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="edu_delete"><input type="hidden" name="student_id" value="<?=$sid?>"><input type="hidden" name="id" value="<?=(int)$ed['id']?>"><button class="btn tiny danger-btn">×</button></form></td></tr><?php endforeach; ?></tbody></table>
<form method="post" class="data-form" style="margin-top:10px"><?=ap_csrf_field()?><input type="hidden" name="action" value="edu_save"><input type="hidden" name="student_id" value="<?=$sid?>"><label>Jenjang<input name="level" list="lvList" placeholder="TK/SD/SMP"></label><label>Nama sekolah<input name="school_name" required></label><label>Tahun masuk<input type="number" name="year_in"></label><label>Tahun lulus<input type="number" name="year_out"></label><div class="form-actions"><button class="btn tiny primary">Tambah</button></div></form>
<datalist id="lvList"><option>TK/RA</option><option>SD/MI</option><option>SMP/MTs</option><option>SMA/MA/SMK</option><option>Pesantren</option></datalist></section>
<section class="panel"><div class="panel-heading"><div><h2>Riwayat perpindahan</h2></div></div>
<?php if (!$hist): ?><p class="muted">Belum ada riwayat.</p><?php endif; ?><?php foreach ($hist as $h): ?><div class="announcement-row"><span class="announcement-dot"></span><div><strong><?=e($historyLabels[$h['event_type']] ?? $h['event_type'])?></strong> <?=e(trim(($h['from_class'] ?? '') . ($h['to_class'] ? ' → ' . $h['to_class'] : '')))?><p><?=e(ap_date($h['event_date']))?> · <?=e($h['notes'])?> · oleh <?=e($h['by_name'] ?: '-')?></p></div></div><?php endforeach; ?></section></div>
<?php endif; ?>

<?php elseif ($tab === 'mutasi'):
    $hist = $pdo->query('SELECT h.*, s.full_name FROM student_history h JOIN students s ON s.id=h.student_id ORDER BY h.event_date DESC, h.id DESC LIMIT 200')->fetchAll(); ?>
<div class="ap-grid"><section class="panel form-panel"><div class="panel-heading"><div><h2>Pindah kelas / jurusan</h2></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="move_class"><?=$studentPicker()?><label>Kelas tujuan<select name="to_class" required><?=ap_options($classes, '', 'id', 'label', 'Pilih')?></select></label><label class="span-2">Alasan<input name="notes"></label><div class="form-actions"><button class="btn primary">Pindahkan</button></div></form></section>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Mutasi masuk / keluar</h2><p class="muted">Mutasi keluar menonaktifkan akun login siswa. Siswa mutasi masuk ditambahkan dulu di Data Siswa, lalu dicatat di sini.</p></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="mutation"><?=$studentPicker()?><label>Jenis<select name="kind"><option value="mutasi_keluar">Mutasi keluar (pindah sekolah)</option><option value="mutasi_masuk">Mutasi masuk (dari sekolah lain)</option><option value="aktif_kembali">Aktif kembali</option></select></label><label class="span-2">Sekolah asal/tujuan & alasan<input name="notes"></label><div class="form-actions"><button class="btn primary">Catat</button></div></form></section></div>
<section class="panel"><div class="panel-heading"><div><h2>Riwayat perpindahan siswa</h2></div></div><div class="table-wrap"><table class="data-table"><thead><tr><th>Tanggal</th><th>Nama</th><th>Peristiwa</th><th>Dari</th><th>Ke</th><th>Catatan</th></tr></thead><tbody>
<?php foreach ($hist as $h): ?><tr><td><?=e(ap_date($h['event_date']))?></td><td><a class="text-link" href="kesiswaan.php?tab=profil&student_id=<?=(int)$h['student_id']?>"><?=e($h['full_name'])?></a></td><td><?=e($historyLabels[$h['event_type']] ?? $h['event_type'])?></td><td><?=e($h['from_class'])?></td><td><?=e($h['to_class'])?></td><td><?=e($h['notes'])?></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$hist): ?><div class="empty-state"><strong>Belum ada riwayat</strong></div><?php endif; ?></section>

<?php elseif ($tab === 'cuti'):
    $rows = $pdo->query("SELECT l.*, s.full_name, c.name AS class_name FROM student_leaves l JOIN students s ON s.id=l.student_id LEFT JOIN classes c ON c.id=s.class_id WHERE $scopeSql ORDER BY (l.status='diajukan') DESC, l.id DESC LIMIT 200")->fetchAll(); ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Ajukan cuti / pengunduran diri</h2><p class="muted">Pengajuan diperiksa admin sekolah. Bila disetujui, status siswa berubah (cuti = nonaktif, mengundurkan diri = keluar).</p></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="leave_submit">
<?php if ($myIds !== null && count($allStudents) === 1): ?><input type="hidden" name="student_id" value="<?=(int)$allStudents[0]['id']?>"><?php elseif ($myIds !== null): ?><label><?=e(ap_term('siswa'))?><select name="student_id"><?=ap_options($allStudents, '')?></select></label><?php else: ?><?=$studentPicker()?><?php endif; ?>
<label>Jenis<select name="leave_type"><option value="cuti">Cuti sementara</option><option value="mengundurkan_diri">Mengundurkan diri</option></select></label><label>Mulai<input type="date" name="start_date"></label><label>Sampai (khusus cuti)<input type="date" name="end_date"></label>
<label class="span-2">Alasan<textarea name="reason" rows="2" required></textarea></label><div class="form-actions"><button class="btn primary">Kirim pengajuan</button></div></form></section>
<section class="panel"><div class="table-wrap"><table class="data-table"><thead><tr><th>Diajukan</th><th>Nama</th><th>Jenis</th><th>Periode</th><th>Alasan</th><th>Status</th><?php if ($isAdmin): ?><th>Keputusan</th><?php endif; ?></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><td><?=e(ap_date($r['created_at']))?></td><td><?=e($r['full_name'])?></td><td><?=e(str_replace('_', ' ', $r['leave_type']))?></td><td><?=e(ap_date($r['start_date']))?> – <?=e(ap_date($r['end_date']))?></td><td><?=e($r['reason'])?></td>
<td><span class="ap-pill <?=['diajukan' => 'warn', 'disetujui' => 'ok', 'ditolak' => 'bad'][$r['status']]?>"><?=e($r['status'])?></span><?php if ($r['decision_note']): ?><br><small><?=e($r['decision_note'])?></small><?php endif; ?></td>
<?php if ($isAdmin): ?><td><?php if ($r['status'] === 'diajukan'): ?><form method="post" class="inline-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="leave_decide"><input type="hidden" name="id" value="<?=(int)$r['id']?>"><input name="decision_note" placeholder="Catatan" style="width:120px"><button class="btn tiny primary" name="decision" value="disetujui">Setujui</button><button class="btn tiny danger-btn" name="decision" value="ditolak">Tolak</button></form><?php endif; ?></td><?php endif; ?></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$rows): ?><div class="empty-state"><strong>Belum ada pengajuan</strong></div><?php endif; ?></section>

<?php elseif ($tab === 'alumni'):
    $year = (int)($_GET['year'] ?? 0);
    $sql = "SELECT s.id, s.full_name, s.nisn, a.graduation_year, a.activity, a.institution, a.phone, a.notes FROM students s LEFT JOIN alumni_tracer a ON a.student_id=s.id WHERE s.status='lulus'" . ($year ? ' AND a.graduation_year=' . $year : '') . ' ORDER BY a.graduation_year DESC, s.full_name';
    $rows = $pdo->query($sql)->fetchAll(); $stat = []; foreach ($rows as $r) $stat[$r['activity'] ? ucfirst($r['activity']) : 'Belum terlacak'] = ($stat[$r['activity'] ? ucfirst($r['activity']) : 'Belum terlacak'] ?? 0) + 1; ?>
<form class="ap-filter" method="get"><input type="hidden" name="tab" value="alumni"><label>Tahun lulus<input type="number" name="year" value="<?=$year ?: ''?>"></label><button class="btn primary">Filter</button></form>
<div class="ap-grid"><section class="panel"><div class="panel-heading"><div><h2>Sebaran kegiatan alumni</h2><p class="muted">Siswa berstatus lulus otomatis masuk daftar ini.</p></div></div><?=ap_bar_chart($stat, ' orang')?></section></div>
<section class="panel"><div class="table-wrap"><table class="data-table ap-table-tight"><thead><tr><th>Nama</th><th>Lulus</th><th>Kegiatan</th><th>Instansi/kampus</th><th>HP</th><th>Catatan</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><form method="post"><?=ap_csrf_field()?><input type="hidden" name="action" value="alumni_save"><input type="hidden" name="student_id" value="<?=(int)$r['id']?>">
<td><?=e($r['full_name'])?></td><td><input class="ap-score" name="graduation_year" value="<?=e($r['graduation_year'])?>"></td>
<td><select name="activity"><option value=""></option><?php foreach (['kuliah','kerja','wirausaha','mondok','lainnya'] as $a): ?><option <?=$r['activity'] === $a ? 'selected' : ''?>><?=$a?></option><?php endforeach; ?></select></td>
<td><input name="institution" value="<?=e($r['institution'])?>"></td><td><input name="phone" value="<?=e($r['phone'])?>" style="width:110px"></td><td><input name="notes" value="<?=e($r['notes'])?>"></td><td><button class="btn tiny primary">Simpan</button></td></form></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$rows): ?><div class="empty-state"><strong>Belum ada alumni</strong><p>Siswa berstatus lulus (lewat menu Akademik > Kenaikan & kelulusan) akan tampil di sini.</p></div><?php endif; ?></section>

<?php elseif ($tab === 'ortu'):
    $links = $pdo->query('SELECT p.id, p.relation, u.name, u.username, u.is_active, s.full_name, c.name AS class_name FROM parent_students p JOIN users u ON u.id=p.user_id JOIN students s ON s.id=p.student_id LEFT JOIN classes c ON c.id=s.class_id ORDER BY u.name')->fetchAll(); ?>
<div class="ap-grid"><section class="panel form-panel"><div class="panel-heading"><div><h2>Buat akun orang tua baru</h2><p class="muted">Satu akun orang tua dapat dihubungkan ke beberapa anak.</p></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="parent_create"><?=$studentPicker()?><label>Hubungan<select name="relation"><option>Ayah</option><option>Ibu</option><option>Wali</option></select></label><label>Nama orang tua<input name="name" required></label><label>Username<input name="username" required></label><label>Kata sandi (min. 8)<input type="password" name="password" minlength="8" required></label><div class="form-actions"><button class="btn primary">Buat & hubungkan</button></div></form></section>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Hubungkan akun yang sudah ada</h2><p class="muted">Untuk kakak-adik: hubungkan akun orang tua yang sama ke anak berikutnya.</p></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="parent_link"><?=$studentPicker()?><label>Username orang tua<input name="username" required></label><label>Hubungan<select name="relation"><option>Ayah</option><option>Ibu</option><option>Wali</option></select></label><div class="form-actions"><button class="btn primary">Hubungkan</button></div></form></section></div>
<section class="panel"><div class="table-wrap"><table class="data-table"><thead><tr><th>Orang tua</th><th>Username</th><th>Hubungan</th><th>Anak</th><th>Kelas</th><th></th></tr></thead><tbody>
<?php foreach ($links as $l): ?><tr><td><?=e($l['name'])?></td><td><?=e($l['username'])?></td><td><?=e($l['relation'])?></td><td><?=e($l['full_name'])?></td><td><?=e($l['class_name'])?></td><td><form method="post" class="inline-form" onsubmit="return confirm('Lepas tautan?')"><?=ap_csrf_field()?><input type="hidden" name="action" value="parent_unlink"><input type="hidden" name="id" value="<?=(int)$l['id']?>"><button class="btn tiny danger-btn">Lepas</button></form></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$links): ?><div class="empty-state"><strong>Belum ada akun orang tua terhubung</strong></div><?php endif; ?></section>

<?php elseif ($tab === 'field'): $defs = $pdo->query('SELECT * FROM student_field_defs ORDER BY sort_order, id')->fetchAll(); ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Field data tambahan siswa</h2><p class="muted">Contoh: NIK, ukuran seragam, tinggi badan, riwayat penyakit. Diisi di tab Profil lengkap dan ikut di Laporan susun sendiri.</p></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="field_save"><label>Nama field<input name="label" required></label><label>Jenis<select name="field_type"><option value="text">Teks</option><option value="number">Angka</option><option value="date">Tanggal</option><option value="select">Pilihan</option></select></label><label>Pilihan (untuk jenis Pilihan, pisahkan koma)<input name="options" placeholder="S,M,L,XL"></label><label>Urutan<input type="number" name="sort_order" value="0"></label><div class="form-actions"><button class="btn primary">Tambah field</button></div></form></section>
<section class="panel"><div class="table-wrap"><table class="data-table"><thead><tr><th>Field</th><th>Jenis</th><th>Pilihan</th><th>Status</th><th></th></tr></thead><tbody>
<?php foreach ($defs as $d): ?><tr><td><?=e($d['label'])?></td><td><?=e($d['field_type'])?></td><td><?=e($d['options'])?></td><td><?=$d['is_active'] ? '<span class="ap-pill ok">Aktif</span>' : '<span class="ap-pill">Nonaktif</span>'?></td><td><form method="post" class="inline-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="field_toggle"><input type="hidden" name="id" value="<?=(int)$d['id']?>"><button class="btn tiny"><?=$d['is_active'] ? 'Nonaktifkan' : 'Aktifkan'?></button></form></td></tr><?php endforeach; ?>
</tbody></table></div></section>

<?php elseif ($tab === 'kartu'): ?>
<section class="panel"><div class="panel-heading"><div><h2>Kartu <?=e(strtolower(ap_term('siswa')))?> digital dengan QR</h2><p class="muted">QR berisi tautan verifikasi. Kartu yang sama dipakai untuk absensi QR di menu Absensi QR & Rekap.</p></div></div>
<?php if ($myIds === null): ?><form method="get" class="ap-filter" target="_blank"><input type="hidden" name="tab" value="kartu"><input type="hidden" name="print" value="1"><label>Cetak satu kelas<select name="class_id" required><?=ap_options($classes, '', 'id', 'label', 'Pilih kelas')?></select></label><button class="btn primary"><i class="fa-solid fa-print"></i> Cetak kartu</button></form>
<?php else: ?><a class="btn primary" target="_blank" href="kesiswaan.php?tab=kartu&print=1"><i class="fa-solid fa-id-card"></i> Tampilkan kartu saya</a><?php endif; ?></section>

<?php elseif ($tab === 'ekskul'):
    $list = $pdo->query("SELECT e.*, (SELECT COUNT(*) FROM extracurricular_members m WHERE m.extracurricular_id=e.id AND m.status='aktif') AS members FROM extracurriculars e ORDER BY e.status, e.name")->fetchAll();
    $members = $pdo->query("SELECT m.*, s.full_name, c.name AS class_name, e.name AS ekskul FROM extracurricular_members m JOIN students s ON s.id=m.student_id LEFT JOIN classes c ON c.id=s.class_id JOIN extracurriculars e ON e.id=m.extracurricular_id WHERE $scopeSql ORDER BY (m.status='diajukan') DESC, e.name, s.full_name")->fetchAll(); ?>
<?php if ($isAdmin): ?><section class="panel form-panel"><div class="panel-heading"><div><h2>Tambah / ubah ekstrakurikuler</h2></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="ekskul_save"><label>Nama<input name="name" required></label><label>Pembina<input name="coach"></label><label>Jadwal<input name="schedule_text" placeholder="Jumat 14.00-16.00"></label><label>Status<select name="status"><option>aktif</option><option>nonaktif</option></select></label><div class="form-actions"><button class="btn primary">Simpan</button></div></form></section><?php endif; ?>
<section class="panel"><div class="panel-heading"><div><h2>Daftar ekstrakurikuler</h2></div></div><div class="table-wrap"><table class="data-table"><thead><tr><th>Nama</th><th>Pembina</th><th>Jadwal</th><th>Anggota aktif</th><th>Status</th><th>Daftar</th></tr></thead><tbody>
<?php foreach ($list as $x): ?><tr><td><?=e($x['name'])?></td><td><?=e($x['coach'])?></td><td><?=e($x['schedule_text'])?></td><td><?=(int)$x['members']?></td><td><?=e($x['status'])?></td>
<td><?php if ($x['status'] === 'aktif'): ?><form method="post" class="inline-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="ekskul_join"><input type="hidden" name="extracurricular_id" value="<?=(int)$x['id']?>">
<?php if ($myIds !== null): ?><select name="student_id"><?=ap_options($allStudents, '')?></select><?php else: ?><select name="student_id" style="max-width:180px"><?=ap_options($allStudents, '', 'id', 'name', 'Pilih siswa')?></select><?php endif; ?><button class="btn tiny primary">Daftar</button></form><?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$list): ?><div class="empty-state"><strong>Belum ada ekstrakurikuler</strong></div><?php endif; ?></section>
<section class="panel"><div class="panel-heading"><div><h2>Keanggotaan</h2></div></div><div class="table-wrap"><table class="data-table"><thead><tr><th>Ekskul</th><th>Nama</th><th>Kelas</th><th>Status</th><?php if ($isStaff): ?><th></th><?php endif; ?></tr></thead><tbody>
<?php foreach ($members as $m): ?><tr><td><?=e($m['ekskul'])?></td><td><?=e($m['full_name'])?></td><td><?=e($m['class_name'])?></td><td><span class="ap-pill <?=$m['status'] === 'aktif' ? 'ok' : ($m['status'] === 'diajukan' ? 'warn' : '')?>"><?=e($m['status'])?></span></td>
<?php if ($isStaff): ?><td><form method="post" class="inline-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="ekskul_member"><input type="hidden" name="id" value="<?=(int)$m['id']?>"><?php if ($m['status'] !== 'aktif'): ?><button class="btn tiny primary" name="status" value="aktif">Terima</button><?php endif; ?><?php if ($m['status'] !== 'keluar'): ?><button class="btn tiny" name="status" value="keluar">Keluarkan</button><?php endif; ?></form></td><?php endif; ?></tr><?php endforeach; ?>
</tbody></table></div></section>

<?php elseif ($tab === 'surat'):
    letters_ensure_schema($pdo);
    $tpls = $pdo->query('SELECT id, code, name FROM letter_templates WHERE is_active=1 ORDER BY name')->fetchAll();
    $rows = $pdo->query("SELECT r.*, s.full_name, c.name AS class_name, t.name AS template_name, t.code, l.number AS letter_number, l.verify_token FROM letter_requests r JOIN students s ON s.id=r.student_id LEFT JOIN classes c ON c.id=s.class_id LEFT JOIN letter_templates t ON t.id=r.template_id LEFT JOIN letters l ON l.id=r.letter_id WHERE $scopeSql ORDER BY (r.status IN ('diajukan','diproses')) DESC, r.id DESC LIMIT 200")->fetchAll();
    $canLetters = has_role(LETTER_MANAGERS); ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Ajukan surat online</h2><p class="muted">Contoh: surat keterangan aktif untuk beasiswa, surat izin, rekomendasi. Status dapat dipantau di bawah.</p></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="letter_request">
<?php if ($myIds !== null && count($allStudents) === 1): ?><input type="hidden" name="student_id" value="<?=(int)$allStudents[0]['id']?>"><?php elseif ($myIds !== null): ?><label><?=e(ap_term('siswa'))?><select name="student_id"><?=ap_options($allStudents, '')?></select></label><?php else: ?><?=$studentPicker()?><?php endif; ?>
<label>Jenis surat<select name="template_id"><?=ap_options($tpls, '', 'id', 'name', 'Lainnya')?></select></label><label class="span-2">Keperluan<input name="purpose" required placeholder="Persyaratan beasiswa PIP"></label><div class="form-actions"><button class="btn primary">Kirim pengajuan</button></div></form></section>
<section class="panel"><div class="table-wrap"><table class="data-table"><thead><tr><th>Tanggal</th><th>Nama</th><th>Surat</th><th>Keperluan</th><th>Status</th><?php if ($canLetters): ?><th>Proses</th><?php endif; ?></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><td><?=e(ap_date($r['created_at']))?></td><td><?=e($r['full_name'])?><br><small class="muted"><?=e($r['class_name'])?></small></td><td><?=e($r['template_name'] ?: 'Lainnya')?></td><td><?=e($r['purpose'])?></td>
<td><span class="ap-pill <?=['diajukan' => 'warn', 'diproses' => 'info', 'selesai' => 'ok', 'ditolak' => 'bad'][$r['status']]?>"><?=e($r['status'])?></span><?php if ($r['admin_note']): ?><br><small><?=e($r['admin_note'])?></small><?php endif; ?><?php if ($r['letter_number']): ?><br><small>No. <?=e($r['letter_number'])?></small> <?php if ($r['verify_token']): ?><a class="text-link" target="_blank" href="letter-verify.php?t=<?=e($r['verify_token'])?>">cek keaslian</a><?php endif; ?><?php endif; ?></td>
<?php if ($canLetters): ?><td><a class="btn tiny" href="letters.php?view=form&dir=out&template=<?=e($r['code'] ?? '')?>&student=<?=(int)$r['student_id']?>">Buat surat</a>
<form method="post" class="inline-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="letter_request_update"><input type="hidden" name="id" value="<?=(int)$r['id']?>"><select name="status"><?php foreach (['diajukan','diproses','selesai','ditolak'] as $s): ?><option <?=$r['status'] === $s ? 'selected' : ''?>><?=$s?></option><?php endforeach; ?></select><input name="letter_number" placeholder="No. surat (opsional)" style="width:130px"><input name="admin_note" placeholder="Catatan" value="<?=e($r['admin_note'])?>" style="width:120px"><button class="btn tiny primary">Simpan</button></form></td><?php endif; ?></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$rows): ?><div class="empty-state"><strong>Belum ada pengajuan surat</strong></div><?php endif; ?></section>
<?php endif; ?>
<script>
// Pemilih siswa: ketik nama, id tersimpan di input tersembunyi.
document.querySelectorAll('.stu-pick').forEach(function(inp){var h=inp.parentElement.querySelector('input[type=hidden]');var opts=document.querySelectorAll('#stuList option');
if(h.value){opts.forEach(function(o){if(o.dataset.id===h.value)inp.value=o.value;});}
inp.addEventListener('input',function(){h.value='';opts.forEach(function(o){if(o.value===inp.value)h.value=o.dataset.id;});});
inp.form&&inp.form.addEventListener('submit',function(ev){if(!h.value){ev.preventDefault();alert('Pilih siswa dari daftar saran.');inp.focus();}});});
</script>
<?php ap_page_end();
