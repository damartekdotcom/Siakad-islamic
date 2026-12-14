<?php
// Absensi QR/barcode (J01) untuk siswa dan pegawai (D04), pengaturan kombinasi QR/GPS (J03), absensi manual lengkap
// hadir/izin/sakit/alpa (J04), rekap per kelas & hari (J05), notifikasi ketidakhadiran ke orang tua (J06).
require_once __DIR__ . '/includes/bootstrap.php';
require_role(['super_admin','admin_tu','operator','guru','staff']);
require_feature_access('absensi_qr');

$isAdmin = has_role(['super_admin','admin_tu']);
$me = (int)current_user()['id'];
$tab = (string)($_GET['tab'] ?? 'scan');
$mode = ($_GET['mode'] ?? $_POST['mode'] ?? 'siswa') === 'guru' ? 'guru' : 'siswa';
$error = ''; $success = ap_flash();
$statuses = ['hadir' => 'Hadir', 'terlambat' => 'Terlambat', 'izin' => 'Izin', 'sakit' => 'Sakit', 'alpa' => 'Alpa'];

/** Kirim notifikasi ketidakhadiran ke orang tua (aplikasi), sekali per hari per siswa. */
function aq_notify_absent(PDO $pdo, int $studentId, string $date, string $status): bool {
    $st = $pdo->prepare('SELECT a.id, a.parent_notified_at, s.full_name FROM attendance a JOIN students s ON s.id=a.student_id WHERE a.student_id=? AND a.attendance_date=?'); $st->execute([$studentId, $date]); $r = $st->fetch();
    if (!$r || $r['parent_notified_at']) return false;
    foreach (ap_parent_user_ids($pdo, $studentId) as $uid) ap_notify($pdo, $uid, 'Kehadiran ' . $r['full_name'] . ': ' . $status, 'Tanggal ' . ap_date($date) . '. Hubungi wali kelas bila ada keterangan.', 'portal_ortu.php');
    $pdo->prepare('UPDATE attendance SET parent_notified_at=NOW() WHERE id=?')->execute([$r['id']]);
    return true;
}

/* ---------------- Pindai (AJAX) ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'scan') {
    verify_csrf();
    header('Content-Type: application/json; charset=utf-8');
    try {
        $raw = trim((string)($_POST['code'] ?? ''));
        $token = preg_match('/[?&]t=([a-f0-9]{24})/i', $raw, $m) ? strtolower($m[1]) : (preg_match('/^[a-f0-9]{24}$/i', $raw) ? strtolower($raw) : '');
        $kind = ($_POST['kind'] ?? 'masuk') === 'pulang' ? 'pulang' : 'masuk';
        $now = date('H:i:s'); $today = date('Y-m-d'); $late = substr($now, 0, 5) > ap_setting('late_after');
        if ($mode === 'guru') {
            $st = $token !== '' ? $pdo->prepare("SELECT id, full_name FROM teachers WHERE card_token=? AND status='aktif'") : $pdo->prepare("SELECT id, full_name FROM teachers WHERE (nip=? OR employee_no=?) AND status='aktif' LIMIT 1");
            $st->execute($token !== '' ? [$token] : [$raw, $raw]); $t = $st->fetch();
            if (!$t) throw new RuntimeException('Kartu pegawai tidak dikenal.');
            $q = $pdo->prepare('SELECT * FROM staff_attendance WHERE teacher_id=? AND attendance_date=?'); $q->execute([$t['id'], $today]); $row = $q->fetch();
            if ($kind === 'pulang') { if (!$row || !$row['check_in']) throw new RuntimeException($t['full_name'] . ' belum absen masuk.'); $pdo->prepare('UPDATE staff_attendance SET check_out=? WHERE id=?')->execute([$now, $row['id']]); }
            else { if ($row && $row['check_in']) throw new RuntimeException($t['full_name'] . ' sudah absen masuk ' . substr($row['check_in'], 0, 5) . '.');
                $pdo->prepare("INSERT INTO staff_attendance (teacher_id, attendance_date, check_in, status, method, recorded_by) VALUES (?,?,?,?,'qr',?) ON DUPLICATE KEY UPDATE check_in=VALUES(check_in), status=VALUES(status), method='qr'")->execute([$t['id'], $today, $now, $late ? 'terlambat' : 'hadir', $me]); }
            exit(json_encode(['ok' => true, 'msg' => $t['full_name'] . ' · ' . $kind . ' ' . substr($now, 0, 5) . ($kind === 'masuk' && $late ? ' (terlambat)' : '')]));
        }
        if (ap_setting('attendance_mode') === 'gps') throw new RuntimeException('Mode absensi sekolah: GPS saja. Ubah di tab Pengaturan bila ingin memakai QR.');
        $st = $token !== '' ? $pdo->prepare("SELECT s.id, s.full_name, c.name AS class_name FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.card_token=?") : $pdo->prepare("SELECT s.id, s.full_name, c.name AS class_name FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.nisn=? OR s.nis=? LIMIT 1");
        $st->execute($token !== '' ? [$token] : [$raw, $raw]); $s = $st->fetch();
        if (!$s) throw new RuntimeException('Kartu/NISN tidak dikenal.');
        $q = $pdo->prepare('SELECT * FROM attendance WHERE student_id=? AND attendance_date=?'); $q->execute([$s['id'], $today]); $row = $q->fetch();
        $both = ap_setting('attendance_mode') === 'keduanya';
        if ($kind === 'pulang') {
            if (!$row || (!$row['check_in'] && !$row['qr_at'])) throw new RuntimeException($s['full_name'] . ' belum absen masuk.');
            $pdo->prepare('UPDATE attendance SET check_out=? WHERE id=?')->execute([$now, $row['id']]);
        } else {
            if ($row && ($row['qr_at'] || ($row['check_in'] && !$both))) throw new RuntimeException($s['full_name'] . ' sudah absen masuk hari ini.');
            $pdo->prepare("INSERT INTO attendance (student_id, attendance_date, check_in, status, method, qr_at, notes) VALUES (?,?,?,?,'qr',NOW(),?) ON DUPLICATE KEY UPDATE check_in=COALESCE(check_in, VALUES(check_in)), status=IF(status IN ('hadir','terlambat'), status, VALUES(status)), qr_at=NOW(), method=IF(method='gps','gps+qr','qr')")
                ->execute([$s['id'], $today, $now, $late ? 'terlambat' : 'hadir', $both && !($row['check_in_photo'] ?? null) ? 'Menunggu presensi GPS' : null]);
        }
        exit(json_encode(['ok' => true, 'msg' => $s['full_name'] . ' (' . ($s['class_name'] ?? '-') . ') · ' . $kind . ' ' . substr($now, 0, 5) . ($kind === 'masuk' && $late ? ' · terlambat' : '')]));
    } catch (Throwable $ex) {
        exit(json_encode(['ok' => false, 'msg' => $ex instanceof RuntimeException ? $ex->getMessage() : 'Gagal: ' . $ex->getMessage()]));
    }
}

/* ---------------- Aksi lain ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'settings_save') {
            if (!$isAdmin) throw new RuntimeException('Hanya admin.');
            ap_set($pdo, 'attendance_mode', in_array($_POST['attendance_mode'] ?? '', ['semua','qr','gps','keduanya'], true) ? $_POST['attendance_mode'] : 'semua');
            ap_set($pdo, 'late_after', preg_match('/^\d{2}:\d{2}$/', (string)$_POST['late_after']) ? $_POST['late_after'] : '07:15');
            ap_set($pdo, 'notify_parent_absent', empty($_POST['notify_parent_absent']) ? '0' : '1');
            ap_go('absensi_qr.php?tab=pengaturan', 'Pengaturan absensi disimpan.');
        }
        if ($action === 'rekap_save') {
            $cid = (int)$_POST['class_id']; $date = (string)$_POST['date'];
            if (!$cid || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) throw new RuntimeException('Pilih kelas dan tanggal.');
            $valid = array_map('intval', array_column(ap_students_in_class($pdo, $cid), 'id'));
            $up = $pdo->prepare("INSERT INTO attendance (student_id, attendance_date, status, notes, method) VALUES (?,?,?,?,'manual') ON DUPLICATE KEY UPDATE status=VALUES(status), notes=VALUES(notes)");
            $n = 0; $notified = 0;
            foreach ((array)($_POST['status'] ?? []) as $sid => $st) {
                if (!in_array((int)$sid, $valid, true) || !isset($statuses[$st])) continue;
                $up->execute([(int)$sid, $date, $st, trim((string)($_POST['note'][$sid] ?? '')) ?: null]); $n++;
                if (ap_setting('notify_parent_absent') === '1' && in_array($st, ['alpa','terlambat'], true) && aq_notify_absent($pdo, (int)$sid, $date, $statuses[$st])) $notified++;
            }
            ap_go("absensi_qr.php?tab=rekap&class_id=$cid&date=$date", "Absensi $n siswa disimpan." . ($notified ? " $notified orang tua diberi notifikasi." : ''));
        }
        if ($action === 'notify_absent') {
            $cid = (int)$_POST['class_id']; $date = (string)$_POST['date']; $n = 0;
            $q = $pdo->prepare("SELECT a.student_id, a.status FROM attendance a JOIN students s ON s.id=a.student_id WHERE s.class_id=? AND a.attendance_date=? AND a.status IN ('alpa','izin','sakit','terlambat')"); $q->execute([$cid, $date]);
            foreach ($q->fetchAll() as $r) if (aq_notify_absent($pdo, (int)$r['student_id'], $date, $statuses[$r['status']] ?? $r['status'])) $n++;
            // Siswa yang belum tercatat sama sekali dianggap alpa.
            if (!empty($_POST['mark_missing'])) foreach (ap_students_in_class($pdo, $cid) as $s) {
                $c = $pdo->prepare('SELECT COUNT(*) FROM attendance WHERE student_id=? AND attendance_date=?'); $c->execute([$s['id'], $date]);
                if (!$c->fetchColumn()) { $pdo->prepare("INSERT INTO attendance (student_id, attendance_date, status, method) VALUES (?,?,'alpa','manual')")->execute([$s['id'], $date]); if (aq_notify_absent($pdo, (int)$s['id'], $date, 'Alpa (belum absen)')) $n++; }
            }
            ap_go("absensi_qr.php?tab=rekap&class_id=$cid&date=$date", "$n orang tua diberi notifikasi di aplikasi.");
        }
    } catch (Throwable $ex) {
        $error = $ex instanceof RuntimeException ? $ex->getMessage() : 'Gagal memproses: ' . $ex->getMessage();
    }
}

$classes = ap_classes($pdo);
$tabs = ['scan' => 'Pindai QR', 'rekap' => 'Rekap harian', 'bulanan' => 'Rekap bulanan'];
if ($isAdmin) $tabs['pengaturan'] = 'Pengaturan';
if (!isset($tabs[$tab])) $tab = 'scan';
$modeLabels = ['semua' => 'QR atau GPS (salah satu cukup)', 'qr' => 'QR/barcode saja', 'gps' => 'GPS + selfie saja', 'keduanya' => 'Wajib QR dan GPS'];

ap_page_start('Absensi QR & Rekap', 'ABSENSI', 'Mode sekolah: ' . $modeLabels[ap_setting('attendance_mode')] . ' · terlambat setelah ' . ap_setting('late_after'));
echo ap_alerts($success, $error);
echo ap_tabs($tabs, $tab, 'absensi_qr.php');

if ($tab === 'scan'): ?>
<section class="panel ap-scan-box"><div class="panel-heading"><div><h2>Pindai kartu <?=$mode === 'guru' ? 'pegawai' : strtolower(ap_term('siswa'))?></h2><p class="muted">Arahkan kamera ke QR kartu, atau pakai alat pemindai barcode USB/Bluetooth (ketik otomatis ke kolom di bawah). Bisa juga ketik NISN/NIP lalu Enter.</p></div></div>
<div class="ap-actions" style="margin-bottom:10px"><a class="btn tiny <?=$mode === 'siswa' ? 'primary' : ''?>" href="absensi_qr.php?mode=siswa"><?=e(ap_term('siswa'))?></a><a class="btn tiny <?=$mode === 'guru' ? 'primary' : ''?>" href="absensi_qr.php?mode=guru">Pegawai</a>
<label class="ap-pill"><input type="radio" name="kind" value="masuk" checked> Masuk</label><label class="ap-pill"><input type="radio" name="kind" value="pulang"> Pulang</label></div>
<video id="cam" playsinline muted hidden></video><div id="camFallback"></div>
<div class="ap-actions" style="margin:10px 0"><button type="button" class="btn primary" id="camBtn"><i class="fa-solid fa-camera"></i> Nyalakan kamera</button></div>
<form id="manual" class="ap-filter"><label>Kode / NISN / NIP<input id="code" autofocus autocomplete="off"></label><button class="btn">Catat</button></form>
<div class="ap-scan-log" id="log"></div></section>
<script>
(function(){
const csrf=<?=json_encode(csrf_token())?>, mode=<?=json_encode($mode)?>; let busy=false,last='',lastAt=0;
const log=(ok,msg)=>{const d=document.createElement('div');d.innerHTML='<span class="ap-pill '+(ok?'ok':'bad')+'">'+(ok?'✔':'✖')+'</span> '+new Date().toLocaleTimeString().slice(0,5)+' · ';d.append(msg);document.getElementById('log').prepend(d);if(navigator.vibrate)navigator.vibrate(ok?80:[60,60,60]);};
async function send(code){code=(code||'').trim();if(!code||busy)return;if(code===last&&Date.now()-lastAt<4000)return;busy=true;last=code;lastAt=Date.now();
 const fd=new FormData();fd.append('_csrf',csrf);fd.append('action','scan');fd.append('mode',mode);fd.append('code',code);fd.append('kind',document.querySelector('input[name=kind]:checked').value);
 try{const r=await fetch('absensi_qr.php?mode='+mode,{method:'POST',body:fd,headers:{'Accept':'application/json'}});const j=await r.json();log(j.ok,j.msg);}catch(e){log(false,'Koneksi gagal');}busy=false;}
document.getElementById('manual').addEventListener('submit',e=>{e.preventDefault();const c=document.getElementById('code');send(c.value);c.value='';c.focus();});
document.getElementById('camBtn').addEventListener('click',async()=>{
 if('BarcodeDetector' in window){try{const det=new BarcodeDetector({formats:['qr_code','code_128','code_39','ean_13']});const v=document.getElementById('cam');v.hidden=false;
  v.srcObject=await navigator.mediaDevices.getUserMedia({video:{facingMode:'environment'}});await v.play();
  const tick=async()=>{try{const c=await det.detect(v);if(c.length)await send(c[0].rawValue);}catch(e){}requestAnimationFrame(tick);};tick();return;}catch(e){}}
 // Cadangan untuk browser tanpa BarcodeDetector (iPhone/Firefox).
 const s=document.createElement('script');s.src='https://cdnjs.cloudflare.com/ajax/libs/html5-qrcode/2.3.8/html5-qrcode.min.js';
 s.onload=()=>{const el=document.getElementById('camFallback');el.id='camFallback';const q=new Html5Qrcode('camFallback');q.start({facingMode:'environment'},{fps:8,qrbox:220},t=>send(t)).catch(()=>log(false,'Kamera tidak bisa dibuka. Izinkan akses kamera (perlu HTTPS).'));};
 s.onerror=()=>log(false,'Pemindai kamera tidak tersedia di browser ini. Gunakan kolom kode.');document.body.appendChild(s);});
})();
</script>

<?php elseif ($tab === 'rekap'):
    $cid = (int)($_GET['class_id'] ?? 0); $date = (string)($_GET['date'] ?? date('Y-m-d'));
    $both = ap_setting('attendance_mode') === 'keduanya'; ?>
<form class="ap-filter" method="get"><input type="hidden" name="tab" value="rekap"><label><?=e(ap_term('kelas'))?><select name="class_id"><?=ap_options($classes, $cid, 'id', 'label', 'Pilih')?></select></label><label>Tanggal<input type="date" name="date" value="<?=e($date)?>"></label><button class="btn primary">Tampilkan</button></form>
<?php if ($cid):
    $q = $pdo->prepare("SELECT s.id, s.full_name, s.nisn, s.parent_phone, a.status, a.check_in, a.check_out, a.method, a.qr_at, a.check_in_photo, a.notes, a.sick_reason, a.parent_notified_at FROM students s LEFT JOIN attendance a ON a.student_id=s.id AND a.attendance_date=? WHERE s.class_id=? AND s.status='aktif' ORDER BY s.full_name");
    $q->execute([$date, $cid]); $rows = $q->fetchAll();
    $count = array_count_values(array_map(fn($r) => $r['status'] ?? 'belum', $rows)); ?>
<div class="ap-kpis"><?php foreach (array_merge($statuses, ['belum' => 'Belum tercatat']) as $k => $l): ?><div class="ap-kpi"><span><?=e($l)?></span><strong><?=(int)($count[$k] ?? 0)?></strong></div><?php endforeach; ?></div>
<section class="panel"><form method="post"><?=ap_csrf_field()?><input type="hidden" name="action" value="rekap_save"><input type="hidden" name="class_id" value="<?=$cid?>"><input type="hidden" name="date" value="<?=e($date)?>">
<div class="table-wrap"><table class="data-table ap-table-tight"><thead><tr><th>Nama</th><th>Masuk</th><th>Pulang</th><th>Cara</th><th>Status</th><th>Keterangan</th><th>Ortu</th></tr></thead><tbody>
<?php foreach ($rows as $r): $incomplete = $both && $r['status'] && in_array($r['status'], ['hadir','terlambat'], true) && (!$r['qr_at'] || !$r['check_in_photo']); ?>
<tr><td><?=e($r['full_name'])?><?php if ($incomplete): ?><br><span class="ap-pill warn">Belum lengkap (<?=!$r['qr_at'] ? 'QR' : 'GPS'?>)</span><?php endif; ?></td><td><?=e($r['check_in'] ? substr($r['check_in'], 0, 5) : '-')?></td><td><?=e($r['check_out'] ? substr($r['check_out'], 0, 5) : '-')?></td><td><?=e($r['method'] ?: ($r['check_in_photo'] ? 'gps' : '-'))?></td>
<td><select name="status[<?=(int)$r['id']?>]"><option value="">- belum -</option><?php foreach ($statuses as $k => $l): ?><option value="<?=$k?>" <?=$r['status'] === $k ? 'selected' : ''?>><?=$l?></option><?php endforeach; ?></select></td>
<td><input name="note[<?=(int)$r['id']?>]" value="<?=e($r['notes'] ?: $r['sick_reason'])?>"></td>
<td><?php if ($r['parent_notified_at']): ?><span class="ap-pill ok" title="<?=e($r['parent_notified_at'])?>">Terkirim</span><?php endif; ?><?php if ($r['parent_phone'] && in_array($r['status'], ['alpa','terlambat','izin','sakit', null], true)): ?> <a class="btn tiny" target="_blank" href="<?=e(ap_wa_link($r['parent_phone'], "Assalamu'alaikum. Kami informasikan " . $r['full_name'] . ' tercatat ' . ($statuses[$r['status']] ?? 'belum hadir') . ' pada ' . ap_date($date) . '. Mohon konfirmasi kepada wali kelas. Terima kasih.'))?>"><i class="fa-brands fa-whatsapp"></i></a><?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div><div class="form-actions" style="margin-top:12px"><button class="btn primary">Simpan absensi</button></div></form>
<form method="post" class="ap-actions" style="margin-top:10px"><?=ap_csrf_field()?><input type="hidden" name="action" value="notify_absent"><input type="hidden" name="class_id" value="<?=$cid?>"><input type="hidden" name="date" value="<?=e($date)?>"><label class="ap-pill"><input type="checkbox" name="mark_missing" value="1"> Tandai yang belum tercatat sebagai alpa</label><button class="btn">Kirim notifikasi ke orang tua</button></form></section>
<?php endif; ?>

<?php elseif ($tab === 'bulanan'):
    $cid = (int)($_GET['class_id'] ?? 0); $month = (string)($_GET['month'] ?? date('Y-m')); ?>
<form class="ap-filter" method="get"><input type="hidden" name="tab" value="bulanan"><label><?=e(ap_term('kelas'))?><select name="class_id"><?=ap_options($classes, $cid, 'id', 'label', 'Pilih')?></select></label><label>Bulan<input type="month" name="month" value="<?=e($month)?>"></label><button class="btn primary">Tampilkan</button>
<?php if ($cid): ?><a class="btn" href="laporan.php?tab=kehadiran&class_id=<?=$cid?>&month=<?=e($month)?>&export=1">Ekspor Excel</a><?php endif; ?></form>
<?php if ($cid):
    $q = $pdo->prepare("SELECT s.full_name, SUM(a.status='hadir') h, SUM(a.status='terlambat') t, SUM(a.status='izin') i, SUM(a.status='sakit') sk, SUM(a.status='alpa') al FROM students s LEFT JOIN attendance a ON a.student_id=s.id AND DATE_FORMAT(a.attendance_date,'%Y-%m')=? WHERE s.class_id=? AND s.status='aktif' GROUP BY s.id, s.full_name ORDER BY s.full_name");
    $q->execute([$month, $cid]); $rows = $q->fetchAll(); ?>
<section class="panel"><div class="table-wrap"><table class="data-table"><thead><tr><th>Nama</th><th>Hadir</th><th>Terlambat</th><th>Izin</th><th>Sakit</th><th>Alpa</th><th>% hadir</th></tr></thead><tbody>
<?php foreach ($rows as $r): $tot = $r['h'] + $r['t'] + $r['i'] + $r['sk'] + $r['al']; ?><tr><td><?=e($r['full_name'])?></td><td><?=(int)$r['h']?></td><td><?=(int)$r['t']?></td><td><?=(int)$r['i']?></td><td><?=(int)$r['sk']?></td><td><?=(int)$r['al'] >= 3 ? '<span class="ap-pill bad">' . (int)$r['al'] . '</span>' : (int)$r['al']?></td><td><?=$tot ? round(($r['h'] + $r['t']) / $tot * 100) . '%' : '-'?></td></tr><?php endforeach; ?>
</tbody></table></div></section>
<?php endif; ?>

<?php elseif ($tab === 'pengaturan'): ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Pengaturan absensi siswa</h2><p class="muted">QR = kartu pelajar dipindai petugas/guru. GPS = presensi selfie siswa dari HP (menu Presensi) dalam radius sekolah.</p></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="settings_save">
<label class="span-2">Mode absensi<select name="attendance_mode"><?php foreach ($modeLabels as $k => $l): ?><option value="<?=$k?>" <?=ap_setting('attendance_mode') === $k ? 'selected' : ''?>><?=$l?></option><?php endforeach; ?></select></label>
<label>Dianggap terlambat setelah<input type="time" name="late_after" value="<?=e(ap_setting('late_after'))?>"></label>
<label><span><input type="checkbox" name="notify_parent_absent" value="1" <?=ap_setting('notify_parent_absent') === '1' ? 'checked' : ''?>> Otomatis kirim notifikasi ke orang tua saat siswa alpa/terlambat</span></label>
<div class="form-actions"><button class="btn primary">Simpan</button></div></form>
<p class="muted">Kartu pelajar dicetak di menu Kesiswaan > Kartu siswa. Kartu pegawai di Kepegawaian > Data pegawai.</p></section>
<?php endif;
ap_page_end();
