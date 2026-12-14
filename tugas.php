<?php
// Tugas & pengumpulan (D09/E13): guru membuat tugas per kelas & mapel, siswa mengumpulkan file/tautan/teks,
// guru menilai + umpan balik, nilai bisa disalin ke Input nilai (jenis Tugas). Orang tua memantau status.
require_once __DIR__ . '/includes/bootstrap.php';
require_role(['super_admin','admin_tu','guru','siswa','orang_tua']);
require_feature_access('tugas');

$isTeacher = has_role(['super_admin','admin_tu','guru']);
$isStudent = has_role(['siswa']);
$me = (int)current_user()['id'];
$myIds = ap_visible_student_ids($pdo);
$error = ''; $success = ap_flash();

if (!empty($_GET['file'])) {
    $st = $pdo->prepare('SELECT * FROM assignment_submissions WHERE id=?'); $st->execute([(int)$_GET['file']]); $sb = $st->fetch();
    if (!$sb || (!$isTeacher && !in_array((int)$sb['student_id'], $myIds ?? [], true))) { http_response_code(404); exit('Berkas tidak ditemukan.'); }
    ap_send_file((string)$sb['file_path'], $sb['file_name']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if (in_array($action, ['task_save','task_toggle','task_delete','grade','push_grades'], true) && !$isTeacher) throw new RuntimeException('Hanya guru.');
        if ($action === 'task_save') {
            $title = trim((string)$_POST['title']); $class = trim((string)$_POST['class_name']); $subject = trim((string)$_POST['subject_name']);
            if ($title === '' || $class === '' || $subject === '') throw new RuntimeException('Judul, kelas, dan mapel wajib diisi.');
            $link = trim((string)($_POST['link_url'] ?? '')); if ($link !== '' && !filter_var($link, FILTER_VALIDATE_URL)) throw new RuntimeException('Tautan harus URL lengkap.');
            $due = trim((string)$_POST['due_date']); $due = $due !== '' ? str_replace('T', ' ', $due) . (strlen($due) === 16 ? ':00' : '') : null;
            $id = (int)($_POST['id'] ?? 0);
            $vals = [$title, $subject, $class, trim((string)$_POST['description']) ?: null, $due, max(1, (float)($_POST['max_score'] ?? 100)), $link ?: null];
            if ($id) $pdo->prepare('UPDATE assignments SET title=?, subject_name=?, class_name=?, description=?, due_date=?, max_score=?, link_url=? WHERE id=?' . (has_role(['super_admin','admin_tu']) ? '' : ' AND created_by=' . $me))->execute(array_merge($vals, [$id]));
            else {
                $pdo->prepare("INSERT INTO assignments (title, subject_name, class_name, description, due_date, max_score, link_url, status, created_by) VALUES (?,?,?,?,?,?,?,'aktif',?)")->execute(array_merge($vals, [$me]));
                $cq = $pdo->prepare('SELECT id FROM classes WHERE name=?'); $cq->execute([$class]);
                foreach ($cq->fetchAll(PDO::FETCH_COLUMN) as $cid) foreach (ap_students_in_class($pdo, (int)$cid) as $s) ap_notify_student_and_parents($pdo, (int)$s['id'], 'Tugas baru: ' . $title, $subject . ($due ? ' · tenggat ' . date('d/m H:i', strtotime($due)) : ''), 'tugas.php');
            }
            ap_go('tugas.php', 'Tugas disimpan.');
        }
        if ($action === 'task_toggle') { $pdo->prepare("UPDATE assignments SET status=IF(status='aktif','ditutup','aktif') WHERE id=?")->execute([(int)$_POST['id']]); ap_go('tugas.php', 'Status tugas diperbarui.'); }
        if ($action === 'task_delete') {
            $q = $pdo->prepare('SELECT file_path FROM assignment_submissions WHERE assignment_id=?'); $q->execute([(int)$_POST['id']]); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $f) ap_delete_file($f);
            $pdo->prepare('DELETE FROM assignment_submissions WHERE assignment_id=?')->execute([(int)$_POST['id']]);
            $pdo->prepare('DELETE FROM assignments WHERE id=?')->execute([(int)$_POST['id']]); ap_go('tugas.php', 'Tugas dan pengumpulannya dihapus.');
        }
        if ($action === 'submit') {
            if (!$isStudent) throw new RuntimeException('Hanya siswa yang dapat mengumpulkan.');
            $stu = student_for_user($pdo, current_user()); if (!$stu) throw new RuntimeException('Akun belum terhubung ke data siswa.');
            $q = $pdo->prepare("SELECT * FROM assignments WHERE id=? AND class_name=? AND status='aktif'"); $q->execute([(int)$_POST['assignment_id'], (string)$stu['class_name']]); $task = $q->fetch();
            if (!$task) throw new RuntimeException('Tugas tidak ditemukan atau sudah ditutup.');
            $link = trim((string)($_POST['link_url'] ?? '')); if ($link !== '' && !filter_var($link, FILTER_VALIDATE_URL)) throw new RuntimeException('Tautan harus URL lengkap (https://...).');
            $text = trim((string)($_POST['answer_text'] ?? ''));
            $file = [null, null, null];
            if (!empty($_FILES['answer_file']) && $_FILES['answer_file']['error'] !== UPLOAD_ERR_NO_FILE) $file = ap_store_upload($_FILES['answer_file'], 'tugas', AP_DOC_MIMES, 10);
            if ($text === '' && $link === '' && !$file[0]) throw new RuntimeException('Isi jawaban, tautan, atau unggah berkas.');
            $old = $pdo->prepare('SELECT * FROM assignment_submissions WHERE assignment_id=? AND student_id=?'); $old->execute([$task['id'], $stu['id']]); $old = $old->fetch();
            if ($old && $old['score'] !== null) throw new RuntimeException('Tugas sudah dinilai, tidak dapat dikumpulkan ulang.');
            if ($old && $file[0]) ap_delete_file($old['file_path']);
            $pdo->prepare('INSERT INTO assignment_submissions (assignment_id, student_id, answer_text, link_url, file_path, file_name, submitted_at) VALUES (?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE answer_text=VALUES(answer_text), link_url=VALUES(link_url), file_path=COALESCE(VALUES(file_path), file_path), file_name=COALESCE(VALUES(file_name), file_name), submitted_at=NOW()')
                ->execute([$task['id'], $stu['id'], $text ?: null, $link ?: null, $file[0], $file[2]]);
            if ($task['created_by']) ap_notify($pdo, (int)$task['created_by'], 'Pengumpulan tugas: ' . $task['title'], $stu['full_name'] . ' (' . $stu['class_name'] . ')', 'tugas.php?id=' . $task['id']);
            ap_go('tugas.php', 'Tugas terkumpul' . ($task['due_date'] && $task['due_date'] < date('Y-m-d H:i:s') ? ' (melewati tenggat)' : '') . '.');
        }
        if ($action === 'grade') {
            $tid = (int)$_POST['assignment_id']; $q = $pdo->prepare('SELECT * FROM assignments WHERE id=?'); $q->execute([$tid]); $task = $q->fetch();
            $up = $pdo->prepare('UPDATE assignment_submissions SET score=?, feedback=?, graded_by=? WHERE id=? AND assignment_id=?'); $n = 0;
            foreach ((array)($_POST['score'] ?? []) as $sbId => $v) {
                $v = trim(str_replace(',', '.', (string)$v)); if ($v === '') continue;
                if (!is_numeric($v) || $v < 0 || $v > (float)$task['max_score']) throw new RuntimeException('Nilai harus 0 - ' . (float)$task['max_score'] . '.');
                $up->execute([(float)$v, trim((string)($_POST['feedback'][$sbId] ?? '')) ?: null, $me, (int)$sbId, $tid]); $n++;
            }
            ap_go('tugas.php?id=' . $tid, "$n nilai disimpan.");
        }
        if ($action === 'push_grades') {
            // Salin nilai tugas (skala 0-100) ke Input nilai sebagai Tugas ke-N pada periode aktif.
            $tid = (int)$_POST['assignment_id']; $seq = max(1, min(30, (int)$_POST['seq']));
            $q = $pdo->prepare('SELECT a.*, sub.id AS subject_id FROM assignments a LEFT JOIN subjects sub ON sub.name=a.subject_name WHERE a.id=?'); $q->execute([$tid]); $task = $q->fetch();
            $p = ap_active_period($pdo); if (!$p || !$task['subject_id']) throw new RuntimeException('Periode aktif atau mapel master tidak ditemukan.');
            $q = $pdo->prepare('SELECT student_id, score FROM assignment_submissions WHERE assignment_id=? AND score IS NOT NULL'); $q->execute([$tid]);
            $up = $pdo->prepare("INSERT INTO grade_scores (period_id, student_id, subject_id, kind, seq, score, entered_by) VALUES (?,?,?,'tugas',?,?,?) ON DUPLICATE KEY UPDATE score=VALUES(score)"); $n = 0;
            foreach ($q->fetchAll() as $r) { $up->execute([$p['id'], $r['student_id'], $task['subject_id'], $seq, round((float)$r['score'] / (float)$task['max_score'] * 100, 2), $me]); $n++; }
            ap_go('tugas.php?id=' . $tid, "$n nilai disalin ke Input nilai sebagai Tugas ke-$seq (" . ap_period_label($p) . ').');
        }
    } catch (Throwable $ex) {
        $error = $ex instanceof RuntimeException ? $ex->getMessage() : 'Gagal memproses: ' . $ex->getMessage();
    }
}

ap_page_start('Tugas & Pengumpulan', 'TUGAS', $isTeacher ? 'Buat tugas, terima pengumpulan, beri nilai & umpan balik.' : 'Daftar tugas dan pengumpulan secara online.');
echo ap_alerts($success, $error);

if ($isTeacher):
    $detail = (int)($_GET['id'] ?? 0);
    if ($detail):
        $q = $pdo->prepare('SELECT * FROM assignments WHERE id=?'); $q->execute([$detail]); $task = $q->fetch();
        $subs = $pdo->prepare("SELECT s.id AS student_id, s.full_name, sb.* FROM classes c JOIN students s ON s.class_id=c.id AND s.status='aktif' LEFT JOIN assignment_submissions sb ON sb.student_id=s.id AND sb.assignment_id=? WHERE c.name=? ORDER BY s.full_name");
        $subs->execute([$detail, (string)($task['class_name'] ?? '')]); $subs = $subs->fetchAll(); ?>
<p><a class="text-link" href="tugas.php">← Semua tugas</a></p>
<section class="panel"><div class="panel-heading"><div><h2><?=e($task['title'] ?? '')?></h2><p class="muted"><?=e(($task['subject_name'] ?? '') . ' · ' . ($task['class_name'] ?? '') . ' · tenggat ' . ($task['due_date'] ?? '-') . ' · skor maks ' . (float)($task['max_score'] ?? 100))?></p></div></div>
<?php if (!empty($task['description'])): ?><p><?=nl2br(e($task['description']))?></p><?php endif; ?>
<form method="post"><?=ap_csrf_field()?><input type="hidden" name="action" value="grade"><input type="hidden" name="assignment_id" value="<?=$detail?>">
<div class="table-wrap"><table class="data-table ap-table-tight"><thead><tr><th>Nama</th><th>Dikumpulkan</th><th>Jawaban</th><th>Nilai</th><th>Umpan balik</th></tr></thead><tbody>
<?php foreach ($subs as $s): ?><tr class="<?=$s['id'] ? '' : 'ap-muted-row'?>"><td><?=e($s['full_name'])?></td><td><?php if ($s['submitted_at']): ?><?=e(date('d/m H:i', strtotime($s['submitted_at'])))?><?=$task['due_date'] && $s['submitted_at'] > $task['due_date'] ? ' <span class="ap-pill warn">terlambat</span>' : ''?><?php else: ?>Belum<?php endif; ?></td>
<td><?php if ($s['answer_text']): ?><details><summary>Teks</summary><?=nl2br(e($s['answer_text']))?></details><?php endif; ?><?php if ($s['link_url']): ?><a class="text-link" target="_blank" rel="noopener" href="<?=e($s['link_url'])?>">Tautan</a> <?php endif; ?><?php if ($s['file_path']): ?><a class="btn tiny" href="tugas.php?file=<?=(int)$s['id']?>"><?=e(mb_strimwidth((string)$s['file_name'], 0, 24, '…'))?></a><?php endif; ?></td>
<td><?php if ($s['id']): ?><input class="ap-score" name="score[<?=(int)$s['id']?>]" value="<?=e($s['score'])?>"><?php endif; ?></td><td><?php if ($s['id']): ?><input name="feedback[<?=(int)$s['id']?>]" value="<?=e($s['feedback'])?>"><?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div><div class="form-actions" style="margin-top:10px"><button class="btn primary">Simpan nilai</button></div></form>
<form method="post" class="ap-filter" style="margin-top:14px"><?=ap_csrf_field()?><input type="hidden" name="action" value="push_grades"><input type="hidden" name="assignment_id" value="<?=$detail?>"><label>Salin nilai ke Input nilai sebagai Tugas ke-<input type="number" name="seq" min="1" max="30" value="1"></label><button class="btn">Salin ke rekap nilai</button></form></section>
<?php else:
    $classes = ap_classes($pdo); $subjects = ap_subjects($pdo);
    $where = has_role(['super_admin','admin_tu']) ? '1=1' : 'a.created_by=' . $me;
    $rows = $pdo->query("SELECT a.*, (SELECT COUNT(*) FROM assignment_submissions sb WHERE sb.assignment_id=a.id) AS n_sub, (SELECT COUNT(*) FROM assignment_submissions sb WHERE sb.assignment_id=a.id AND sb.score IS NULL) AS n_ungraded FROM assignments a WHERE $where ORDER BY a.status, a.due_date DESC, a.id DESC LIMIT 200")->fetchAll(); ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Buat tugas</h2><p class="muted">Siswa dan orang tua di kelas tersebut mendapat notifikasi.</p></div></div>
<form method="post" class="data-form" id="taskForm"><?=ap_csrf_field()?><input type="hidden" name="action" value="task_save"><input type="hidden" name="id" id="t_id">
<label>Judul<input name="title" id="t_title" required></label><label>Mapel<select name="subject_name" id="t_subject" required><?=ap_options($subjects, '', 'name', 'name', 'Pilih')?></select></label>
<label><?=e(ap_term('kelas'))?><select name="class_name" id="t_class" required><?=ap_options(array_map(fn($c) => ['name' => $c['name'], 'label' => $c['label']], $classes), '', 'name', 'label', 'Pilih')?></select></label><label>Tenggat<input type="datetime-local" name="due_date" id="t_due"></label>
<label>Skor maksimal<input type="number" name="max_score" id="t_max" value="100" min="1"></label><label>Tautan lampiran (opsional)<input name="link_url" id="t_link" placeholder="https://"></label>
<label class="span-2">Petunjuk<textarea name="description" id="t_desc" rows="3"></textarea></label><div class="form-actions"><button class="btn primary">Simpan tugas</button></div></form></section>
<section class="panel"><div class="table-wrap"><table class="data-table"><thead><tr><th>Tugas</th><th>Kelas</th><th>Tenggat</th><th>Terkumpul</th><th>Belum dinilai</th><th>Status</th><th>Aksi</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><td><a class="text-link" href="tugas.php?id=<?=(int)$r['id']?>"><?=e($r['title'])?></a><br><small class="muted"><?=e($r['subject_name'])?></small></td><td><?=e($r['class_name'])?></td><td><?=e($r['due_date'] ? date('d/m/Y H:i', strtotime($r['due_date'])) : '-')?></td><td><?=(int)$r['n_sub']?></td><td><?=(int)$r['n_ungraded']?></td><td><?=e($r['status'])?></td>
<td class="ap-actions"><a class="btn tiny primary" href="tugas.php?id=<?=(int)$r['id']?>">Nilai</a><button type="button" class="btn tiny" onclick='const r=<?=json_encode($r, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)?>;t_id.value=r.id;t_title.value=r.title;t_subject.value=r.subject_name;t_class.value=r.class_name;t_due.value=(r.due_date||"").replace(" ","T").slice(0,16);t_max.value=r.max_score;t_link.value=r.link_url||"";t_desc.value=r.description||"";window.scrollTo(0,0)'>Edit</button>
<form method="post" class="inline-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="task_toggle"><input type="hidden" name="id" value="<?=(int)$r['id']?>"><button class="btn tiny"><?=$r['status'] === 'aktif' ? 'Tutup' : 'Buka'?></button></form>
<form method="post" class="inline-form" onsubmit="return confirm('Hapus tugas beserta semua pengumpulannya?')"><?=ap_csrf_field()?><input type="hidden" name="action" value="task_delete"><input type="hidden" name="id" value="<?=(int)$r['id']?>"><button class="btn tiny danger-btn">Hapus</button></form></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$rows): ?><div class="empty-state"><strong>Belum ada tugas</strong></div><?php endif; ?></section>
<?php endif;
else:
    $in = $myIds ? implode(',', array_map('intval', $myIds)) : '0';
    $rows = $pdo->query("SELECT a.*, s.id AS sid, s.full_name, sb.id AS sb_id, sb.submitted_at, sb.score, sb.feedback, sb.file_name, sb.link_url AS sb_link, sb.answer_text FROM students s JOIN classes c ON c.id=s.class_id JOIN assignments a ON a.class_name=c.name LEFT JOIN assignment_submissions sb ON sb.assignment_id=a.id AND sb.student_id=s.id WHERE s.id IN ($in) ORDER BY (a.status='aktif') DESC, a.due_date IS NULL, a.due_date ASC LIMIT 200")->fetchAll(); ?>
<?php if (!$rows): ?><section class="panel"><div class="empty-state"><strong>Belum ada tugas</strong></div></section><?php endif; ?>
<?php foreach ($rows as $r): $late = $r['due_date'] && !$r['submitted_at'] && $r['due_date'] < date('Y-m-d H:i:s'); ?>
<section class="panel"><div class="panel-heading"><div><h2><?=e($r['title'])?></h2><p class="muted"><?=e($r['subject_name'])?> · tenggat <?=e($r['due_date'] ? date('d/m/Y H:i', strtotime($r['due_date'])) : '-')?><?=count($myIds ?? []) > 1 ? ' · ' . e($r['full_name']) : ''?></p></div>
<span class="ap-pill <?=$r['score'] !== null ? 'ok' : ($r['submitted_at'] ? 'info' : ($late ? 'bad' : 'warn'))?>"><?=$r['score'] !== null ? 'Nilai ' . e((float)$r['score']) . '/' . e((float)$r['max_score']) : ($r['submitted_at'] ? 'Terkumpul' : ($late ? 'Terlambat' : 'Belum dikumpulkan'))?></span></div>
<?php if ($r['description']): ?><p><?=nl2br(e($r['description']))?></p><?php endif; ?><?php if ($r['link_url']): ?><p><a class="text-link" target="_blank" rel="noopener" href="<?=e($r['link_url'])?>">Lampiran tugas</a></p><?php endif; ?>
<?php if ($r['feedback']): ?><div class="notice-card"><div><strong>Umpan balik guru</strong><p><?=e($r['feedback'])?></p></div></div><?php endif; ?>
<?php if ($r['submitted_at']): ?><p class="muted">Dikumpulkan <?=e(date('d/m/Y H:i', strtotime($r['submitted_at'])))?><?=$r['file_name'] ? ' · berkas ' . e($r['file_name']) : ''?><?=$r['sb_link'] ? ' · tautan' : ''?></p><?php endif; ?>
<?php if ($isStudent && $r['status'] === 'aktif' && $r['score'] === null): ?><details <?=$r['submitted_at'] ? '' : 'open'?>><summary class="btn tiny primary"><?=$r['submitted_at'] ? 'Kumpulkan ulang' : 'Kumpulkan'?></summary>
<form method="post" enctype="multipart/form-data" class="data-form" style="margin-top:8px"><?=ap_csrf_field()?><input type="hidden" name="action" value="submit"><input type="hidden" name="assignment_id" value="<?=(int)$r['id']?>">
<label class="span-2">Jawaban teks<textarea name="answer_text" rows="3"><?=e($r['answer_text'])?></textarea></label><label>Tautan (Google Drive, YouTube, dll.)<input name="link_url" value="<?=e($r['sb_link'])?>" placeholder="https://"></label><label>Berkas (maks 10 MB)<input type="file" name="answer_file"></label>
<div class="form-actions"><button class="btn primary">Kirim</button></div></form></details><?php endif; ?></section>
<?php endforeach;
endif;
ap_page_end();
