<?php
declare(strict_types=1);

// Fitur lanjutan dari "Proposal Pengembangan SIAKAD Damartek": akademik (periode, kurikulum, nilai, rapor, jurnal),
// kesiswaan, keuangan, kepegawaian, absensi QR, portal orang tua, tugas & forum, laporan, PPDB online, impor, cadangan.
// Semua tabel baru terdaftar di includes/tenant.php sehingga terpisah per sekolah (awalan t{id}_).
// Tabel dibuat otomatis saat pertama dibuka (versi skema disimpan di ap_settings), atau impor sql/03_fitur_proposal.sql.

const AP_SCHEMA_VERSION = 3;
const AP_STAFF_ROLES = ['super_admin','admin_tu','guru','guru_bk','bendahara','operator','staff'];
const AP_ADMIN_ROLES = ['super_admin','admin_tu','operator'];
const AP_FINANCE_ROLES = ['super_admin','admin_tu','bendahara'];
define('AP_STORAGE', dirname(__DIR__) . '/storage/ap');

function ap_table_sql(): array {
    $t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    return [
        "CREATE TABLE IF NOT EXISTS ap_settings (setting_key VARCHAR(60) NOT NULL PRIMARY KEY, setting_value TEXT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)$t",
        "CREATE TABLE IF NOT EXISTS academic_periods (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, academic_year VARCHAR(20) NOT NULL, semester ENUM('Ganjil','Genap') NOT NULL DEFAULT 'Ganjil', start_date DATE NULL, end_date DATE NULL, is_active TINYINT(1) NOT NULL DEFAULT 0, is_closed TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_period (academic_year, semester))$t",
        "CREATE TABLE IF NOT EXISTS rooms (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(80) NOT NULL, room_type VARCHAR(40) NULL, capacity INT UNSIGNED NULL, notes VARCHAR(255) NULL, is_active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_room_name (name))$t",
        "CREATE TABLE IF NOT EXISTS curriculum (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, class_id INT UNSIGNED NOT NULL, subject_id INT UNSIGNED NOT NULL, teacher_id INT UNSIGNED NULL, hours_per_week TINYINT UNSIGNED NOT NULL DEFAULT 2, kkm DECIMAL(5,2) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_curriculum (class_id, subject_id), KEY idx_curriculum_teacher (teacher_id))$t",
        "CREATE TABLE IF NOT EXISTS grade_scores (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, period_id INT UNSIGNED NOT NULL, student_id INT UNSIGNED NOT NULL, subject_id INT UNSIGNED NOT NULL, kind ENUM('harian','tugas','uts','uas') NOT NULL, seq TINYINT UNSIGNED NOT NULL DEFAULT 1, score DECIMAL(5,2) NOT NULL, entered_by INT UNSIGNED NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uq_grade_score (period_id, student_id, subject_id, kind, seq), KEY idx_grade_scores_subject (period_id, subject_id))$t",
        "CREATE TABLE IF NOT EXISTS report_notes (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, period_id INT UNSIGNED NOT NULL, student_id INT UNSIGNED NOT NULL, homeroom_note TEXT NULL, decision VARCHAR(60) NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uq_report_note (period_id, student_id))$t",
        "CREATE TABLE IF NOT EXISTS teaching_journals (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, period_id INT UNSIGNED NULL, journal_date DATE NOT NULL, class_id INT UNSIGNED NOT NULL, subject_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NULL, meeting_no SMALLINT UNSIGNED NULL, topic VARCHAR(255) NOT NULL, notes TEXT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_journal_class (class_id, journal_date), KEY idx_journal_user (user_id, journal_date))$t",
        "CREATE TABLE IF NOT EXISTS journal_absences (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, journal_id INT UNSIGNED NOT NULL, student_id INT UNSIGNED NOT NULL, status ENUM('izin','sakit','alpa','terlambat') NOT NULL DEFAULT 'alpa', UNIQUE KEY uq_journal_absence (journal_id, student_id), KEY idx_journal_absence_student (student_id))$t",
        "CREATE TABLE IF NOT EXISTS teaching_docs (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, subject_id INT UNSIGNED NULL, class_id INT UNSIGNED NULL, doc_type VARCHAR(30) NOT NULL DEFAULT 'RPP', title VARCHAR(200) NOT NULL, file_path VARCHAR(255) NULL, file_name VARCHAR(200) NULL, link_url VARCHAR(500) NULL, uploaded_by INT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)$t",
        "CREATE TABLE IF NOT EXISTS student_history (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, student_id INT UNSIGNED NOT NULL, event_type VARCHAR(30) NOT NULL, from_class VARCHAR(100) NULL, to_class VARCHAR(100) NULL, event_date DATE NOT NULL, notes VARCHAR(255) NULL, created_by INT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_student_history (student_id, event_date))$t",
        "CREATE TABLE IF NOT EXISTS student_records (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, student_id INT UNSIGNED NOT NULL, record_type ENUM('prestasi','pelanggaran') NOT NULL, record_date DATE NOT NULL, title VARCHAR(200) NOT NULL, level_category VARCHAR(80) NULL, points INT NOT NULL DEFAULT 0, notes TEXT NULL, created_by INT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_student_records (student_id, record_date))$t",
        "CREATE TABLE IF NOT EXISTS student_education (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, student_id INT UNSIGNED NOT NULL, level VARCHAR(30) NOT NULL, school_name VARCHAR(190) NOT NULL, year_in SMALLINT UNSIGNED NULL, year_out SMALLINT UNSIGNED NULL, notes VARCHAR(255) NULL, KEY idx_student_education (student_id))$t",
        "CREATE TABLE IF NOT EXISTS student_field_defs (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, label VARCHAR(80) NOT NULL, field_type ENUM('text','number','date','select') NOT NULL DEFAULT 'text', options VARCHAR(500) NULL, sort_order SMALLINT NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1)$t",
        "CREATE TABLE IF NOT EXISTS student_field_values (student_id INT UNSIGNED NOT NULL, field_id INT UNSIGNED NOT NULL, value VARCHAR(500) NULL, PRIMARY KEY (student_id, field_id))$t",
        "CREATE TABLE IF NOT EXISTS student_leaves (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, student_id INT UNSIGNED NOT NULL, leave_type ENUM('cuti','mengundurkan_diri') NOT NULL, reason TEXT NOT NULL, start_date DATE NULL, end_date DATE NULL, status ENUM('diajukan','disetujui','ditolak') NOT NULL DEFAULT 'diajukan', decision_note VARCHAR(255) NULL, submitted_by INT UNSIGNED NULL, decided_by INT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, decided_at DATETIME NULL, KEY idx_student_leaves (student_id))$t",
        "CREATE TABLE IF NOT EXISTS alumni_tracer (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, student_id INT UNSIGNED NOT NULL, graduation_year SMALLINT UNSIGNED NULL, activity ENUM('kuliah','kerja','wirausaha','mondok','lainnya') NULL, institution VARCHAR(190) NULL, phone VARCHAR(30) NULL, notes VARCHAR(255) NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uq_alumni_student (student_id))$t",
        "CREATE TABLE IF NOT EXISTS parent_students (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, student_id INT UNSIGNED NOT NULL, relation VARCHAR(30) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_parent_student (user_id, student_id), KEY idx_parent_student_student (student_id))$t",
        "CREATE TABLE IF NOT EXISTS extracurricular_members (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, extracurricular_id INT UNSIGNED NOT NULL, student_id INT UNSIGNED NOT NULL, status ENUM('diajukan','aktif','keluar') NOT NULL DEFAULT 'diajukan', role_name VARCHAR(60) NULL, joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_ekskul_member (extracurricular_id, student_id))$t",
        "CREATE TABLE IF NOT EXISTS admission_files (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, admission_id BIGINT UNSIGNED NOT NULL, label VARCHAR(80) NOT NULL, file_path VARCHAR(255) NOT NULL, mime VARCHAR(100) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_admission_files (admission_id))$t",
        "CREATE TABLE IF NOT EXISTS fee_discounts (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, student_id INT UNSIGNED NULL, class_id INT UNSIGNED NULL, fee_type_id INT UNSIGNED NULL, discount_kind ENUM('persen','nominal') NOT NULL DEFAULT 'persen', discount_value DECIMAL(14,2) NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)$t",
        "CREATE TABLE IF NOT EXISTS expenses (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, expense_date DATE NOT NULL, category VARCHAR(80) NOT NULL, description VARCHAR(255) NULL, amount DECIMAL(14,2) NOT NULL, created_by INT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_expenses_date (expense_date))$t",
        "CREATE TABLE IF NOT EXISTS staff_attendance (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, teacher_id INT UNSIGNED NOT NULL, attendance_date DATE NOT NULL, check_in TIME NULL, check_out TIME NULL, status ENUM('hadir','terlambat','izin','sakit','cuti','alpa','dinas') NOT NULL DEFAULT 'hadir', method VARCHAR(10) NOT NULL DEFAULT 'manual', notes VARCHAR(255) NULL, recorded_by INT UNSIGNED NULL, UNIQUE KEY uq_staff_attendance (teacher_id, attendance_date))$t",
        "CREATE TABLE IF NOT EXISTS staff_leaves (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, teacher_id INT UNSIGNED NOT NULL, leave_type VARCHAR(30) NOT NULL, start_date DATE NOT NULL, end_date DATE NOT NULL, reason TEXT NOT NULL, status ENUM('diajukan','disetujui_atasan','disetujui','ditolak') NOT NULL DEFAULT 'diajukan', step1_by INT UNSIGNED NULL, step1_at DATETIME NULL, step2_by INT UNSIGNED NULL, step2_at DATETIME NULL, decision_note VARCHAR(255) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_staff_leaves (teacher_id))$t",
        "CREATE TABLE IF NOT EXISTS staff_history (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, teacher_id INT UNSIGNED NOT NULL, history_type ENUM('jabatan','pendidikan','pelatihan','sertifikasi') NOT NULL, title VARCHAR(190) NOT NULL, institution VARCHAR(190) NULL, year_start SMALLINT UNSIGNED NULL, year_end SMALLINT UNSIGNED NULL, notes VARCHAR(255) NULL, KEY idx_staff_history (teacher_id))$t",
        "CREATE TABLE IF NOT EXISTS staff_appraisals (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, teacher_id INT UNSIGNED NOT NULL, period_id INT UNSIGNED NULL, scores_json TEXT NOT NULL, total DECIMAL(5,2) NOT NULL, notes TEXT NULL, assessed_by INT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_staff_appraisals (teacher_id))$t",
        "CREATE TABLE IF NOT EXISTS assignment_submissions (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, assignment_id INT UNSIGNED NOT NULL, student_id INT UNSIGNED NOT NULL, answer_text TEXT NULL, link_url VARCHAR(500) NULL, file_path VARCHAR(255) NULL, file_name VARCHAR(200) NULL, submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, score DECIMAL(5,2) NULL, feedback VARCHAR(500) NULL, graded_by INT UNSIGNED NULL, UNIQUE KEY uq_assignment_submission (assignment_id, student_id))$t",
        "CREATE TABLE IF NOT EXISTS forum_posts (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, class_id INT UNSIGNED NOT NULL, parent_id BIGINT UNSIGNED NULL, user_id INT UNSIGNED NULL, title VARCHAR(200) NULL, body TEXT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_forum_class (class_id, parent_id, id))$t",
        "CREATE TABLE IF NOT EXISTS letter_requests (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, student_id INT UNSIGNED NOT NULL, requested_by INT UNSIGNED NULL, template_id INT UNSIGNED NULL, purpose VARCHAR(255) NOT NULL, status ENUM('diajukan','diproses','selesai','ditolak') NOT NULL DEFAULT 'diajukan', letter_id BIGINT UNSIGNED NULL, admin_note VARCHAR(255) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, KEY idx_letter_requests (student_id))$t",
        "CREATE TABLE IF NOT EXISTS user_notifications (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, title VARCHAR(190) NOT NULL, body TEXT NULL, link VARCHAR(255) NULL, is_read TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_user_notifications (user_id, is_read, id))$t",
    ];
}

/** Kolom tambahan pada tabel lama: [tabel => [kolom => definisi]]. */
function ap_column_sql(): array {
    return [
        'classes' => ['grade_level' => 'VARCHAR(10) NULL', 'capacity' => 'INT UNSIGNED NULL'],
        'subjects' => ['category' => 'VARCHAR(60) NULL', 'hours_per_week' => 'TINYINT UNSIGNED NULL'],
        'students' => ['father_job' => 'VARCHAR(100) NULL', 'father_phone' => 'VARCHAR(30) NULL', 'mother_job' => 'VARCHAR(100) NULL', 'mother_phone' => 'VARCHAR(30) NULL',
            'guardian_name' => 'VARCHAR(150) NULL', 'guardian_relation' => 'VARCHAR(40) NULL', 'guardian_job' => 'VARCHAR(100) NULL', 'guardian_phone' => 'VARCHAR(30) NULL',
            'card_token' => 'CHAR(24) NULL', 'entry_year' => 'SMALLINT UNSIGNED NULL'],
        'teachers' => ['nip' => 'VARCHAR(30) NULL', 'nuptk' => 'VARCHAR(30) NULL', 'position' => 'VARCHAR(100) NULL', 'card_token' => 'CHAR(24) NULL'],
        'attendance' => ['method' => 'VARCHAR(10) NULL', 'qr_at' => 'DATETIME NULL', 'parent_notified_at' => 'DATETIME NULL'],
        'admissions' => ['email' => 'VARCHAR(190) NULL', 'gender' => "ENUM('L','P') NULL", 'birth_place' => 'VARCHAR(100) NULL', 'birth_date' => 'DATE NULL',
            'address' => 'TEXT NULL', 'parent_name' => 'VARCHAR(150) NULL', 'target_class' => 'VARCHAR(100) NULL', 'academic_year' => 'VARCHAR(20) NULL',
            'check_code' => 'CHAR(8) NULL', 'verify_note' => 'VARCHAR(255) NULL', 'announced' => 'TINYINT(1) NOT NULL DEFAULT 0', 'student_id' => 'INT UNSIGNED NULL', 'invoice_id' => 'BIGINT UNSIGNED NULL'],
        'invoices' => ['period_label' => 'VARCHAR(40) NULL', 'discount' => 'DECIMAL(14,2) NOT NULL DEFAULT 0', 'notes' => 'VARCHAR(255) NULL', 'last_reminder_at' => 'DATETIME NULL'],
        'payments' => ['receipt_no' => 'VARCHAR(40) NULL', 'proof_path' => 'VARCHAR(255) NULL', 'status' => "ENUM('verified','pending','rejected') NOT NULL DEFAULT 'verified'", 'note' => 'VARCHAR(255) NULL', 'submitted_by' => 'INT UNSIGNED NULL'],
        'fee_types' => ['description' => 'VARCHAR(255) NULL'],
        'assignments' => ['max_score' => 'DECIMAL(5,2) NOT NULL DEFAULT 100', 'link_url' => 'VARCHAR(500) NULL'],
    ];
}

function ap_ensure_schema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $v = $pdo->query("SELECT setting_value FROM ap_settings WHERE setting_key='schema_version'")->fetchColumn();
        if ((int)$v >= AP_SCHEMA_VERSION) return;
    } catch (Throwable $e) {}
    foreach (ap_table_sql() as $sql) $pdo->exec($sql);
    foreach (ap_column_sql() as $table => $cols) {
        try { $have = $pdo->query("SHOW COLUMNS FROM {$table}")->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) { continue; }
        foreach ($cols as $col => $def) {
            if (!in_array($col, $have, true)) { try { $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$col} {$def}"); } catch (Throwable $e) {} }
        }
    }
    try { $pdo->exec("ALTER TABLE payments MODIFY method ENUM('tunai','transfer','tabungan','va','lainnya') NOT NULL DEFAULT 'tunai'"); } catch (Throwable $e) {}
    // Periode aktif awal diambil dari tahun ajaran kelas yang sudah ada.
    if (!(int)$pdo->query('SELECT COUNT(*) FROM academic_periods')->fetchColumn()) {
        $year = '';
        try { $year = (string)$pdo->query("SELECT academic_year FROM classes WHERE academic_year<>'' GROUP BY academic_year ORDER BY COUNT(*) DESC LIMIT 1")->fetchColumn(); } catch (Throwable $e) {}
        if (!preg_match('#^\d{4}/\d{4}$#', $year)) { $y = (int)date('Y') - ((int)date('n') < 7 ? 1 : 0); $year = $y . '/' . ($y + 1); }
        $sem = ((int)date('n') >= 7) ? 'Ganjil' : 'Genap';
        $pdo->prepare('INSERT INTO academic_periods (academic_year, semester, is_active) VALUES (?,?,1)')->execute([$year, $sem]);
    }
    $pdo->prepare("INSERT INTO ap_settings (setting_key, setting_value) VALUES ('schema_version', ?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)")->execute([(string)AP_SCHEMA_VERSION]);
}

/* ---------------- Pengaturan ---------------- */
function ap_defaults(): array {
    return [
        'w_harian' => '30', 'w_tugas' => '20', 'w_uts' => '20', 'w_uas' => '30', 'kkm' => '75', 'rounding' => '0',
        'predicates' => 'A:90,B:80,C:70,D:0',
        'attendance_mode' => 'semua', 'late_after' => '07:15', 'notify_parent_absent' => '1',
        'block_report_arrears' => '0', 'report_footer' => '', 'receipt_footer' => 'Terima kasih. Simpan kwitansi ini sebagai bukti pembayaran yang sah.',
        'term_siswa' => 'Siswa', 'term_kelas' => 'Kelas', 'term_wali' => 'Wali Kelas', 'term_rapor' => 'Rapor', 'term_guru' => 'Guru',
        'ppdb_open' => '0', 'ppdb_year' => '', 'ppdb_info' => '', 'ppdb_reregistration_fee' => '0',
        'appraisal_indicators' => "Kedisiplinan\nPenguasaan materi\nPengelolaan kelas\nAdministrasi pembelajaran\nKerja sama",
        'backup_auto' => '1', 'backup_keep' => '7',
    ];
}
function ap_setting(string $key): string {
    global $pdo; static $cache = null;
    if ($cache === null) {
        $cache = [];
        try { foreach ($pdo->query('SELECT setting_key, setting_value FROM ap_settings')->fetchAll() as $r) $cache[$r['setting_key']] = (string)$r['setting_value']; } catch (Throwable $e) {}
    }
    return $cache[$key] ?? (ap_defaults()[$key] ?? '');
}
function ap_set(PDO $pdo, string $key, string $value): void {
    $pdo->prepare('INSERT INTO ap_settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)')->execute([$key, $value]);
}
/** I02: istilah yang bisa diganti per sekolah (siswa/peserta didik, kelas/rombel, dst). */
function ap_term(string $key): string { $v = trim(ap_setting('term_' . $key)); return $v !== '' ? $v : (ap_defaults()['term_' . $key] ?? ucfirst($key)); }

/* ---------------- Periode ---------------- */
function ap_active_period(PDO $pdo): ?array {
    static $p = false;
    if ($p === false) { try { $p = $pdo->query('SELECT * FROM academic_periods WHERE is_active=1 ORDER BY id DESC LIMIT 1')->fetch() ?: null; } catch (Throwable $e) { $p = null; } }
    return $p;
}
function ap_periods(PDO $pdo): array { return $pdo->query("SELECT * FROM academic_periods ORDER BY academic_year DESC, FIELD(semester,'Genap','Ganjil')")->fetchAll(); }
function ap_period_label(?array $p): string { return $p ? $p['academic_year'] . ' ' . $p['semester'] : '-'; }
/** Periode yang dipilih lewat ?period=, bawaan periode aktif. */
function ap_selected_period(PDO $pdo): ?array {
    $id = (int)($_GET['period'] ?? $_POST['period_id'] ?? 0);
    if ($id) { $st = $pdo->prepare('SELECT * FROM academic_periods WHERE id=?'); $st->execute([$id]); if ($r = $st->fetch()) return $r; }
    return ap_active_period($pdo);
}

/* ---------------- Relasi pengguna ↔ siswa ---------------- */
/** Id siswa yang boleh dilihat akun ini: siswa = dirinya, orang tua = anak yang terhubung. Null = staf (semua). */
function ap_visible_student_ids(PDO $pdo): ?array {
    $u = current_user(); $role = $u['role'] ?? '';
    if (in_array($role, AP_STAFF_ROLES, true)) return null;
    $ids = [];
    if ($role === 'siswa') { $s = student_for_user($pdo, $u); if ($s) $ids[] = (int)$s['id']; }
    if ($role === 'orang_tua') {
        try { $st = $pdo->prepare('SELECT student_id FROM parent_students WHERE user_id=?'); $st->execute([(int)$u['id']]); $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) {}
        if (!$ids) { $s = student_for_user($pdo, $u); if ($s) $ids[] = (int)$s['id']; }
    }
    return $ids;
}
function ap_can_see_student(PDO $pdo, int $studentId): bool { $ids = ap_visible_student_ids($pdo); return $ids === null || in_array($studentId, $ids, true); }
/** Akun orang tua yang terhubung ke siswa (untuk notifikasi). */
function ap_parent_user_ids(PDO $pdo, int $studentId): array {
    try { $st = $pdo->prepare('SELECT user_id FROM parent_students WHERE student_id=?'); $st->execute([$studentId]); return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) { return []; }
}
function ap_teacher_for_user(PDO $pdo, ?int $userId = null): ?array {
    $userId = $userId ?? (int)(current_user()['id'] ?? 0);
    try { $st = $pdo->prepare('SELECT * FROM teachers WHERE user_id=? LIMIT 1'); $st->execute([$userId]); return $st->fetch() ?: null; } catch (Throwable $e) { return null; }
}

/* ---------------- Notifikasi pengguna (E09) ---------------- */
function ap_notify(PDO $pdo, int $userId, string $title, string $body = '', string $link = ''): void {
    if ($userId < 1) return;
    try { $pdo->prepare('INSERT INTO user_notifications (user_id, title, body, link) VALUES (?,?,?,?)')->execute([$userId, mb_substr($title, 0, 190), $body, $link ?: null]); } catch (Throwable $e) {}
}
function ap_notify_student_and_parents(PDO $pdo, int $studentId, string $title, string $body = '', string $link = ''): void {
    $st = $pdo->prepare('SELECT user_id FROM students WHERE id=?'); $st->execute([$studentId]); $uid = (int)$st->fetchColumn();
    if ($uid) ap_notify($pdo, $uid, $title, $body, $link);
    foreach (ap_parent_user_ids($pdo, $studentId) as $p) ap_notify($pdo, $p, $title, $body, $link);
}
function ap_unread_count(PDO $pdo): int {
    try { $st = $pdo->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id=? AND is_read=0'); $st->execute([(int)(current_user()['id'] ?? 0)]); return (int)$st->fetchColumn(); } catch (Throwable $e) { return 0; }
}

/* ---------------- Nilai (A11-A14, I06) ---------------- */
const AP_GRADE_KINDS = ['harian' => 'Harian', 'tugas' => 'Tugas', 'uts' => 'UTS', 'uas' => 'UAS'];
function ap_weights(): array {
    $w = []; foreach (array_keys(AP_GRADE_KINDS) as $k) $w[$k] = max(0, (float)ap_setting('w_' . $k));
    return $w;
}
/** Nilai akhir dari rata-rata tiap jenis × bobot. Jenis yang belum diisi tidak dihitung (bobot dibagi ulang). */
function ap_final_score(array $byKind): ?float {
    $w = ap_weights(); $sum = 0.0; $wsum = 0.0;
    foreach ($w as $k => $wt) {
        if (empty($byKind[$k]) || $wt <= 0) continue;
        $sum += (array_sum($byKind[$k]) / count($byKind[$k])) * $wt; $wsum += $wt;
    }
    if ($wsum <= 0) return null;
    return round($sum / $wsum, max(0, min(2, (int)ap_setting('rounding'))));
}
function ap_predicate(?float $score): string {
    if ($score === null) return '-';
    $pairs = [];
    foreach (explode(',', ap_setting('predicates')) as $p) { [$l, $min] = array_pad(explode(':', trim($p)), 2, '0'); if (trim($l) !== '') $pairs[] = [trim($l), (float)$min]; }
    usort($pairs, fn($a, $b) => $b[1] <=> $a[1]);
    foreach ($pairs as [$l, $min]) if ($score >= $min) return $l;
    return $pairs ? end($pairs)[0] : '-';
}
function ap_kkm(PDO $pdo, int $classId, int $subjectId): float {
    try { $st = $pdo->prepare('SELECT kkm FROM curriculum WHERE class_id=? AND subject_id=?'); $st->execute([$classId, $subjectId]); $v = $st->fetchColumn(); if ($v !== false && $v !== null) return (float)$v; } catch (Throwable $e) {}
    return (float)ap_setting('kkm');
}
/** Rekap nilai satu kelas: [student_id => [subject_id => ['by'=>[kind=>[..]], 'final'=>x]]]. */
function ap_class_scores(PDO $pdo, int $periodId, int $classId, ?int $subjectId = null): array {
    $sql = 'SELECT g.student_id, g.subject_id, g.kind, g.score FROM grade_scores g JOIN students s ON s.id=g.student_id WHERE g.period_id=? AND s.class_id=?' . ($subjectId ? ' AND g.subject_id=?' : '');
    $st = $pdo->prepare($sql); $st->execute($subjectId ? [$periodId, $classId, $subjectId] : [$periodId, $classId]);
    $out = [];
    foreach ($st->fetchAll() as $r) $out[(int)$r['student_id']][(int)$r['subject_id']]['by'][$r['kind']][] = (float)$r['score'];
    foreach ($out as $sid => $subs) foreach ($subs as $sub => $d) $out[$sid][$sub]['final'] = ap_final_score($d['by']);
    return $out;
}
function ap_student_scores(PDO $pdo, int $periodId, int $studentId): array {
    $st = $pdo->prepare('SELECT g.subject_id, g.kind, g.score, sub.name FROM grade_scores g LEFT JOIN subjects sub ON sub.id=g.subject_id WHERE g.period_id=? AND g.student_id=? ORDER BY sub.name');
    $st->execute([$periodId, $studentId]); $out = [];
    foreach ($st->fetchAll() as $r) { $out[(int)$r['subject_id']]['name'] = $r['name']; $out[(int)$r['subject_id']]['by'][$r['kind']][] = (float)$r['score']; }
    foreach ($out as $k => $d) $out[$k]['final'] = ap_final_score($d['by']);
    return $out;
}

/* ---------------- Keuangan ---------------- */
function ap_invoice_balance(array $inv): float { return max(0, (float)$inv['amount'] - (float)($inv['discount'] ?? 0) - (float)$inv['paid_amount']); }
function ap_refresh_invoice(PDO $pdo, int $invoiceId): void {
    $pdo->prepare("UPDATE invoices i SET paid_amount=(SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.invoice_id=i.id AND p.status='verified') WHERE i.id=?")->execute([$invoiceId]);
    $pdo->prepare("UPDATE invoices SET status=CASE WHEN paid_amount>=amount-discount THEN 'lunas' WHEN paid_amount>0 THEN 'sebagian' ELSE 'belum_bayar' END WHERE id=?")->execute([$invoiceId]);
}
function ap_student_arrears(PDO $pdo, int $studentId): float {
    $st = $pdo->prepare("SELECT COALESCE(SUM(amount-discount-paid_amount),0) FROM invoices WHERE student_id=? AND status<>'lunas' AND (due_date IS NULL OR due_date<CURDATE())");
    $st->execute([$studentId]); return max(0.0, (float)$st->fetchColumn());
}
function ap_next_number(PDO $pdo, string $table, string $col, string $prefix): string {
    $st = $pdo->prepare("SELECT {$col} FROM {$table} WHERE {$col} LIKE ? ORDER BY id DESC LIMIT 1"); $st->execute([$prefix . '%']);
    $last = (string)$st->fetchColumn(); $n = $last !== '' ? ((int)substr($last, strlen($prefix)) + 1) : 1;
    return $prefix . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
}

/* ---------------- Kartu & QR ---------------- */
function ap_card_token(PDO $pdo, string $table, int $id): string {
    $st = $pdo->prepare("SELECT card_token FROM {$table} WHERE id=?"); $st->execute([$id]); $t = (string)$st->fetchColumn();
    if ($t === '') { $t = bin2hex(random_bytes(12)); $pdo->prepare("UPDATE {$table} SET card_token=? WHERE id=?")->execute([$t, $id]); }
    return $t;
}
/** URL absolut ke halaman di aplikasi (ikut alamat /s/{sekolah}/). */
function ap_abs_url(string $page): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir . tenant_url_path() . '/' . ltrim($page, '/');
}

/* ---------------- Unggahan privat ---------------- */
function ap_store_upload(array $file, string $sub, array $mimes, int $maxMb): array {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException('Berkas gagal diunggah.');
    if ($file['size'] > $maxMb * 1024 * 1024) throw new RuntimeException('Ukuran berkas maksimal ' . $maxMb . ' MB.');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ext = $mimes[$mime] ?? null;
    if (!$ext) throw new RuntimeException('Jenis berkas tidak didukung (' . $mime . ').');
    $dir = AP_STORAGE . '/' . $sub;
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) throw new RuntimeException('Folder penyimpanan tidak dapat dibuat.');
    $name = date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) throw new RuntimeException('Berkas gagal disimpan.');
    return [$sub . '/' . $name, $mime, mb_substr(basename((string)$file['name']), 0, 200)];
}
const AP_DOC_MIMES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
    'application/msword' => 'doc', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    'application/vnd.ms-powerpoint' => 'ppt', 'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
    'application/vnd.ms-excel' => 'xls', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx', 'application/zip' => 'zip'];
const AP_IMG_PDF_MIMES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
function ap_send_file(string $rel, ?string $downloadName = null): never {
    $rel = str_replace(['..', '\\'], '', $rel);
    $path = AP_STORAGE . '/' . $rel;
    if ($rel === '' || !is_file($path)) { http_response_code(404); exit('Berkas tidak ditemukan.'); }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream';
    header('Content-Type: ' . $mime); header('Content-Length: ' . filesize($path)); header('X-Content-Type-Options: nosniff');
    $inline = str_starts_with($mime, 'image/') || $mime === 'application/pdf';
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $downloadName ?: basename($path)) . '"');
    readfile($path); exit;
}
function ap_delete_file(?string $rel): void { if ($rel) { $p = AP_STORAGE . '/' . str_replace(['..', '\\'], '', $rel); if (is_file($p)) @unlink($p); } }

/* ---------------- Tampilan ---------------- */
function ap_flash(string $msg = ''): string { if ($msg !== '') { $_SESSION['ap_flash'] = $msg; return ''; } $m = (string)($_SESSION['ap_flash'] ?? ''); unset($_SESSION['ap_flash']); return $m; }
function ap_go(string $url, string $msg = ''): never { if ($msg !== '') ap_flash($msg); redirect($url); }
function ap_tabs(array $tabs, string $current, string $page): string {
    $h = '<nav class="ap-tabs">';
    foreach ($tabs as $k => $label) $h .= '<a class="' . ($k === $current ? 'on' : '') . '" href="' . e($page . (str_contains($page, '?') ? '&' : '?') . 'tab=' . $k) . '">' . e($label) . '</a>';
    return $h . '</nav>';
}
function ap_csrf_field(): string { return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">'; }
function ap_alerts(string $success, string $error): string {
    return ($success !== '' ? '<div class="alert success">' . e($success) . '</div>' : '') . ($error !== '' ? '<div class="alert danger">' . e($error) . '</div>' : '');
}
function ap_options(array $rows, $selected, string $valueKey = 'id', string $labelKey = 'name', string $empty = ''): string {
    $h = $empty !== '' ? '<option value="">' . e($empty) . '</option>' : '';
    foreach ($rows as $r) $h .= '<option value="' . e($r[$valueKey]) . '"' . ((string)$r[$valueKey] === (string)$selected ? ' selected' : '') . '>' . e($r[$labelKey]) . '</option>';
    return $h;
}
function ap_classes(PDO $pdo): array { return $pdo->query("SELECT id, name, major, CONCAT(name, IF(major IS NULL OR major='', '', CONCAT(' — ', major))) AS label FROM classes ORDER BY name, major")->fetchAll(); }
function ap_subjects(PDO $pdo): array { return $pdo->query('SELECT id, name FROM subjects ORDER BY name')->fetchAll(); }
function ap_teachers(PDO $pdo): array { return $pdo->query("SELECT id, full_name AS name, user_id FROM teachers WHERE status='aktif' ORDER BY full_name")->fetchAll(); }
function ap_students_in_class(PDO $pdo, int $classId): array { $st = $pdo->prepare("SELECT id, nisn, full_name, user_id FROM students WHERE class_id=? AND status='aktif' ORDER BY full_name"); $st->execute([$classId]); return $st->fetchAll(); }
function ap_date(?string $d): string { return $d ? date('d/m/Y', strtotime($d)) : '-'; }
function ap_wa_link(?string $phone, string $text): string {
    $p = preg_replace('/\D+/', '', (string)$phone) ?? '';
    if (str_starts_with($p, '0')) $p = '62' . substr($p, 1);
    return 'https://wa.me/' . $p . '?text=' . rawurlencode($text);
}
/** G05: unduh CSV yang langsung terbuka di Excel (pemisah titik koma, BOM UTF-8). */
function ap_csv(string $filename, array $headers, array $rows): never {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename) . '.csv"');
    $out = fopen('php://output', 'w'); fwrite($out, "\xEF\xBB\xBF"); fwrite($out, "sep=;\n");
    fputcsv($out, $headers, ';');
    foreach ($rows as $r) fputcsv($out, array_values(array_map(fn($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, (array)$r)), ';');
    fclose($out); exit;
}
/** Grafik batang sederhana tanpa pustaka luar. $data = [label => nilai]. */
function ap_bar_chart(array $data, string $suffix = ''): string {
    if (!$data) return '<p class="muted">Belum ada data.</p>';
    $max = max(1, max(array_map('floatval', $data)));
    $h = '<div class="ap-bars">';
    foreach ($data as $label => $v) $h .= '<div class="ap-bar"><span class="ap-bar-label">' . e($label) . '</span><span class="ap-bar-track"><span class="ap-bar-fill" style="width:' . round((float)$v / $max * 100, 1) . '%"></span></span><b>' . e(is_float($v) ? number_format($v, 1, ',', '.') : $v) . e($suffix) . '</b></div>';
    return $h . '</div>';
}
function ap_page_start(string $title, string $eyebrow, string $subtitle): void {
    global $pdo, $config, $pageTitle, $extraCss;
    $pageTitle = $title; $extraCss = array_merge($extraCss ?? [], ['assets/css/akademik-plus.css']);
    require dirname(__DIR__) . '/views/header.php';
    echo '<section class="welcome-row"><div><p class="eyebrow">' . e($eyebrow) . '</p><h1>' . e($title) . '</h1><p class="muted">' . e($subtitle) . '</p></div></section>';
}
function ap_page_end(): void { global $pdo, $config, $schoolProfile; require dirname(__DIR__) . '/views/footer.php'; }

/** Menu baru (dipakai nav_items() di bootstrap.php). */
function ap_nav_items(): array {
    $staff = AP_STAFF_ROLES;
    return [
        ['Portal Orang Tua', 'portal_ortu.php', 'fa-people-roof', ['orang_tua']],
        ['Notifikasi Saya', 'notifikasi.php', 'fa-bell', ['siswa','orang_tua','guru','guru_bk','bendahara','operator','staff','admin_tu','super_admin']],
        ['Akademik & Nilai', 'akademik.php', 'fa-graduation-cap', ['super_admin','admin_tu','operator','guru','siswa','orang_tua']],
        ['Kesiswaan', 'kesiswaan.php', 'fa-id-card', ['super_admin','admin_tu','operator','guru','guru_bk','siswa','orang_tua']],
        ['Tugas & Pengumpulan', 'tugas.php', 'fa-file-circle-check', ['super_admin','admin_tu','guru','siswa','orang_tua']],
        ['Forum Kelas', 'forum.php', 'fa-comments', ['super_admin','admin_tu','guru','siswa']],
        ['Absensi QR & Rekap', 'absensi_qr.php', 'fa-qrcode', ['super_admin','admin_tu','operator','guru','staff']],
        ['Keuangan', 'keuangan.php', 'fa-cash-register', ['super_admin','admin_tu','bendahara','siswa','orang_tua']],
        ['Kepegawaian', 'kepegawaian.php', 'fa-user-tie', $staff],
        ['Laporan & Statistik', 'laporan.php', 'fa-chart-line', ['super_admin','admin_tu','operator','guru','guru_bk','bendahara']],
        ['PPDB Online', 'ppdb_online.php', 'fa-user-plus', ['super_admin','admin_tu','operator']],
        ['Impor Data Excel', 'impor.php', 'fa-file-import', ['super_admin','admin_tu','operator']],
        ['Cadangan Data', 'backup.php', 'fa-database', ['super_admin']],
    ];
}
/** Kunci fitur menu baru untuk matriks Hak Akses Fitur per Peran. */
function ap_feature_labels(): array {
    return ['akademik' => 'Akademik & Nilai', 'kesiswaan' => 'Kesiswaan', 'tugas' => 'Tugas & Pengumpulan', 'forum' => 'Forum Kelas', 'absensi_qr' => 'Absensi QR & Rekap',
        'keuangan' => 'Keuangan', 'kepegawaian' => 'Kepegawaian', 'laporan' => 'Laporan & Statistik', 'ppdb_online' => 'PPDB Online', 'impor' => 'Impor Data Excel', 'backup' => 'Cadangan Data'];
}

/** H05: cadangan otomatis harian (dipanggil dari bootstrap, maks. sekali sehari, hanya saat super admin/admin membuka aplikasi). */
function ap_maybe_auto_backup(PDO $pdo): void {
    if (ap_setting('backup_auto') !== '1' || !in_array(current_user()['role'] ?? '', ['super_admin','admin_tu'], true)) return;
    $dir = AP_STORAGE . '/backup/' . (($pdo instanceof TenantPDO && $pdo->tablePrefix !== '') ? rtrim($pdo->tablePrefix, '_') : 'utama');
    $stamp = $dir . '/.last_auto';
    if (is_file($stamp) && (string)@file_get_contents($stamp) === date('Y-m-d')) return;
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return;
    @file_put_contents($stamp, date('Y-m-d'));
    try { require_once __DIR__ . '/backup.php'; ap_backup_create($pdo, 'otomatis'); ap_backup_prune($pdo); } catch (Throwable $e) {}
}

if (isset($pdo) && $pdo instanceof PDO) {
    try { ap_ensure_schema($pdo); } catch (Throwable $e) {}
}
