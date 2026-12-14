<?php
declare(strict_types=1);

// Tampilan & fitur per sekolah (SaaS). Diatur dari panel Damartek (Langganan Sekolah > Kelola),
// disimpan di saas_tenants.theme_json dan saas_tenants.features_json. Kode tetap satu untuk semua sekolah.
//
// Cara kerja tampilan: halaman tidak perlu diubah. Saat tema diisi, HTML yang keluar disaring:
// app.css diganti tema.php?f=css (app.css yang warnanya diganti sesuai tema), nama aplikasi, logo,
// dan teks halaman login diganti. Sekolah tanpa tema tampil persis seperti sebelumnya.
//
// Cara kerja fitur: modul yang dimatikan hilang dari menu (feature_allowed), tautannya disembunyikan,
// dan alamatnya diblokir di server (tenant_feature_guard). Data modul tetap tersimpan.

/**
 * Katalog fitur yang bisa dinyalakan/dimatikan per sekolah: kunci => [label, kunci hak akses, selector tambahan].
 * SALINAN SAMA ada di panel Damartek (app/modules/saas/saas.php, SAAS_FEATURES). Ubah keduanya bersamaan.
 * Modul inti (dashboard, data siswa/guru/kelas/mapel, akun, pengaturan, profil) selalu aktif.
 */
const TENANT_FEATURES = [
    'schedules' => ['Jadwal Pelajaran', ['schedules'], ['section#jadwal', '.student-app-grid a[href="#jadwal"]']],
    'attendance' => ['Presensi', ['attendance'], []],
    'materials' => ['LMS & Materi', ['materials'], ['section#materi']],
    'assignments' => ['Tugas', ['assignments'], ['section#tugas', '.student-app-grid a[href="#tugas"]', '.student-stats a[href="#tugas"]']],
    'quiz' => ['Soal Pilihan Ganda', ['quiz'], []],
    'exams' => ['Ujian CBT', ['exams', 'cbt'], []],
    'grades' => ['Nilai & e-Raport', ['grades'], ['section#nilai', '.student-app-grid a[href="#nilai"]', '.student-stats a[href="#nilai"]']],
    'ibadah' => ['Mutabaah Yaumiyah & Hafalan', ['ibadah', 'ibadah-guru', 'ibadah-print'], []],
    'counseling' => ['Bimbingan Konseling', ['counseling'], []],
    'payments' => ['Tagihan & Pembayaran', ['payments'], []],
    'savings' => ['Tabungan Siswa', ['savings'], []],
    'canteen' => ['E-Kantin', ['canteen'], []],
    'admissions' => ['SPMB / PPDB', ['admissions'], []],
    'library' => ['Perpustakaan', ['library'], []],
    'extracurriculars' => ['Ekstrakurikuler', ['extracurriculars'], []],
    'announcements' => ['Berita & Pengumuman', ['announcements'], ['section#pengumuman', 'a[href="#pengumuman"]']],
    'letters' => ['Arsip Surat', ['letters'], []],
    // Modul tambahan dari proposal (thread "Tambah fitur proposal"): kunci = nama file halaman tanpa .php.
    'akademik' => ['Akademik Lanjutan', ['akademik'], []],
    'keuangan' => ['Keuangan Lanjutan', ['keuangan'], []],
    'kesiswaan' => ['Kesiswaan Lanjutan', ['kesiswaan'], []],
    'kepegawaian' => ['Kepegawaian Guru', ['kepegawaian'], []],
    'absensi_qr' => ['Absensi QR/Barcode', ['absensi_qr', 'absensi-qr'], []],
    'laporan' => ['Laporan & Statistik', ['laporan'], []],
    'ppdb_online' => ['PPDB Online', ['ppdb_online', 'ppdb-online'], []],
    'tugas' => ['Pengumpulan Tugas Online', ['tugas'], []],
    'forum' => ['Forum Diskusi Kelas', ['forum'], []],
    'portal_ortu' => ['Portal Orang Tua', ['portal_ortu', 'portal-ortu'], []],
    'impor' => ['Impor Data Excel', ['impor'], []],
    'backup' => ['Cadangan Data', ['backup'], []],
];

/** Pilihan font (Google Fonts). Kunci = nama keluarga font. */
const THEME_FONTS = ['Inter', 'Poppins', 'Plus Jakarta Sans', 'Nunito', 'Lato', 'Montserrat', 'Source Sans 3', 'Lexend', 'Rubik'];
/** Warna dasar tampilan bawaan (biru app.css). */
const THEME_BASE_PRIMARY = '#2563eb';

/** Tambahkan kolom tema & fitur ke saas_tenants bila belum ada (sekali saja). */
function tenant_theme_ensure_columns(TenantPDO $pdo, array &$tenant): void {
    if (array_key_exists('theme_json', $tenant) && array_key_exists('features_json', $tenant)) return;
    try {
        $cols = $pdo->rawQuery("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='saas_tenants'")->fetchAll(PDO::FETCH_COLUMN);
        $cols = array_map('strtolower', $cols);
        if (!in_array('theme_json', $cols, true)) $pdo->rawQuery('ALTER TABLE saas_tenants ADD COLUMN theme_json MEDIUMTEXT NULL');
        if (!in_array('features_json', $cols, true)) $pdo->rawQuery('ALTER TABLE saas_tenants ADD COLUMN features_json TEXT NULL');
    } catch (Throwable $e) {}
    $tenant['theme_json'] = $tenant['theme_json'] ?? null;
    $tenant['features_json'] = $tenant['features_json'] ?? null;
}

/** Tema sekolah aktif (array kosong = tampilan bawaan). */
function tenant_theme(): array {
    static $theme = null;
    if ($theme !== null) return $theme;
    $raw = (string)($GLOBALS['tenant']['theme_json'] ?? '');
    $t = $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($t) || empty($t['enabled'])) return $theme = [];
    $hex = fn($v) => is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? strtolower($v) : null;
    $txt = fn($k, $max) => mb_substr(trim(strip_tags((string)($t[$k] ?? ''))), 0, $max);
    $theme = [
        'primary' => $hex($t['primary'] ?? null) ?? THEME_BASE_PRIMARY,
        'sidebar' => in_array($t['sidebar'] ?? '', ['gelap', 'hitam', 'warna', 'terang'], true) ? $t['sidebar'] : 'gelap',
        'layout' => in_array($t['layout'] ?? '', ['standar', 'lembut', 'kotak', 'islami'], true) ? $t['layout'] : 'standar',
        'font' => in_array($t['font'] ?? '', THEME_FONTS, true) ? $t['font'] : 'Inter',
        'app_name' => $txt('app_name', 40),
        'login_title' => $txt('login_title', 120),
        'login_subtitle' => $txt('login_subtitle', 240),
        'footer_text' => $txt('footer_text', 120),
        'logo' => (is_string($t['logo'] ?? null) && preg_match('#^data:image/(png|jpeg|webp|gif);base64,[A-Za-z0-9+/=]+$#', $t['logo'])) ? $t['logo'] : '',
        'custom_css' => str_ireplace(['</style', '<script', '@import'], '', (string)($t['custom_css'] ?? '')),
    ];
    $theme['version'] = substr(md5(json_encode($theme) . '|' . @filemtime(dirname(__DIR__) . '/assets/css/app.css') . '|' . @filemtime(__FILE__)), 0, 12);
    return $theme;
}

/** Fitur yang dimatikan untuk sekolah ini (kunci TENANT_FEATURES). Kosong = semua aktif. */
function tenant_disabled_features(): array {
    static $off = null;
    if ($off !== null) return $off;
    $raw = (string)($GLOBALS['tenant']['features_json'] ?? '');
    $f = $raw !== '' ? json_decode($raw, true) : null;
    $off = [];
    if (is_array($f) && is_array($f['disabled'] ?? null)) {
        $off = array_values(array_intersect(array_keys(TENANT_FEATURES), array_map('strval', $f['disabled'])));
    }
    return $off;
}

/** Fitur katalog yang memuat kunci hak akses ini (null = modul inti). */
function tenant_feature_of(string $permKey): ?string {
    foreach (TENANT_FEATURES as $k => [, $keys]) if (in_array($permKey, $keys, true)) return $k;
    return null;
}

/** Apakah kunci hak akses (mis. 'materials', 'quiz', 'ibadah-guru') aktif dalam paket sekolah ini. */
function tenant_feature_key_enabled(string $permKey): bool {
    $f = tenant_feature_of($permKey);
    return $f === null || !in_array($f, tenant_disabled_features(), true);
}

/** Blokir halaman modul yang dimatikan untuk sekolah ini, juga bila dibuka lewat alamat langsung. */
function tenant_feature_guard(): void {
    if (PHP_SAPI === 'cli' || !tenant_disabled_features()) return;
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''), '.php');
    $key = $script === 'module' ? (string)($_GET['m'] ?? '') : $script;
    if ($key === '' || tenant_feature_key_enabled($key)) return;
    $label = TENANT_FEATURES[tenant_feature_of($key)][0];
    http_response_code(403);
    if (stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== '') {
        header('Content-Type: application/json; charset=utf-8');
        exit(json_encode(['ok' => false, 'error' => 'Fitur ' . $label . ' tidak aktif di sekolah ini.']));
    }
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $home = (($_SESSION['user']['role'] ?? '') === 'siswa') ? 'student-portal.php' : 'dashboard.php';
    exit('<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Fitur tidak tersedia</title><style>body{font:16px/1.6 system-ui,sans-serif;background:#f4f7fb;color:#172033;display:grid;place-items:center;min-height:100vh;margin:0;padding:20px}.card{background:#fff;max-width:480px;padding:30px;border-radius:18px;box-shadow:0 12px 36px #15213b14;text-align:center}h1{font-size:21px;margin:0 0 8px}p{color:#526078;margin:0 0 18px}a{display:inline-block;background:' . $h(tenant_theme()['primary'] ?? THEME_BASE_PRIMARY) . ';color:#fff;border-radius:10px;padding:10px 16px;text-decoration:none}</style></head><body><main class="card"><h1>Fitur tidak tersedia</h1><p>Fitur <b>' . $h($label) . '</b> tidak termasuk dalam layanan sekolah ini. Hubungi admin sekolah bila fitur ini dibutuhkan.</p><a href="' . $home . '">Kembali ke beranda</a></main></body></html>');
}

/* ---------------- Warna ---------------- */

function theme_hex_to_rgb(string $hex): array { $hex = ltrim($hex, '#'); return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))]; }
function theme_rgb_to_hsl(int $r, int $g, int $b): array {
    $r /= 255; $g /= 255; $b /= 255;
    $max = max($r, $g, $b); $min = min($r, $g, $b); $l = ($max + $min) / 2;
    if ($max == $min) return [0.0, 0.0, $l];
    $d = $max - $min;
    $s = $l > 0.5 ? $d / (2 - $max - $min) : $d / ($max + $min);
    $h = match (true) { $max == $r => ($g - $b) / $d + ($g < $b ? 6 : 0), $max == $g => ($b - $r) / $d + 2, default => ($r - $g) / $d + 4 };
    return [$h * 60, $s, $l];
}
function theme_hsl_to_hex(float $h, float $s, float $l): string {
    $h = fmod($h + 360, 360) / 360; $s = max(0, min(1, $s)); $l = max(0, min(1, $l));
    if ($s == 0) { $r = $g = $b = $l; }
    else {
        $q = $l < 0.5 ? $l * (1 + $s) : $l + $s - $l * $s; $p = 2 * $l - $q;
        $f = function ($t) use ($p, $q) { if ($t < 0) $t += 1; if ($t > 1) $t -= 1; if ($t < 1 / 6) return $p + ($q - $p) * 6 * $t; if ($t < 1 / 2) return $q; if ($t < 2 / 3) return $p + ($q - $p) * (2 / 3 - $t) * 6; return $p; };
        $r = $f($h + 1 / 3); $g = $f($h); $b = $f($h - 1 / 3);
    }
    return sprintf('#%02x%02x%02x', (int)round($r * 255), (int)round($g * 255), (int)round($b * 255));
}

/**
 * Ubah satu warna dari palet biru bawaan ke warna tema. Hanya warna kebiruan yang berwarna (bukan abu-abu)
 * yang diubah, sehingga merah/hijau/oranye penanda status tetap sama. Terang-gelapnya mengikuti warna tema.
 */
function theme_map_color(string $hex6, string $primary): string {
    static $cache = [];
    $key = $hex6 . $primary;
    if (isset($cache[$key])) return $cache[$key];
    [$r, $g, $b] = theme_hex_to_rgb($hex6);
    [$h, $s, $l] = theme_rgb_to_hsl($r, $g, $b);
    if ($s < 0.3 || $h < 200 || $h > 240) return $cache[$key] = $hex6;
    [$bh, $bs, $bl] = theme_rgb_to_hsl(...theme_hex_to_rgb(THEME_BASE_PRIMARY));
    [$ph, $ps, $pl] = theme_rgb_to_hsl(...theme_hex_to_rgb($primary));
    $s2 = $s * ($ps / $bs);
    // Warna sangat terang (latar lembut) dan sangat gelap (sidebar) hanya bergeser sedikit.
    $w = $l <= $bl ? $l / $bl : max(0, 1 - ($l - $bl) / 0.35);
    $l2 = $l + ($pl - $bl) * $w;
    return $cache[$key] = theme_hsl_to_hex($ph + ($h - $bh), min(1, $s2), $l2);
}

/** Ganti semua warna kebiruan di teks CSS/HTML (#rrggbb, #rrggbbaa, rgba(37,99,235,..)). */
function theme_recolor(string $css, string $primary): string {
    if ($primary === THEME_BASE_PRIMARY) return $css;
    $css = preg_replace_callback('/#([0-9a-fA-F]{6})(?=[0-9a-fA-F]{2}\b|\b)/', fn($m) => theme_map_color('#' . strtolower($m[1]), $primary), $css) ?? $css;
    return preg_replace_callback('/rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*([,)])/', function ($m) use ($primary) {
        $hex = theme_map_color(sprintf('#%02x%02x%02x', min(255, (int)$m[1]), min(255, (int)$m[2]), min(255, (int)$m[3])), $primary);
        [$r, $g, $b] = theme_hex_to_rgb($hex);
        return 'rgba(' . $r . ',' . $g . ',' . $b . $m[4];
    }, $css) ?? $css;
}

/** Pola geometris islami (bintang delapan) sebagai latar SVG. */
function theme_islamic_pattern(string $color = '#ffffff', float $opacity = 0.07): string {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="56" height="56" viewBox="0 0 56 56"><g fill="none" stroke="' . $color . '" stroke-opacity="' . $opacity . '" stroke-width="1.2"><path d="M28 4l7 17 17 7-17 7-7 17-7-17-17-7 17-7z"/><path d="M11 11l17 7 17-7-7 17 7 17-17-7-17 7 7-17z"/><circle cx="28" cy="28" r="6"/></g></svg>';
    return 'url("data:image/svg+xml,' . rawurlencode($svg) . '")';
}

/** app.css versi sekolah ini: warna, font, sudut, sidebar, gaya layout, lalu CSS tambahan. */
function theme_build_css(array $t): string {
    $css = (string)@file_get_contents(dirname(__DIR__) . '/assets/css/app.css');
    $p = $t['primary'];
    $css = theme_recolor($css, $p);
    // Font
    if ($t['font'] !== 'Inter') {
        $css = preg_replace('#@import url\([\'"]?https://fonts\.googleapis\.com/css2\?family=Inter[^)]*\);#', '', $css, 1) ?? $css;
        $css = "@import url('https://fonts.googleapis.com/css2?family=" . str_replace(' ', '+', $t['font']) . ":wght@400;500;600;700;800&display=swap');\n" . $css;
        $css = str_replace('font-family:Inter,', "font-family:'" . $t['font'] . "',", $css);
    }
    // Sudut kartu & tombol
    $factor = ['standar' => 1.0, 'lembut' => 1.3, 'kotak' => 0.4, 'islami' => 1.0][$t['layout']];
    if ($factor !== 1.0) {
        $css = preg_replace_callback('/(border-radius|--radius):\s*([0-9.]+)px/', fn($m) => $m[1] . ':' . ((float)$m[2] >= 4 && (float)$m[2] < 60 ? max(3, (int)round((float)$m[2] * $factor)) : $m[2]) . 'px', $css) ?? $css;
    }
    [$h, $s, $l] = theme_rgb_to_hsl(...theme_hex_to_rgb($p));
    $dark = theme_hsl_to_hex($h, $s, max(0.12, $l - 0.12));
    $deep = theme_hsl_to_hex($h, min(1, $s * 0.9), 0.16);
    $soft = theme_hsl_to_hex($h, min(1, $s), 0.96);
    $x = "\n/* ===== Tema sekolah (dibuat otomatis dari pengaturan Damartek) ===== */\n:root{--primary:$p;--primary-dark:$dark;--primary-soft:$soft}\n";
    if ($t['sidebar'] === 'hitam') {
        $x .= ":root{--sidebar:#111827}.sidebar{background:#111827}\n";
    } elseif ($t['sidebar'] === 'warna') {
        $x .= ".sidebar{background:linear-gradient(180deg,$dark 0,$deep 100%)}.nav-item{color:#ffffffc7}.nav-label,.side-brand small,.user-mini small,.sidebar-help small{color:#ffffffa6}.nav-item.active{background:#ffffff26;box-shadow:none}.sidebar-help>i{color:#fff}\n";
    } elseif ($t['sidebar'] === 'terang') {
        $x .= ".sidebar{background:#fff;color:var(--ink);border-right:1px solid var(--line)}.side-brand,.sidebar-bottom{border-color:var(--line)}.side-brand small,.user-mini small,.sidebar-help small{color:var(--muted)}.nav-label{color:#94a3b8}.nav-item{color:#475569}.nav-item:hover{background:var(--primary-soft);color:var(--primary)}.nav-item.active{color:#fff}.sidebar-help{background:#f8fafc;border-color:var(--line)}.sidebar-help>i{color:var(--primary)}.logout-link{color:#b42318}\n";
    }
    if ($t['layout'] === 'lembut') {
        $x .= "body.app-body,body.student-body{background:linear-gradient(180deg,$soft 0,#f7f8fb 340px)!important}.topbar,.student-topbar{background:#ffffffe6}\n";
    } elseif ($t['layout'] === 'kotak') {
        $x .= ".topbar,.student-topbar{box-shadow:none}.nav-item.active{background:$p}\n";
    } elseif ($t['layout'] === 'islami') {
        $pat = theme_islamic_pattern();
        $patInk = theme_islamic_pattern($p, 0.06);
        $x .= ".sidebar,.login-brand,.student-hero{background-image:$pat}"
            . ".sidebar{background-color:" . ($t['sidebar'] === 'terang' ? '#fff' : ($t['sidebar'] === 'warna' ? $dark : 'var(--sidebar)')) . "}"
            . ".student-hero,.login-brand{background-color:$dark}"
            . "body.app-body,body.student-body,.login-page{background-image:$patInk!important}"
            . ($t['sidebar'] === 'terang' ? ".sidebar{background-image:$patInk}" : '') . "\n";
    }
    if ($t['custom_css'] !== '') $x .= "/* CSS tambahan dari Damartek */\n" . $t['custom_css'] . "\n";
    return $css . $x;
}

/** CSS untuk menyembunyikan tautan fitur yang dimatikan. */
function theme_features_css(): string {
    $sel = [];
    $dir = dirname(__DIR__);
    foreach (tenant_disabled_features() as $f) {
        [, $keys, $extra] = TENANT_FEATURES[$f];
        foreach ($keys as $k) {
            $sel[] = 'a[href="module.php?m=' . $k . '"]';
            $sel[] = 'a[href^="module.php?m=' . $k . '&"]';
            if (is_file($dir . '/' . $k . '.php')) { $sel[] = 'a[href="' . $k . '.php"]'; $sel[] = 'a[href^="' . $k . '.php?"]'; $sel[] = 'a[href^="' . $k . '.php#"]'; }
        }
        foreach ($extra as $e) $sel[] = $e;
    }
    return $sel ? implode(',', array_unique($sel)) . '{display:none!important}' : '';
}

/** Pasang penyaring HTML bila sekolah punya tema atau fitur yang dimatikan. */
function theme_start_output(): void {
    if (PHP_SAPI === 'cli') return;
    if (!tenant_theme() && !tenant_disabled_features()) return;
    ob_start('theme_filter_html');
}

function theme_filter_html(string $html): string {
    // Hanya halaman HTML lengkap; unduhan berkas, JSON, dan gambar dilewatkan apa adanya.
    if (stripos($html, '</head>') === false) return $html;
    foreach (headers_list() as $hd) if (stripos($hd, 'content-type:') === 0 && stripos($hd, 'text/html') === false) return $html;
    $t = tenant_theme();
    $inject = '';
    if ($t) {
        $v = $t['version'];
        $p = $t['primary'];
        $html = preg_replace('#(href=")assets/css/app\.css(?:\?v=\d+)?(")#', '$1tema.php?f=css&amp;v=' . $v . '$2', $html) ?? $html;
        $html = preg_replace('#(<meta name="theme-color" content=")[^"]*(")#', '${1}' . $p . '$2', $html) ?? $html;
        // Warna di atribut style dan blok <style> di halaman juga mengikuti tema.
        $html = preg_replace_callback('#(<style\b[^>]*>)(.*?)(</style>)#is', fn($m) => $m[1] . theme_recolor($m[2], $p) . $m[3], $html) ?? $html;
        $html = preg_replace_callback('#\sstyle="([^"]*)"#i', fn($m) => ' style="' . theme_recolor($m[1], $p) . '"', $html) ?? $html;
        $ex = fn($v) => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        if ($t['app_name'] !== '') $html = str_replace(PWA_APP_NAME, $ex($t['app_name']), $html);
        if ($t['login_title'] !== '') $html = str_replace('Semua kebutuhan sekolah, dalam satu platform.', $ex($t['login_title']), $html);
        if ($t['login_subtitle'] !== '') $html = str_replace('Akademik, pembelajaran, presensi, dan administrasi sekolah terintegrasi.', $ex($t['login_subtitle']), $html);
        if ($t['footer_text'] !== '') $html = str_replace('PT Damartek Technology Solutions', $ex($t['footer_text']), $html);
        if ($t['logo'] !== '') {
            $logo = 'tema.php?f=logo&amp;v=' . $v;
            // Logo aplikasi di login & portal siswa, serta logo sidebar bila sekolah belum mengunggah logo sendiri.
            $html = preg_replace('#(<(?:span|div) class="brand-mark[^"]*app-logo[^"]*"><img src=")[^"]*(")#', '${1}' . $logo . '$2', $html) ?? $html;
            $html = preg_replace('#<span class="brand-mark">[A-Z0-9 ]{1,2}</span>#', '<span class="brand-mark"><img src="' . $logo . '" alt="Logo"></span>', $html) ?? $html;
            $html = preg_replace('#(<link rel="(?:icon|apple-touch-icon)"[^>]*href=")[^"]*(")#', '${1}' . $logo . '$2', $html) ?? $html;
        }
    }
    $hide = theme_features_css();
    if ($hide !== '') $inject .= '<style id="tenant-features">' . $hide . '</style>';
    if ($inject !== '') $html = preg_replace('#</head>#i', $inject . '</head>', $html, 1) ?? $html;
    return $html;
}
