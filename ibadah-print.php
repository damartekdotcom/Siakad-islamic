<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_login();
ibadah_ensure_schema($pdo);

// Halaman cetak mutabaah & hafalan (A4). Siswa hanya boleh mencetak laporannya sendiri.
$type = (string)($_GET['type'] ?? '');
$isTeacher = ibadah_is_teacher();
$from = ibadah_date_param('from', date('Y-m-01'));
$to = ibadah_date_param('to', date('Y-m-d'));
if ($from > $to) [$from, $to] = [$to, $from];
if ((strtotime($to) - strtotime($from)) / 86400 > 92) $from = date('Y-m-d', strtotime($to . ' -92 days'));
$classId = (int)($_GET['class_id'] ?? 0);
$school = [];
try { $school = $pdo->query('SELECT school_name,school_address,school_logo,principal_name,school_phone FROM school_settings WHERE id=1')->fetch() ?: []; } catch (Throwable $e) {}
$className = '';
if ($classId) { $c = $pdo->prepare('SELECT name, major, homeroom_teacher FROM classes WHERE id=?'); $c->execute([$classId]); $cls = $c->fetch() ?: []; $className = trim(($cls['name'] ?? '') . ' ' . ($cls['major'] ?? '')); }
$deny = function () { http_response_code(403); require __DIR__ . '/views/403.php'; exit; };

$blocks = [];   // [judul, html]
$title = 'Mutabaah Yaumiyah';
$signLabel = 'Guru Pembimbing';
if ($type === 'report') {
    $r = ibadah_report_find($pdo, (int)($_GET['id'] ?? 0));
    if (!$r) $deny();
    if (!$isTeacher) {
        $me = student_for_user($pdo, current_user());
        if (!$me || (int)$me['id'] !== (int)$r['student_id']) $deny();
    }
    $days = ibadah_days($pdo, (int)$r['student_id'], $r['period_start'], $r['period_end']);
    $title = 'Laporan Mutabaah Yaumiyah';
    $hp = $r['summary']['hafalan'] ?? null;
    $html = '<table class="meta"><tr><td>Nama</td><td>: <b>' . e($r['full_name']) . '</b></td><td>Kelas</td><td>: ' . e($r['class_name'] ?? '-') . '</td></tr><tr><td>NISN</td><td>: ' . e($r['nisn'] ?? '-') . '</td><td>Periode</td><td>: ' . e(ibadah_period_label($r['period_start'], $r['period_end'])) . '</td></tr>'
        . '<tr><td>Dikirim</td><td>: ' . e(date('d/m/Y H:i', strtotime($r['submitted_at']))) . '</td><td>Guru</td><td>: ' . e($r['teacher_name'] ?? '-') . '</td></tr></table>'
        . ibadah_stats_kv($r['summary'] ?: ibadah_stats($days));
    if ($hp && !empty($hp['last'])) $html .= '<p><b>Hafalan:</b> ' . e(hafalan_label($hp['last'])) . ' · Juz ' . (int)$hp['last']['juz'] . ' · Halaman ' . (int)$hp['last']['page_to'] . ' · total ' . (int)$hp['pages'] . ' halaman</p>';
    $html .= ibadah_daily_table($days);
    if ($r['student_note']) $html .= '<p><b>Catatan siswa:</b> ' . e($r['student_note']) . '</p>';
    if ($r['teacher_note']) $html .= '<p><b>Catatan guru:</b> ' . e($r['teacher_note']) . '</p>';
    $blocks[] = ['', $html];
    $signName = $r['teacher_name'] ?? '';
} elseif (!$isTeacher) {
    $deny();
} elseif ($type === 'rekap') {
    $title = 'Rekap Mutabaah Yaumiyah' . ($className ? ' Kelas ' . $className : '');
    $rows = '';
    $n = 0;
    foreach (ibadah_class_students($pdo, $classId) as $stu) {
        $s = ibadah_stats(ibadah_days($pdo, (int)$stu['id'], $from, $to));
        $rows .= '<tr><td class="c">' . (++$n) . '</td><td>' . e($stu['full_name']) . '</td>' . ($classId ? '' : '<td>' . e($stu['class_name'] ?? '-') . '</td>')
            . '<td class="c">' . $s['shalat_done'] . '/' . $s['shalat_total'] . '</td><td class="c">' . $s['ontime_pct'] . '%</td><td class="c">' . $s['rawatib'] . '</td><td class="c">' . $s['dhuha'] . '</td><td class="c">' . $s['tahajud'] . '</td><td class="c">' . $s['puasa'] . '</td><td class="c">' . $s['tilawah_pages'] . '</td><td class="c">' . $s['dzikir_days'] . '</td><td class="c">' . $s['sedekah'] . '</td><td class="c">' . $s['shalawat'] . '</td><td class="c">' . $s['kajian'] . '</td><td class="c">' . $s['filled_days'] . '/' . $s['days'] . '</td><td class="c"><b>' . $s['score_pct'] . '%</b></td></tr>';
    }
    $blocks[] = ['', '<p>Periode: <b>' . e(ibadah_period_label($from, $to)) . '</b></p><table class="data-table"><thead><tr><th>No</th><th>Nama siswa</th>' . ($classId ? '' : '<th>Kelas</th>') . '<th>Shalat wajib</th><th>Tepat waktu</th><th>Rawatib</th><th>Dhuha</th><th>Tahajud</th><th>Puasa</th><th>Tilawah (hal)</th><th>Dzikir (hari)</th><th>Sedekah</th><th>Shalawat</th><th>Kajian</th><th>Hari tercatat</th><th>Kelengkapan</th></tr></thead><tbody>' . ($rows ?: '<tr><td colspan="16">Tidak ada siswa.</td></tr>') . '</tbody></table>'];
    $signLabel = 'Wali Kelas'; $signName = $cls['homeroom_teacher'] ?? '';
} elseif ($type === 'semua' || $type === 'siswa') {
    $list = $type === 'siswa' ? array_values(array_filter(ibadah_class_students($pdo, 0), fn($s) => (int)$s['id'] === (int)($_GET['student_id'] ?? 0))) : ibadah_class_students($pdo, $classId);
    if (!$list) $deny();
    foreach ($list as $stu) {
        $days = ibadah_days($pdo, (int)$stu['id'], $from, $to);
        $p = hafalan_progress($pdo, (int)$stu['id']);
        $blocks[] = [$stu['full_name'], '<table class="meta"><tr><td>Nama</td><td>: <b>' . e($stu['full_name']) . '</b></td><td>Kelas</td><td>: ' . e($stu['class_name'] ?? '-') . '</td></tr><tr><td>NISN</td><td>: ' . e($stu['nisn'] ?? '-') . '</td><td>Periode</td><td>: ' . e(ibadah_period_label($from, $to)) . '</td></tr></table>'
            . ibadah_stats_kv(ibadah_stats($days))
            . '<p><b>Hafalan:</b> ' . ($p['last'] ? e(hafalan_label($p['last'])) . ' · Juz ' . (int)$p['last']['juz'] . ' · Halaman ' . (int)$p['last']['page_to'] . ' · total ' . $p['pages'] . ' halaman' : 'belum ada setoran diterima') . '</p>'
            . ibadah_daily_table($days)];
    }
    $signLabel = 'Wali Kelas'; $signName = $cls['homeroom_teacher'] ?? '';
} elseif ($type === 'hafalan') {
    $title = 'Progres Hafalan Al-Qur\'an' . ($className ? ' Kelas ' . $className : '');
    $rows = ''; $n = 0;
    foreach (ibadah_class_students($pdo, $classId) as $stu) {
        $p = hafalan_progress($pdo, (int)$stu['id']); $l = $p['last'];
        $rows .= '<tr><td class="c">' . (++$n) . '</td><td>' . e($stu['full_name']) . '</td>' . ($classId ? '' : '<td>' . e($stu['class_name'] ?? '-') . '</td>')
            . '<td>' . ($l ? e(quran_surah_name((int)$l['surah_no'])) : '-') . '</td><td class="c">' . ($l ? (int)$l['ayat_to'] : '-') . '</td><td class="c">' . ($l ? (int)$l['juz'] : '-') . '</td><td class="c">' . ($l ? (int)$l['page_to'] : '-') . '</td><td class="c">' . $p['pages'] . '</td><td class="c">' . e((string)$p['juz_equiv']) . '</td><td class="c">' . $p['surah_complete'] . '</td><td class="c">' . ($l ? e(date('d/m/Y', strtotime($l['record_date']))) : '-') . '</td></tr>';
    }
    $blocks[] = ['', '<p>Per tanggal <b>' . e(id_date_long(date('Y-m-d'))) . '</b> (setoran ziyadah yang diterima guru)</p><table class="data-table"><thead><tr><th>No</th><th>Nama siswa</th>' . ($classId ? '' : '<th>Kelas</th>') . '<th>Sampai surah</th><th>Ayat</th><th>Juz</th><th>Halaman</th><th>Total halaman</th><th>≈ Juz</th><th>Surah tuntas</th><th>Setoran terakhir</th></tr></thead><tbody>' . ($rows ?: '<tr><td colspan="11">Tidak ada siswa.</td></tr>') . '</tbody></table>'];
    $signLabel = 'Guru Tahfidz'; $signName = '';
} elseif ($type === 'hafalan_siswa') {
    $sid = (int)($_GET['student_id'] ?? 0);
    $stu = array_values(array_filter(ibadah_class_students($pdo, 0), fn($s) => (int)$s['id'] === $sid))[0] ?? null;
    if (!$stu) $deny();
    $title = 'Kartu Setoran Hafalan';
    $p = hafalan_progress($pdo, $sid);
    $st = $pdo->prepare('SELECT * FROM hafalan_records WHERE student_id=? AND status=\'diterima\' ORDER BY record_date, id'); $st->execute([$sid]);
    $rows = ''; $n = 0;
    foreach ($st->fetchAll() as $h) $rows .= '<tr><td class="c">' . (++$n) . '</td><td>' . e(date('d/m/Y', strtotime($h['record_date']))) . '</td><td>' . e(ucfirst($h['jenis'])) . '</td><td>' . e(hafalan_label($h)) . '</td><td class="c">' . (int)$h['juz'] . '</td><td class="c">' . (int)$h['page_from'] . ($h['page_to'] != $h['page_from'] ? '–' . (int)$h['page_to'] : '') . '</td><td>' . e(ucfirst((string)$h['kelancaran'])) . '</td><td>' . e($h['note'] ?? '') . '</td></tr>';
    $blocks[] = ['', '<table class="meta"><tr><td>Nama</td><td>: <b>' . e($stu['full_name']) . '</b></td><td>Kelas</td><td>: ' . e($stu['class_name'] ?? '-') . '</td></tr></table>'
        . '<p><b>Posisi terakhir:</b> ' . ($p['last'] ? e(hafalan_label($p['last'])) . ' · Juz ' . (int)$p['last']['juz'] . ' · Halaman ' . (int)$p['last']['page_to'] : '-') . ' · total ' . $p['pages'] . ' halaman (≈ ' . e((string)$p['juz_equiv']) . ' juz)</p>'
        . '<table class="data-table"><thead><tr><th>No</th><th>Tanggal</th><th>Jenis</th><th>Surah &amp; ayat</th><th>Juz</th><th>Halaman</th><th>Kelancaran</th><th>Catatan</th></tr></thead><tbody>' . ($rows ?: '<tr><td colspan="8">Belum ada setoran diterima.</td></tr>') . '</tbody></table>'];
    $signLabel = 'Guru Tahfidz'; $signName = '';
} else {
    $deny();
}
$schoolName = ($school['school_name'] ?? '') ?: ($config['app_name'] ?? 'Sekolah');
?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><?=app_icon_tags(false)?><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=e($title)?> - <?=e($schoolName)?></title>
<style>
@page{size:A4 landscape;margin:12mm}
body{font:12px/1.45 Arial,Helvetica,sans-serif;color:#111;margin:0;background:#eef2f1}
.sheet{background:#fff;max-width:1100px;margin:16px auto;padding:22px 26px;box-shadow:0 4px 20px #0001}
.kop{display:flex;align-items:center;gap:14px;border-bottom:3px double #111;padding-bottom:10px;margin-bottom:12px}
.kop img{width:60px;height:60px;object-fit:contain}
.kop h1{font-size:18px;margin:0}.kop p{margin:2px 0 0;font-size:11px;color:#444}
h2{text-align:center;font-size:15px;margin:6px 0 12px;text-transform:uppercase;letter-spacing:.5px}
table.data-table{width:100%;border-collapse:collapse;margin:8px 0}
.data-table th,.data-table td{border:1px solid #888;padding:4px 5px;font-size:10.5px;vertical-align:top}
.data-table th{background:#e6efed}
.c{text-align:center}
.meta td{padding:2px 10px 2px 0;font-size:12px}
.ib-kv{display:grid;grid-template-columns:repeat(5,1fr);gap:6px;margin:10px 0}
.ib-kv div{border:1px solid #bbb;border-radius:6px;padding:5px 7px}.ib-kv small{display:block;font-size:9.5px;color:#555}.ib-kv strong{font-size:13px}
.ib-legend{font-size:9.5px;color:#555;margin:2px 0 8px}
sup{font-size:8px;color:#0f5e50}
.sign{display:flex;justify-content:flex-end;margin-top:26px}.sign div{text-align:center;min-width:220px}.sign .line{margin-top:58px;border-top:1px solid #111;padding-top:3px;font-weight:bold}
.block+.block{page-break-before:always;margin-top:20px}
.toolbar{text-align:center;margin:14px}.toolbar button{padding:9px 18px;border:0;border-radius:8px;background:#0f3d37;color:#fff;font-weight:bold;cursor:pointer}
@media print{body{background:#fff}.sheet{box-shadow:none;margin:0;padding:0;max-width:none}.toolbar{display:none}}
</style></head><body>
<div class="toolbar"><button onclick="window.print()">Cetak / Simpan PDF</button></div>
<?php foreach ($blocks as [$name, $html]): ?>
<div class="sheet block">
<div class="kop"><?php if (!empty($school['school_logo'])): ?><img src="<?=e($school['school_logo'])?>" alt=""><?php endif; ?><div><h1><?=e($schoolName)?></h1><p><?=e($school['school_address'] ?? '')?><?=!empty($school['school_phone']) ? ' · Telp. ' . e($school['school_phone']) : ''?></p></div></div>
<h2><?=e($title)?></h2>
<?=$html?>
<div class="sign"><div><?=e(id_date_long(date('Y-m-d')))?><br><?=e($signLabel)?><div class="line"><?=e($signName ?? '') ?: '&nbsp;'?></div></div></div>
</div>
<?php endforeach; ?>
</body></html>
