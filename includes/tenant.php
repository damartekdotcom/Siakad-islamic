<?php
declare(strict_types=1);

// Multi-sekolah (SaaS) dalam satu kode dan satu database.
// Setiap sekolah penyewa memakai set tabel sendiri dengan awalan (mis. t2_users, t2_students).
// Sekolah utama (data lama) memakai awalan kosong sehingga tabel yang sudah ada tidak berubah.
// Query lama tidak perlu diubah: TenantPDO menambahkan awalan pada nama tabel sebelum query dikirim.
// Daftar sekolah & masa langganan ada di tabel saas_tenants (dikelola dari panel _damartek).

/** Semua tabel milik satu sekolah. Tabel baru WAJIB didaftarkan di sini agar ikut terpisah per sekolah. */
function tenant_tables(): array {
    return [
        'users', 'students', 'classes', 'subjects', 'teachers', 'schedules', 'attendance', 'materials', 'assignments', 'exams',
        'fee_types', 'invoices', 'payments', 'announcements', 'audit_logs', 'grades', 'counseling_cases', 'savings',
        'canteen_products', 'admissions', 'library_books', 'extracurriculars', 'notifications', 'school_settings',
        'letter_settings', 'letter_signatories', 'letter_templates', 'letters', 'role_permissions',
        'cbt_questions', 'cbt_invites', 'cbt_attempts', 'cbt_answers', 'quiz_sets', 'quiz_questions',
        'subject_quiz_attempts', 'subject_quiz_progress',
        // Mutabaah yaumiyah & hafalan
        'ibadah_daily', 'ibadah_custom_items', 'ibadah_reports', 'hafalan_records',
        // Fitur proposal (includes/akademik-plus.php)
        'ap_settings', 'academic_periods', 'rooms', 'curriculum', 'grade_scores', 'report_notes', 'teaching_journals', 'journal_absences',
        'teaching_docs', 'student_history', 'student_records', 'student_education', 'student_field_defs', 'student_field_values',
        'student_leaves', 'alumni_tracer', 'parent_students', 'extracurricular_members', 'admission_files', 'fee_discounts', 'expenses',
        'staff_attendance', 'staff_leaves', 'staff_history', 'staff_appraisals', 'assignment_submissions', 'forum_posts',
        'letter_requests', 'user_notifications',
    ];
}

/** Tambahkan awalan sekolah pada nama tabel di dalam SQL. Awalan kosong = SQL dikembalikan apa adanya. */
function tenant_sql(string $sql, string $prefix): string {
    if ($prefix === '') return $sql;
    static $re = null;
    if ($re === null) {
        $names = tenant_tables();
        usort($names, fn($a, $b) => strlen($b) <=> strlen($a));
        $alt = implode('|', array_map(fn($n) => preg_quote($n, '/'), $names));
        $re = [
            // FROM x, JOIN x, INTO x, UPDATE x, TABLE x, IF NOT EXISTS x, REFERENCES x(...), DESCRIBE x
            'kw' => '/(?<![A-Za-z0-9_])((?:FROM|JOIN|INTO|(?<!KEY )UPDATE|TABLE|EXISTS|REFERENCES|DESCRIBE)\s+`?)(' . $alt . ')(?![A-Za-z0-9_])/i',
            // SHOW TABLES LIKE 'x'
            'like' => '/(SHOW\s+TABLES\s+LIKE\s+[\'"])(' . $alt . ')([\'"])/i',
            // Nama constraint harus unik per database.
            'fk' => '/(CONSTRAINT\s+`?)([A-Za-z_][A-Za-z0-9_]*)/i',
        ];
    }
    $sql = preg_replace($re['kw'], '$1' . $prefix . '$2', $sql) ?? $sql;
    $sql = preg_replace($re['like'], '$1' . $prefix . '$2$3', $sql) ?? $sql;
    $sql = preg_replace($re['fk'], '$1' . $prefix . '$2', $sql) ?? $sql;
    return $sql;
}

final class TenantPDO extends PDO {
    public string $tablePrefix = '';
    public function prepare(string $query, array $options = []): PDOStatement|false {
        return parent::prepare(tenant_sql($query, $this->tablePrefix), $options);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        $query = tenant_sql($query, $this->tablePrefix);
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
    public function exec(string $statement): int|false {
        return parent::exec(tenant_sql($statement, $this->tablePrefix));
    }
    /** Jalankan query untuk sekolah lain (dipakai pembersihan file lintas sekolah). */
    public function queryForPrefix(string $query, string $prefix): PDOStatement|false {
        return parent::query(tenant_sql($query, $prefix));
    }
    /** Query tanpa awalan sama sekali (tabel global saas_*). */
    public function rawQuery(string $query): PDOStatement|false { return parent::query($query); }
    public function rawPrepare(string $query): PDOStatement|false { return parent::prepare($query); }
}

/** Slug sekolah dari alamat /s/{slug}/... (diatur oleh .htaccess). Null = bukan alamat sekolah penyewa. */
function tenant_slug_from_request(): ?string {
    $env = (string)($_SERVER['SIAKAD_TENANT'] ?? $_SERVER['REDIRECT_SIAKAD_TENANT'] ?? '');
    if ($env !== '' && preg_match('/^[a-z0-9][a-z0-9-]{1,40}$/', $env)) return $env;
    $uri = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if (preg_match('#/s/([a-z0-9][a-z0-9-]{1,40})(?:/|$)#', $uri, $m)) return $m[1];
    return null;
}

/** Awalan URL sekolah relatif terhadap folder aplikasi, mis. "/s/sdit-alfalah" (kosong untuk sekolah utama/domain sendiri). */
function tenant_url_path(): string {
    $t = $GLOBALS['tenant'] ?? null;
    return ($t && !empty($t['via_path'])) ? '/s/' . $t['slug'] : '';
}

function saas_ensure_registry(PDO $pdo): void {
    $exec = fn(string $sql) => $pdo instanceof TenantPDO ? $pdo->rawQuery($sql) : $pdo->exec($sql);
    $exec("CREATE TABLE IF NOT EXISTS saas_tenants (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        slug VARCHAR(60) NOT NULL UNIQUE,
        name VARCHAR(190) NOT NULL,
        domain VARCHAR(190) NULL UNIQUE,
        table_prefix VARCHAR(20) NOT NULL DEFAULT '',
        is_default TINYINT(1) NOT NULL DEFAULT 0,
        status ENUM('trial','active','suspended') NOT NULL DEFAULT 'active',
        plan VARCHAR(60) NULL,
        price DECIMAL(14,2) NULL,
        starts_at DATE NULL,
        ends_at DATE NULL,
        grace_days TINYINT UNSIGNED NOT NULL DEFAULT 0,
        contact_name VARCHAR(150) NULL,
        contact_phone VARCHAR(40) NULL,
        contact_email VARCHAR(190) NULL,
        admin_username VARCHAR(80) NULL,
        admin_password_hash VARCHAR(255) NULL,
        provisioned_at DATETIME NULL,
        last_seen_at DATETIME NULL,
        notes TEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $exec("CREATE TABLE IF NOT EXISTS saas_payments (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        tenant_id INT UNSIGNED NOT NULL,
        period_start DATE NOT NULL,
        period_end DATE NOT NULL,
        amount DECIMAL(14,2) NOT NULL DEFAULT 0,
        paid_at DATE NULL,
        method VARCHAR(60) NULL,
        note VARCHAR(255) NULL,
        created_by VARCHAR(150) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_saas_payments_tenant (tenant_id, period_end),
        CONSTRAINT saas_fk_payments_tenant FOREIGN KEY (tenant_id) REFERENCES saas_tenants(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/**
 * Tentukan sekolah yang sedang dibuka: alamat /s/{slug}/, lalu domain sendiri, lalu sekolah utama.
 * Mengembalikan baris saas_tenants + via_path, atau menghentikan halaman bila slug tidak dikenal.
 */
function tenant_resolve(TenantPDO $pdo, array $config): array {
    saas_ensure_registry($pdo);
    if (!(int)$pdo->rawQuery('SELECT COUNT(*) FROM saas_tenants WHERE is_default=1')->fetchColumn()) {
        $pdo->rawPrepare("INSERT IGNORE INTO saas_tenants (slug,name,table_prefix,is_default,status,plan,starts_at,provisioned_at) VALUES ('utama',?,'',1,'active','Sekolah utama',CURDATE(),NOW())")
            ->execute([(string)($config['app_name'] ?? 'Sekolah Utama')]);
    }
    $slug = tenant_slug_from_request();
    if ($slug !== null) {
        $st = $pdo->rawPrepare('SELECT * FROM saas_tenants WHERE slug=? LIMIT 1');
        $st->execute([$slug]);
        $row = $st->fetch();
        if (!$row) tenant_stop_page('Portal sekolah tidak ditemukan', 'Alamat portal ini belum terdaftar. Periksa kembali tautan dari sekolah Anda.', 404);
        $row['via_path'] = true;
        return $row;
    }
    $host = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')) ?? '');
    $host = preg_replace('/^www\./', '', $host) ?? $host;
    if ($host !== '') {
        $st = $pdo->rawPrepare('SELECT * FROM saas_tenants WHERE domain=? LIMIT 1');
        $st->execute([$host]);
        if ($row = $st->fetch()) { $row['via_path'] = false; return $row; }
    }
    // Alamat utama disembunyikan: tanpa /s/{alamat}/ atau domain terdaftar, pengunjung dialihkan (config 'root_redirect').
    $redirect = trim((string)($config['root_redirect'] ?? ''));
    if ($redirect !== '' && PHP_SAPI !== 'cli' && preg_match('#^https?://#i', $redirect)) {
        header('Location: ' . $redirect, true, 302);
        exit;
    }
    $row = $pdo->rawQuery('SELECT * FROM saas_tenants WHERE is_default=1 ORDER BY id LIMIT 1')->fetch();
    $row['via_path'] = false;
    return $row;
}

/** Sisa hari langganan (null = tanpa batas). Negatif = sudah lewat. */
function tenant_days_left(array $t): ?int {
    if (empty($t['ends_at'])) return null;
    $end = new DateTimeImmutable($t['ends_at']);
    $today = new DateTimeImmutable('today');
    return (int)$today->diff($end)->format('%r%a');
}

/** Hentikan akses bila langganan ditangguhkan atau masa aktif (plus masa tenggang) habis. */
function tenant_enforce_subscription(array $t): void {
    if ($t['status'] === 'suspended') {
        tenant_stop_page('Portal sedang dinonaktifkan', 'Akses portal ' . $t['name'] . ' sedang ditangguhkan. Hubungi pengelola layanan untuk mengaktifkan kembali.', 403);
    }
    if (!empty($t['starts_at']) && $t['starts_at'] > date('Y-m-d')) {
        tenant_stop_page('Portal belum aktif', 'Portal ' . $t['name'] . ' mulai aktif pada ' . date('d/m/Y', strtotime($t['starts_at'])) . '.', 403);
    }
    $left = tenant_days_left($t);
    if ($left !== null && $left + (int)$t['grace_days'] < 0) {
        tenant_stop_page('Masa langganan berakhir', 'Masa aktif portal ' . $t['name'] . ' berakhir pada ' . date('d/m/Y', strtotime($t['ends_at'])) . '. Data sekolah tetap tersimpan aman dan akan terbuka kembali setelah langganan diperpanjang.', 402);
    }
}

function tenant_stop_page(string $title, string $message, int $code): never {
    http_response_code($code);
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    exit('<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $h($title) . '</title><style>body{font:16px/1.6 system-ui,sans-serif;background:#f1f7f5;color:#13322d;display:grid;place-items:center;min-height:100vh;margin:0;padding:20px}.card{background:#fff;max-width:520px;padding:32px;border-radius:20px;box-shadow:0 12px 36px #0f4c4514;text-align:center}.ic{width:64px;height:64px;border-radius:50%;background:#e3f2ee;display:grid;place-items:center;margin:0 auto 12px;font-size:28px}h1{font-size:22px;margin:0 0 8px}p{color:#4b6661;margin:0}</style></head><body><main class="card"><div class="ic">🔒</div><h1>' . $h($title) . '</h1><p>' . $h($message) . '</p></main></body></html>');
}

/**
 * Awalan semua sekolah yang tabelnya sudah dibuat (untuk pembersihan file bersama).
 * Melempar exception bila daftar tidak bisa dibaca, agar pembersihan tidak menghapus berkas sekolah lain.
 */
function tenant_all_prefixes(TenantPDO $pdo): array {
    $out = [];
    $exists = $pdo->rawPrepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
    foreach ($pdo->rawQuery('SELECT table_prefix FROM saas_tenants')->fetchAll(PDO::FETCH_COLUMN) as $px) {
        $px = (string)$px;
        if ($px !== '' && !preg_match('/^t\d+_$/', $px)) continue;
        $exists->execute([$px . 'users']);
        if ($exists->fetchColumn()) $out[] = $px;
    }
    if (!in_array($pdo->tablePrefix, $out, true)) $out[] = $pdo->tablePrefix;
    return $out;
}
