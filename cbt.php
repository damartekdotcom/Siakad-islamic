<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_role(array_merge(CBT_MANAGERS, ['siswa']));
require_feature_access('exams');
cbt_ensure_schema($pdo);

$isStudent = has_role(['siswa']);
$isSuper = has_role(['super_admin']);
$me = (int)current_user()['id'];
$student = $isStudent ? student_for_user($pdo, current_user()) : null;
$view = (string)($_GET['view'] ?? '');
$error = (string)($_SESSION['cbt_flash_err'] ?? ''); $success = (string)($_SESSION['cbt_flash'] ?? ''); unset($_SESSION['cbt_flash'], $_SESSION['cbt_flash_err']);
$statusLabels = cbt_status_labels();
$attemptLabels = ['belum' => 'Belum mulai', 'in_progress' => 'Sedang mengerjakan', 'locked' => 'Terkunci', 'submitted' => 'Selesai'];
function cbt_go(string $url, string $msg = '', bool $isError = false): never { if ($msg !== '') $_SESSION[$isError ? 'cbt_flash_err' : 'cbt_flash'] = $msg; redirect($url); }
function cbt_json(array $data, int $code = 200): never { http_response_code($code); header('Content-Type: application/json'); echo json_encode($data); exit; }
/** Percobaan milik siswa yang login. */
function cbt_my_attempt(PDO $pdo, ?array $student, int $id): ?array {
    $att = $id ? cbt_attempt($pdo, $id) : null;
    return ($att && $student && (int)$att['student_id'] === (int)$student['id']) ? $att : null;
}
/** Simpan satu jawaban; hanya untuk soal yang memang ada di urutan percobaan. */
function cbt_save_answer(PDO $pdo, array $att, int $qid, string $answer): bool {
    $ids = array_column(json_decode($att['question_order'], true) ?: [], 'q');
    if (!in_array($qid, $ids, true)) return false;
    $pdo->prepare('INSERT INTO cbt_answers (attempt_id,question_id,answer) VALUES (?,?,?) ON DUPLICATE KEY UPDATE answer=VALUES(answer)')
        ->execute([$att['id'], $qid, mb_substr($answer, 0, 5000)]);
    return true;
}

/* ================= AKSI ================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    // Sinyal dari halaman ujian (autosave & kunci) dibalas JSON.
    if (in_array($action, ['save_answer', 'lock'], true)) {
        $tok = $_POST['_csrf'] ?? ''; if (!is_string($tok) || !hash_equals(csrf_token(), $tok)) cbt_json(['ok' => false, 'error' => 'Sesi berakhir.'], 419);
        $att = cbt_my_attempt($pdo, $student, (int)($_POST['attempt_id'] ?? 0));
        if (!$att) cbt_json(['ok' => false, 'error' => 'Ujian tidak ditemukan.'], 404);
        $att = cbt_check_deadline($pdo, $att);
        if ($att['status'] !== 'in_progress') cbt_json(['ok' => false, 'locked' => $att['status'] === 'locked', 'submitted' => $att['status'] === 'submitted']);
        if (!hash_equals((string)$att['page_token'], (string)($_POST['token'] ?? ''))) {
            // Halaman ujian dibuka di tempat lain → kunci.
            cbt_lock($pdo, $att, 'Halaman ujian dibuka di tab/perangkat lain');
            cbt_json(['ok' => false, 'locked' => true]);
        }
        if ($action === 'lock') { cbt_lock($pdo, $att, mb_substr((string)($_POST['reason'] ?? 'Keluar dari halaman ujian'), 0, 120)); cbt_json(['ok' => true, 'locked' => true]); }
        cbt_save_answer($pdo, $att, (int)($_POST['question_id'] ?? 0), (string)($_POST['answer'] ?? ''));
        cbt_json(['ok' => true]);
    }
    verify_csrf();
    try {
        /* ---------- Siswa ---------- */
        if ($action === 'start') {
            if (!$student) throw new RuntimeException('Akun belum terhubung ke data siswa.');
            $exam = cbt_exam($pdo, (int)($_POST['exam_id'] ?? 0));
            $st = $pdo->prepare('SELECT 1 FROM cbt_invites WHERE exam_id=? AND student_id=?'); $st->execute([$exam['id'] ?? 0, $student['id']]);
            if (!$exam || !$st->fetchColumn()) throw new RuntimeException('Kamu belum diundang ke ujian ini.');
            if (!cbt_is_open($exam)) throw new RuntimeException('Ujian belum dibuka atau sudah ditutup.');
            $questions = cbt_questions($pdo, (int)$exam['id']);
            if (!$questions) throw new RuntimeException('Ujian belum memiliki soal.');
            $st = $pdo->prepare('SELECT id FROM cbt_attempts WHERE exam_id=? AND student_id=?'); $st->execute([$exam['id'], $student['id']]);
            if ($existing = $st->fetchColumn()) cbt_go('cbt.php?view=take&attempt=' . $existing);
            $pdo->prepare("INSERT INTO cbt_attempts (exam_id,student_id,status,question_order,started_at,deadline_at) VALUES (?,?,'in_progress',?,NOW(),DATE_ADD(NOW(), INTERVAL ? MINUTE))")
                ->execute([$exam['id'], $student['id'], json_encode(cbt_build_order($questions)), max(1, (int)$exam['duration_minutes'])]);
            $newAttempt = (int)$pdo->lastInsertId();   // ambil sebelum audit_log menyisipkan baris lain
            audit_log($pdo, 'cbt_started', $student['full_name'] . ' · ' . $exam['title']);
            cbt_go('cbt.php?view=take&attempt=' . $newAttempt);
        }
        if ($action === 'submit') {
            $att = cbt_my_attempt($pdo, $student, (int)($_POST['attempt_id'] ?? 0));
            if (!$att) throw new RuntimeException('Ujian tidak ditemukan.');
            if ($att['status'] === 'in_progress' && hash_equals((string)$att['page_token'], (string)($_POST['token'] ?? ''))
                && strtotime($att['deadline_at']) + 60 >= time()) {   // toleransi 60 detik untuk pengiriman otomatis saat waktu habis
                foreach ((array)($_POST['answers'] ?? []) as $qid => $ans) if (is_string($ans)) cbt_save_answer($pdo, $att, (int)$qid, $ans);
                cbt_finalize($pdo, (int)$att['id']);
                audit_log($pdo, 'cbt_submitted', 'attempt=' . $att['id']);
            } else $att = cbt_check_deadline($pdo, $att);
            cbt_go('cbt.php?view=result&attempt=' . $att['id']);
        }
        if ($isStudent) throw new RuntimeException('Aksi tidak diizinkan.');

        /* ---------- Super Admin: kunci ---------- */
        if (in_array($action, ['unlock', 'force_submit', 'reset_attempt'], true)) {
            if (!$isSuper) throw new RuntimeException('Hanya Super Admin yang dapat membuka kunci atau mengatur ulang ujian siswa.');
            $att = cbt_attempt($pdo, (int)($_POST['attempt_id'] ?? 0)); if (!$att) throw new RuntimeException('Percobaan tidak ditemukan.');
            $back = 'cbt.php?view=manage&tab=hasil&id=' . $att['exam_id'];
            if ($action === 'unlock') {
                if ($att['status'] !== 'locked') throw new RuntimeException('Percobaan tidak dalam keadaan terkunci.');
                $pdo->prepare("UPDATE cbt_attempts SET status='in_progress', deadline_at=DATE_ADD(NOW(), INTERVAL ? SECOND), page_token=NULL, unlocked_by=? WHERE id=?")
                    ->execute([max(60, (int)$att['locked_remaining']), $me, $att['id']]);
                audit_log($pdo, 'cbt_unlocked', 'attempt=' . $att['id']);
                cbt_go($back, 'Kunci dibuka. Siswa dapat melanjutkan dengan sisa waktu ' . ceil(max(60, (int)$att['locked_remaining']) / 60) . ' menit.');
            }
            if ($action === 'force_submit') { cbt_finalize($pdo, (int)$att['id']); audit_log($pdo, 'cbt_force_submit', 'attempt=' . $att['id']); cbt_go($back, 'Jawaban siswa dikumpulkan dan dinilai.'); }
            $exam = cbt_exam($pdo, (int)$att['exam_id']);
            $pdo->prepare('DELETE FROM cbt_answers WHERE attempt_id=?')->execute([$att['id']]);
            $pdo->prepare('DELETE FROM cbt_attempts WHERE id=?')->execute([$att['id']]);
            $pdo->prepare('DELETE FROM grades WHERE student_id=? AND assessment_name=?')->execute([$att['student_id'], mb_substr('CBT: ' . $exam['title'] . ' #' . $exam['id'], 0, 120)]);
            audit_log($pdo, 'cbt_reset', 'attempt=' . $att['id']);
            cbt_go($back, 'Percobaan dihapus. Siswa dapat mengerjakan ulang dari awal.');
        }

        /* ---------- Guru: ujian ---------- */
        if ($action === 'exam_save') {
            $id = (int)($_POST['exam_id'] ?? 0); $exam = $id ? cbt_exam($pdo, $id) : null;
            if ($id && !cbt_can_manage($exam)) throw new RuntimeException('Ujian tidak ditemukan.');
            $title = trim((string)($_POST['title'] ?? '')); if ($title === '') throw new RuntimeException('Judul ujian wajib diisi.');
            $status = array_key_exists($_POST['status'] ?? '', $statusLabels) ? $_POST['status'] : 'draft';
            $start = trim((string)($_POST['start_at'] ?? '')); $startAt = $start !== '' && strtotime($start) ? date('Y-m-d H:i:s', strtotime($start)) : null;
            $v = [mb_substr($title, 0, 200), trim((string)($_POST['description'] ?? '')) ?: null, trim((string)($_POST['subject_name'] ?? '')) ?: null, trim((string)($_POST['class_name'] ?? '')) ?: null, $startAt, max(5, min(600, (int)($_POST['duration_minutes'] ?? 60))), $status];
            if ($id) { $pdo->prepare('UPDATE exams SET title=?,description=?,subject_name=?,class_name=?,start_at=?,duration_minutes=?,status=? WHERE id=?')->execute([...$v, $id]); }
            else { $pdo->prepare('INSERT INTO exams (title,description,subject_name,class_name,start_at,duration_minutes,status,created_by) VALUES (?,?,?,?,?,?,?,?)')->execute([...$v, $me]); $id = (int)$pdo->lastInsertId(); }
            audit_log($pdo, 'cbt_exam_saved', $title);
            cbt_go('cbt.php?view=manage&id=' . $id . '&tab=' . ($exam ? 'pengaturan' : 'soal'), 'Ujian disimpan.' . ($exam ? '' : ' Tambahkan soal lalu undang siswa.'));
        }
        $exam = cbt_exam($pdo, (int)($_POST['exam_id'] ?? 0));
        if (!cbt_can_manage($exam)) throw new RuntimeException('Ujian tidak ditemukan atau bukan milik Anda.');
        $eid = (int)$exam['id'];
        if ($action === 'exam_delete') {
            $st = $pdo->prepare('SELECT image_path FROM cbt_questions WHERE exam_id=?'); $st->execute([$eid]); $imgs = $st->fetchAll(PDO::FETCH_COLUMN);
            $pdo->prepare('DELETE a FROM cbt_answers a JOIN cbt_attempts t ON t.id=a.attempt_id WHERE t.exam_id=?')->execute([$eid]);
            foreach (['cbt_attempts', 'cbt_invites', 'cbt_questions'] as $t) $pdo->prepare("DELETE FROM $t WHERE exam_id=?")->execute([$eid]);
            $pdo->prepare('DELETE FROM exams WHERE id=?')->execute([$eid]);
            foreach ($imgs as $img) delete_public_upload($img);
            audit_log($pdo, 'cbt_exam_deleted', $exam['title']);
            cbt_go('cbt.php', 'Ujian "' . $exam['title'] . '" dihapus.');
        }
        if ($action === 'question_save') {
            $qid = (int)($_POST['question_id'] ?? 0); $type = ($_POST['type'] ?? '') === 'uraian' ? 'uraian' : 'pg';
            $old = null; if ($qid) { $st = $pdo->prepare('SELECT * FROM cbt_questions WHERE id=? AND exam_id=?'); $st->execute([$qid, $eid]); $old = $st->fetch(); if (!$old) throw new RuntimeException('Soal tidak ditemukan.'); }
            $text = trim((string)($_POST['question_text'] ?? '')); if ($text === '') throw new RuntimeException('Pertanyaan wajib diisi.');
            $opts = []; foreach (CBT_OPTIONS as $o) $opts[$o] = mb_substr(trim((string)($_POST['option_' . $o] ?? '')), 0, 500);
            $correct = strtolower((string)($_POST['correct_option'] ?? '')); $key = trim((string)($_POST['answer_key'] ?? ''));
            if ($type === 'pg') {
                if (count(array_filter($opts, fn($v) => $v !== '')) < 2) throw new RuntimeException('Soal pilihan ganda minimal memiliki 2 pilihan jawaban.');
                if (!in_array($correct, CBT_OPTIONS, true) || $opts[$correct] === '') throw new RuntimeException('Pilih kunci jawaban dari pilihan yang terisi.');
                $key = null;
            } else {
                if ($key === '') throw new RuntimeException('Kunci jawaban uraian wajib diisi (kata kunci dipisah koma).');
                $opts = array_fill_keys(CBT_OPTIONS, ''); $correct = null;
            }
            $points = max(0.5, min(100, (float)str_replace(',', '.', (string)($_POST['points'] ?? '1'))));
            $img = null; $up = $_FILES['image'] ?? null;
            if ($up && $up['error'] !== UPLOAD_ERR_NO_FILE) {
                if ($up['error'] !== UPLOAD_ERR_OK || $up['size'] > 3 * 1024 * 1024) throw new RuntimeException('Gambar soal maksimal 3 MB.');
                $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][(new finfo(FILEINFO_MIME_TYPE))->file($up['tmp_name'])] ?? null;
                if (!$ext || !@getimagesize($up['tmp_name'])) throw new RuntimeException('Gambar soal harus JPG, PNG, atau WEBP.');
                $dir = __DIR__ . '/assets/uploads/cbt'; if (!is_dir($dir) && !mkdir($dir, 0755, true)) throw new RuntimeException('Folder gambar soal gagal dibuat.');
                $fn = 'soal_' . $eid . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                if (!move_uploaded_file($up['tmp_name'], $dir . '/' . $fn)) throw new RuntimeException('Gambar soal gagal disimpan.');
                $img = 'assets/uploads/cbt/' . $fn;
            }
            if (isset($_POST['remove_image']) && $old) { delete_public_upload($old['image_path']); $old['image_path'] = null; }
            $imagePath = $img ?? ($old['image_path'] ?? null);
            $v = [$type, $text, $imagePath, $opts['a'] ?: null, $opts['b'] ?: null, $opts['c'] ?: null, $opts['d'] ?: null, $opts['e'] ?: null, $correct, $key, $points];
            if ($old) {
                $pdo->prepare('UPDATE cbt_questions SET type=?,question_text=?,image_path=?,option_a=?,option_b=?,option_c=?,option_d=?,option_e=?,correct_option=?,answer_key=?,points=? WHERE id=?')->execute([...$v, $qid]);
                if ($img && $old['image_path']) delete_public_upload($old['image_path']);
            } else $pdo->prepare('INSERT INTO cbt_questions (type,question_text,image_path,option_a,option_b,option_c,option_d,option_e,correct_option,answer_key,points,exam_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')->execute([...$v, $eid]);
            cbt_go('cbt.php?view=manage&tab=soal&id=' . $eid, $old ? 'Soal diperbarui. Gunakan "Hitung ulang nilai" bila kunci jawaban berubah.' : 'Soal ditambahkan.');
        }
        if ($action === 'question_delete') {
            $st = $pdo->prepare('SELECT image_path FROM cbt_questions WHERE id=? AND exam_id=?'); $st->execute([(int)($_POST['question_id'] ?? 0), $eid]); $img = $st->fetchColumn();
            $pdo->prepare('DELETE FROM cbt_questions WHERE id=? AND exam_id=?')->execute([(int)($_POST['question_id'] ?? 0), $eid]);
            if ($img) delete_public_upload($img);
            cbt_go('cbt.php?view=manage&tab=soal&id=' . $eid, 'Soal dihapus.');
        }
        if ($action === 'invite_class' || $action === 'invite_student') {
            $ids = [];
            if ($action === 'invite_class') { $st = $pdo->prepare("SELECT id FROM students WHERE class_id=? AND status='aktif'"); $st->execute([(int)($_POST['class_id'] ?? 0)]); $ids = $st->fetchAll(PDO::FETCH_COLUMN); }
            else { $st = $pdo->prepare("SELECT id FROM students WHERE id=?"); $st->execute([(int)($_POST['student_id'] ?? 0)]); $ids = $st->fetchAll(PDO::FETCH_COLUMN); }
            if (!$ids) throw new RuntimeException('Tidak ada siswa aktif yang dipilih.');
            $ins = $pdo->prepare('INSERT IGNORE INTO cbt_invites (exam_id,student_id,invited_by) VALUES (?,?,?)'); $n = 0;
            foreach ($ids as $sid) { $ins->execute([$eid, $sid, $me]); $n += $ins->rowCount(); }
            audit_log($pdo, 'cbt_invited', $exam['title'] . ' · ' . $n . ' siswa');
            cbt_go('cbt.php?view=manage&tab=peserta&id=' . $eid, $n . ' siswa diundang' . ($n < count($ids) ? ' (' . (count($ids) - $n) . ' sudah diundang sebelumnya)' : '') . '.');
        }
        if ($action === 'invite_remove') {
            $sid = (int)($_POST['student_id'] ?? 0);
            $st = $pdo->prepare('SELECT 1 FROM cbt_attempts WHERE exam_id=? AND student_id=?'); $st->execute([$eid, $sid]);
            if ($st->fetchColumn()) throw new RuntimeException('Siswa sudah mulai mengerjakan; undangan tidak dapat dibatalkan.');
            $pdo->prepare('DELETE FROM cbt_invites WHERE exam_id=? AND student_id=?')->execute([$eid, $sid]);
            cbt_go('cbt.php?view=manage&tab=peserta&id=' . $eid, 'Undangan dibatalkan.');
        }
        if ($action === 'essay_grade') {
            $att = cbt_attempt($pdo, (int)($_POST['attempt_id'] ?? 0)); if (!$att || (int)$att['exam_id'] !== $eid) throw new RuntimeException('Percobaan tidak ditemukan.');
            $qs = cbt_questions($pdo, $eid);
            $up = $pdo->prepare('INSERT INTO cbt_answers (attempt_id,question_id,points_awarded,teacher_graded) VALUES (?,?,?,1) ON DUPLICATE KEY UPDATE points_awarded=VALUES(points_awarded), teacher_graded=1');
            foreach ((array)($_POST['points'] ?? []) as $qid => $p) {
                $qid = (int)$qid; if (!isset($qs[$qid]) || $qs[$qid]['type'] !== 'uraian' || $p === '') continue;
                $up->execute([$att['id'], $qid, max(0, min((float)$qs[$qid]['points'], (float)str_replace(',', '.', (string)$p)))]);
            }
            cbt_score_attempt($pdo, (int)$att['id']); if ($att['status'] === 'submitted') cbt_sync_grade($pdo, (int)$att['id']);
            cbt_go('cbt.php?view=detail&attempt=' . $att['id'], 'Koreksi uraian disimpan dan nilai dihitung ulang.');
        }
        if ($action === 'regrade') {
            $st = $pdo->prepare("SELECT id FROM cbt_attempts WHERE exam_id=? AND status='submitted'"); $st->execute([$eid]); $n = 0;
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $aid) { cbt_score_attempt($pdo, (int)$aid); cbt_sync_grade($pdo, (int)$aid); $n++; }
            cbt_go('cbt.php?view=manage&tab=hasil&id=' . $eid, $n . ' nilai dihitung ulang dengan kunci jawaban terbaru.');
        }
        throw new RuntimeException('Aksi tidak dikenal.');
    } catch (Throwable $e) {
        $error = $e instanceof RuntimeException ? $e->getMessage() : 'Gagal memproses: ' . $e->getMessage();
    }
}

/* ================= HALAMAN MENGERJAKAN (siswa) ================= */
if ($isStudent && $view === 'take') {
    $att = cbt_my_attempt($pdo, $student, (int)($_GET['attempt'] ?? 0));
    if (!$att) cbt_go('cbt.php', 'Ujian tidak ditemukan.', true);
    $att = cbt_check_deadline($pdo, $att);
    if ($att['status'] === 'submitted') cbt_go('cbt.php?view=result&attempt=' . $att['id']);
    if ($att['status'] === 'in_progress' && $att['page_token'] !== null) {
        // Halaman ujian sudah pernah dibuka: memuat ulang / membuka lagi = keluar dari ujian.
        cbt_lock($pdo, $att, 'Memuat ulang atau membuka ulang halaman ujian');
        $att = cbt_attempt($pdo, (int)$att['id']);
    }
    if ($att['status'] === 'locked') cbt_go('cbt.php', 'Ujian terkunci karena kamu keluar dari halaman ujian. Hubungi Super Admin untuk membuka kunci.', true);
    $token = bin2hex(random_bytes(16));
    $pdo->prepare('UPDATE cbt_attempts SET page_token=? WHERE id=?')->execute([$token, $att['id']]);
    $exam = cbt_exam($pdo, (int)$att['exam_id']); $questions = cbt_questions($pdo, (int)$exam['id']);
    $st = $pdo->prepare('SELECT question_id, answer FROM cbt_answers WHERE attempt_id=?'); $st->execute([$att['id']]); $saved = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    $order = array_values(array_filter(json_decode($att['question_order'], true) ?: [], fn($o) => isset($questions[$o['q']])));
    $remaining = max(0, strtotime($att['deadline_at']) - time()); ?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><?=app_icon_tags(false)?><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>Ujian · <?= e($exam['title']) ?></title>
<link rel="stylesheet" href="<?= e(asset_url('assets/css/app.css')) ?>"><link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<style>
body{background:#f4f7fb;margin:0;font-family:Inter,system-ui,sans-serif;color:#172033}
.cbt-top{position:sticky;top:0;z-index:50;background:#fff;border-bottom:1px solid #e8edf4;padding:10px 16px;display:flex;justify-content:space-between;align-items:center;gap:12px}
.cbt-top h1{font-size:15px;margin:0}.cbt-top small{color:#778197}
.cbt-timer{font:800 18px/1 ui-monospace,monospace;background:#e9f1ff;color:#1d4ed8;padding:9px 12px;border-radius:10px;white-space:nowrap}.cbt-timer.low{background:#fff0f0;color:#b42318}
.cbt-wrap{max-width:860px;margin:0 auto;padding:16px 16px 120px}
.cbt-warn{background:#fff7e6;border:1px solid #fde3b0;color:#8a5a00;border-radius:12px;padding:10px 12px;font-size:12px;margin-bottom:14px}
.cbt-q{background:#fff;border:1px solid #e8edf4;border-radius:16px;padding:16px;margin-bottom:12px;scroll-margin-top:80px}
.cbt-q .num{font-size:11px;font-weight:800;color:#2563eb;letter-spacing:.5px;text-transform:uppercase}.cbt-q .num span{color:#778197;font-weight:600}
.cbt-q .text{font-size:15px;line-height:1.55;margin:6px 0 12px;white-space:pre-wrap}
.cbt-q img.qimg{max-width:100%;max-height:320px;border-radius:10px;margin-bottom:10px}
.cbt-opt{display:flex;gap:10px;align-items:flex-start;padding:11px 12px;border:1px solid #e1e7f0;border-radius:12px;margin-bottom:8px;cursor:pointer;font-size:14px}
.cbt-opt:has(input:checked){border-color:#2563eb;background:#eef4ff}.cbt-opt b{min-width:20px}
.cbt-q textarea{width:100%;min-height:120px;border:1px solid #dfe5ee;border-radius:12px;padding:11px;font:inherit;font-size:14px;box-sizing:border-box}
.cbt-nav{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:14px}.cbt-nav a{width:34px;height:34px;display:grid;place-items:center;border-radius:9px;background:#fff;border:1px solid #e1e7f0;font-size:12px;font-weight:700;color:#475569}.cbt-nav a.done{background:#2563eb;color:#fff;border-color:#2563eb}
.cbt-bottom{position:fixed;bottom:0;left:0;right:0;background:#fff;border-top:1px solid #e8edf4;padding:12px 16px calc(12px + env(safe-area-inset-bottom));display:flex;justify-content:space-between;align-items:center;gap:10px;z-index:50}
.cbt-bottom small{color:#778197}.save-state{font-size:11px;color:#778197}
.cbt-overlay{position:fixed;inset:0;background:#0f172acc;display:none;place-items:center;z-index:100;padding:20px}.cbt-overlay.show{display:grid}
.cbt-overlay div{background:#fff;border-radius:18px;padding:24px;max-width:420px;text-align:center}.cbt-overlay i{font-size:40px;color:#b42318}
</style></head><body>
<header class="cbt-top"><div><h1><?= e($exam['title']) ?></h1><small><?= e($student['full_name']) ?> · <?= count($order) ?> soal</small></div><div class="cbt-timer" id="timer">--:--</div></header>
<main class="cbt-wrap">
<div class="cbt-warn"><i class="fa-solid fa-triangle-exclamation"></i> Jangan pindah tab/aplikasi, memuat ulang, atau menutup halaman ini. Ujian akan <b>terkunci otomatis</b> dan hanya Super Admin yang dapat membukanya. Jawaban tersimpan otomatis.</div>
<nav class="cbt-nav" id="qnav"><?php foreach ($order as $i => $o): ?><a href="#q<?= $i + 1 ?>" data-q="<?= (int)$o['q'] ?>" class="<?= ($saved[$o['q']] ?? '') !== '' ? 'done' : '' ?>"><?= $i + 1 ?></a><?php endforeach; ?></nav>
<form method="post" id="examForm"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="submit"><input type="hidden" name="attempt_id" value="<?= (int)$att['id'] ?>"><input type="hidden" name="token" value="<?= e($token) ?>">
<?php foreach ($order as $i => $o): $q = $questions[$o['q']]; $val = (string)($saved[$q['id']] ?? ''); ?>
<section class="cbt-q" id="q<?= $i + 1 ?>"><div class="num">Soal <?= $i + 1 ?> <span>· <?= $q['type'] === 'pg' ? 'Pilihan ganda' : 'Uraian' ?> · <?= rtrim(rtrim(number_format((float)$q['points'], 2, ',', ''), '0'), ',') ?> poin</span></div>
<div class="text"><?= e($q['question_text']) ?></div>
<?php if ($q['image_path']): ?><img class="qimg" src="<?= e($q['image_path']) ?>" alt="Gambar soal <?= $i + 1 ?>"><?php endif; ?>
<?php if ($q['type'] === 'pg'): foreach ($o['o'] as $k => $letter): if (trim((string)$q['option_' . $letter]) === '') continue; ?>
<label class="cbt-opt"><input type="radio" name="answers[<?= (int)$q['id'] ?>]" value="<?= e($letter) ?>" data-q="<?= (int)$q['id'] ?>" <?= $val === $letter ? 'checked' : '' ?>><b><?= chr(65 + $k) ?>.</b><span><?= e($q['option_' . $letter]) ?></span></label>
<?php endforeach; else: ?>
<textarea name="answers[<?= (int)$q['id'] ?>]" data-q="<?= (int)$q['id'] ?>" placeholder="Tulis jawabanmu di sini..."><?= e($val) ?></textarea>
<?php endif; ?></section>
<?php endforeach; ?>
</form></main>
<div class="cbt-bottom"><div><small><span id="answeredCount">0</span>/<?= count($order) ?> dijawab</small><div class="save-state" id="saveState">Jawaban tersimpan otomatis</div></div><button class="btn primary" type="button" id="finishBtn"><i class="fa-solid fa-paper-plane"></i> Selesai &amp; kumpulkan</button></div>
<div class="cbt-overlay" id="lockOverlay"><div><i class="fa-solid fa-lock"></i><h2>Ujian terkunci</h2><p>Kamu keluar dari halaman ujian. Hubungi Super Admin untuk membuka kunci.</p><a class="btn primary" href="student-portal.php">Kembali ke portal</a></div></div>
<script>
(function(){
var A=<?= (int)$att['id'] ?>,TOK=<?= json_encode($token) ?>,CSRF=<?= json_encode(csrf_token()) ?>,left=<?= (int)$remaining ?>,leaving=false,locked=false;
var form=document.getElementById('examForm'),state=document.getElementById('saveState'),timers={};
function fd(extra){var f=new FormData();f.append('_csrf',CSRF);f.append('attempt_id',A);f.append('token',TOK);for(var k in extra)f.append(k,extra[k]);return f;}
function showLocked(){locked=true;leaving=true;document.getElementById('lockOverlay').classList.add('show');}
function save(q,v){state.textContent='Menyimpan…';fetch('cbt.php',{method:'POST',body:fd({action:'save_answer',question_id:q,answer:v}),credentials:'same-origin'}).then(function(r){return r.json();}).then(function(d){if(d.ok){state.textContent='Tersimpan '+new Date().toLocaleTimeString('id-ID');}else if(d.locked){showLocked();}else if(d.submitted){leaving=true;location.href='cbt.php?view=result&attempt='+A;}else{state.textContent=d.error||'Gagal menyimpan';}}).catch(function(){state.textContent='Offline — akan dikirim saat kumpulkan';});}
function counts(){var done={};form.querySelectorAll('[data-q]').forEach(function(el){if((el.type==='radio'&&el.checked)||(el.tagName==='TEXTAREA'&&el.value.trim()!==''))done[el.dataset.q]=1;});document.getElementById('answeredCount').textContent=Object.keys(done).length;document.querySelectorAll('#qnav a').forEach(function(a){a.classList.toggle('done',!!done[a.dataset.q]);});return Object.keys(done).length;}
form.addEventListener('change',function(e){var el=e.target;if(el.type==='radio'){save(el.dataset.q,el.value);}counts();});
form.addEventListener('input',function(e){var el=e.target;if(el.tagName!=='TEXTAREA')return;clearTimeout(timers[el.dataset.q]);timers[el.dataset.q]=setTimeout(function(){save(el.dataset.q,el.value);},800);counts();});
function submitNow(){leaving=true;form.submit();}
document.getElementById('finishBtn').addEventListener('click',function(){var n=counts(),t=<?= count($order) ?>;if(confirm((n<t?'Masih ada '+(t-n)+' soal belum dijawab. ':'')+'Kumpulkan jawaban sekarang? Jawaban tidak bisa diubah lagi.'))submitNow();});
// Keluar dari halaman ujian → kirim sinyal kunci.
function lockNow(reason){if(leaving||locked)return;locked=true;navigator.sendBeacon('cbt.php',fd({action:'lock',reason:reason}));}
document.addEventListener('visibilitychange',function(){if(document.visibilityState==='hidden'){lockNow('Pindah tab atau aplikasi saat ujian');setTimeout(showLocked,50);}});
window.addEventListener('pagehide',function(){lockNow('Menutup atau meninggalkan halaman ujian');});
window.addEventListener('beforeunload',function(e){if(!leaving){e.preventDefault();e.returnValue='';}});
// Timer
var el=document.getElementById('timer');function tick(){if(left<=0){el.textContent='00:00';if(!leaving){state.textContent='Waktu habis, mengumpulkan…';submitNow();}return;}var h=Math.floor(left/3600),m=Math.floor(left%3600/60),s=left%60;el.textContent=(h?h+':':'')+String(m).padStart(2,'0')+':'+String(s).padStart(2,'0');el.classList.toggle('low',left<=300);left--;setTimeout(tick,1000);}
counts();tick();
})();
</script></body></html>
<?php exit; }

/* ================= HALAMAN BIASA ================= */
$pageTitle = 'Ujian CBT';
require __DIR__ . '/views/header.php';
?>
<style>
.cbt-tabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px}.cbt-tabs .btn{background:#fff;border:1px solid var(--line);color:var(--ink)}.cbt-tabs .btn.primary{background:var(--primary);color:#fff;border-color:var(--primary)}
.pill{display:inline-block;padding:3px 9px;border-radius:999px;font-size:11px;font-weight:700;background:#eef2f7;color:#475569}
.pill.draft{background:#eef2f7}.pill.terjadwal{background:#fff4e5;color:#b45309}.pill.berlangsung,.pill.in_progress{background:#e8f0ff;color:#1d4ed8}.pill.selesai,.pill.submitted{background:#e8f9ef;color:#157347}.pill.locked{background:#fff0f0;color:#b42318}
.q-card{border:1px solid var(--line);border-radius:14px;padding:14px;margin-bottom:10px;background:#fff}.q-card .q-text{white-space:pre-wrap;margin:6px 0}.q-card ol{margin:6px 0 0 18px;padding:0}.q-card li.key{color:#157347;font-weight:700}
.q-card img{max-width:220px;max-height:140px;border-radius:8px}
.exam-card{border:1px solid var(--line);border-radius:16px;padding:16px;background:#fff;margin-bottom:12px;display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:center}
.exam-card h3{margin:0 0 4px;font-size:16px}.exam-card p{margin:2px 0;color:var(--muted);font-size:12px}
.score-big{font-size:46px;font-weight:800;color:#15803d;line-height:1}
.data-table td.wrap{white-space:normal;min-width:220px}
.opt-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}@media(max-width:700px){.opt-grid{grid-template-columns:1fr}}
</style>
<?php if ($success): ?><div class="alert success"><?= e($success) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert danger"><?= e($error) ?></div><?php endif; ?>

<?php if ($isStudent):
/* ================= SISWA ================= */
if ($view === 'result'):
    $att = cbt_my_attempt($pdo, $student, (int)($_GET['attempt'] ?? 0));
    if ($att) $att = cbt_check_deadline($pdo, $att);
    $exam = $att ? cbt_exam($pdo, (int)$att['exam_id']) : null; ?>
<section class="student-section"><div class="student-section-heading"><div><h2>Hasil ujian</h2><p><?= e($exam['title'] ?? '') ?></p></div><a href="cbt.php">Semua ujian</a></div>
<?php if ($att && $att['status'] === 'submitted'): ?>
<div class="panel" style="text-align:center"><p class="muted">Nilai kamu</p><div class="score-big"><?= e(rtrim(rtrim(number_format((float)$att['score'], 2, ',', '.'), '0'), ',')) ?></div>
<p class="muted"><?= e(rtrim(rtrim(number_format((float)$att['earned_points'], 2, ',', '.'), '0'), ',')) ?> dari <?= e(rtrim(rtrim(number_format((float)$att['total_points'], 2, ',', '.'), '0'), ',')) ?> poin<?= (int)$att['pg_total'] ? ' · pilihan ganda benar ' . (int)$att['pg_correct'] . '/' . (int)$att['pg_total'] : '' ?></p>
<p class="muted">Dikumpulkan <?= e(date('d M Y H:i', strtotime($att['submitted_at']))) ?></p></div>
<?php else: ?><div class="student-empty">Hasil belum tersedia.</div><?php endif; ?></section>
<?php else:
    $rows = [];
    if ($student) {
        $st = $pdo->prepare("SELECT e.*, a.id AS attempt_id, a.status AS attempt_status, a.score, (SELECT COUNT(*) FROM cbt_questions q WHERE q.exam_id=e.id) AS q_count
            FROM cbt_invites i JOIN exams e ON e.id=i.exam_id LEFT JOIN cbt_attempts a ON a.exam_id=e.id AND a.student_id=i.student_id
            WHERE i.student_id=? AND e.status<>'draft' ORDER BY (a.status='submitted'), e.start_at IS NULL, e.start_at DESC, e.id DESC");
        $st->execute([$student['id']]); $rows = $st->fetchAll();
    } ?>
<section class="student-section"><div class="student-section-heading"><div><h2>Ujian CBT</h2><p>Ujian yang mengundangmu</p></div></div>
<?php if (!$student): ?><div class="student-empty">Akun belum terhubung ke data siswa. Hubungi admin sekolah.</div>
<?php elseif (!$rows): ?><div class="student-empty">Belum ada undangan ujian.</div>
<?php else: foreach ($rows as $r): $as = $r['attempt_status'] ?? null; ?>
<div class="exam-card"><div><h3><?= e($r['title']) ?></h3><p><?= e($r['subject_name'] ?: 'Umum') ?> · <?= (int)$r['q_count'] ?> soal · <?= (int)$r['duration_minutes'] ?> menit</p>
<p><?= $r['start_at'] ? 'Mulai ' . e(date('d M Y H:i', strtotime($r['start_at']))) : 'Dapat dikerjakan saat dibuka guru' ?></p>
<?php if ($r['description']): ?><p><?= e($r['description']) ?></p><?php endif; ?></div>
<div style="text-align:right">
<?php if ($as === 'submitted'): ?><span class="pill submitted">Selesai</span><div style="font-size:24px;font-weight:800;color:#15803d"><?= e(rtrim(rtrim(number_format((float)$r['score'], 2, ',', '.'), '0'), ',')) ?></div><a class="text-link" href="cbt.php?view=result&attempt=<?= (int)$r['attempt_id'] ?>">Lihat hasil</a>
<?php elseif ($as === 'locked'): ?><span class="pill locked"><i class="fa-solid fa-lock"></i> Terkunci</span><p>Hubungi Super Admin</p>
<?php elseif ($as === 'in_progress'): ?><a class="btn primary" href="cbt.php?view=take&attempt=<?= (int)$r['attempt_id'] ?>">Lanjutkan</a>
<?php elseif (cbt_is_open($r) && (int)$r['q_count'] > 0): ?>
<form method="post" onsubmit="return confirm('Mulai ujian sekarang? Waktu langsung berjalan. Jangan pindah tab, memuat ulang, atau keluar dari halaman ujian — ujian akan terkunci otomatis.')"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="start"><input type="hidden" name="exam_id" value="<?= (int)$r['id'] ?>"><button class="btn primary"><i class="fa-solid fa-play"></i> Mulai ujian</button></form>
<?php else: ?><span class="pill"><?= $r['status'] === 'selesai' ? 'Ditutup' : 'Belum dibuka' ?></span><?php endif; ?>
</div></div>
<?php endforeach; endif; ?></section>
<?php endif; ?>

<?php else:
/* ================= GURU / ADMIN ================= */
$subjects = $pdo->query('SELECT name FROM subjects ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);
$classes = $pdo->query('SELECT id,name FROM classes ORDER BY name')->fetchAll();
$examForm = function (?array $x) use ($subjects, $classes, $statusLabels): void { ?>
<form method="post" class="data-form"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="exam_save"><input type="hidden" name="exam_id" value="<?= (int)($x['id'] ?? 0) ?>">
<label class="span-2">Judul ujian<input name="title" required maxlength="200" value="<?= e($x['title'] ?? '') ?>" placeholder="Contoh: PTS Matematika Kelas X"></label>
<label>Mata pelajaran<select name="subject_name"><option value="">Umum</option><?php foreach ($subjects as $s): ?><option <?= ($x['subject_name'] ?? '') === $s ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?></select></label>
<label>Kelas sasaran<select name="class_name"><option value="">—</option><?php foreach ($classes as $c): ?><option <?= ($x['class_name'] ?? '') === $c['name'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select></label>
<label>Waktu mulai (opsional)<input type="datetime-local" name="start_at" value="<?= !empty($x['start_at']) ? e(date('Y-m-d\TH:i', strtotime($x['start_at']))) : '' ?>"></label>
<label>Durasi (menit)<input type="number" name="duration_minutes" min="5" max="600" value="<?= (int)($x['duration_minutes'] ?? 60) ?>" required></label>
<label>Status<select name="status"><?php foreach ($statusLabels as $k => $l): ?><option value="<?= $k ?>" <?= ($x['status'] ?? 'draft') === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select><small class="muted">Siswa hanya bisa mulai saat status Terjadwal/Dibuka dan waktu mulai sudah tiba.</small></label>
<label class="span-2">Petunjuk untuk siswa (opsional)<textarea name="description" rows="2"><?= e($x['description'] ?? '') ?></textarea></label>
<div class="form-actions"><button class="btn primary"><i class="fa-solid fa-floppy-disk"></i> Simpan ujian</button></div></form>
<?php };

if ($view === 'detail'):
    /* ---------- Detail jawaban siswa ---------- */
    $att = cbt_attempt($pdo, (int)($_GET['attempt'] ?? 0)); $exam = $att ? cbt_exam($pdo, (int)$att['exam_id']) : null;
    if (!cbt_can_manage($exam)): ?><div class="panel"><div class="empty-state"><strong>Data tidak ditemukan</strong></div></div><?php else:
    $qs = cbt_questions($pdo, (int)$exam['id']);
    $st = $pdo->prepare('SELECT * FROM cbt_answers WHERE attempt_id=?'); $st->execute([$att['id']]); $ans = []; foreach ($st->fetchAll() as $a) $ans[(int)$a['question_id']] = $a;
    $st = $pdo->prepare('SELECT s.full_name, s.nisn, c.name class_name FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.id=?'); $st->execute([$att['student_id']]); $stu = $st->fetch() ?: []; ?>
<p><a class="text-link" href="cbt.php?view=manage&tab=hasil&id=<?= (int)$exam['id'] ?>">← Hasil <?= e($exam['title']) ?></a></p>
<section class="panel"><div class="panel-heading"><div><h2><?= e($stu['full_name'] ?? '-') ?></h2><p class="muted">NISN <?= e($stu['nisn'] ?? '-') ?> · <?= e($stu['class_name'] ?? '-') ?> · <span class="pill <?= e($att['status']) ?>"><?= e($attemptLabels[$att['status']]) ?></span></p></div>
<div style="text-align:right"><div class="score-big" style="font-size:34px"><?= $att['score'] !== null ? e(rtrim(rtrim(number_format((float)$att['score'], 2, ',', '.'), '0'), ',')) : '—' ?></div><small class="muted"><?= $att['earned_points'] !== null ? e($att['earned_points'] . ' / ' . $att['total_points'] . ' poin') : '' ?></small></div></div>
<form method="post"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="essay_grade"><input type="hidden" name="exam_id" value="<?= (int)$exam['id'] ?>"><input type="hidden" name="attempt_id" value="<?= (int)$att['id'] ?>">
<?php $n = 0; foreach ($qs as $qid => $q): $n++; $a = $ans[$qid] ?? []; $given = (string)($a['answer'] ?? ''); ?>
<div class="q-card"><strong>Soal <?= $n ?></strong> <span class="muted">· <?= $q['type'] === 'pg' ? 'Pilihan ganda' : 'Uraian' ?> · <?= e($q['points']) ?> poin</span>
<div class="q-text"><?= e($q['question_text']) ?></div>
<?php if ($q['type'] === 'pg'): ?><p>Jawaban: <strong><?= $given !== '' ? e(strtoupper($given) . '. ' . $q['option_' . $given]) : '<span class="muted">tidak dijawab</span>' ?></strong> · Kunci: <strong><?= e(strtoupper((string)$q['correct_option'])) ?></strong> · <?= ($a['is_correct'] ?? 0) ? '<span style="color:#157347">Benar</span>' : '<span style="color:#b42318">Salah</span>' ?></p>
<?php else: ?><p class="muted" style="margin:4px 0">Jawaban siswa:</p><div class="q-text" style="background:#f7f9fc;padding:10px;border-radius:10px"><?= $given !== '' ? e($given) : '<span class="muted">tidak dijawab</span>' ?></div>
<p class="muted" style="margin:4px 0">Kunci: <?= e($q['answer_key']) ?></p>
<label style="display:flex;align-items:center;gap:8px">Poin <input type="number" step="0.25" min="0" max="<?= e($q['points']) ?>" name="points[<?= (int)$qid ?>]" value="<?= e($a['points_awarded'] ?? '') ?>" style="width:90px;border:1px solid #dfe5ee;border-radius:8px;padding:6px"> / <?= e($q['points']) ?> <?= !empty($a['teacher_graded']) ? '<span class="pill submitted">dikoreksi guru</span>' : '<span class="pill">otomatis</span>' ?></label><?php endif; ?></div>
<?php endforeach; ?>
<div class="form-actions"><button class="btn primary">Simpan koreksi uraian &amp; hitung ulang</button></div></form></section>
<?php endif; ?>

<?php elseif ($view === 'manage'):
    /* ---------- Kelola satu ujian ---------- */
    $exam = cbt_exam($pdo, (int)($_GET['id'] ?? 0));
    if (!cbt_can_manage($exam)): ?><div class="panel"><div class="empty-state"><strong>Ujian tidak ditemukan</strong><p><a class="text-link" href="cbt.php">Kembali</a></p></div></div><?php else:
    $eid = (int)$exam['id']; $tab = in_array($_GET['tab'] ?? '', ['soal', 'peserta', 'hasil', 'pengaturan'], true) ? $_GET['tab'] : 'soal';
    $qs = cbt_questions($pdo, $eid); $totalPts = array_sum(array_map(fn($q) => (float)$q['points'], $qs)); ?>
<p><a class="text-link" href="cbt.php">← Semua ujian</a></p>
<section class="welcome-row"><div><p class="eyebrow">UJIAN CBT · <span class="pill <?= e($exam['status']) ?>"><?= e($statusLabels[$exam['status']]) ?></span></p><h1><?= e($exam['title']) ?></h1><p class="muted"><?= e($exam['subject_name'] ?: 'Umum') ?> · <?= e($exam['class_name'] ?: 'semua kelas') ?> · <?= (int)$exam['duration_minutes'] ?> menit · <?= count($qs) ?> soal (<?= e(rtrim(rtrim(number_format($totalPts, 2, ',', ''), '0'), ',')) ?> poin)<?= $exam['start_at'] ? ' · mulai ' . e(date('d M Y H:i', strtotime($exam['start_at']))) : '' ?></p></div></section>
<div class="cbt-tabs"><?php foreach (['soal' => 'fa-list-ol|Soal & kunci', 'peserta' => 'fa-user-check|Undang siswa', 'hasil' => 'fa-chart-simple|Hasil & kunci', 'pengaturan' => 'fa-gear|Pengaturan'] as $k => $l): [$ic, $lb] = explode('|', $l); ?><a class="btn <?= $tab === $k ? 'primary' : '' ?>" href="cbt.php?view=manage&id=<?= $eid ?>&tab=<?= $k ?>"><i class="fa-solid <?= $ic ?>"></i> <?= $lb ?></a><?php endforeach; ?></div>

<?php if ($tab === 'soal'): $edit = isset($_GET['q'], $qs[(int)$_GET['q']]) ? $qs[(int)$_GET['q']] : null; $type = $edit['type'] ?? 'pg'; ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2><?= $edit ? 'Ubah soal' : 'Tambah soal' ?></h2><p class="muted">Urutan soal dan pilihan jawaban diacak otomatis untuk setiap siswa.</p></div></div>
<form method="post" enctype="multipart/form-data" class="data-form" id="qForm"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="question_save"><input type="hidden" name="exam_id" value="<?= $eid ?>"><input type="hidden" name="question_id" value="<?= (int)($edit['id'] ?? 0) ?>">
<label>Jenis soal<select name="type" id="qType"><option value="pg" <?= $type === 'pg' ? 'selected' : '' ?>>Pilihan ganda</option><option value="uraian" <?= $type === 'uraian' ? 'selected' : '' ?>>Uraian</option></select></label>
<label>Bobot poin<input name="points" type="number" step="0.5" min="0.5" max="100" value="<?= e($edit['points'] ?? '1') ?>" required></label>
<label class="span-2">Pertanyaan<textarea name="question_text" rows="4" required><?= e($edit['question_text'] ?? '') ?></textarea></label>
<label class="span-2">Gambar soal (opsional, JPG/PNG/WEBP maks. 3 MB)<input type="file" name="image" accept="image/jpeg,image/png,image/webp"><?php if (!empty($edit['image_path'])): ?><span style="display:flex;gap:10px;align-items:center;margin-top:6px"><img src="<?= e($edit['image_path']) ?>" alt="" style="max-height:70px;border-radius:8px"><span><input type="checkbox" name="remove_image" value="1" style="width:auto"> Hapus gambar</span></span><?php endif; ?></label>
<div class="span-2" id="pgBox"><div class="opt-grid"><?php foreach (CBT_OPTIONS as $o): ?><label>Pilihan <?= strtoupper($o) ?><?= $o === 'e' ? ' (opsional)' : '' ?><input name="option_<?= $o ?>" maxlength="500" value="<?= e($edit['option_' . $o] ?? '') ?>"></label><?php endforeach; ?>
<label>Kunci jawaban<select name="correct_option"><?php foreach (CBT_OPTIONS as $o): ?><option value="<?= $o ?>" <?= ($edit['correct_option'] ?? 'a') === $o ? 'selected' : '' ?>><?= strtoupper($o) ?></option><?php endforeach; ?></select></label></div></div>
<label class="span-2" id="essayBox">Kunci jawaban uraian<textarea name="answer_key" rows="3" placeholder="Tulis kata kunci dipisah koma, mis.: fotosintesis, klorofil, cahaya matahari, oksigen"><?= e($edit['answer_key'] ?? '') ?></textarea><small class="muted">Nilai otomatis = bobot × (kata kunci yang muncul di jawaban ÷ jumlah kata kunci). Guru tetap bisa mengoreksi manual di menu Hasil.</small></label>
<div class="form-actions"><button class="btn primary"><i class="fa-solid fa-floppy-disk"></i> <?= $edit ? 'Simpan perubahan' : 'Tambah soal' ?></button> <?php if ($edit): ?><a class="btn" href="cbt.php?view=manage&id=<?= $eid ?>&tab=soal">Batal</a><?php endif; ?></div></form></section>
<section class="panel"><div class="panel-heading"><h2>Daftar soal (<?= count($qs) ?>)</h2></div>
<?php $n = 0; foreach ($qs as $q): $n++; ?><div class="q-card"><div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap"><strong><?= $n ?>. <?= $q['type'] === 'pg' ? 'Pilihan ganda' : 'Uraian' ?> · <?= e($q['points']) ?> poin</strong>
<span><a class="btn tiny" href="cbt.php?view=manage&id=<?= $eid ?>&tab=soal&q=<?= (int)$q['id'] ?>">Ubah</a> <form method="post" class="inline-form" onsubmit="return confirm('Hapus soal ini?')"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="question_delete"><input type="hidden" name="exam_id" value="<?= $eid ?>"><input type="hidden" name="question_id" value="<?= (int)$q['id'] ?>"><button class="btn tiny danger-btn">Hapus</button></form></span></div>
<div class="q-text"><?= e($q['question_text']) ?></div><?php if ($q['image_path']): ?><img src="<?= e($q['image_path']) ?>" alt=""><?php endif; ?>
<?php if ($q['type'] === 'pg'): ?><ol type="A"><?php foreach (CBT_OPTIONS as $o): if (trim((string)$q['option_' . $o]) === '') continue; ?><li class="<?= $q['correct_option'] === $o ? 'key' : '' ?>"><?= e($q['option_' . $o]) ?><?= $q['correct_option'] === $o ? ' ✔' : '' ?></li><?php endforeach; ?></ol>
<?php else: ?><p class="muted">Kunci: <?= e($q['answer_key']) ?></p><?php endif; ?></div><?php endforeach; ?>
<?php if (!$qs): ?><div class="empty-state"><strong>Belum ada soal</strong><p>Tambahkan soal pilihan ganda atau uraian beserta kunci jawabannya.</p></div><?php endif; ?></section>
<script>(function(){var t=document.getElementById('qType'),pg=document.getElementById('pgBox'),es=document.getElementById('essayBox');function u(){var isPg=t.value==='pg';pg.style.display=isPg?'':'none';es.style.display=isPg?'none':'';}t.addEventListener('change',u);u();})();</script>

<?php elseif ($tab === 'peserta'):
    $st = $pdo->prepare('SELECT s.id, s.full_name, s.nisn, s.user_id, c.name class_name, i.invited_at, a.status attempt_status FROM cbt_invites i JOIN students s ON s.id=i.student_id LEFT JOIN classes c ON c.id=s.class_id LEFT JOIN cbt_attempts a ON a.exam_id=i.exam_id AND a.student_id=i.student_id WHERE i.exam_id=? ORDER BY c.name, s.full_name');
    $st->execute([$eid]); $invited = $st->fetchAll();
    $allStudents = $pdo->query("SELECT s.id, s.full_name, s.nisn, c.name class_name FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.status='aktif' ORDER BY s.full_name")->fetchAll(); ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Undang siswa</h2><p class="muted">Hanya siswa yang diundang yang dapat melihat dan mengerjakan ujian ini di portalnya.</p></div></div>
<div class="data-form">
<form method="post" class="inline-form" style="flex-wrap:wrap"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="invite_class"><input type="hidden" name="exam_id" value="<?= $eid ?>">
<select name="class_id" required style="min-width:200px"><option value="">Pilih kelas</option><?php foreach ($classes as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $exam['class_name'] === $c['name'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select><button class="btn primary"><i class="fa-solid fa-users"></i> Undang satu kelas</button></form>
<form method="post" class="inline-form" style="flex-wrap:wrap"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="invite_student"><input type="hidden" name="exam_id" value="<?= $eid ?>">
<select name="student_id" required style="min-width:240px"><option value="">Pilih siswa</option><?php foreach ($allStudents as $s): ?><option value="<?= (int)$s['id'] ?>"><?= e($s['full_name'] . ' · ' . ($s['class_name'] ?: '-') . ($s['nisn'] ? ' · ' . $s['nisn'] : '')) ?></option><?php endforeach; ?></select><button class="btn"><i class="fa-solid fa-user-plus"></i> Undang siswa</button></form>
</div></section>
<section class="panel"><div class="panel-heading"><div><h2>Siswa diundang (<?= count($invited) ?>)</h2></div><div class="table-search"><i class="fa-solid fa-magnifying-glass"></i><input id="tableSearch" placeholder="Cari siswa..."></div></div>
<?php if ($invited): ?><div class="table-wrap"><table class="data-table" id="dataTable"><thead><tr><th>Siswa</th><th>Kelas</th><th>Diundang</th><th>Status</th><th>Aksi</th></tr></thead><tbody>
<?php foreach ($invited as $r): ?><tr><td><div class="name-cell"><?= avatar_html($r['user_id'] ? (int)$r['user_id'] : null, $r['full_name']) ?><span><?= e($r['full_name']) ?><br><small class="muted"><?= e($r['nisn'] ?: '-') ?></small></span></div></td><td><?= e($r['class_name'] ?: '-') ?></td><td><?= e(date('d/m/Y H:i', strtotime($r['invited_at']))) ?></td><td><span class="pill <?= e($r['attempt_status'] ?? '') ?>"><?= e($attemptLabels[$r['attempt_status'] ?? 'belum']) ?></span></td>
<td><?php if (!$r['attempt_status']): ?><form method="post" class="inline-form"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="invite_remove"><input type="hidden" name="exam_id" value="<?= $eid ?>"><input type="hidden" name="student_id" value="<?= (int)$r['id'] ?>"><button class="btn tiny danger-btn">Batalkan</button></form><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php else: ?><div class="empty-state"><strong>Belum ada siswa diundang</strong></div><?php endif; ?></section>

<?php elseif ($tab === 'hasil'):
    $st = $pdo->prepare('SELECT s.id student_id, s.full_name, s.nisn, s.user_id, c.name class_name, a.* FROM cbt_invites i JOIN students s ON s.id=i.student_id LEFT JOIN classes c ON c.id=s.class_id LEFT JOIN cbt_attempts a ON a.exam_id=i.exam_id AND a.student_id=i.student_id WHERE i.exam_id=? ORDER BY (a.status=\'locked\') DESC, a.score DESC, s.full_name');
    $st->execute([$eid]); $res = $st->fetchAll();
    $done = array_filter($res, fn($r) => $r['status'] === 'submitted'); $avg = $done ? array_sum(array_column($done, 'score')) / count($done) : null;
    $lockedN = count(array_filter($res, fn($r) => $r['status'] === 'locked')); ?>
<section class="stat-grid" style="margin-bottom:16px">
<div class="stat-card"><span class="stat-icon tint-blue"><i class="fa-solid fa-users"></i></span><div><span class="stat-label">Diundang</span><strong><?= count($res) ?></strong></div></div>
<div class="stat-card"><span class="stat-icon tint-green"><i class="fa-solid fa-check-double"></i></span><div><span class="stat-label">Selesai · rata-rata</span><strong><?= count($done) ?> · <?= $avg === null ? '—' : e(number_format($avg, 1, ',', '.')) ?></strong></div></div>
<div class="stat-card"><span class="stat-icon tint-orange"><i class="fa-solid fa-lock"></i></span><div><span class="stat-label">Terkunci</span><strong><?= $lockedN ?></strong></div></div>
</section>
<section class="panel"><div class="panel-heading"><div><h2>Hasil ujian</h2><p class="muted">Nilai dihitung otomatis dari kunci jawaban dan tercatat di Nilai &amp; e-Raport.<?= $isSuper ? '' : ' Buka kunci hanya dapat dilakukan Super Admin.' ?></p></div>
<form method="post" onsubmit="return confirm('Hitung ulang semua nilai dengan kunci jawaban terbaru?')"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="regrade"><input type="hidden" name="exam_id" value="<?= $eid ?>"><button class="btn"><i class="fa-solid fa-rotate"></i> Hitung ulang nilai</button></form></div>
<?php if ($res): ?><div class="table-wrap"><table class="data-table"><thead><tr><th>Siswa</th><th>Kelas</th><th>Status</th><th>Mulai</th><th>Dikumpulkan</th><th>PG benar</th><th>Nilai</th><th>Aksi</th></tr></thead><tbody>
<?php foreach ($res as $r): $stt = $r['status'] ?? 'belum'; ?><tr><td><div class="name-cell"><?= avatar_html($r['user_id'] ? (int)$r['user_id'] : null, $r['full_name']) ?><span><?= e($r['full_name']) ?><br><small class="muted"><?= e($r['nisn'] ?: '-') ?></small></span></div></td><td><?= e($r['class_name'] ?: '-') ?></td>
<td><span class="pill <?= e($stt) ?>"><?= $stt === 'locked' ? '<i class="fa-solid fa-lock"></i> ' : '' ?><?= e($attemptLabels[$stt]) ?></span><?php if ($stt === 'locked'): ?><br><small class="muted"><?= e($r['lock_reason']) ?> · <?= e(date('H:i', strtotime($r['locked_at']))) ?></small><?php elseif ((int)($r['lock_count'] ?? 0)): ?><br><small class="muted">pernah terkunci <?= (int)$r['lock_count'] ?>×</small><?php endif; ?></td>
<td><?= $r['started_at'] ? e(date('d/m H:i', strtotime($r['started_at']))) : '—' ?></td><td><?= $r['submitted_at'] ? e(date('d/m H:i', strtotime($r['submitted_at']))) : '—' ?></td>
<td><?= $r['pg_total'] !== null ? (int)$r['pg_correct'] . '/' . (int)$r['pg_total'] : '—' ?></td><td><strong><?= $r['score'] !== null && $stt === 'submitted' ? e(rtrim(rtrim(number_format((float)$r['score'], 2, ',', '.'), '0'), ',')) : '—' ?></strong></td>
<td><?php if ($r['id']): ?><a class="btn tiny" href="cbt.php?view=detail&attempt=<?= (int)$r['id'] ?>">Jawaban</a>
<?php if ($isSuper): ?>
<?php if ($stt === 'locked'): ?><form method="post" class="inline-form"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="unlock"><input type="hidden" name="attempt_id" value="<?= (int)$r['id'] ?>"><button class="btn tiny primary"><i class="fa-solid fa-lock-open"></i> Buka kunci</button></form><?php endif; ?>
<?php if ($stt !== 'submitted'): ?><form method="post" class="inline-form" onsubmit="return confirm('Kumpulkan dan nilai jawaban siswa sekarang?')"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="force_submit"><input type="hidden" name="attempt_id" value="<?= (int)$r['id'] ?>"><button class="btn tiny">Kumpulkan</button></form><?php endif; ?>
<form method="post" class="inline-form" onsubmit="return confirm('Hapus percobaan ini? Semua jawaban dan nilai siswa untuk ujian ini dihapus dan siswa dapat mengulang dari awal.')"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="reset_attempt"><input type="hidden" name="attempt_id" value="<?= (int)$r['id'] ?>"><button class="btn tiny danger-btn">Reset</button></form>
<?php endif; ?><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php else: ?><div class="empty-state"><strong>Belum ada peserta</strong><p>Undang siswa terlebih dahulu.</p></div><?php endif; ?></section>

<?php else: ?>
<section class="panel form-panel"><div class="panel-heading"><h2>Pengaturan ujian</h2></div><?php $examForm($exam); ?></section>
<section class="panel"><div class="panel-heading"><div><h2>Hapus ujian</h2><p class="muted">Menghapus soal, undangan, jawaban, dan percobaan siswa untuk ujian ini.</p></div>
<form method="post" onsubmit="return confirm('Hapus ujian ini beserta semua soal dan jawaban siswa?')"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="exam_delete"><input type="hidden" name="exam_id" value="<?= $eid ?>"><button class="btn danger-btn">Hapus ujian</button></form></div></section>
<?php endif; ?>
<?php endif; ?>

<?php else:
    /* ---------- Daftar ujian ---------- */
    $sql = 'SELECT e.*, u.name creator_name, (SELECT COUNT(*) FROM cbt_questions q WHERE q.exam_id=e.id) q_count, (SELECT COUNT(*) FROM cbt_invites i WHERE i.exam_id=e.id) inv_count,
        (SELECT COUNT(*) FROM cbt_attempts a WHERE a.exam_id=e.id AND a.status=\'submitted\') done_count, (SELECT COUNT(*) FROM cbt_attempts a WHERE a.exam_id=e.id AND a.status=\'locked\') lock_count
        FROM exams e LEFT JOIN users u ON u.id=e.created_by';
    $args = []; if (has_role(['guru'])) { $sql .= ' WHERE e.created_by=?'; $args[] = $me; }
    $st = $pdo->prepare($sql . ' ORDER BY e.id DESC'); $st->execute($args); $exams = $st->fetchAll(); ?>
<section class="welcome-row"><div><p class="eyebrow">PENILAIAN</p><h1>Ujian CBT</h1><p class="muted">Pilihan ganda &amp; uraian, soal diacak per siswa, siswa wajib diundang, nilai keluar otomatis. Siswa yang keluar dari halaman ujian langsung terkunci.</p></div></section>
<section class="panel form-panel"><div class="panel-heading"><h2>Buat ujian baru</h2></div><?php $examForm(null); ?></section>
<section class="panel"><div class="panel-heading"><h2>Daftar ujian</h2></div>
<?php if ($exams): ?><div class="table-wrap"><table class="data-table"><thead><tr><th>Ujian</th><th>Mapel / kelas</th><th>Status</th><th>Soal</th><th>Diundang</th><th>Selesai</th><th>Terkunci</th><th>Aksi</th></tr></thead><tbody>
<?php foreach ($exams as $x): ?><tr><td class="wrap"><strong><?= e($x['title']) ?></strong><br><small class="muted"><?= $x['start_at'] ? e(date('d M Y H:i', strtotime($x['start_at']))) . ' · ' : '' ?><?= (int)$x['duration_minutes'] ?> menit · <?= e($x['creator_name'] ?: '-') ?></small></td><td><?= e($x['subject_name'] ?: 'Umum') ?><br><small class="muted"><?= e($x['class_name'] ?: '-') ?></small></td>
<td><span class="pill <?= e($x['status']) ?>"><?= e($statusLabels[$x['status']]) ?></span></td><td><?= (int)$x['q_count'] ?></td><td><?= (int)$x['inv_count'] ?></td><td><?= (int)$x['done_count'] ?></td><td><?= (int)$x['lock_count'] ? '<span class="pill locked">' . (int)$x['lock_count'] . '</span>' : '0' ?></td>
<td><a class="btn tiny primary" href="cbt.php?view=manage&id=<?= (int)$x['id'] ?>">Kelola</a> <a class="btn tiny" href="cbt.php?view=manage&tab=hasil&id=<?= (int)$x['id'] ?>">Hasil</a></td></tr><?php endforeach; ?>
</tbody></table></div><?php else: ?><div class="empty-state"><div class="empty-icon"><i class="fa-solid fa-laptop-file"></i></div><strong>Belum ada ujian</strong><p>Buat ujian, tambahkan soal dengan kunci jawaban, lalu undang siswa.</p></div><?php endif; ?></section>
<?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/views/footer.php'; ?>
