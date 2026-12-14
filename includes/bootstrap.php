<?php
declare(strict_types=1);

// Keep LMS sessions separate from other PHP applications on the same host.
// A shared PHPSESSID cookie can make CSRF tokens appear invalid when another
// application replaces the active session ID.
require_once __DIR__ . '/tenant.php';
require_once __DIR__ . '/theme.php';
$tenantSlug = tenant_slug_from_request();
if (session_status() !== PHP_SESSION_ACTIVE) {
    // Tiap portal sekolah (/s/{slug}/) memakai cookie sesi sendiri agar login antarsekolah tidak tercampur.
    session_name($tenantSlug === null ? 'LMSGREENSESSID' : 'LMSG_' . substr(md5($tenantSlug), 0, 10));
    $sessionPath = '/';
    if ($tenantSlug !== null && preg_match('#^(.*?/s/' . preg_quote($tenantSlug, '#') . ')(?:/|$)#', (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), $pm)) $sessionPath = $pm[1] . '/';

    $forwardedProto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
        || $forwardedProto === 'https';

    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => $sessionPath,
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    // Forms and authenticated pages must not be restored from a stale cache.
    session_cache_limiter('nocache');
    session_start();
}
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$configPath = __DIR__ . '/../config/config.php';
if (!file_exists($configPath)) {
    // Default local XAMPP config. Change credentials in this file for other environments.
    $defaultConfig = [
        'db_host' => '127.0.0.1',
        'db_name' => 'sekolah_damartek',
        'db_user' => 'root',
        'db_pass' => '',
        'app_name' => 'Portal Sekolah',
        'base_url' => '',
        'timezone' => 'Asia/Jakarta',
        'auto_setup' => true,
    ];
    @file_put_contents($configPath, "<?php\nreturn " . var_export($defaultConfig, true) . ";\n");
    if (!file_exists($configPath)) {
        http_response_code(500);
        exit('Konfigurasi aplikasi tidak dapat dibuat. Buat config/config.php berdasarkan config/config.example.php.');
    }
}
$config = require $configPath;
date_default_timezone_set($config['timezone'] ?? 'Asia/Jakarta');

try {
    if (!empty($config['auto_setup'])) {
        $serverPdo = new PDO(
            'mysql:host=' . $config['db_host'] . ';charset=utf8mb4',
            $config['db_user'], $config['db_pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
        $dbName = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$config['db_name']);
        $serverPdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
    $pdo = new TenantPDO(
        'mysql:host=' . $config['db_host'] . ';dbname=' . $config['db_name'] . ';charset=utf8mb4',
        $config['db_user'], $config['db_pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
    );
    // Sekolah aktif menentukan awalan tabel; semua query sesudah baris ini otomatis memakai tabel sekolah tersebut.
    $tenant = tenant_resolve($pdo, $config);
    $pdo->tablePrefix = (string)$tenant['table_prefix'];
    tenant_theme_ensure_columns($pdo, $tenant);
    tenant_enforce_subscription($tenant);
    if (!$tenant['is_default']) $config['app_name'] = $tenant['name'];
    if (isset($_SESSION['tenant_id']) && (int)$_SESSION['tenant_id'] !== (int)$tenant['id']) { $_SESSION = []; session_regenerate_id(true); }
    $_SESSION['tenant_id'] = (int)$tenant['id'];
    if (empty($tenant['last_seen_at']) || strtotime($tenant['last_seen_at']) < time() - 3600) {
        try { $pdo->rawPrepare('UPDATE saas_tenants SET last_seen_at=NOW() WHERE id=?')->execute([$tenant['id']]); } catch (Throwable $e) {}
    }
    // Sekolah penyewa baru: tabel dibuat otomatis saat portal pertama kali dibuka, walau auto_setup dimatikan.
    // Ditandai selesai lewat provisioned_at, sehingga pembuatan yang sempat terputus diulang pada kunjungan berikutnya.
    $needsProvision = !$tenant['is_default'] && empty($tenant['provisioned_at']);
    if ($needsProvision) @set_time_limit(300);
    if (!empty($config['auto_setup']) || $needsProvision) {
        $usersTableExists = (bool)$pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();
        // Support both the current package layout (schema.sql at project root)
        // and older layouts that stored it under database/schema.sql.
        $schemaCandidates = [
            dirname(__DIR__) . '/schema.sql',
            dirname(__DIR__) . '/database/schema.sql',
        ];
        $schemaPath = null;
        foreach ($schemaCandidates as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                $schemaPath = $candidate;
                break;
            }
        }
        // schema.sql hanya wajib untuk database baru. Bila tabel sudah ada, aplikasi tetap jalan
        // walau file ini tidak ikut terunggah (kolom/tabel baru ditambahkan oleh migrasi di bawah).
        if ($schemaPath === null && !$usersTableExists) {
            throw new RuntimeException('File schema.sql tidak ditemukan. Pastikan schema.sql berada di folder utama aplikasi atau folder database/.');
        }
        $schema = $schemaPath !== null ? file_get_contents($schemaPath) : '';
        if ($schema === false) {
            if (!$usersTableExists) throw new RuntimeException('File schema.sql ditemukan tetapi tidak dapat dibaca. Periksa izin file.');
            $schema = '';
        }
        foreach (array_filter(array_map('trim', explode(';', $schema))) as $sql) {
            if (stripos($sql, 'CREATE TABLE IF NOT EXISTS') === 0) $pdo->exec($sql);
        }
        if (!$usersTableExists || ($needsProvision && !(int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn())) {
            // Admin awal sekolah penyewa diambil dari data langganan yang dibuat di panel _damartek.
            $seedUser = !$tenant['is_default'] && !empty($tenant['admin_username']) ? (string)$tenant['admin_username'] : 'admin';
            $seedHash = !$tenant['is_default'] && !empty($tenant['admin_password_hash']) ? (string)$tenant['admin_password_hash'] : password_hash('Admin123!', PASSWORD_DEFAULT);
            $stmt = $pdo->prepare('INSERT INTO users (name, username, email, password, role, is_active, approval_status, created_at) VALUES (?, ?, ?, ?, ?, 1, ?, NOW())');
            $stmt->execute(['Administrator', $seedUser, $tenant['is_default'] ? 'admin@sekolah.local' : null, $seedHash, 'super_admin', 'approved']);
        }
        if ($needsProvision) $pdo->rawPrepare('UPDATE saas_tenants SET provisioned_at=NOW(), admin_password_hash=NULL WHERE id=?')->execute([$tenant['id']]);
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo '<!doctype html><html lang="id"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="assets/css/app.css"><body class="install-page"><main class="install-card"><h2>Database belum siap</h2><p>Login tidak membutuhkan halaman install, tetapi MySQL harus aktif dan akun database pada <code>config/config.php</code> harus memiliki izin membuat database/tabel.</p><p><strong>Pesan teknis:</strong> ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</p><p>Di XAMPP, nyalakan MySQL lalu muat ulang halaman ini.</p></main></body></html>';
    exit;
}

// Lightweight schema migrations for existing local databases.
try {
    $userCols = $pdo->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('approval_status', $userCols, true)) {
        $pdo->exec("ALTER TABLE users ADD COLUMN approval_status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'approved' AFTER is_active");
    }
    $studentCols = $pdo->query("SHOW COLUMNS FROM students")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('email', $studentCols, true)) $pdo->exec("ALTER TABLE students ADD COLUMN email VARCHAR(190) NULL AFTER full_name");
    // Biodata siswa: tempat lahir, golongan darah, nama ayah & ibu (jenis kelamin dan tanggal lahir sudah ada).
    foreach ([
        'birth_place' => "ALTER TABLE students ADD COLUMN birth_place VARCHAR(100) NULL AFTER gender",
        'blood_type' => "ALTER TABLE students ADD COLUMN blood_type VARCHAR(3) NULL AFTER birth_date",
        'father_name' => "ALTER TABLE students ADD COLUMN father_name VARCHAR(150) NULL AFTER class_id",
        'mother_name' => "ALTER TABLE students ADD COLUMN mother_name VARCHAR(150) NULL AFTER father_name",
    ] as $col => $sql) { if (!in_array($col, $studentCols, true)) { try { $pdo->exec($sql); } catch (Throwable $bioError) {} } }
    $pdo->exec("CREATE TABLE IF NOT EXISTS notifications (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,title VARCHAR(190) NOT NULL,message TEXT NOT NULL,type VARCHAR(40) NOT NULL DEFAULT 'input',source_user_id INT UNSIGNED NULL,target_user_id INT UNSIGNED NULL,is_read TINYINT(1) NOT NULL DEFAULT 0,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,INDEX idx_notifications_read_created (is_read,created_at),CONSTRAINT fk_notifications_user FOREIGN KEY (source_user_id) REFERENCES users(id) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS role_permissions (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, role_name VARCHAR(40) NOT NULL, feature_key VARCHAR(80) NOT NULL, allowed TINYINT(1) NOT NULL DEFAULT 0, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uniq_role_feature (role_name,feature_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS school_settings (id TINYINT UNSIGNED PRIMARY KEY, school_name VARCHAR(190) NULL, school_address TEXT NULL, latitude DECIMAL(10,7) NULL, longitude DECIMAL(10,7) NULL, radius_m INT UNSIGNED NOT NULL DEFAULT 150, vision TEXT NULL, mission TEXT NULL, school_logo VARCHAR(255) NULL, principal_name VARCHAR(150) NULL, school_phone VARCHAR(40) NULL, school_email VARCHAR(190) NULL, school_website VARCHAR(190) NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("INSERT IGNORE INTO school_settings (id,school_name,radius_m) VALUES (1,'Sekolah',150)");
    if (!$tenant['is_default']) $pdo->prepare("UPDATE school_settings SET school_name=? WHERE id=1 AND school_name='Sekolah'")->execute([$tenant['name']]);
    $schoolCols = $pdo->query("SHOW COLUMNS FROM school_settings")->fetchAll(PDO::FETCH_COLUMN);
    foreach ([
      'vision' => "ALTER TABLE school_settings ADD COLUMN vision TEXT NULL",
      'mission' => "ALTER TABLE school_settings ADD COLUMN mission TEXT NULL",
      'school_logo' => "ALTER TABLE school_settings ADD COLUMN school_logo VARCHAR(255) NULL",
      'principal_name' => "ALTER TABLE school_settings ADD COLUMN principal_name VARCHAR(150) NULL",
      'school_phone' => "ALTER TABLE school_settings ADD COLUMN school_phone VARCHAR(40) NULL",
      'school_email' => "ALTER TABLE school_settings ADD COLUMN school_email VARCHAR(190) NULL",
      'school_website' => "ALTER TABLE school_settings ADD COLUMN school_website VARCHAR(190) NULL"
    ] as $col=>$sql) { if (!in_array($col,$schoolCols,true)) $pdo->exec($sql); }
    $attendanceCols=$pdo->query("SHOW COLUMNS FROM attendance")->fetchAll(PDO::FETCH_COLUMN);
    foreach ([
      'check_out' => "ALTER TABLE attendance ADD COLUMN check_out TIME NULL AFTER check_in",
      'check_in_photo' => "ALTER TABLE attendance ADD COLUMN check_in_photo VARCHAR(255) NULL AFTER check_out",
      'check_out_photo' => "ALTER TABLE attendance ADD COLUMN check_out_photo VARCHAR(255) NULL AFTER check_in_photo",
      'latitude' => "ALTER TABLE attendance ADD COLUMN latitude DECIMAL(10,7) NULL AFTER check_out_photo",
      'longitude' => "ALTER TABLE attendance ADD COLUMN longitude DECIMAL(10,7) NULL AFTER latitude",
      'sick_reason' => "ALTER TABLE attendance ADD COLUMN sick_reason VARCHAR(500) NULL AFTER notes"
    ] as $col=>$sql) { if (!in_array($col,$attendanceCols,true)) $pdo->exec($sql); }
    $materialCols=$pdo->query("SHOW COLUMNS FROM materials")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('description',$materialCols,true)) $pdo->exec("ALTER TABLE materials ADD COLUMN description TEXT NULL");
    if (!in_array('file_path',$materialCols,true)) $pdo->exec("ALTER TABLE materials ADD COLUMN file_path VARCHAR(255) NULL");
    // Migration for older databases: image uploads in LMS and student quiz pages require this column.
    if (!in_array('image_path',$materialCols,true)) $pdo->exec("ALTER TABLE materials ADD COLUMN image_path VARCHAR(255) NULL AFTER file_path");
    $notificationCols=$pdo->query("SHOW COLUMNS FROM notifications")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('target_user_id',$notificationCols,true)) $pdo->exec("ALTER TABLE notifications ADD COLUMN target_user_id INT UNSIGNED NULL AFTER source_user_id");
    $teacherCols = $pdo->query("SHOW COLUMNS FROM teachers")->fetchAll(PDO::FETCH_COLUMN);
    foreach ([
        'address' => "ALTER TABLE teachers ADD COLUMN address TEXT NULL AFTER phone",
        'gender' => "ALTER TABLE teachers ADD COLUMN gender ENUM('L','P') NULL AFTER address",
        'religion' => "ALTER TABLE teachers ADD COLUMN religion VARCHAR(50) NULL AFTER gender",
        'education' => "ALTER TABLE teachers ADD COLUMN education VARCHAR(100) NULL AFTER religion"
    ] as $col => $sql) {
        if (!in_array($col, $teacherCols, true)) $pdo->exec($sql);
    }
    // Foto profil untuk setiap akun pengguna.
    if (!in_array('photo_path', $userCols, true)) $pdo->exec("ALTER TABLE users ADD COLUMN photo_path VARCHAR(255) NULL AFTER email");
    // Tabungan siswa: nomor transaksi otomatis, tanggal, relasi siswa, dan saldo setelah transaksi.
    $savingCols = $pdo->query("SHOW COLUMNS FROM savings")->fetchAll(PDO::FETCH_COLUMN);
    foreach ([
        'trans_no' => "ALTER TABLE savings ADD COLUMN trans_no VARCHAR(40) NULL AFTER id",
        'student_id' => "ALTER TABLE savings ADD COLUMN student_id INT UNSIGNED NULL AFTER trans_no",
        'trans_date' => "ALTER TABLE savings ADD COLUMN trans_date DATE NULL AFTER student_id",
        'balance_after' => "ALTER TABLE savings ADD COLUMN balance_after DECIMAL(14,2) NULL AFTER amount"
    ] as $col => $sql) { if (!in_array($col, $savingCols, true)) $pdo->exec($sql); }
    if (!$pdo->query("SHOW INDEX FROM savings WHERE Key_name='uq_savings_trans_no'")->fetch()) {
        $pdo->exec("UPDATE savings sv JOIN students st ON st.full_name=sv.student_name SET sv.student_id=st.id WHERE sv.student_id IS NULL");
        $pdo->exec("UPDATE savings SET trans_no=CONCAT('TB-LAMA-',id), trans_date=DATE(created_at) WHERE trans_no IS NULL");
        $pdo->exec("ALTER TABLE savings ADD UNIQUE KEY uq_savings_trans_no (trans_no), ADD KEY idx_savings_student (student_id, id)");
    }
    $pdo->exec("ALTER TABLE teachers MODIFY status ENUM('aktif','keluar','dipecat','nonaktif') NOT NULL DEFAULT 'aktif'");
    $pdo->exec("ALTER TABLE students MODIFY status ENUM('aktif','lulus','keluar','drop_out','pindah','nonaktif') NOT NULL DEFAULT 'aktif'");
    // Seed the master subject list from existing LMS and assessment data.
    foreach (['materials','assignments','exams','grades','quiz_sets'] as $sourceTable) {
        try {
            $pdo->exec("INSERT INTO subjects (name) SELECT DISTINCT TRIM(src.subject_name) FROM {$sourceTable} src WHERE src.subject_name IS NOT NULL AND TRIM(src.subject_name)<>'' AND NOT EXISTS (SELECT 1 FROM subjects sub WHERE sub.name=TRIM(src.subject_name))");
        } catch (Throwable $seedError) {}
    }

} catch (Throwable $migrationError) {
    // Migration errors are shown through affected module checks rather than breaking every login.
}
function e($value): string { return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8'); }
function is_logged_in(): bool { return !empty($_SESSION['user']['id']); }
function current_user(): array { return $_SESSION['user'] ?? []; }
function redirect(string $path): never { header('Location: ' . $path); exit; }
function require_login(): void { if (!is_logged_in()) redirect('login.php'); }
function has_role(array $roles): bool { return in_array(current_user()['role'] ?? '', $roles, true); }
function require_role(array $roles): void {
    require_login();
    if (!has_role($roles)) { http_response_code(403); require __DIR__ . '/../views/403.php'; exit; }
}
function csrf_token(): string {
    $stored = $_SESSION['csrf_token'] ?? null;
    if (!is_string($stored) || !preg_match('/\A[a-f0-9]{64}\z/D', $stored)) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return (string)$_SESSION['csrf_token'];
}
function verify_csrf(): void {
    $submitted = $_POST['_csrf'] ?? null;
    $stored = $_SESSION['csrf_token'] ?? null;
    if (is_string($submitted) && is_string($stored) && $stored !== '' && hash_equals($stored, $submitted)) {
        return;
    }

    http_response_code(419);
    header('Content-Type: text/html; charset=UTF-8');
    exit('<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Sesi formulir berakhir</title><style>body{font:16px/1.6 system-ui,sans-serif;background:#f4f7fb;color:#172033;display:grid;place-items:center;min-height:100vh;margin:0;padding:20px}.card{background:#fff;max-width:520px;padding:28px;border-radius:16px;box-shadow:0 12px 36px #15213b14}a,button{display:inline-block;background:#2563eb;color:white;border:0;border-radius:9px;padding:11px 16px;text-decoration:none;font:inherit;cursor:pointer}p{color:#526078}</style></head><body><main class="card"><h1>Sesi formulir berakhir</h1><p>Halaman formulir mungkin sudah lama terbuka atau sesi browser berubah. Kembali ke halaman formulir, muat ulang halaman, lalu kirim ulang data.</p><button type="button" onclick="history.back()">Kembali ke formulir</button></main></body></html>');
}
function audit_log(PDO $pdo, string $action, string $detail = ''): void {
    try {
        $stmt = $pdo->prepare('INSERT INTO audit_logs (user_id, action, detail, ip_address, created_at) VALUES (?, ?, ?, ?, NOW())');
        $stmt->execute([current_user()['id'] ?? null, $action, $detail, $_SERVER['REMOTE_ADDR'] ?? 'unknown']);
    } catch (Throwable $e) {}
}
/** Path foto profil pengguna (null bila belum ada). Hasil di-cache per request. */
function user_photo(?int $userId): ?string {
    global $pdo; static $cache = [];
    if (!$userId) return null;
    if (!array_key_exists($userId, $cache)) {
        try { $st = $pdo->prepare('SELECT photo_path FROM users WHERE id=?'); $st->execute([$userId]); $cache[$userId] = $st->fetchColumn() ?: null; } catch (Throwable $e) { $cache[$userId] = null; }
    }
    return $cache[$userId];
}
/** Avatar bulat: foto profil bila ada, selain itu inisial nama. $photo=false berarti ambil dari database. */
function avatar_html(?int $userId, string $name, string $class = 'avatar', string|false|null $photo = false): string {
    if ($photo === false) $photo = user_photo($userId);
    // Ukuran foto ditulis inline agar tetap pas di lingkaran walau browser masih memakai app.css lama dari cache.
    $inner = $photo ? '<img src="' . e($photo) . '" alt="Foto ' . e($name) . '" width="40" height="40" style="width:100%;height:100%;max-width:100%;object-fit:cover;display:block;border-radius:inherit">' : e(strtoupper(mb_substr(trim($name) ?: 'U', 0, 1)));
    return '<div class="' . e($class) . ($photo ? ' has-photo' : '') . '"' . ($photo ? ' style="overflow:hidden;padding:0"' : '') . '>' . $inner . '</div>';
}
/** URL aset dengan versi = waktu ubah file, supaya browser/CDN mengambil versi terbaru setelah update. */
function asset_url(string $path): string {
    $file = dirname(__DIR__) . '/' . $path;
    return $path . (is_file($file) ? '?v=' . filemtime($file) : '');
}
/** Nama aplikasi PWA portal siswa. */
const PWA_APP_NAME = 'Sekolah Pintar';
/** Tag favicon, dan bila $pwa = true juga manifest & meta aplikasi terpasang (PWA). Path relatif agar jalan di /s/{sekolah}/. */
function app_icon_tags(bool $pwa = true): string {
    $h = '<link rel="icon" href="' . e(asset_url('assets/icons/favicon.ico')) . '" sizes="any">'
       . '<link rel="icon" type="image/png" sizes="32x32" href="' . e(asset_url('assets/icons/favicon-32.png')) . '">'
       . '<link rel="apple-touch-icon" sizes="180x180" href="' . e(asset_url('assets/icons/apple-touch-icon.png')) . '">';
    if ($pwa) {
        $h .= '<link rel="manifest" href="manifest.json">'
            . '<meta name="application-name" content="' . PWA_APP_NAME . '">'
            . '<meta name="apple-mobile-web-app-capable" content="yes">'
            . '<meta name="mobile-web-app-capable" content="yes">'
            . '<meta name="apple-mobile-web-app-title" content="' . PWA_APP_NAME . '">'
            . '<meta name="apple-mobile-web-app-status-bar-style" content="default">'
            . '<meta name="format-detection" content="telephone=no">';
        // Layar pembuka (splash) iPhone saat aplikasi dibuka dari layar utama: [lebar CSS, tinggi CSS, rasio piksel].
        foreach ([[440, 956, 3], [402, 874, 3], [430, 932, 3], [393, 852, 3], [428, 926, 3], [390, 844, 3], [375, 812, 3], [414, 896, 3], [414, 896, 2], [414, 736, 3], [375, 667, 2]] as [$w, $hh, $r]) {
            $h .= '<link rel="apple-touch-startup-image" media="(device-width: ' . $w . 'px) and (device-height: ' . $hh . 'px) and (-webkit-device-pixel-ratio: ' . $r . ') and (orientation: portrait)" href="assets/icons/splash/splash-' . ($w * $r) . 'x' . ($hh * $r) . '.png">';
        }
        // Tangkap event pasang aplikasi Android sedini mungkin (dipakai assets/js/pwa.js).
        $h .= '<script>window.addEventListener("beforeinstallprompt",function(e){e.preventDefault();window.__pwaPrompt=e;});</script>';
    }
    return $h;
}
/** Data siswa milik akun login (relasi user_id, atau NISN = username). */
function student_for_user(PDO $pdo, array $user): ?array {
    try {
        $st = $pdo->prepare('SELECT s.*, c.name AS class_name FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.user_id=? LIMIT 1');
        $st->execute([$user['id'] ?? 0]); $row = $st->fetch();
        if (!$row && !empty($user['username'])) { $st = $pdo->prepare('SELECT s.*, c.name AS class_name FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.nisn=? LIMIT 1'); $st->execute([$user['username']]); $row = $st->fetch(); }
        return $row ?: null;
    } catch (Throwable $e) { return null; }
}
const BLOOD_TYPES = ['A', 'B', 'AB', 'O'];
/** Biodata siswa dari formulir: [birth_place, birth_date, gender, blood_type, father_name, mother_name] siap disimpan. */
function student_bio_input(array $in): array {
    $date = trim((string)($in['birth_date'] ?? ''));
    if ($date !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4)) || $date > date('Y-m-d'))) throw new RuntimeException('Tanggal lahir tidak valid.');
    $gender = (string)($in['gender'] ?? '');
    if ($gender !== '' && !in_array($gender, ['L', 'P'], true)) throw new RuntimeException('Jenis kelamin tidak valid.');
    $blood = strtoupper(trim((string)($in['blood_type'] ?? '')));
    if ($blood !== '' && !in_array($blood, BLOOD_TYPES, true)) throw new RuntimeException('Golongan darah tidak valid.');
    $text = fn(string $k, int $max) => mb_substr(trim((string)($in[$k] ?? '')), 0, $max) ?: null;
    return [$text('birth_place', 100), $date ?: null, $gender ?: null, $blood ?: null, $text('father_name', 150), $text('mother_name', 150)];
}
function rupiah($amount): string { return 'Rp ' . number_format((float)$amount, 0, ',', '.'); }
function notify_admin(PDO $pdo, string $title, string $message, string $type = 'input', ?int $targetUserId = null): void { try { $st=$pdo->prepare('INSERT INTO notifications (title,message,type,source_user_id,target_user_id,created_at) VALUES (?,?,?,?,?,NOW())'); $st->execute([$title,$message,$type,current_user()['id'] ?? null,$targetUserId]); } catch (Throwable $e) {} }
function feature_permission_key(string $url): string {
    if (str_contains($url, '?m=')) return (string)substr($url, strpos($url, '?m=') + 3);
    return match (basename(parse_url($url, PHP_URL_PATH) ?: $url)) {
        'quiz.php' => 'quiz', 'cbt.php' => 'exams', 'cleanup.php' => 'cleanup', 'dashboard.php' => 'dashboard', 'student-portal.php' => 'student_portal', default => basename(parse_url($url, PHP_URL_PATH) ?: $url, '.php')
    };
}
function feature_allowed(string $featureKey, ?string $role = null): bool {
    global $pdo;
    // Fitur yang dimatikan dari Damartek untuk sekolah ini tertutup bagi semua peran, termasuk superadmin.
    if (!tenant_feature_key_enabled($featureKey)) return false;
    $role = $role ?? (current_user()['role'] ?? '');
    if ($role === 'super_admin') return true;
    try {
        $st = $pdo->prepare('SELECT allowed FROM role_permissions WHERE role_name=? AND feature_key=? LIMIT 1');
        $st->execute([$role, $featureKey]); $value = $st->fetchColumn();
        if ($value !== false) return (int)$value === 1;
    } catch (Throwable $e) {}
    return true; // sebelum matriks disimpan, gunakan akses default yang sudah ada
}
function require_feature_access(string $featureKey): void {
    require_login();
    if (!feature_allowed($featureKey)) { http_response_code(403); require __DIR__ . '/../views/403.php'; exit; }
}
function nav_items(): array {
    $role = current_user()['role'] ?? '';
    $items = [
        ['Dashboard','dashboard.php','fa-gauge',['super_admin','admin_tu','guru','guru_bk','bendahara','operator','staff','siswa','orang_tua','calon_siswa','vendor_kantin','kasir_kantin']],
        ['Portal Siswa','student-portal.php','fa-mobile-screen-button',['siswa']],
        ['Ibadah & Hafalan','ibadah.php','fa-mosque',['siswa']],
        ['Mutabaah & Hafalan','ibadah-guru.php','fa-mosque',['super_admin','admin_tu','guru','guru_bk']],
        ['Data Siswa','module.php?m=students','fa-user-graduate',['super_admin','admin_tu','operator']],
        ['Data Guru & Staff','module.php?m=teachers','fa-chalkboard-user',['super_admin','admin_tu','operator']],
        ['Kelas & Jurusan','module.php?m=classes','fa-school',['super_admin','admin_tu','operator']],
        ['Mata Pelajaran','module.php?m=subjects','fa-book-open',['super_admin','admin_tu','operator']],
        ['Jadwal Pelajaran','module.php?m=schedules','fa-calendar-days',['super_admin','admin_tu','guru','siswa','orang_tua','operator']],
        ['Presensi','module.php?m=attendance','fa-clipboard-check',['super_admin','admin_tu','guru','staff','siswa','orang_tua','operator']],
        ['LMS & Materi','module.php?m=materials','fa-book-open-reader',['super_admin','guru','siswa','admin_tu']],
        ['Soal Pilihan Ganda','quiz.php','fa-list-check',['super_admin','admin_tu','guru','siswa']],
        ['Tugas','module.php?m=assignments','fa-file-arrow-up',['super_admin','guru','siswa']],
        ['Ujian CBT','cbt.php','fa-laptop-file',['super_admin','admin_tu','guru','siswa','operator']],
        ['Nilai & e-Raport','module.php?m=grades','fa-chart-column',['super_admin','guru','admin_tu','siswa','orang_tua']],
        ['Bimbingan Konseling','module.php?m=counseling','fa-hand-holding-heart',['super_admin','guru_bk']],
        ['Tagihan & Pembayaran','module.php?m=payments','fa-wallet',['super_admin','bendahara','admin_tu','orang_tua','siswa']],
        ['Tabungan Siswa','savings.php','fa-piggy-bank',['super_admin','bendahara','siswa','orang_tua']],
        ['E-Kantin','module.php?m=canteen','fa-utensils',['super_admin','vendor_kantin','kasir_kantin','siswa']],
        ['SPMB / PPDB','module.php?m=admissions','fa-user-plus',['super_admin','admin_tu','operator','calon_siswa']],
        ['Perpustakaan','module.php?m=library','fa-book',['super_admin','admin_tu','siswa','guru']],
        ['Ekstrakurikuler','module.php?m=extracurriculars','fa-futbol',['super_admin','admin_tu','guru','siswa']],
        ['Berita & Pengumuman','module.php?m=announcements','fa-bullhorn',['super_admin','admin_tu','guru','siswa','orang_tua','calon_siswa']],
        ['Arsip Surat','letters.php','fa-envelope-open-text',['super_admin','admin_tu','operator','staff','guru','guru_bk','bendahara']],
        ['Daftar Akun & Pengguna','module.php?m=users','fa-shield-halved',['super_admin']],
        ['Pengaturan Sekolah','module.php?m=settings','fa-gear',['super_admin','admin_tu']],
        ['Hak Akses Fitur per Peran','role-permissions.php','fa-shield-halved',['super_admin']],
        ['Pembersihan File','cleanup.php','fa-broom',['super_admin']],
        ['Profil Saya','profile.php','fa-circle-user',['super_admin','admin_tu','guru','guru_bk','bendahara','operator','staff','siswa','orang_tua','calon_siswa','vendor_kantin','kasir_kantin']],
    ];
    // Menu fitur proposal (includes/akademik-plus.php) disisipkan sebelum menu pengaturan akun.
    if (function_exists('ap_nav_items')) {
        $at = count($items);
        foreach ($items as $i => $it) if ($it[1] === 'module.php?m=users') { $at = $i; break; }
        array_splice($items, $at, 0, ap_nav_items());
    }
    return array_values(array_filter($items, fn($item) => in_array($role, $item[3], true) && feature_allowed(feature_permission_key($item[1]), $role)));
}

// Pembersihan otomatis file unggahan yang tidak dipakai (maks. sekali sehari).
require_once __DIR__ . '/cleanup.php';
require_once __DIR__ . '/cbt.php';
require_once __DIR__ . '/ibadah.php';
cleanup_maybe_run($pdo);
// Fitur proposal: akademik, kesiswaan, keuangan, kepegawaian, absensi QR, laporan, PPDB online, dll.
require_once __DIR__ . '/akademik-plus.php';
ap_maybe_auto_backup($pdo);
// Tampilan & fitur per sekolah dari Damartek (includes/theme.php).
tenant_feature_guard();
theme_start_output();
