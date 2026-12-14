<?php
declare(strict_types=1);

// Ujian CBT: soal pilihan ganda + uraian, urutan soal & opsi diacak per siswa, siswa harus diundang,
// nilai keluar otomatis dari kunci jawaban guru. Bila siswa keluar dari halaman ujian (pindah tab,
// menutup, membuka halaman lain), percobaan otomatis TERKUNCI dan hanya Super Admin yang bisa membukanya.

const CBT_MANAGERS = ['super_admin','admin_tu','guru','operator'];
const CBT_OPTIONS = ['a','b','c','d','e'];

function cbt_ensure_schema(PDO $pdo): void {
    $cols = $pdo->query('SHOW COLUMNS FROM exams')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('description', $cols, true)) $pdo->exec('ALTER TABLE exams ADD COLUMN description TEXT NULL AFTER title');
    $pdo->exec("CREATE TABLE IF NOT EXISTS cbt_questions (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, exam_id INT UNSIGNED NOT NULL, type ENUM('pg','uraian') NOT NULL DEFAULT 'pg',
 question_text TEXT NOT NULL, image_path VARCHAR(255) NULL,
 option_a VARCHAR(500) NULL, option_b VARCHAR(500) NULL, option_c VARCHAR(500) NULL, option_d VARCHAR(500) NULL, option_e VARCHAR(500) NULL,
 correct_option CHAR(1) NULL, answer_key TEXT NULL, points DECIMAL(6,2) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_cbt_q_exam (exam_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS cbt_invites (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, exam_id INT UNSIGNED NOT NULL, student_id INT UNSIGNED NOT NULL,
 invited_by INT UNSIGNED NULL, invited_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_cbt_invite (exam_id, student_id), KEY idx_cbt_inv_student (student_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS cbt_attempts (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, exam_id INT UNSIGNED NOT NULL, student_id INT UNSIGNED NOT NULL,
 status ENUM('in_progress','locked','submitted') NOT NULL DEFAULT 'in_progress', question_order TEXT NOT NULL,
 started_at DATETIME NOT NULL, deadline_at DATETIME NOT NULL, submitted_at DATETIME NULL,
 locked_at DATETIME NULL, lock_reason VARCHAR(160) NULL, locked_remaining INT NULL, lock_count INT UNSIGNED NOT NULL DEFAULT 0,
 unlocked_by INT UNSIGNED NULL, page_token CHAR(32) NULL,
 total_points DECIMAL(8,2) NULL, earned_points DECIMAL(8,2) NULL, score DECIMAL(5,2) NULL, pg_correct INT NULL, pg_total INT NULL,
 UNIQUE KEY uq_cbt_attempt (exam_id, student_id), KEY idx_cbt_att_student (student_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS cbt_answers (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, attempt_id INT UNSIGNED NOT NULL, question_id INT UNSIGNED NOT NULL,
 answer TEXT NULL, is_correct TINYINT(1) NULL, points_awarded DECIMAL(6,2) NULL, teacher_graded TINYINT(1) NOT NULL DEFAULT 0,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_cbt_answer (attempt_id, question_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function cbt_status_labels(): array { return ['draft' => 'Draft', 'terjadwal' => 'Terjadwal', 'berlangsung' => 'Dibuka', 'selesai' => 'Ditutup']; }
function cbt_exam(PDO $pdo, int $id): ?array {
    $st = $pdo->prepare('SELECT e.*, u.name AS creator_name FROM exams e LEFT JOIN users u ON u.id=e.created_by WHERE e.id=?');
    $st->execute([$id]); return $st->fetch() ?: null;
}
/** Guru hanya mengelola ujian buatannya; admin/operator semua ujian. */
function cbt_can_manage(?array $exam): bool {
    if (!$exam || !has_role(CBT_MANAGERS)) return false;
    return !has_role(['guru']) || (int)$exam['created_by'] === (int)(current_user()['id'] ?? 0);
}
/** Ujian dapat dimulai siswa: tidak draft/ditutup dan waktu mulai sudah lewat. */
function cbt_is_open(array $exam): bool {
    return in_array($exam['status'], ['terjadwal', 'berlangsung'], true) && (empty($exam['start_at']) || strtotime($exam['start_at']) <= time());
}
function cbt_questions(PDO $pdo, int $examId): array {
    $st = $pdo->prepare('SELECT * FROM cbt_questions WHERE exam_id=? ORDER BY id'); $st->execute([$examId]);
    $rows = []; foreach ($st->fetchAll() as $q) $rows[(int)$q['id']] = $q; return $rows;
}
function cbt_attempt(PDO $pdo, int $id): ?array { $st = $pdo->prepare('SELECT * FROM cbt_attempts WHERE id=?'); $st->execute([$id]); return $st->fetch() ?: null; }

/* ---------------- Penilaian ---------------- */
function cbt_normalize(string $s): string {
    $s = mb_strtolower($s, 'UTF-8');
    $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? '';
    return trim(preg_replace('/\s+/', ' ', $s) ?? '');
}
/**
 * Nilai uraian dari kunci guru. Kunci berupa kata kunci dipisah koma/titik koma/baris baru;
 * nilai = poin × (kata kunci yang muncul ÷ jumlah kata kunci). Bila kunci hanya satu kalimat,
 * tiap kata (≥3 huruf) dihitung sebagai kata kunci. Jawaban yang sama persis dengan kunci = poin penuh.
 */
function cbt_grade_essay(string $answer, string $key, float $points): float {
    $ans = cbt_normalize($answer);
    if ($ans === '' || trim($key) === '') return 0.0;
    if ($ans === cbt_normalize($key)) return $points;
    $keywords = array_values(array_filter(array_map('cbt_normalize', preg_split('/[,;\n\r]+/', $key) ?: []), fn($k) => $k !== ''));
    if (count($keywords) === 1 && str_contains($keywords[0], ' ')) $keywords = array_values(array_filter(explode(' ', $keywords[0]), fn($w) => mb_strlen($w) >= 3));
    if (!$keywords) return 0.0;
    $hay = ' ' . $ans . ' '; $hit = 0;
    foreach (array_unique($keywords) as $k) if (str_contains($hay, ' ' . $k . ' ')) $hit++;
    return round($points * $hit / count(array_unique($keywords)), 2);
}
/** Hitung nilai percobaan; jawaban uraian yang sudah dikoreksi guru tidak ditimpa. */
function cbt_score_attempt(PDO $pdo, int $attemptId): array {
    $att = cbt_attempt($pdo, $attemptId);
    $questions = cbt_questions($pdo, (int)$att['exam_id']);
    $st = $pdo->prepare('SELECT * FROM cbt_answers WHERE attempt_id=?'); $st->execute([$attemptId]);
    $answers = []; foreach ($st->fetchAll() as $a) $answers[(int)$a['question_id']] = $a;
    $total = 0.0; $earned = 0.0; $pgCorrect = 0; $pgTotal = 0;
    $up = $pdo->prepare('INSERT INTO cbt_answers (attempt_id,question_id,answer,is_correct,points_awarded) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE is_correct=VALUES(is_correct), points_awarded=IF(teacher_graded=1, points_awarded, VALUES(points_awarded))');
    foreach ($questions as $qid => $q) {
        $pts = (float)$q['points']; $total += $pts;
        $a = $answers[$qid] ?? null; $given = (string)($a['answer'] ?? '');
        if ($q['type'] === 'pg') {
            $pgTotal++;
            $ok = $given !== '' && strtolower($given) === strtolower((string)$q['correct_option']);
            if ($ok) $pgCorrect++;
            $award = $ok ? $pts : 0.0; $correct = $ok ? 1 : 0;
        } else {
            $award = ($a && (int)$a['teacher_graded']) ? (float)$a['points_awarded'] : cbt_grade_essay($given, (string)$q['answer_key'], $pts);
            $correct = $award >= $pts ? 1 : ($award > 0 ? null : 0);
        }
        $earned += $award;
        $up->execute([$attemptId, $qid, $a ? $a['answer'] : null, $correct, $award]);
    }
    $score = $total > 0 ? round($earned / $total * 100, 2) : 0.0;
    $pdo->prepare('UPDATE cbt_attempts SET total_points=?, earned_points=?, score=?, pg_correct=?, pg_total=? WHERE id=?')->execute([$total, $earned, $score, $pgCorrect, $pgTotal, $attemptId]);
    return ['score' => $score, 'earned' => $earned, 'total' => $total];
}
/** Kumpulkan percobaan: nilai dihitung otomatis dan dicatat ke Nilai & e-Raport. */
function cbt_finalize(PDO $pdo, int $attemptId): array {
    $pdo->prepare("UPDATE cbt_attempts SET status='submitted', submitted_at=COALESCE(submitted_at,NOW()), page_token=NULL WHERE id=?")->execute([$attemptId]);
    $r = cbt_score_attempt($pdo, $attemptId);
    cbt_sync_grade($pdo, $attemptId);
    return $r;
}
function cbt_sync_grade(PDO $pdo, int $attemptId): void {
    try {
        $att = cbt_attempt($pdo, $attemptId); $exam = cbt_exam($pdo, (int)$att['exam_id']);
        $label = mb_substr('CBT: ' . $exam['title'] . ' #' . $exam['id'], 0, 120);
        $pdo->prepare('DELETE FROM grades WHERE student_id=? AND assessment_name=?')->execute([$att['student_id'], $label]);
        $pdo->prepare('INSERT INTO grades (student_id,subject_name,assessment_name,score,teacher_name) VALUES (?,?,?,?,?)')
            ->execute([$att['student_id'], $exam['subject_name'] ?: 'Umum', $label, $att['score'], $exam['creator_name']]);
    } catch (Throwable $e) {}
}
/** Waktu habis → kumpulkan otomatis. Mengembalikan percobaan terbaru. */
function cbt_check_deadline(PDO $pdo, array $att): array {
    if ($att['status'] === 'in_progress' && strtotime($att['deadline_at']) <= time()) { cbt_finalize($pdo, (int)$att['id']); $att = cbt_attempt($pdo, (int)$att['id']); }
    return $att;
}
function cbt_lock(PDO $pdo, array $att, string $reason): void {
    if ($att['status'] !== 'in_progress') return;
    $remaining = max(0, strtotime($att['deadline_at']) - time());
    $pdo->prepare("UPDATE cbt_attempts SET status='locked', locked_at=NOW(), lock_reason=?, locked_remaining=?, lock_count=lock_count+1, page_token=NULL WHERE id=? AND status='in_progress'")
        ->execute([mb_substr($reason, 0, 160), $remaining, $att['id']]);
    $st = $pdo->prepare('SELECT s.full_name, e.title FROM students s, exams e WHERE s.id=? AND e.id=?'); $st->execute([$att['student_id'], $att['exam_id']]); $info = $st->fetch() ?: [];
    audit_log($pdo, 'cbt_locked', ($info['full_name'] ?? '') . ' · ' . ($info['title'] ?? '') . ' · ' . $reason);
    notify_admin($pdo, 'Ujian CBT terkunci', ($info['full_name'] ?? 'Siswa') . ' terkunci pada ujian "' . ($info['title'] ?? '') . '" (' . $reason . '). Hanya Super Admin yang dapat membuka kunci.', 'cbt');
}
/**
 * Dipanggil di setiap halaman siswa: bila siswa membuka halaman lain saat ujian berlangsung,
 * percobaannya langsung dikunci (cadangan bila sinyal dari browser tidak terkirim).
 */
function cbt_guard_student(PDO $pdo): void {
    if (!has_role(['siswa']) || basename($_SERVER['SCRIPT_NAME'] ?? '') === 'cbt.php') return;
    try {
        $student = student_for_user($pdo, current_user()); if (!$student) return;
        $st = $pdo->prepare("SELECT * FROM cbt_attempts WHERE student_id=? AND status='in_progress'"); $st->execute([$student['id']]);
        foreach ($st->fetchAll() as $att) {
            $att = cbt_check_deadline($pdo, $att);
            if ($att['status'] === 'in_progress') cbt_lock($pdo, $att, 'Keluar dari halaman ujian ke ' . basename($_SERVER['SCRIPT_NAME'] ?? 'portal'));
        }
    } catch (Throwable $e) {}
}
/** Urutan acak per siswa: soal diacak, opsi pilihan ganda diacak. */
function cbt_build_order(array $questions): array {
    $ids = array_keys($questions); shuffle($ids); $order = [];
    foreach ($ids as $id) {
        $opts = [];
        if ($questions[$id]['type'] === 'pg') { foreach (CBT_OPTIONS as $o) if (trim((string)$questions[$id]['option_' . $o]) !== '') $opts[] = $o; shuffle($opts); }
        $order[] = ['q' => $id, 'o' => $opts];
    }
    return $order;
}
