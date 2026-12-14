<?php
// Impor data dari Excel (H10): simpan lembar Excel sebagai CSV, lalu unggah di sini. Siswa, guru, nilai, jadwal.
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/jadwal-otomatis.php';
require_role(['super_admin','admin_tu','operator']);
require_feature_access('impor');

const IM_TEMPLATES = [
    'siswa' => ['nisn','nis','nama','jk','tempat_lahir','tanggal_lahir','kelas','nama_ayah','nama_ibu','nama_wali','hp_ortu','alamat','tahun_masuk'],
    'guru'  => ['nip','nuptk','nama','jk','mapel','hp','alamat','jabatan','pendidikan'],
    'nilai' => ['nisn','nama','nilai'],
    'jadwal'=> ['hari','mulai','selesai','kelas','mapel','guru','ruang'],
];
const IM_EXAMPLES = [
    'siswa' => ['0012345678','2401','Ahmad Fauzi','L','Bandung','2012-05-17','7A','Budi','Siti','','081234567890','Jl. Merdeka 1','2024'],
    'guru'  => ['198501012010011001','1234567890123456','Nur Aini','P','Matematika','081298765432','Jl. Sudirman 5','Wali Kelas 7A','S1 Pendidikan Matematika'],
    'nilai' => ['0012345678','Ahmad Fauzi','85'],
    'jadwal'=> ['Senin','07:30','08:50','7A','Matematika','Nur Aini','R-101'],
];

$type = (string)($_GET['type'] ?? $_POST['type'] ?? 'siswa'); if (!isset(IM_TEMPLATES[$type])) $type = 'siswa';
if (isset($_GET['template'])) ap_csv('template-impor-' . $type, IM_TEMPLATES[$type], [IM_EXAMPLES[$type]]);

function im_read_csv(string $path): array {
    $raw = (string)file_get_contents($path);
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
    if (!mb_check_encoding($raw, 'UTF-8')) $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
    if ($lines && stripos($lines[0], 'sep=') === 0) array_shift($lines);
    $first = $lines[0] ?? '';
    $sep = substr_count($first, ';') >= substr_count($first, ',') ? ';' : ',';
    if (substr_count($first, "\t") > substr_count($first, $sep)) $sep = "\t";
    $rows = [];
    foreach ($lines as $l) { if (trim($l) === '') continue; $rows[] = array_map('trim', str_getcsv($l, $sep, '"', '')); }
    if (!$rows) return [];
    $head = array_map(fn($h) => strtolower(preg_replace('/[^a-z0-9_]+/i', '_', trim((string)$h)) ?? ''), array_shift($rows));
    $out = [];
    foreach ($rows as $r) { $a = []; foreach ($head as $i => $h) if ($h !== '') $a[$h] = (string)($r[$i] ?? ''); $out[] = $a; }
    return $out;
}
function im_date(string $v): ?string {
    $v = trim($v); if ($v === '') return null;
    if (preg_match('#^(\d{1,2})[/\-.](\d{1,2})[/\-.](\d{4})$#', $v, $m)) return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    if (preg_match('#^\d{4}-\d{2}-\d{2}$#', $v)) return $v;
    if (is_numeric($v) && (int)$v > 20000) return date('Y-m-d', ((int)$v - 25569) * 86400); // nomor seri tanggal Excel
    return null;
}
function im_time(string $v): ?string { return preg_match('/^(\d{1,2})[:.](\d{2})/', trim($v), $m) ? sprintf('%02d:%02d:00', $m[1], $m[2]) : null; }
function im_class_id(PDO $pdo, string $name): ?int {
    static $map = null;
    if ($map === null) { $map = []; foreach (ap_classes($pdo) as $c) { $map[strtolower(trim($c['name']))] ??= (int)$c['id']; $map[strtolower(trim($c['label']))] = (int)$c['id']; } }
    return $map[strtolower(trim($name))] ?? null;
}
function im_subject_id(PDO $pdo, string $name): ?int {
    $st = $pdo->prepare('SELECT id FROM subjects WHERE LOWER(name)=LOWER(?) OR LOWER(subject_code)=LOWER(?) LIMIT 1'); $st->execute([trim($name), trim($name)]);
    $id = $st->fetchColumn(); return $id ? (int)$id : null;
}

$error = ''; $success = ap_flash(); $report = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        if (empty($_FILES['file']['tmp_name']) || !is_uploaded_file($_FILES['file']['tmp_name'])) throw new RuntimeException('Pilih berkas CSV.');
        if (!preg_match('/\.(csv|txt)$/i', (string)$_FILES['file']['name'])) throw new RuntimeException('Simpan lembar Excel sebagai CSV (File > Save As > CSV) lalu unggah berkas .csv tersebut.');
        $rows = im_read_csv($_FILES['file']['tmp_name']);
        if (!$rows) throw new RuntimeException('Berkas kosong.');
        $missing = array_diff(array_slice(IM_TEMPLATES[$type], 0, $type === 'jadwal' ? 4 : ($type === 'nilai' ? 1 : 3)), array_keys($rows[0]));
        if ($type !== 'nilai' && !isset($rows[0]['nama']) && $type !== 'jadwal') throw new RuntimeException('Kolom "nama" tidak ditemukan. Gunakan templat.');
        if ($type === 'jadwal' && $missing) throw new RuntimeException('Kolom wajib tidak ada: ' . implode(', ', $missing));
        $dry = !empty($_POST['dry_run']);
        $ins = 0; $upd = 0; $skip = 0;
        $pdo->beginTransaction();
        foreach ($rows as $i => $r) {
            $line = $i + 2;
            try {
                if ($type === 'siswa') {
                    $name = trim($r['nama'] ?? ''); if ($name === '') { $skip++; $report[] = "Baris {$line}: nama kosong, dilewati."; continue; }
                    $cid = ($r['kelas'] ?? '') !== '' ? im_class_id($pdo, $r['kelas']) : null;
                    if (($r['kelas'] ?? '') !== '' && !$cid) $report[] = "Baris {$line}: kelas \"{$r['kelas']}\" tidak ditemukan, siswa disimpan tanpa kelas.";
                    $jk = strtoupper(substr(trim($r['jk'] ?? ''), 0, 1)); $jk = in_array($jk, ['L','P'], true) ? $jk : null;
                    $data = ['nis' => $r['nis'] ?? null, 'full_name' => $name, 'gender' => $jk, 'birth_place' => $r['tempat_lahir'] ?? null, 'birth_date' => im_date($r['tanggal_lahir'] ?? ''),
                        'class_id' => $cid, 'father_name' => $r['nama_ayah'] ?? null, 'mother_name' => $r['nama_ibu'] ?? null, 'guardian_name' => $r['nama_wali'] ?? null,
                        'parent_name' => ($r['nama_ayah'] ?? '') ?: (($r['nama_ibu'] ?? '') ?: ($r['nama_wali'] ?? null)), 'parent_phone' => $r['hp_ortu'] ?? null, 'address' => $r['alamat'] ?? null,
                        'entry_year' => ctype_digit($r['tahun_masuk'] ?? '') ? (int)$r['tahun_masuk'] : null];
                    $data = array_map(fn($v) => $v === '' ? null : $v, $data); $data['full_name'] = $name;
                    $nisn = preg_replace('/\s+/', '', (string)($r['nisn'] ?? ''));
                    $id = false;
                    if ($nisn !== '') { $q = $pdo->prepare('SELECT id FROM students WHERE nisn=?'); $q->execute([$nisn]); $id = $q->fetchColumn(); }
                    if ($id) {
                        $data = array_filter($data, fn($v) => $v !== null);
                        $pdo->prepare('UPDATE students SET ' . implode(',', array_map(fn($k) => "$k=?", array_keys($data))) . ' WHERE id=?')->execute([...array_values($data), $id]); $upd++;
                    } else {
                        $data['nisn'] = $nisn ?: null; $data['status'] = 'aktif';
                        $pdo->prepare('INSERT INTO students (' . implode(',', array_keys($data)) . ') VALUES (' . implode(',', array_fill(0, count($data), '?')) . ')')->execute(array_values($data)); $ins++;
                    }
                } elseif ($type === 'guru') {
                    $name = trim($r['nama'] ?? ''); if ($name === '') { $skip++; $report[] = "Baris {$line}: nama kosong, dilewati."; continue; }
                    $jk = strtoupper(substr(trim($r['jk'] ?? ''), 0, 1)); $jk = in_array($jk, ['L','P'], true) ? $jk : null;
                    $data = array_map(fn($v) => $v === '' ? null : $v, ['nip' => $r['nip'] ?? '', 'nuptk' => $r['nuptk'] ?? '', 'full_name' => $name, 'gender' => $jk, 'subject' => $r['mapel'] ?? '',
                        'phone' => $r['hp'] ?? '', 'address' => $r['alamat'] ?? '', 'position' => $r['jabatan'] ?? '', 'education' => $r['pendidikan'] ?? '']);
                    $q = ($data['nip'] ?? null) ? $pdo->prepare('SELECT id FROM teachers WHERE nip=? LIMIT 1') : $pdo->prepare('SELECT id FROM teachers WHERE LOWER(full_name)=LOWER(?) LIMIT 1');
                    $q->execute([($data['nip'] ?? null) ?: $name]); $id = $q->fetchColumn();
                    if ($id) { $d = array_filter($data, fn($v) => $v !== null); $pdo->prepare('UPDATE teachers SET ' . implode(',', array_map(fn($k) => "$k=?", array_keys($d))) . ' WHERE id=?')->execute([...array_values($d), $id]); $upd++; }
                    else { $data['status'] = 'aktif'; $pdo->prepare('INSERT INTO teachers (' . implode(',', array_keys($data)) . ') VALUES (' . implode(',', array_fill(0, count($data), '?')) . ')')->execute(array_values($data)); $ins++; }
                } elseif ($type === 'nilai') {
                    $pid = (int)$_POST['period_id']; $sid = (int)$_POST['subject_id']; $kind = (string)$_POST['kind']; $seq = in_array($kind, ['uts','uas'], true) ? 1 : max(1, (int)$_POST['seq']);
                    if (!$pid || !$sid || !array_key_exists($kind, AP_GRADE_KINDS)) throw new RuntimeException('Pilih periode, mapel dan jenis nilai.');
                    $nisn = preg_replace('/\s+/', '', (string)($r['nisn'] ?? '')); $score = str_replace(',', '.', trim($r['nilai'] ?? ''));
                    if ($nisn === '' || $score === '' || !is_numeric($score)) { $skip++; $report[] = "Baris {$line}: NISN atau nilai kosong/tidak valid."; continue; }
                    $score = max(0, min(100, (float)$score));
                    $q = $pdo->prepare('SELECT id FROM students WHERE nisn=?'); $q->execute([$nisn]); $stuId = $q->fetchColumn();
                    if (!$stuId) { $skip++; $report[] = "Baris {$line}: siswa dengan NISN {$nisn} tidak ditemukan."; continue; }
                    $pdo->prepare('INSERT INTO grade_scores (period_id, student_id, subject_id, kind, seq, score, entered_by) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE score=VALUES(score), entered_by=VALUES(entered_by)')
                        ->execute([$pid, $stuId, $sid, $kind, $seq, $score, current_user()['id']]); $ins++;
                } else { // jadwal
                    $day = ucfirst(strtolower(trim($r['hari'] ?? ''))); if ($day === "Jum'at") $day = 'Jumat';
                    $start = im_time($r['mulai'] ?? ''); $end = im_time($r['selesai'] ?? ''); $cid = im_class_id($pdo, $r['kelas'] ?? '');
                    if (!in_array($day, [...AP_DAYS, 'Minggu'], true) || !$start || !$end || $end <= $start || !$cid) { $skip++; $report[] = "Baris {$line}: hari/jam/kelas tidak valid, dilewati."; continue; }
                    $sub = ($r['mapel'] ?? '') !== '' ? im_subject_id($pdo, $r['mapel']) : null;
                    if (($r['mapel'] ?? '') !== '' && !$sub) { $skip++; $report[] = "Baris {$line}: mapel \"{$r['mapel']}\" tidak ditemukan."; continue; }
                    $conf = ap_schedule_conflicts($pdo, $day, $start, $end, $cid, (string)($r['guru'] ?? ''), (string)($r['ruang'] ?? ''));
                    if ($conf) { $skip++; $report[] = "Baris {$line}: bentrok, " . $conf[0]; continue; }
                    $pdo->prepare('INSERT INTO schedules (class_id, subject_id, teacher_name, day_name, start_time, end_time, room) VALUES (?,?,?,?,?,?,?)')
                        ->execute([$cid, $sub, ($r['guru'] ?? '') ?: null, $day, $start, $end, ($r['ruang'] ?? '') ?: null]); $ins++;
                }
            } catch (PDOException $ex) { $skip++; $report[] = "Baris {$line}: gagal disimpan (" . $ex->getMessage() . ')'; }
        }
        if ($dry) { $pdo->rollBack(); $success = "Uji coba: {$ins} baru, {$upd} diperbarui, {$skip} dilewati. Belum ada data yang disimpan."; }
        else { $pdo->commit(); audit_log($pdo, 'import_' . $type, "{$ins} baru, {$upd} diperbarui, {$skip} dilewati"); $success = "Impor selesai: {$ins} baru, {$upd} diperbarui, {$skip} dilewati."; }
    } catch (Throwable $ex) { if ($pdo->inTransaction()) $pdo->rollBack(); $error = $ex instanceof RuntimeException ? $ex->getMessage() : 'Gagal: ' . $ex->getMessage(); }
}

$labels = ['siswa' => 'Data Siswa', 'guru' => 'Data Guru', 'nilai' => 'Nilai', 'jadwal' => 'Jadwal'];
$help = [
    'siswa' => 'Siswa dengan NISN yang sudah ada akan diperbarui; sisanya ditambahkan. Kolom kelas diisi nama kelas persis seperti di aplikasi (mis. 7A). Tanggal lahir: dd/mm/yyyy atau yyyy-mm-dd.',
    'guru' => 'Guru dicocokkan lewat NIP (atau nama bila NIP kosong). Akun login guru tetap dibuat dari menu Pengguna.',
    'nilai' => 'Pilih periode, mapel dan jenis nilai, lalu unggah daftar NISN dan nilai (0–100). Nilai yang sudah ada akan ditimpa.',
    'jadwal' => 'Baris yang bentrok (kelas, guru, atau ruang di jam yang sama) dilewati dan dilaporkan.',
];
ap_page_start('Impor Data Excel', 'DATA', 'Isi templat di Excel, simpan sebagai CSV, lalu unggah. Gunakan "Uji coba" untuk memeriksa sebelum menyimpan.');
echo '<nav class="ap-tabs">'; foreach ($labels as $k => $l) echo '<a class="' . ($k === $type ? 'on' : '') . '" href="impor.php?type=' . $k . '">' . e($l) . '</a>'; echo '</nav>';
echo ap_alerts($success, $error);
?>
<section class="panel form-panel"><h3>Impor <?=e($labels[$type])?></h3><p class="muted"><?=e($help[$type])?></p>
<p><a class="btn tiny" href="impor.php?type=<?=$type?>&template=1"><i class="fa-solid fa-download"></i> Unduh templat (CSV)</a> <span class="muted">Kolom: <?=e(implode(', ', IM_TEMPLATES[$type]))?></span></p>
<form method="post" enctype="multipart/form-data" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="type" value="<?=e($type)?>">
<?php if ($type === 'nilai'): $periods = ap_periods($pdo); $ap = ap_active_period($pdo); ?>
<label>Periode<select name="period_id"><?php foreach ($periods as $p): ?><option value="<?=$p['id']?>" <?=($ap && (int)$ap['id'] === (int)$p['id']) ? 'selected' : ''?>><?=e(ap_period_label($p))?></option><?php endforeach; ?></select></label>
<label>Mapel<select name="subject_id" required><?=ap_options(ap_subjects($pdo), '', 'id', 'name', '— pilih —')?></select></label>
<label>Jenis nilai<select name="kind"><?php foreach (AP_GRADE_KINDS as $k => $l): ?><option value="<?=$k?>"><?=e($l)?></option><?php endforeach; ?></select></label>
<label>Ke- (untuk harian/tugas)<input type="number" name="seq" min="1" max="20" value="1"></label>
<?php endif; ?>
<label class="span-2">Berkas CSV<input type="file" name="file" accept=".csv,.txt" required></label>
<label class="span-2"><span><input type="checkbox" name="dry_run" value="1" checked> Uji coba dulu (tidak menyimpan)</span></label>
<div class="form-actions"><button class="btn primary"><i class="fa-solid fa-file-import"></i> Proses</button></div></form></section>
<?php if ($report): ?><section class="panel"><h3>Catatan (<?=count($report)?>)</h3><ul><?php foreach (array_slice($report, 0, 300) as $m): ?><li><?=e($m)?></li><?php endforeach; ?></ul></section><?php endif; ?>
<?php ap_page_end();
