<?php
declare(strict_types=1);

// Arsip surat masuk & keluar. Surat keluar: nomor otomatis per kode/tahun, isi dari template
// yang bisa diketik ulang, dicetak dengan kop sekolah + tanda tangan + QR verifikasi keaslian.
// Surat masuk: nomor agenda otomatis, scan surat, dan lembar disposisi ke guru/staf.

const LETTER_MANAGERS = ['super_admin','admin_tu','operator','staff'];
const LETTER_READERS = ['guru','guru_bk','bendahara'];
define('LETTER_STORAGE', dirname(__DIR__) . '/storage/letters');

function letters_ensure_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS letter_settings (setting_key VARCHAR(60) NOT NULL PRIMARY KEY, setting_value TEXT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS letter_signatories (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(150) NOT NULL, title VARCHAR(150) NOT NULL, nip VARCHAR(40) NULL,
 signature_path VARCHAR(255) NULL, is_active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS letter_templates (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, code VARCHAR(12) NOT NULL, subject VARCHAR(200) NULL,
 body TEXT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS letters (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, direction ENUM('in','out') NOT NULL, year SMALLINT UNSIGNED NOT NULL,
 code VARCHAR(12) NOT NULL, seq INT UNSIGNED NOT NULL, number VARCHAR(80) NOT NULL, letter_date DATE NOT NULL,
 subject VARCHAR(220) NOT NULL, party VARCHAR(200) NULL, external_number VARCHAR(80) NULL, attachment_note VARCHAR(120) NULL,
 body MEDIUMTEXT NULL, template_id INT UNSIGNED NULL, student_id INT UNSIGNED NULL, teacher_id INT UNSIGNED NULL,
 signatory_id INT UNSIGNED NULL, file_path VARCHAR(255) NULL, file_mime VARCHAR(100) NULL, disposition VARCHAR(255) NULL,
 disposition_to INT UNSIGNED NULL, disposition_status ENUM('baru','dibaca','selesai') NOT NULL DEFAULT 'baru',
 disposition_note VARCHAR(255) NULL, verify_token CHAR(32) NULL, created_by INT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_letter_seq (direction,year,code,seq), UNIQUE KEY uq_letter_token (verify_token),
 KEY idx_letter_date (letter_date), KEY idx_letter_dispo (disposition_to)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if ((int)$pdo->query('SELECT COUNT(*) FROM letter_templates')->fetchColumn() === 0) {
        $st = $pdo->prepare('INSERT INTO letter_templates (name,code,subject,body) VALUES (?,?,?,?)');
        foreach (letter_default_templates() as $t) $st->execute($t);
        // Penanda tangan awal: kepala sekolah dari Pengaturan Sekolah.
        $pdo->exec("INSERT INTO letter_signatories (name,title) SELECT COALESCE(NULLIF(principal_name,''),'Kepala Sekolah'),'Kepala Sekolah' FROM school_settings WHERE id=1 AND NOT EXISTS (SELECT 1 FROM letter_signatories)");
    }
}

function letter_default_templates(): array {
    return [
        ['Surat Keterangan Aktif Siswa', 'SKET', 'Surat Keterangan Aktif Sekolah',
         "Yang bertanda tangan di bawah ini, {jabatan_penanda_tangan} {nama_sekolah}, menerangkan bahwa:\n\n    Nama                 : {nama}\n    NISN                 : {nisn}\n    Kelas                : {kelas}\n    Tanggal lahir        : {tanggal_lahir}\n    Nama orang tua/wali  : {nama_orang_tua}\n\nadalah benar siswa aktif {nama_sekolah} pada tahun ajaran {tahun_ajaran}.\n\nDemikian surat keterangan ini dibuat untuk dipergunakan sebagaimana mestinya."],
        ['Surat Tugas Guru', 'ST', 'Surat Tugas',
         "Yang bertanda tangan di bawah ini, {jabatan_penanda_tangan} {nama_sekolah}, memberikan tugas kepada:\n\n    Nama           : {nama}\n    NIP/No. pegawai: {nip}\n    Mata pelajaran : {mapel}\n\nuntuk melaksanakan tugas sebagai berikut:\n\n    Kegiatan : .............................................\n    Tempat   : .............................................\n    Waktu    : .............................................\n\nDemikian surat tugas ini dibuat untuk dilaksanakan dengan penuh tanggung jawab."],
        ['Undangan Orang Tua/Wali', 'UND', 'Undangan',
         "Kepada Yth.\nBapak/Ibu {nama_orang_tua}\nOrang tua/wali dari {nama} (Kelas {kelas})\ndi tempat\n\nDengan hormat,\nSehubungan dengan kegiatan sekolah, kami mengundang Bapak/Ibu untuk hadir pada:\n\n    Hari/tanggal : .............................................\n    Waktu        : .............................................\n    Tempat       : {nama_sekolah}\n    Acara        : .............................................\n\nMengingat pentingnya acara tersebut, kami mohon Bapak/Ibu dapat hadir tepat waktu. Atas perhatian dan kehadirannya kami ucapkan terima kasih."],
    ];
}

/* ---------------- Pengaturan kop & nomor ---------------- */
function letter_defaults(): array {
    return ['kop_tagline' => '', 'kop_city' => '', 'kop_color' => '#15803d', 'school_code' => 'SKL',
            'letter_format' => '{no}/{kode}/{kode_sekolah}/{bulan_romawi}/{tahun}', 'letter_in_format' => 'SM-{no}/{bulan_romawi}/{tahun}',
            'letter_sign_mode' => 'signature', 'default_signatory' => ''];
}
function letter_setting(PDO $pdo, string $key): string {
    static $cache = null;
    if ($cache === null) {
        $cache = letter_defaults();
        try { foreach ($pdo->query('SELECT setting_key,setting_value FROM letter_settings') as $r) $cache[$r['setting_key']] = (string)$r['setting_value']; } catch (Throwable $e) {}
    }
    return (string)($cache[$key] ?? '');
}
function letter_setting_save(PDO $pdo, array $values): void {
    $st = $pdo->prepare('INSERT INTO letter_settings (setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
    foreach ($values as $k => $v) $st->execute([$k, $v]);
}
function letter_school(PDO $pdo): array {
    static $school = null;
    if ($school === null) { try { $school = $pdo->query('SELECT * FROM school_settings WHERE id=1')->fetch() ?: []; } catch (Throwable $e) { $school = []; } }
    return $school;
}
function kop_color(PDO $pdo): string {
    $c = letter_setting($pdo, 'kop_color');
    return preg_match('/^#[0-9a-fA-F]{6}$/', $c) ? $c : '#15803d';
}

/* ---------------- Utilitas ---------------- */
function romawi(int $n): string { return ['', 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'][$n] ?? (string)$n; }
function id_date(?string $d): string {
    $t = $d ? strtotime($d) : false;
    if (!$t) return '—';
    $m = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    return date('j', $t) . ' ' . $m[(int)date('n', $t)] . ' ' . date('Y', $t);
}
function valid_date(string $d): bool { $t = DateTime::createFromFormat('Y-m-d', $d); return $t && $t->format('Y-m-d') === $d; }
function new_token(): string { return bin2hex(random_bytes(16)); }
function valid_token(string $t): bool { return (bool)preg_match('/^[a-f0-9]{32}$/', $t); }
function school_year(string $date): string { $t = strtotime($date) ?: time(); $y = (int)date('Y', $t); return (int)date('n', $t) >= 7 ? $y . '/' . ($y + 1) : ($y - 1) . '/' . $y; }
function app_base_url(): string {
    global $config;
    if (!empty($config['base_url'])) return rtrim((string)$config['base_url'], '/') . tenant_url_path();
    $proto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') || $proto === 'https';
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if (!preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $host)) $host = 'localhost';
    $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir . tenant_url_path();
}
function letter_can_manage(): bool { return has_role(LETTER_MANAGERS); }

/* ---------------- Data surat ---------------- */
function letter_placeholders(): array {
    return ['{nomor}' => 'Nomor surat', '{tanggal}' => 'Tanggal surat', '{perihal}' => 'Perihal', '{tujuan}' => 'Tujuan / penerima',
            '{nama_sekolah}' => 'Nama sekolah', '{alamat_sekolah}' => 'Alamat sekolah', '{kepala_sekolah}' => 'Nama kepala sekolah', '{tahun_ajaran}' => 'Tahun ajaran',
            '{nama}' => 'Nama siswa/guru', '{nisn}' => 'NISN siswa', '{nis}' => 'NIS siswa', '{kelas}' => 'Kelas siswa', '{jurusan}' => 'Jurusan siswa',
            '{tanggal_lahir}' => 'Tanggal lahir siswa', '{jenis_kelamin}' => 'Jenis kelamin', '{nama_orang_tua}' => 'Nama orang tua/wali', '{alamat}' => 'Alamat siswa/guru',
            '{nip}' => 'NIP / no. pegawai guru', '{mapel}' => 'Mata pelajaran guru',
            '{penanda_tangan}' => 'Nama penanda tangan', '{jabatan_penanda_tangan}' => 'Jabatan penanda tangan', '{nip_penanda_tangan}' => 'NIP penanda tangan'];
}
function letter_templates(PDO $pdo, bool $active = true): array { return $pdo->query('SELECT * FROM letter_templates' . ($active ? ' WHERE is_active=1' : '') . ' ORDER BY name')->fetchAll(); }
function letter_signatories(PDO $pdo, bool $active = true): array { return $pdo->query('SELECT * FROM letter_signatories' . ($active ? ' WHERE is_active=1' : '') . ' ORDER BY name')->fetchAll(); }
function letter_find(PDO $pdo, int $id): array {
    $q = $pdo->prepare('SELECT l.*, s.name AS signer_name, s.title AS signer_title, s.nip AS signer_nip, s.signature_path, u.name AS dispo_name, c.name AS creator_name
        FROM letters l LEFT JOIN letter_signatories s ON s.id=l.signatory_id LEFT JOIN users u ON u.id=l.disposition_to LEFT JOIN users c ON c.id=l.created_by WHERE l.id=?');
    $q->execute([$id]);
    return $q->fetch() ?: [];
}
/** Pengelola arsip boleh membuka semua surat; guru/staf lain hanya surat yang didisposisikan kepadanya. */
function letter_can_view(array $l): bool {
    return $l && (letter_can_manage() || (int)($l['disposition_to'] ?? 0) === (int)(current_user()['id'] ?? -1));
}
function letter_format_number(string $fmt, int $seq, string $code, string $date, string $schoolCode): string {
    $t = strtotime($date);
    return strtr($fmt, ['{no}' => str_pad((string)$seq, 3, '0', STR_PAD_LEFT), '{kode}' => $code, '{kode_sekolah}' => $schoolCode, '{bulan}' => date('m', $t),
                        '{bulan_romawi}' => romawi((int)date('n', $t)), '{tahun}' => date('Y', $t)]);
}
/** Isi placeholder dengan data sekolah, siswa/guru, dan penanda tangan. */
function letter_fill(PDO $pdo, string $text, array $ctx): string {
    $school = letter_school($pdo); $date = $ctx['letter_date'] ?? date('Y-m-d');
    $map = ['{nomor}' => $ctx['number'] ?? '{nomor}', '{tanggal}' => id_date($date), '{perihal}' => $ctx['subject'] ?? '', '{tujuan}' => $ctx['party'] ?? '',
            '{nama_sekolah}' => $school['school_name'] ?? '', '{alamat_sekolah}' => $school['school_address'] ?? '', '{kepala_sekolah}' => $school['principal_name'] ?? '',
            '{tahun_ajaran}' => school_year($date)];
    if (!empty($ctx['student_id'])) {
        $q = $pdo->prepare('SELECT s.*, c.name AS class_name, c.major FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.id=?'); $q->execute([(int)$ctx['student_id']]);
        if ($s = $q->fetch()) $map += ['{nama}' => $s['full_name'], '{nisn}' => $s['nisn'] ?: '-', '{nis}' => $s['nis'] ?: '-', '{kelas}' => $s['class_name'] ?: '-', '{jurusan}' => $s['major'] ?: '-',
            '{tanggal_lahir}' => $s['birth_date'] ? id_date($s['birth_date']) : '-', '{jenis_kelamin}' => ['L' => 'Laki-laki', 'P' => 'Perempuan'][$s['gender'] ?? ''] ?? '-',
            '{nama_orang_tua}' => $s['parent_name'] ?: '-', '{alamat}' => $s['address'] ?: '-'];
    } elseif (!empty($ctx['teacher_id'])) {
        $q = $pdo->prepare('SELECT * FROM teachers WHERE id=?'); $q->execute([(int)$ctx['teacher_id']]);
        if ($t = $q->fetch()) $map += ['{nama}' => $t['full_name'], '{nip}' => $t['employee_no'] ?: '-', '{mapel}' => $t['subject'] ?: '-', '{alamat}' => $t['address'] ?: '-',
            '{jenis_kelamin}' => ['L' => 'Laki-laki', 'P' => 'Perempuan'][$t['gender'] ?? ''] ?? '-'];
    }
    if (!empty($ctx['signatory_id'])) {
        $q = $pdo->prepare('SELECT name,title,nip FROM letter_signatories WHERE id=?'); $q->execute([(int)$ctx['signatory_id']]);
        if ($sg = $q->fetch()) $map += ['{penanda_tangan}' => $sg['name'], '{jabatan_penanda_tangan}' => $sg['title'], '{nip_penanda_tangan}' => $sg['nip'] ?: '-'];
    }
    return strtr($text, $map);
}

/* ---------------- Unggahan ---------------- */
/** Simpan unggahan tervalidasi MIME. $private=true menyimpan ke storage/ (tidak bisa diakses langsung). */
function letter_upload(string $input, array $map, int $maxBytes, string $prefix, bool $private): ?array {
    $up = $_FILES[$input] ?? null;
    if (!$up || $up['error'] === UPLOAD_ERR_NO_FILE) return null;
    if ($up['error'] !== UPLOAD_ERR_OK || $up['size'] > $maxBytes) throw new RuntimeException('Berkas gagal diunggah atau melebihi ' . round($maxBytes / 1048576) . ' MB.');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($up['tmp_name']);
    $ext = $map[$mime] ?? null;
    if (!$ext) throw new RuntimeException('Format berkas tidak didukung (' . implode(', ', array_unique(array_values($map))) . ').');
    $dir = $private ? LETTER_STORAGE : dirname(__DIR__) . '/assets/uploads/letters';
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) throw new RuntimeException('Folder unggahan surat gagal dibuat.');
    if ($private && !is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    $fn = $prefix . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!move_uploaded_file($up['tmp_name'], $dir . '/' . $fn)) throw new RuntimeException('Berkas gagal disimpan.');
    return ['path' => $private ? $fn : 'assets/uploads/letters/' . $fn, 'mime' => $mime];
}
function letter_delete_file(?string $path, bool $private): void {
    $path = (string)$path;
    if ($path === '' || str_contains($path, '..')) return;
    $f = $private ? LETTER_STORAGE . '/' . basename($path) : dirname(__DIR__) . '/' . $path;
    if (is_file($f)) @unlink($f);
}

/* ---------------- Kop surat ---------------- */
/**
 * CSS kop. print-color-adjust:exact di setiap elemen agar warna kop tetap tercetak
 * walau opsi "Background graphics" pada dialog cetak mati.
 */
function kop_css(string $color): string {
    return '*{-webkit-print-color-adjust:exact!important;print-color-adjust:exact!important;color-adjust:exact!important}'
        . '.kop{display:flex;align-items:center;gap:16px;padding:10px 0 9px;margin-bottom:4px;border-top:6px solid ' . $color . '}'
        . '.kop img.logo{height:78px;width:auto;max-width:42mm;object-fit:contain}.kop .t{flex:1;text-align:center}'
        . '.kop h1{margin:0;font:bold 19pt Arial,sans-serif;color:' . $color . ';letter-spacing:.5px;text-transform:uppercase}'
        . '.kop .tag{font:italic 10.5pt Arial,sans-serif;color:' . $color . '}.kop .ad{font:9.5pt Arial,sans-serif;color:#374151}'
        . '.kop-line{height:0;border-top:3px solid ' . $color . ';border-bottom:1px solid ' . $color . ';padding-top:2px;margin-bottom:18px}';
}
function kop_html(PDO $pdo): string {
    $s = letter_school($pdo); $logo = (string)($s['school_logo'] ?? '');
    $contact = implode(' · ', array_filter([$s['school_phone'] ?? '' ? 'Telp. ' . $s['school_phone'] : '', $s['school_email'] ?? '', $s['school_website'] ?? '']));
    $tag = letter_setting($pdo, 'kop_tagline');
    return '<div class="kop">' . ($logo !== '' ? '<img class="logo" src="' . e($logo) . '" alt="Logo">' : '')
        . '<div class="t"><h1>' . e($s['school_name'] ?? 'Nama Sekolah') . '</h1>'
        . ($tag !== '' ? '<div class="tag">' . e($tag) . '</div>' : '')
        . '<div class="ad">' . e($s['school_address'] ?? '') . '</div>' . ($contact !== '' ? '<div class="ad">' . e($contact) . '</div>' : '') . '</div>'
        . ($logo !== '' ? '<div class="sp" style="width:78px"></div>' : '') . '</div><div class="kop-line"></div>';
}
function qr_scripts(): string {
    return '<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcode-generator/1.4.4/qrcode.min.js"></script>' . <<<'JS'
<script>(function(){document.querySelectorAll("[data-qr]").forEach(function(el){
var t=el.dataset.qr||"",s=+el.dataset.size||100;if(!t)return;
if(!window.qrcode){el.textContent=t;el.style.cssText+=";font:7px Arial;word-break:break-all;max-width:"+s+"px";return;}
try{var q=qrcode(0,"M");q.addData(t);q.make();var n=q.getModuleCount(),m=2,d="";
for(var r=0;r<n;r++)for(var c=0;c<n;c++)if(q.isDark(r,c))d+="M"+(c+m)+" "+(r+m)+"h1v1h-1z";
var v=n+2*m;el.innerHTML='<svg xmlns="http://www.w3.org/2000/svg" width="'+s+'" height="'+s+'" viewBox="0 0 '+v+' '+v+'" shape-rendering="crispEdges" style="display:block"><rect width="'+v+'" height="'+v+'" fill="#fff"/><path d="'+d+'" fill="#000"/></svg>';
}catch(e){el.textContent=t;}});})();</script>
JS;
}
/** QR dipakai sebagai tanda tangan elektronik bila dipilih di pengaturan atau penanda tangan belum punya gambar tanda tangan. */
function letter_sign_uses_qr(PDO $pdo, array $l): bool {
    return !empty($l['signatory_id']) && (letter_setting($pdo, 'letter_sign_mode') === 'qr' || empty($l['signature_path']));
}
/** Blok tanda tangan: gambar tanda tangan ATAU QR verifikasi (hanya satu yang dicetak). */
function letter_sign_html(PDO $pdo, array $l, string $opening, string $verifyUrl): string {
    $school = letter_school($pdo);
    if (empty($l['signatory_id'])) $mark = '<div style="height:24mm"></div>';
    elseif (letter_sign_uses_qr($pdo, $l)) $mark = '<div class="sg-qr"><div data-qr="' . e($verifyUrl) . '" data-size="84"></div></div>';
    else $mark = '<img class="sig" src="' . e($l['signature_path']) . '" alt="Tanda tangan">';
    return '<div class="sign">' . e($opening) . '<br>' . e($l['signer_title'] ?: 'Kepala Sekolah')
        . '<div class="sg-row">' . $mark . '</div>'
        . '<div class="nm">' . e($l['signer_name'] ?: ($school['principal_name'] ?? '') ?: '(............................)') . '</div>'
        . (!empty($l['signer_nip']) ? '<div>NIP. ' . e($l['signer_nip']) . '</div>' : '') . '</div>';
}
