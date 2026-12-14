<?php
declare(strict_types=1);

// Mutabaah yaumiyah (catatan ibadah harian siswa), laporan ke guru, dan setoran hafalan Al-Qur'an.
// Tabel dibuat otomatis per sekolah (lihat tenant_tables()).

const IBADAH_PRAYERS = ['subuh' => 'Subuh', 'dzuhur' => 'Dzuhur', 'ashar' => 'Ashar', 'maghrib' => 'Maghrib', 'isya' => 'Isya'];
/** Slot rawatib muakkad yang dicatat: [shalat => [qabliyah?, ba'diyah?]] = 8 slot per hari. */
const IBADAH_RAWATIB = ['subuh' => ['qabliyah'], 'dzuhur' => ['qabliyah', 'badiyah'], 'ashar' => ['qabliyah'], 'maghrib' => ['qabliyah', 'badiyah'], 'isya' => ['qabliyah', 'badiyah']];
const IBADAH_METHODS = ['sendiri' => 'Sendiri', 'berjamaah' => 'Berjamaah', 'masjid' => 'Di Masjid'];
/** Kolom angka yang boleh diubah siswa => batas maksimum per hari. */
const IBADAH_NUMERIC = ['dhuha' => 12, 'tahajud' => 20, 'witir' => 11, 'tilawah_pages' => 604, 'dzikir_count' => 100000, 'sedekah' => 100,
    'shalawat' => 100000, 'kajian_online' => 20, 'kajian_offline' => 20];
const IBADAH_BOOL = ['puasa', 'dzikir_pagi', 'dzikir_petang'];
const IBADAH_TEACHER_ROLES = ['super_admin', 'admin_tu', 'guru', 'guru_bk'];

function ibadah_ensure_schema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS ibadah_daily (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        student_id INT UNSIGNED NOT NULL,
        log_date DATE NOT NULL,
        shalat TEXT NULL,
        dhuha TINYINT UNSIGNED NOT NULL DEFAULT 0,
        tahajud TINYINT UNSIGNED NOT NULL DEFAULT 0,
        witir TINYINT UNSIGNED NOT NULL DEFAULT 0,
        puasa TINYINT(1) NOT NULL DEFAULT 0,
        puasa_jenis VARCHAR(60) NULL,
        tilawah_pages SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        tilawah_position VARCHAR(120) NULL,
        dzikir_count INT UNSIGNED NOT NULL DEFAULT 0,
        dzikir_pagi TINYINT(1) NOT NULL DEFAULT 0,
        dzikir_petang TINYINT(1) NOT NULL DEFAULT 0,
        sedekah SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        shalawat INT UNSIGNED NOT NULL DEFAULT 0,
        kajian_online TINYINT UNSIGNED NOT NULL DEFAULT 0,
        kajian_offline TINYINT UNSIGNED NOT NULL DEFAULT 0,
        amalan_lain TEXT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_ibadah_daily (student_id, log_date),
        CONSTRAINT fk_ibadah_daily_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ibadah_custom_items (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        student_id INT UNSIGNED NOT NULL,
        name VARCHAR(100) NOT NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_ibadah_items_student (student_id, is_active),
        CONSTRAINT fk_ibadah_items_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ibadah_reports (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        student_id INT UNSIGNED NOT NULL,
        teacher_user_id INT UNSIGNED NULL,
        period_start DATE NOT NULL,
        period_end DATE NOT NULL,
        summary MEDIUMTEXT NULL,
        student_note TEXT NULL,
        status ENUM('dikirim','dilihat') NOT NULL DEFAULT 'dikirim',
        teacher_note TEXT NULL,
        submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        reviewed_at DATETIME NULL,
        INDEX idx_ibadah_reports_teacher (teacher_user_id, status),
        INDEX idx_ibadah_reports_student (student_id, submitted_at),
        CONSTRAINT fk_ibadah_reports_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
        CONSTRAINT fk_ibadah_reports_teacher FOREIGN KEY (teacher_user_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS hafalan_records (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        student_id INT UNSIGNED NOT NULL,
        record_date DATE NOT NULL,
        jenis ENUM('ziyadah','murajaah') NOT NULL DEFAULT 'ziyadah',
        surah_no TINYINT UNSIGNED NOT NULL,
        ayat_from SMALLINT UNSIGNED NOT NULL,
        ayat_to SMALLINT UNSIGNED NOT NULL,
        juz TINYINT UNSIGNED NULL,
        page_from SMALLINT UNSIGNED NULL,
        page_to SMALLINT UNSIGNED NULL,
        kelancaran ENUM('lancar','cukup','mengulang') NULL,
        note VARCHAR(255) NULL,
        status ENUM('menunggu','diterima','ditolak') NOT NULL DEFAULT 'menunggu',
        created_by INT UNSIGNED NULL,
        verified_by INT UNSIGNED NULL,
        verified_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_hafalan_student (student_id, status, record_date),
        CONSTRAINT fk_hafalan_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/* ---------------- Data Al-Qur'an (Mushaf Madinah 604 halaman) ---------------- */

/** [nomor => [nama, jumlah ayat, halaman awal]] */
function quran_surahs(): array {
    static $list = null;
    if ($list !== null) return $list;
    $names = ["Al-Fatihah","Al-Baqarah","Ali 'Imran","An-Nisa'","Al-Ma'idah","Al-An'am","Al-A'raf","Al-Anfal","At-Taubah","Yunus","Hud","Yusuf","Ar-Ra'd","Ibrahim","Al-Hijr","An-Nahl","Al-Isra'","Al-Kahf","Maryam","Taha","Al-Anbiya'","Al-Hajj","Al-Mu'minun","An-Nur","Al-Furqan","Asy-Syu'ara'","An-Naml","Al-Qasas","Al-'Ankabut","Ar-Rum","Luqman","As-Sajdah","Al-Ahzab","Saba'","Fatir","Yasin","As-Saffat","Sad","Az-Zumar","Gafir","Fussilat","Asy-Syura","Az-Zukhruf","Ad-Dukhan","Al-Jasiyah","Al-Ahqaf","Muhammad","Al-Fath","Al-Hujurat","Qaf","Az-Zariyat","At-Tur","An-Najm","Al-Qamar","Ar-Rahman","Al-Waqi'ah","Al-Hadid","Al-Mujadilah","Al-Hasyr","Al-Mumtahanah","As-Saff","Al-Jumu'ah","Al-Munafiqun","At-Tagabun","At-Talaq","At-Tahrim","Al-Mulk","Al-Qalam","Al-Haqqah","Al-Ma'arij","Nuh","Al-Jinn","Al-Muzzammil","Al-Muddassir","Al-Qiyamah","Al-Insan","Al-Mursalat","An-Naba'","An-Nazi'at","'Abasa","At-Takwir","Al-Infitar","Al-Mutaffifin","Al-Insyiqaq","Al-Buruj","At-Tariq","Al-A'la","Al-Gasyiyah","Al-Fajr","Al-Balad","Asy-Syams","Al-Lail","Ad-Duha","Asy-Syarh","At-Tin","Al-'Alaq","Al-Qadr","Al-Bayyinah","Az-Zalzalah","Al-'Adiyat","Al-Qari'ah","At-Takasur","Al-'Asr","Al-Humazah","Al-Fil","Quraisy","Al-Ma'un","Al-Kausar","Al-Kafirun","An-Nasr","Al-Lahab","Al-Ikhlas","Al-Falaq","An-Nas"];
    $ayat = [7,286,200,176,120,165,206,75,129,109,123,111,43,52,99,128,111,110,98,135,112,78,118,64,77,227,93,88,69,60,34,30,73,54,45,83,182,88,75,85,54,53,89,59,37,35,38,29,18,45,60,49,62,55,78,96,29,22,24,13,14,11,11,18,12,12,30,52,52,44,28,28,20,56,40,31,50,40,46,42,29,19,36,25,22,17,19,26,30,20,15,21,11,8,8,19,5,8,8,11,11,8,3,9,5,4,7,3,6,3,5,4,5,6];
    $page = [1,2,50,77,106,128,151,177,187,208,221,235,249,255,262,267,282,293,305,312,322,332,342,350,359,367,377,385,396,404,411,415,418,428,434,440,446,453,458,467,477,483,489,496,499,502,507,511,515,518,520,523,526,528,531,534,537,542,545,549,551,553,554,556,558,560,562,564,566,568,570,572,574,575,577,578,580,582,583,585,586,587,587,589,590,591,591,592,593,594,595,595,596,596,597,597,598,598,599,599,600,600,601,601,601,602,602,602,603,603,603,604,604,604];
    $list = [];
    foreach ($names as $i => $n) $list[$i + 1] = [$n, $ayat[$i], $page[$i]];
    return $list;
}
function quran_juz_of_page(int $page): int { return $page <= 21 ? 1 : min(30, intdiv(max(1, $page) - 2, 20) + 1); }
/** Perkiraan halaman mushaf untuk ayat tertentu (dibagi rata di dalam surah). */
function quran_page_of(int $surah, int $ayat): int {
    $s = quran_surahs();
    if (!isset($s[$surah])) return 1;
    [, $count, $start] = $s[$surah];
    $next = $s[$surah + 1][2] ?? 605;
    $span = max(0, min(604, $next) - $start);
    $ayat = max(1, min($count, $ayat));
    return min(604, $start + (int)floor(($ayat - 1) / $count * $span));
}
function quran_surah_name(int $no): string { return quran_surahs()[$no][0] ?? ('Surah ' . $no); }

/* ---------------- Akses ---------------- */

function ibadah_student_or_fail(PDO $pdo): array {
    global $config;
    require_login();
    if (!has_role(['siswa'])) redirect('dashboard.php');
    $s = student_for_user($pdo, current_user());
    if (!$s) {
        $pageTitle = 'Ibadah';
        require __DIR__ . '/../views/student-header.php';
        echo '<div class="student-empty" style="margin-top:20px">Akun ini belum terhubung ke data siswa. Minta admin sekolah menautkan akun Anda di menu Data Siswa.</div>';
        require __DIR__ . '/../views/footer.php';
        exit;
    }
    return $s;
}
function ibadah_is_teacher(): bool { return has_role(IBADAH_TEACHER_ROLES); }

/* ---------------- Data harian ---------------- */

function ibadah_blank_day(string $date): array {
    $d = ['log_date' => $date, 'shalat' => [], 'amalan_lain' => [], 'puasa_jenis' => null, 'tilawah_position' => null];
    foreach (IBADAH_NUMERIC as $k => $_) $d[$k] = 0;
    foreach (IBADAH_BOOL as $k) $d[$k] = 0;
    return $d;
}
function ibadah_decode_row(array $r): array {
    $r['shalat'] = json_decode((string)($r['shalat'] ?? ''), true) ?: [];
    $r['amalan_lain'] = array_values(array_map('intval', json_decode((string)($r['amalan_lain'] ?? ''), true) ?: []));
    foreach (IBADAH_NUMERIC as $k => $_) $r[$k] = (int)($r[$k] ?? 0);
    foreach (IBADAH_BOOL as $k) $r[$k] = (int)($r[$k] ?? 0);
    return $r;
}
/** Catatan per tanggal [Y-m-d => hari] dalam rentang (tanggal tanpa catatan diisi kosong). */
function ibadah_days(PDO $pdo, int $studentId, string $from, string $to): array {
    $out = [];
    for ($t = strtotime($from); $t <= strtotime($to); $t = strtotime('+1 day', $t)) $out[date('Y-m-d', $t)] = ibadah_blank_day(date('Y-m-d', $t));
    $st = $pdo->prepare('SELECT * FROM ibadah_daily WHERE student_id=? AND log_date BETWEEN ? AND ? ORDER BY log_date');
    $st->execute([$studentId, $from, $to]);
    foreach ($st->fetchAll() as $r) $out[$r['log_date']] = ibadah_decode_row($r);
    return $out;
}
function ibadah_day(PDO $pdo, int $studentId, string $date): array { return ibadah_days($pdo, $studentId, $date, $date)[$date]; }

function ibadah_shalat_done(array $day): int {
    $n = 0;
    foreach (IBADAH_PRAYERS as $k => $_) if (!empty($day['shalat'][$k]['done'])) $n++;
    return $n;
}
function ibadah_rawatib_done(array $day): int {
    $n = 0;
    foreach (IBADAH_RAWATIB as $p => $slots) foreach ($slots as $s) if (!empty($day['shalat'][$p][$s])) $n++;
    return $n;
}
/** Nilai 0..1 seberapa lengkap amalan satu hari (untuk peta konsistensi). */
function ibadah_day_score(array $d): float {
    $parts = [ibadah_shalat_done($d) / 5, min(1, ibadah_rawatib_done($d) / 4), $d['dhuha'] > 0 ? 1 : 0, ($d['tahajud'] + $d['witir']) > 0 ? 1 : 0,
        $d['tilawah_pages'] > 0 ? 1 : 0, ($d['dzikir_count'] > 0 || $d['dzikir_pagi'] || $d['dzikir_petang']) ? 1 : 0, $d['sedekah'] > 0 ? 1 : 0, $d['shalawat'] > 0 ? 1 : 0];
    return ibadah_shalat_done($d) / 5 * 0.5 + array_sum(array_slice($parts, 1)) / 7 * 0.5;
}
function ibadah_day_has_any(array $d): bool { return ibadah_day_score($d) > 0 || $d['puasa'] || ($d['kajian_online'] + $d['kajian_offline']) > 0 || $d['amalan_lain']; }

/** Rekap satu periode. */
function ibadah_stats(array $days): array {
    $n = count($days);
    $s = ['days' => $n, 'filled_days' => 0, 'shalat_done' => 0, 'shalat_ontime' => 0, 'per_prayer' => [], 'method' => array_fill_keys(array_keys(IBADAH_METHODS), 0),
        'rawatib' => 0, 'dhuha' => 0, 'tahajud' => 0, 'witir' => 0, 'puasa' => 0, 'tilawah_pages' => 0, 'dzikir_days' => 0, 'dzikir_count' => 0,
        'dzikir_pagi' => 0, 'dzikir_petang' => 0, 'sedekah' => 0, 'shalawat' => 0, 'kajian' => 0, 'kajian_online' => 0, 'kajian_offline' => 0, 'amalan_lain' => 0, 'score' => 0.0];
    foreach (IBADAH_PRAYERS as $k => $_) $s['per_prayer'][$k] = ['done' => 0, 'ontime' => 0];
    foreach ($days as $d) {
        if (ibadah_day_has_any($d)) $s['filled_days']++;
        foreach (IBADAH_PRAYERS as $k => $_) {
            $p = $d['shalat'][$k] ?? [];
            if (!empty($p['done'])) {
                $s['shalat_done']++; $s['per_prayer'][$k]['done']++;
                if (!empty($p['ontime'])) { $s['shalat_ontime']++; $s['per_prayer'][$k]['ontime']++; }
                if (isset($s['method'][$p['method'] ?? ''])) $s['method'][$p['method']]++;
            }
        }
        $s['rawatib'] += ibadah_rawatib_done($d);
        foreach (['dhuha', 'tahajud', 'witir', 'puasa', 'tilawah_pages', 'dzikir_count', 'dzikir_pagi', 'dzikir_petang', 'sedekah', 'shalawat', 'kajian_online', 'kajian_offline'] as $k) $s[$k] += (int)$d[$k];
        if ($d['dzikir_count'] > 0 || $d['dzikir_pagi'] || $d['dzikir_petang']) $s['dzikir_days']++;
        $s['amalan_lain'] += count($d['amalan_lain']);
        $s['score'] += ibadah_day_score($d);
    }
    $s['kajian'] = $s['kajian_online'] + $s['kajian_offline'];
    $s['shalat_total'] = 5 * $n;
    $s['rawatib_total'] = 8 * $n;
    $s['ontime_pct'] = $n ? (int)round($s['shalat_ontime'] / (5 * $n) * 100) : 0;
    $s['shalat_pct'] = $n ? (int)round($s['shalat_done'] / (5 * $n) * 100) : 0;
    $s['score_pct'] = $n ? (int)round($s['score'] / $n * 100) : 0;
    return $s;
}
/** Jumlah hari beruntun (berakhir hari ini atau kemarin) dengan nilai > 0 untuk kolom tertentu. */
function ibadah_streak(PDO $pdo, int $studentId, string $field): int {
    if (!isset(IBADAH_NUMERIC[$field]) && !in_array($field, IBADAH_BOOL, true)) return 0;
    $st = $pdo->prepare("SELECT log_date FROM ibadah_daily WHERE student_id=? AND {$field}>0 AND log_date<=CURDATE() ORDER BY log_date DESC LIMIT 400");
    $st->execute([$studentId]);
    $dates = $st->fetchAll(PDO::FETCH_COLUMN);
    $n = 0; $expect = new DateTimeImmutable('today');
    if ($dates && $dates[0] !== $expect->format('Y-m-d')) $expect = $expect->modify('-1 day');
    foreach ($dates as $d) { if ($d !== $expect->format('Y-m-d')) break; $n++; $expect = $expect->modify('-1 day'); }
    return $n;
}

/** Simpan satu perubahan dari halaman siswa. Mengembalikan hari terbaru. */
function ibadah_apply_change(PDO $pdo, int $studentId, string $date, array $in): array {
    $day = ibadah_day($pdo, $studentId, $date);
    $act = (string)($in['act'] ?? '');
    $field = (string)($in['field'] ?? '');
    if ($act === 'inc' || $act === 'set') {
        if (isset(IBADAH_NUMERIC[$field])) {
            $v = $act === 'inc' ? $day[$field] + (int)($in['value'] ?? 0) : (int)($in['value'] ?? 0);
            $day[$field] = max(0, min(IBADAH_NUMERIC[$field], $v));
        } elseif (in_array($field, IBADAH_BOOL, true)) {
            $day[$field] = !empty($in['value']) && $in['value'] !== '0' ? 1 : 0;
        } elseif ($field === 'tilawah_position' || $field === 'puasa_jenis') {
            $day[$field] = mb_substr(trim((string)($in['value'] ?? '')), 0, $field === 'puasa_jenis' ? 60 : 120) ?: null;
        } else throw new InvalidArgumentException('Kolom tidak dikenal.');
    } elseif ($act === 'shalat') {
        $p = (string)($in['prayer'] ?? '');
        if (!isset(IBADAH_PRAYERS[$p])) throw new InvalidArgumentException('Shalat tidak dikenal.');
        $cur = $day['shalat'][$p] ?? [];
        if ($field === 'method') { $m = (string)($in['value'] ?? ''); if (!isset(IBADAH_METHODS[$m])) throw new InvalidArgumentException('Metode tidak dikenal.'); $cur['method'] = $m; $cur['done'] = 1; }
        elseif (in_array($field, ['done', 'ontime'], true) || in_array($field, IBADAH_RAWATIB[$p], true)) {
            $cur[$field] = !empty($in['value']) && $in['value'] !== '0' ? 1 : 0;
            if ($field === 'ontime' && $cur['ontime']) $cur['done'] = 1;
            if ($field === 'done' && $cur['done'] && empty($cur['method'])) $cur['method'] = 'sendiri';
        } else throw new InvalidArgumentException('Isian shalat tidak dikenal.');
        $day['shalat'][$p] = $cur;
    } elseif ($act === 'amalan_toggle') {
        $id = (int)($in['value'] ?? 0);
        $chk = $pdo->prepare('SELECT 1 FROM ibadah_custom_items WHERE id=? AND student_id=?'); $chk->execute([$id, $studentId]);
        if (!$chk->fetchColumn()) throw new InvalidArgumentException('Amalan tidak ditemukan.');
        $day['amalan_lain'] = in_array($id, $day['amalan_lain'], true) ? array_values(array_diff($day['amalan_lain'], [$id])) : array_merge($day['amalan_lain'], [$id]);
    } else throw new InvalidArgumentException('Aksi tidak dikenal.');

    ibadah_store_day($pdo, $studentId, $date, $day);
    return $day;
}
/** Simpan (insert/update) seluruh isian satu hari. */
function ibadah_store_day(PDO $pdo, int $studentId, string $date, array $day): void {
    $cols = array_merge(array_keys(IBADAH_NUMERIC), IBADAH_BOOL, ['puasa_jenis', 'tilawah_position']);
    $vals = array_map(fn($c) => $day[$c], $cols);
    $sql = 'INSERT INTO ibadah_daily (student_id,log_date,shalat,amalan_lain,' . implode(',', $cols) . ') VALUES (?,?,?,?' . str_repeat(',?', count($cols)) . ') ON DUPLICATE KEY UPDATE shalat=VALUES(shalat),amalan_lain=VALUES(amalan_lain),'
        . implode(',', array_map(fn($c) => "$c=VALUES($c)", $cols));
    $pdo->prepare($sql)->execute(array_merge([$studentId, $date, json_encode($day['shalat']), json_encode($day['amalan_lain'])], $vals));
}
/** Isian satu hari dari formulir guru (semua kolom sekaligus). */
function ibadah_day_from_form(PDO $pdo, int $studentId, string $date, array $in): array {
    $day = ibadah_blank_day($date);
    $sh = is_array($in['shalat'] ?? null) ? $in['shalat'] : [];
    foreach (IBADAH_PRAYERS as $p => $_) {
        $row = is_array($sh[$p] ?? null) ? $sh[$p] : [];
        $cur = ['done' => !empty($row['done']) ? 1 : 0, 'ontime' => !empty($row['ontime']) ? 1 : 0];
        if ($cur['ontime']) $cur['done'] = 1;
        $method = is_string($row['method'] ?? null) ? $row['method'] : '';
        if ($cur['done']) $cur['method'] = isset(IBADAH_METHODS[$method]) ? $method : 'sendiri';
        foreach (IBADAH_RAWATIB[$p] as $slot) $cur[$slot] = !empty($row[$slot]) ? 1 : 0;
        $day['shalat'][$p] = $cur;
    }
    foreach (IBADAH_NUMERIC as $k => $max) $day[$k] = max(0, min($max, (int)($in[$k] ?? 0)));
    foreach (IBADAH_BOOL as $k) $day[$k] = !empty($in[$k]) ? 1 : 0;
    $day['puasa_jenis'] = $day['puasa'] ? (mb_substr(trim((string)($in['puasa_jenis'] ?? '')), 0, 60) ?: null) : null;
    $day['tilawah_position'] = mb_substr(trim((string)($in['tilawah_position'] ?? '')), 0, 120) ?: null;
    $allowed = array_map(fn($r) => (int)$r['id'], ibadah_custom_items($pdo, $studentId));
    $picked = array_map('intval', is_array($in['amalan_lain'] ?? null) ? $in['amalan_lain'] : []);
    $day['amalan_lain'] = array_values(array_intersect($allowed, $picked));
    return $day;
}

function ibadah_custom_items(PDO $pdo, int $studentId): array {
    $st = $pdo->prepare('SELECT id,name FROM ibadah_custom_items WHERE student_id=? AND is_active=1 ORDER BY id');
    $st->execute([$studentId]);
    return $st->fetchAll();
}

/* ---------------- Guru & laporan ---------------- */

/** Akun guru aktif yang dapat menerima laporan: [user_id => nama]. */
function ibadah_teacher_options(PDO $pdo): array {
    $out = [];
    try {
        foreach ($pdo->query("SELECT u.id, COALESCE(t.full_name,u.name) AS name FROM users u LEFT JOIN teachers t ON t.user_id=u.id WHERE u.is_active=1 AND u.role IN ('guru','guru_bk','admin_tu','super_admin') AND (t.id IS NULL OR t.status='aktif') ORDER BY u.role='guru' DESC, name") as $r) $out[(int)$r['id']] = $r['name'];
    } catch (Throwable $e) {}
    return $out;
}
/** User id wali kelas siswa (nama wali kelas pada Kelas & Jurusan dicocokkan ke Data Guru). */
function ibadah_homeroom_user(PDO $pdo, array $student): ?int {
    if (empty($student['class_id'])) return null;
    try {
        $st = $pdo->prepare('SELECT t.user_id FROM classes c JOIN teachers t ON t.full_name=c.homeroom_teacher WHERE c.id=? AND t.user_id IS NOT NULL LIMIT 1');
        $st->execute([$student['class_id']]);
        $v = $st->fetchColumn();
        return $v ? (int)$v : null;
    } catch (Throwable $e) { return null; }
}
function ibadah_report_find(PDO $pdo, int $id): ?array {
    $st = $pdo->prepare('SELECT r.*, s.full_name, s.nisn, s.class_id, c.name AS class_name, u.name AS teacher_name FROM ibadah_reports r JOIN students s ON s.id=r.student_id LEFT JOIN classes c ON c.id=s.class_id LEFT JOIN users u ON u.id=r.teacher_user_id WHERE r.id=?');
    $st->execute([$id]);
    $r = $st->fetch();
    if (!$r) return null;
    $r['summary'] = json_decode((string)$r['summary'], true) ?: [];
    return $r;
}
function ibadah_period_label(string $from, string $to): string { return date('d/m/Y', strtotime($from)) . ' – ' . date('d/m/Y', strtotime($to)); }
function id_day_short(string $date): string { return ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'][(int)date('w', strtotime($date))]; }
function id_date_long(string $date): string {
    $m = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    $h = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
    $t = strtotime($date);
    return $h[(int)date('w', $t)] . ', ' . date('j', $t) . ' ' . $m[(int)date('n', $t)] . ' ' . date('Y', $t);
}

/* ---------------- Hafalan ---------------- */

/** Ringkasan hafalan siswa dari setoran yang diterima: posisi terakhir & jumlah halaman unik. */
function hafalan_progress(PDO $pdo, int $studentId): array {
    $st = $pdo->prepare("SELECT * FROM hafalan_records WHERE student_id=? AND status='diterima' AND jenis='ziyadah' ORDER BY record_date DESC, id DESC");
    $st->execute([$studentId]);
    $rows = $st->fetchAll();
    $pages = []; $surahs = [];
    foreach ($rows as $r) {
        $a = (int)($r['page_from'] ?: quran_page_of((int)$r['surah_no'], (int)$r['ayat_from']));
        $b = (int)($r['page_to'] ?: quran_page_of((int)$r['surah_no'], (int)$r['ayat_to']));
        for ($p = min($a, $b); $p <= max($a, $b); $p++) $pages[$p] = true;
        $surahs[(int)$r['surah_no']] = max($surahs[(int)$r['surah_no']] ?? 0, (int)$r['ayat_to']);
    }
    $complete = 0;
    foreach ($surahs as $no => $maxAyat) if ($maxAyat >= (quran_surahs()[$no][1] ?? PHP_INT_MAX)) $complete++;
    $last = $rows[0] ?? null;
    return ['last' => $last, 'pages' => count($pages), 'juz_equiv' => round(count($pages) / 20, 1), 'surah_complete' => $complete, 'records' => count($rows)];
}
function hafalan_label(array $r): string {
    return quran_surah_name((int)$r['surah_no']) . ' ' . (int)$r['ayat_from'] . '–' . (int)$r['ayat_to'];
}
/** Validasi & normalisasi input setoran. */
function hafalan_input(array $in): array {
    $surah = (int)($in['surah_no'] ?? 0);
    $s = quran_surahs()[$surah] ?? null;
    if (!$s) throw new InvalidArgumentException('Pilih surah.');
    $from = max(1, (int)($in['ayat_from'] ?? 1));
    $to = (int)($in['ayat_to'] ?? 0) ?: $s[1];
    if ($from > $s[1] || $to > $s[1] || $to < $from) throw new InvalidArgumentException('Ayat tidak valid. ' . $s[0] . ' memiliki ' . $s[1] . ' ayat.');
    $pf = (int)($in['page_from'] ?? 0) ?: quran_page_of($surah, $from);
    $pt = (int)($in['page_to'] ?? 0) ?: quran_page_of($surah, $to);
    if ($pf < 1 || $pf > 604 || $pt < 1 || $pt > 604) throw new InvalidArgumentException('Halaman harus 1–604.');
    $juz = (int)($in['juz'] ?? 0) ?: quran_juz_of_page($pt);
    if ($juz < 1 || $juz > 30) throw new InvalidArgumentException('Juz harus 1–30.');
    $date = (string)($in['record_date'] ?? date('Y-m-d'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > date('Y-m-d')) $date = date('Y-m-d');
    $jenis = ($in['jenis'] ?? '') === 'murajaah' ? 'murajaah' : 'ziyadah';
    $lancar = in_array($in['kelancaran'] ?? '', ['lancar', 'cukup', 'mengulang'], true) ? $in['kelancaran'] : null;
    return ['surah_no' => $surah, 'ayat_from' => $from, 'ayat_to' => $to, 'page_from' => min($pf, $pt), 'page_to' => max($pf, $pt), 'juz' => $juz,
        'record_date' => $date, 'jenis' => $jenis, 'kelancaran' => $lancar, 'note' => mb_substr(trim((string)($in['note'] ?? '')), 0, 255) ?: null];
}
function json_out(array $data, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}


/* ---------------- Tampilan bersama (halaman guru & cetak) ---------------- */

/** Tabel harian lengkap satu siswa. */
function ibadah_daily_table(array $days): string {
    $mark = function (array $p): string {
        if (empty($p['done'])) return '<span class="ib-no">–</span>';
        $m = ['sendiri' => 'S', 'berjamaah' => 'J', 'masjid' => 'M'][$p['method'] ?? ''] ?? '';
        return '✓<sup>' . $m . (!empty($p['ontime']) ? '•' : '') . '</sup>';
    };
    $h = '<table class="data-table ib-daily"><thead><tr><th>Tanggal</th>';
    foreach (IBADAH_PRAYERS as $pl) $h .= '<th>' . $pl . '</th>';
    $h .= '<th>Rawatib</th><th>Dhuha</th><th>Tahajud</th><th>Witir</th><th>Puasa</th><th>Tilawah</th><th>Dzikir</th><th>Sedekah</th><th>Shalawat</th><th>Kajian</th><th>Lain</th></tr></thead><tbody>';
    foreach ($days as $d => $r) {
        $h .= '<tr><td>' . e(id_day_short($d) . ', ' . date('d/m', strtotime($d))) . '</td>';
        foreach (IBADAH_PRAYERS as $pk => $_) $h .= '<td class="c">' . $mark($r['shalat'][$pk] ?? []) . '</td>';
        $dz = $r['dzikir_count'] . ($r['dzikir_pagi'] ? ' P' : '') . ($r['dzikir_petang'] ? ' S' : '');
        $h .= '<td class="c">' . ibadah_rawatib_done($r) . '/8</td><td class="c">' . $r['dhuha'] . '</td><td class="c">' . $r['tahajud'] . '</td><td class="c">' . $r['witir'] . '</td>'
            . '<td class="c">' . ($r['puasa'] ? '✓' . ($r['puasa_jenis'] ? '<br><small>' . e($r['puasa_jenis']) . '</small>' : '') : '–') . '</td>'
            . '<td class="c">' . $r['tilawah_pages'] . ($r['tilawah_position'] ? '<br><small>' . e($r['tilawah_position']) . '</small>' : '') . '</td>'
            . '<td class="c">' . e(trim($dz)) . '</td><td class="c">' . $r['sedekah'] . '</td><td class="c">' . $r['shalawat'] . '</td><td class="c">' . ($r['kajian_online'] + $r['kajian_offline']) . '</td><td class="c">' . count($r['amalan_lain']) . '</td></tr>';
    }
    return $h . '</tbody></table><p class="ib-legend">✓ = dikerjakan · S/J/M = sendiri/berjamaah/di masjid · • = tepat waktu · Dzikir: jumlah hitungan, P = dzikir pagi, S = dzikir petang.</p>';
}
/** Kotak angka ringkasan periode. */
function ibadah_stats_kv(array $s): string {
    $items = [
        'Shalat wajib' => $s['shalat_done'] . '/' . $s['shalat_total'], 'Tepat waktu' => $s['ontime_pct'] . '%', 'Rawatib' => $s['rawatib'] . '/' . $s['rawatib_total'],
        'Di masjid / berjamaah' => $s['method']['masjid'] . ' / ' . $s['method']['berjamaah'], 'Dhuha' => $s['dhuha'] . ' rakaat', 'Tahajud' => $s['tahajud'] . ' rakaat',
        'Witir' => $s['witir'] . ' rakaat', 'Puasa sunnah' => $s['puasa'] . ' hari', 'Tilawah' => $s['tilawah_pages'] . ' halaman', 'Dzikir' => $s['dzikir_days'] . ' hari',
        'Sedekah' => $s['sedekah'] . ' kali', 'Shalawat' => number_format((int)$s['shalawat'], 0, ',', '.') . ' kali', 'Kajian' => $s['kajian'] . ' kali',
        'Hari tercatat' => $s['filled_days'] . '/' . $s['days'], 'Kelengkapan' => $s['score_pct'] . '%',
    ];
    $h = '<div class="ib-kv">';
    foreach ($items as $k => $v) $h .= '<div><small>' . e($k) . '</small><strong>' . e($v) . '</strong></div>';
    return $h . '</div>';
}
/** Siswa aktif dalam satu kelas (atau semua kelas bila 0). */
function ibadah_class_students(PDO $pdo, int $classId): array {
    $sql = "SELECT s.id, s.full_name, s.nisn, s.user_id, c.name AS class_name FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.status='aktif'" . ($classId ? ' AND s.class_id=?' : '') . ' ORDER BY c.name, s.full_name';
    $st = $pdo->prepare($sql);
    $st->execute($classId ? [$classId] : []);
    return $st->fetchAll();
}
function ibadah_date_param(string $key, string $default): string {
    $v = (string)($_GET[$key] ?? '');
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : $default;
}
/** Boleh membuka laporan: guru penerima, atau admin sekolah. */
function ibadah_can_open_report(array $r): bool {
    return has_role(['super_admin', 'admin_tu']) || (int)$r['teacher_user_id'] === (int)(current_user()['id'] ?? 0) || has_role(['guru', 'guru_bk']);
}
