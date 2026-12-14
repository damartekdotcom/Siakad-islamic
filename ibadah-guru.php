<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_role(IBADAH_TEACHER_ROLES);
require_feature_access('ibadah-guru');
ibadah_ensure_schema($pdo);

// Panel guru: laporan mutabaah dari siswa, rekap per kelas, detail per siswa, dan setoran hafalan.
$me = (int)current_user()['id'];
$isAdmin = has_role(['super_admin', 'admin_tu']);
$tab = in_array($_GET['tab'] ?? '', ['laporan', 'input', 'rekap', 'siswa', 'hafalan'], true) ? $_GET['tab'] : 'laporan';
$flash = $_SESSION['ibadah_guru_flash'] ?? null; unset($_SESSION['ibadah_guru_flash']);
$classes = $pdo->query('SELECT id, name, major FROM classes ORDER BY name, major')->fetchAll();
$classId = (int)($_GET['class_id'] ?? 0);

/* ---------------- Aksi ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $back = (string)($_POST['back'] ?? 'ibadah-guru.php');
    if (!preg_match('/^ibadah-guru\.php(\?[A-Za-z0-9_=&%.-]*)?$/', $back)) $back = 'ibadah-guru.php';
    try {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'report_review') {
            $r = ibadah_report_find($pdo, (int)($_POST['id'] ?? 0));
            if (!$r || !ibadah_can_open_report($r)) throw new RuntimeException('Laporan tidak ditemukan.');
            $note = mb_substr(trim((string)($_POST['teacher_note'] ?? '')), 0, 1000);
            $pdo->prepare("UPDATE ibadah_reports SET status='dilihat', teacher_note=?, reviewed_at=NOW() WHERE id=?")->execute([$note ?: null, $r['id']]);
            $su = $pdo->prepare('SELECT user_id FROM students WHERE id=?'); $su->execute([$r['student_id']]);
            if ($uid = (int)$su->fetchColumn()) notify_admin($pdo, 'Mutabaah sudah diperiksa', 'Laporan ' . ibadah_period_label($r['period_start'], $r['period_end']) . ' sudah dilihat guru.' . ($note ? ' Catatan: ' . $note : ''), 'ibadah', $uid);
            $_SESSION['ibadah_guru_flash'] = ['success', 'Laporan ditandai sudah dilihat.'];
        } elseif ($action === 'hafalan_verify') {
            $id = (int)($_POST['id'] ?? 0);
            $decision = ($_POST['decision'] ?? '') === 'tolak' ? 'ditolak' : 'diterima';
            $lancar = in_array($_POST['kelancaran'] ?? '', ['lancar', 'cukup', 'mengulang'], true) ? $_POST['kelancaran'] : null;
            $pdo->prepare('UPDATE hafalan_records SET status=?, kelancaran=COALESCE(?,kelancaran), verified_by=?, verified_at=NOW() WHERE id=?')->execute([$decision, $lancar, $me, $id]);
            $_SESSION['ibadah_guru_flash'] = ['success', 'Setoran ' . $decision . '.'];
        } elseif ($action === 'hafalan_add') {
            $sid = (int)($_POST['student_id'] ?? 0);
            $chk = $pdo->prepare('SELECT id FROM students WHERE id=?'); $chk->execute([$sid]);
            if (!$chk->fetchColumn()) throw new RuntimeException('Pilih siswa.');
            $h = hafalan_input($_POST);
            $pdo->prepare("INSERT INTO hafalan_records (student_id,record_date,jenis,surah_no,ayat_from,ayat_to,juz,page_from,page_to,kelancaran,note,status,created_by,verified_by,verified_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,'diterima',?,?,NOW())")
                ->execute([$sid, $h['record_date'], $h['jenis'], $h['surah_no'], $h['ayat_from'], $h['ayat_to'], $h['juz'], $h['page_from'], $h['page_to'], $h['kelancaran'], $h['note'], $me, $me]);
            $_SESSION['ibadah_guru_flash'] = ['success', 'Setoran hafalan dicatat.'];
        } elseif ($action === 'hafalan_update') {
            $id = (int)($_POST['id'] ?? 0);
            $chk = $pdo->prepare('SELECT id FROM hafalan_records WHERE id=?'); $chk->execute([$id]);
            if (!$chk->fetchColumn()) throw new RuntimeException('Setoran tidak ditemukan.');
            $sid = (int)($_POST['student_id'] ?? 0);
            $chk = $pdo->prepare('SELECT id FROM students WHERE id=?'); $chk->execute([$sid]);
            if (!$chk->fetchColumn()) throw new RuntimeException('Pilih siswa.');
            $h = hafalan_input($_POST);
            $status = in_array($_POST['status'] ?? '', ['menunggu', 'diterima', 'ditolak'], true) ? $_POST['status'] : 'diterima';
            $pdo->prepare('UPDATE hafalan_records SET student_id=?,record_date=?,jenis=?,surah_no=?,ayat_from=?,ayat_to=?,juz=?,page_from=?,page_to=?,kelancaran=?,note=?,status=?,verified_by=IF(?=\'menunggu\',NULL,?),verified_at=IF(?=\'menunggu\',NULL,NOW()) WHERE id=?')
                ->execute([$sid, $h['record_date'], $h['jenis'], $h['surah_no'], $h['ayat_from'], $h['ayat_to'], $h['juz'], $h['page_from'], $h['page_to'], $h['kelancaran'], $h['note'], $status, $status, $me, $status, $id]);
            $_SESSION['ibadah_guru_flash'] = ['success', 'Setoran hafalan diperbarui.'];
        } elseif ($action === 'hafalan_delete') {
            $pdo->prepare('DELETE FROM hafalan_records WHERE id=?')->execute([(int)($_POST['id'] ?? 0)]);
            $_SESSION['ibadah_guru_flash'] = ['success', 'Setoran dihapus.'];
        } elseif ($action === 'mutabaah_save' || $action === 'mutabaah_delete') {
            $sid = (int)($_POST['student_id'] ?? 0);
            $chk = $pdo->prepare('SELECT id FROM students WHERE id=?'); $chk->execute([$sid]);
            if (!$chk->fetchColumn()) throw new RuntimeException('Pilih siswa.');
            $date = (string)($_POST['log_date'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date) || $date > date('Y-m-d')) throw new RuntimeException('Tanggal tidak valid (tidak boleh melewati hari ini).');
            if ($action === 'mutabaah_save') {
                ibadah_store_day($pdo, $sid, $date, ibadah_day_from_form($pdo, $sid, $date, $_POST));
                $_SESSION['ibadah_guru_flash'] = ['success', 'Mutabaah tanggal ' . date('d/m/Y', strtotime($date)) . ' disimpan.'];
            } else {
                $pdo->prepare('DELETE FROM ibadah_daily WHERE student_id=? AND log_date=?')->execute([$sid, $date]);
                $_SESSION['ibadah_guru_flash'] = ['success', 'Mutabaah tanggal ' . date('d/m/Y', strtotime($date)) . ' dihapus.'];
            }
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        $_SESSION['ibadah_guru_flash'] = ['danger', $e->getMessage()];
    }
    redirect($back);
}

$pageTitle = 'Mutabaah & Hafalan';
$extraCss = ['assets/css/ibadah.css'];
require __DIR__ . '/views/header.php';
$csrf = '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
$self = e($_SERVER['REQUEST_URI'] ? 'ibadah-guru.php' . (($q = (string)parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_QUERY)) !== '' ? '?' . $q : '') : 'ibadah-guru.php');
$classSelect = function (int $selected, bool $all = true, bool $autoSubmit = false) use ($classes) {
    $h = '<select name="class_id"' . ($autoSubmit ? ' onchange="this.form.submit()"' : '') . '>' . ($all ? '<option value="0">Semua kelas</option>' : '<option value="0">Pilih kelas</option>');
    foreach ($classes as $c) $h .= '<option value="' . (int)$c['id'] . '"' . ((int)$c['id'] === $selected ? ' selected' : '') . '>' . e($c['name'] . ($c['major'] ? ' — ' . $c['major'] : '')) . '</option>';
    return $h . '</select>';
};
$from = ibadah_date_param('from', date('Y-m-01'));
$to = ibadah_date_param('to', date('Y-m-d'));
if ($from > $to) [$from, $to] = [$to, $from];
?>
<section class="welcome-row"><div><p class="eyebrow">KEISLAMAN</p><h1>Mutabaah Yaumiyah &amp; Hafalan</h1><p class="muted">Laporan ibadah harian yang dikirim siswa, rekap per kelas, dan setoran hafalan Al-Qur'an.</p></div></section>
<?php if ($flash): ?><div class="alert <?=e($flash[0])?>"><?=e($flash[1])?></div><?php endif; ?>
<nav class="ib-admin-tabs"><?php foreach (['laporan' => 'Laporan masuk', 'input' => 'Input mutabaah', 'rekap' => 'Rekap kelas', 'siswa' => 'Per siswa', 'hafalan' => 'Hafalan'] as $k => $label): ?><a class="<?=$tab === $k ? 'on' : ''?>" href="ibadah-guru.php?tab=<?=$k?>"><?=$label?></a><?php endforeach; ?></nav>

<?php if ($tab === 'laporan' && !empty($_GET['id'])):
    $r = ibadah_report_find($pdo, (int)$_GET['id']);
    if (!$r || !ibadah_can_open_report($r)): ?><div class="alert danger">Laporan tidak ditemukan.</div><?php else:
    $days = ibadah_days($pdo, (int)$r['student_id'], $r['period_start'], $r['period_end']); ?>
<section class="panel"><div class="panel-heading"><div><h2><?=e($r['full_name'])?> · <?=e($r['class_name'] ?? '-')?></h2><p class="muted">Periode <?=e(ibadah_period_label($r['period_start'], $r['period_end']))?> · dikirim <?=e(date('d/m/Y H:i', strtotime($r['submitted_at'])))?> ke <?=e($r['teacher_name'] ?? '-')?></p></div>
<a class="btn" target="_blank" href="ibadah-print.php?type=report&id=<?=(int)$r['id']?>"><i class="fa-solid fa-print"></i> Cetak</a></div>
<?=ibadah_stats_kv($r['summary'] ?: ibadah_stats($days))?>
<?php if ($r['student_note']): ?><p><strong>Catatan siswa:</strong> <?=e($r['student_note'])?></p><?php endif; ?>
<div class="table-wrap"><?=ibadah_daily_table($days)?></div>
<form method="post" class="data-form" style="margin-top:14px"><?=$csrf?><input type="hidden" name="action" value="report_review"><input type="hidden" name="id" value="<?=(int)$r['id']?>"><input type="hidden" name="back" value="ibadah-guru.php?tab=laporan&id=<?=(int)$r['id']?>">
<label class="span-2">Catatan guru untuk siswa<textarea name="teacher_note" rows="3" maxlength="1000"><?=e($r['teacher_note'] ?? '')?></textarea></label>
<div class="form-actions"><button class="btn primary"><i class="fa-solid fa-check"></i> Simpan &amp; tandai sudah dilihat</button></div></form></section>
<?php endif;
elseif ($tab === 'laporan'):
    $status = in_array($_GET['status'] ?? '', ['dikirim', 'dilihat'], true) ? $_GET['status'] : '';
    $mine = $isAdmin ? !empty($_GET['mine']) : true;
    $where = []; $args = [];
    if ($mine) { $where[] = 'r.teacher_user_id=?'; $args[] = $me; }
    if ($status) { $where[] = 'r.status=?'; $args[] = $status; }
    if ($classId) { $where[] = 's.class_id=?'; $args[] = $classId; }
    $st = $pdo->prepare('SELECT r.*, s.full_name, c.name AS class_name, u.name AS teacher_name FROM ibadah_reports r JOIN students s ON s.id=r.student_id LEFT JOIN classes c ON c.id=s.class_id LEFT JOIN users u ON u.id=r.teacher_user_id' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY r.status=\'dikirim\' DESC, r.submitted_at DESC LIMIT 300');
    $st->execute($args); $rows = $st->fetchAll(); ?>
<section class="panel"><form class="ib-filter"><input type="hidden" name="tab" value="laporan">
<label>Status<select name="status"><option value="">Semua</option><option value="dikirim" <?=$status === 'dikirim' ? 'selected' : ''?>>Belum dilihat</option><option value="dilihat" <?=$status === 'dilihat' ? 'selected' : ''?>>Sudah dilihat</option></select></label>
<label>Kelas<?=$classSelect($classId)?></label>
<?php if ($isAdmin): ?><label style="flex-direction:row;align-items:center;gap:6px"><input type="checkbox" name="mine" value="1" style="width:auto;min-width:0" <?=$mine ? 'checked' : ''?>> Hanya untuk saya</label><?php endif; ?>
<button class="btn primary">Tampilkan</button></form>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Dikirim</th><th>Siswa</th><th>Kelas</th><th>Periode</th><th>Shalat wajib</th><th>Kelengkapan</th><th>Guru</th><th>Status</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $r): $s = json_decode((string)$r['summary'], true) ?: []; ?>
<tr><td><?=e(date('d/m/Y H:i', strtotime($r['submitted_at'])))?></td><td><strong><?=e($r['full_name'])?></strong></td><td><?=e($r['class_name'] ?? '-')?></td><td><?=e(ibadah_period_label($r['period_start'], $r['period_end']))?></td>
<td><?=(int)($s['shalat_done'] ?? 0)?>/<?=(int)($s['shalat_total'] ?? 0)?></td><td><?=(int)($s['score_pct'] ?? 0)?>%</td><td><?=e($r['teacher_name'] ?? '-')?></td>
<td><span class="ib-status s-<?=e($r['status'])?>"><?=$r['status'] === 'dikirim' ? 'Belum dilihat' : 'Sudah dilihat'?></span></td>
<td style="white-space:nowrap"><a class="btn" href="ibadah-guru.php?tab=laporan&id=<?=(int)$r['id']?>">Buka</a> <a class="btn" target="_blank" href="ibadah-print.php?type=report&id=<?=(int)$r['id']?>"><i class="fa-solid fa-print"></i></a></td></tr>
<?php endforeach; if (!$rows): ?><tr><td colspan="9" class="muted">Belum ada laporan.</td></tr><?php endif; ?>
</tbody></table></div></section>

<?php elseif ($tab === 'input'):
    $students = $classId ? ibadah_class_students($pdo, $classId) : [];
    $studentId = (int)($_GET['student_id'] ?? 0);
    if (!in_array($studentId, array_map(fn($s) => (int)$s['id'], $students), true)) $studentId = 0;
    $date = ibadah_date_param('d', date('Y-m-d'));
    if ($date > date('Y-m-d')) $date = date('Y-m-d');
    $baseQuery = ['tab' => 'input', 'class_id' => $classId, 'student_id' => $studentId, 'from' => $from, 'to' => $to];
    $backUrl = 'ibadah-guru.php?' . http_build_query($baseQuery + ['d' => $date]); ?>
<section class="panel"><div class="panel-heading"><div><h2>Input mutabaah yaumiyah</h2><p class="muted">Pilih kelas, lalu siswa dan tanggal. Guru dapat menambah, mengubah, atau menghapus catatan ibadah harian siswa.</p></div></div>
<form class="ib-filter"><input type="hidden" name="tab" value="input">
<label>Kelas<?=$classSelect($classId, false, true)?></label>
<label>Siswa<select name="student_id" onchange="this.form.submit()" <?=$classId ? '' : 'disabled'?>><option value="0"><?=$classId ? 'Pilih siswa' : 'Pilih kelas dahulu'?></option><?php foreach ($students as $stu): ?><option value="<?=(int)$stu['id']?>" <?=(int)$stu['id'] === $studentId ? 'selected' : ''?>><?=e($stu['full_name'] . ($stu['nisn'] ? ' — ' . $stu['nisn'] : ''))?></option><?php endforeach; ?></select></label>
<label>Tanggal<input type="date" name="d" value="<?=e($date)?>" max="<?=e(date('Y-m-d'))?>"></label>
<input type="hidden" name="from" value="<?=e($from)?>"><input type="hidden" name="to" value="<?=e($to)?>">
<button class="btn primary">Tampilkan</button></form>
<?php if ($classId && !$students): ?><div class="alert danger">Tidak ada siswa aktif di kelas ini.</div><?php endif; ?>
</section>
<?php if ($studentId):
    $stuName = '';
    foreach ($students as $stu) if ((int)$stu['id'] === $studentId) $stuName = $stu['full_name'];
    $day = ibadah_day($pdo, $studentId, $date);
    $exists = $pdo->prepare('SELECT 1 FROM ibadah_daily WHERE student_id=? AND log_date=?'); $exists->execute([$studentId, $date]); $exists = (bool)$exists->fetchColumn();
    $items = ibadah_custom_items($pdo, $studentId);
    $numLabels = ['dhuha' => 'Dhuha (rakaat)', 'tahajud' => 'Tahajud (rakaat)', 'witir' => 'Witir (rakaat)', 'tilawah_pages' => 'Tilawah (halaman)', 'dzikir_count' => 'Dzikir (hitungan)', 'sedekah' => 'Sedekah (kali)', 'shalawat' => 'Shalawat (kali)', 'kajian_online' => 'Kajian online (kali)', 'kajian_offline' => 'Kajian offline (kali)'];
    $boolLabels = ['puasa' => 'Puasa sunnah', 'dzikir_pagi' => 'Dzikir pagi', 'dzikir_petang' => 'Dzikir petang']; ?>
<section class="panel"><div class="panel-heading"><div><h2><?=e($stuName)?> · <?=e(id_date_long($date))?></h2><p class="muted"><?=$exists ? 'Catatan sudah ada — ubah lalu simpan, atau hapus.' : 'Belum ada catatan pada tanggal ini — isi lalu simpan untuk menambah.'?></p></div></div>
<form method="post" class="data-form"><?=$csrf?><input type="hidden" name="action" value="mutabaah_save"><input type="hidden" name="student_id" value="<?=$studentId?>"><input type="hidden" name="log_date" value="<?=e($date)?>"><input type="hidden" name="back" value="<?=e($backUrl)?>">
<div class="span-2 table-wrap"><table class="data-table"><thead><tr><th>Shalat wajib</th><th>Dikerjakan</th><th>Tepat waktu</th><th>Cara</th><th>Qabliyah</th><th>Ba'diyah</th></tr></thead><tbody>
<?php foreach (IBADAH_PRAYERS as $pk => $pl): $p = $day['shalat'][$pk] ?? []; ?>
<tr><td><strong><?=e($pl)?></strong></td>
<td><input type="checkbox" name="shalat[<?=$pk?>][done]" value="1" style="width:auto;min-width:0" <?=!empty($p['done']) ? 'checked' : ''?>></td>
<td><input type="checkbox" name="shalat[<?=$pk?>][ontime]" value="1" style="width:auto;min-width:0" <?=!empty($p['ontime']) ? 'checked' : ''?>></td>
<td><select name="shalat[<?=$pk?>][method]"><?php foreach (IBADAH_METHODS as $mk => $ml): ?><option value="<?=$mk?>" <?=($p['method'] ?? 'sendiri') === $mk ? 'selected' : ''?>><?=e($ml)?></option><?php endforeach; ?></select></td>
<?php foreach (['qabliyah', 'badiyah'] as $slot): ?><td><?php if (in_array($slot, IBADAH_RAWATIB[$pk], true)): ?><input type="checkbox" name="shalat[<?=$pk?>][<?=$slot?>]" value="1" style="width:auto;min-width:0" <?=!empty($p[$slot]) ? 'checked' : ''?>><?php else: ?><span class="muted">–</span><?php endif; ?></td><?php endforeach; ?></tr>
<?php endforeach; ?></tbody></table></div>
<?php foreach ($numLabels as $k => $label): ?><label><?=e($label)?><input type="number" name="<?=$k?>" min="0" max="<?=IBADAH_NUMERIC[$k]?>" value="<?=(int)$day[$k]?>"></label><?php endforeach; ?>
<label>Posisi tilawah<input name="tilawah_position" maxlength="120" value="<?=e($day['tilawah_position'] ?? '')?>" placeholder="Contoh: Al-Baqarah 120"></label>
<label>Jenis puasa<input name="puasa_jenis" maxlength="60" value="<?=e($day['puasa_jenis'] ?? '')?>" placeholder="Contoh: Senin-Kamis"></label>
<div class="span-2" style="display:flex;gap:18px;flex-wrap:wrap"><?php foreach ($boolLabels as $k => $label): ?><label style="display:flex;flex-direction:row;align-items:center;gap:6px"><input type="checkbox" name="<?=$k?>" value="1" style="width:auto;min-width:0" <?=$day[$k] ? 'checked' : ''?>> <?=e($label)?></label><?php endforeach; ?></div>
<?php if ($items): ?><div class="span-2"><strong>Amalan lain siswa</strong><div style="display:flex;gap:18px;flex-wrap:wrap;margin-top:6px"><?php foreach ($items as $it): ?><label style="display:flex;flex-direction:row;align-items:center;gap:6px"><input type="checkbox" name="amalan_lain[]" value="<?=(int)$it['id']?>" style="width:auto;min-width:0" <?=in_array((int)$it['id'], $day['amalan_lain'], true) ? 'checked' : ''?>> <?=e($it['name'])?></label><?php endforeach; ?></div></div><?php endif; ?>
<div class="form-actions"><button class="btn primary"><i class="fa-solid fa-floppy-disk"></i> <?=$exists ? 'Simpan perubahan' : 'Tambah catatan'?></button></div></form>
<?php if ($exists): ?><form method="post" style="margin-top:10px" onsubmit="return confirm('Hapus catatan mutabaah tanggal ini?')"><?=$csrf?><input type="hidden" name="action" value="mutabaah_delete"><input type="hidden" name="student_id" value="<?=$studentId?>"><input type="hidden" name="log_date" value="<?=e($date)?>"><input type="hidden" name="back" value="<?=e($backUrl)?>"><button class="btn danger-btn"><i class="fa-solid fa-trash"></i> Hapus catatan tanggal ini</button></form><?php endif; ?>
</section>
<?php
    $list = $pdo->prepare('SELECT * FROM ibadah_daily WHERE student_id=? AND log_date BETWEEN ? AND ? ORDER BY log_date DESC');
    $list->execute([$studentId, $from, $to]); $list = array_map('ibadah_decode_row', $list->fetchAll()); ?>
<section class="panel"><form class="ib-filter"><?php foreach (['tab' => 'input', 'class_id' => $classId, 'student_id' => $studentId, 'd' => $date] as $k => $v): ?><input type="hidden" name="<?=$k?>" value="<?=e((string)$v)?>"><?php endforeach; ?>
<label>Dari<input type="date" name="from" value="<?=e($from)?>"></label><label>Sampai<input type="date" name="to" value="<?=e($to)?>"></label><button class="btn primary">Tampilkan riwayat</button></form>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Tanggal</th><th>Shalat wajib</th><th>Rawatib</th><th>Dhuha</th><th>Tahajud</th><th>Tilawah</th><th>Dzikir</th><th>Sedekah</th><th>Puasa</th><th>Aksi</th></tr></thead><tbody>
<?php foreach ($list as $r): ?><tr><td><?=e(id_day_short($r['log_date']) . ', ' . date('d/m/Y', strtotime($r['log_date'])))?></td><td><?=ibadah_shalat_done($r)?>/5</td><td><?=ibadah_rawatib_done($r)?>/8</td><td><?=$r['dhuha']?></td><td><?=$r['tahajud']?></td><td><?=$r['tilawah_pages']?></td><td><?=$r['dzikir_count']?></td><td><?=$r['sedekah']?></td><td><?=$r['puasa'] ? '✓' : '–'?></td>
<td style="white-space:nowrap"><a class="btn" href="ibadah-guru.php?<?=e(http_build_query($baseQuery + ['d' => $r['log_date']]))?>"><i class="fa-solid fa-pen"></i> Edit</a>
<form method="post" style="display:inline" onsubmit="return confirm('Hapus catatan mutabaah tanggal ini?')"><?=$csrf?><input type="hidden" name="action" value="mutabaah_delete"><input type="hidden" name="student_id" value="<?=$studentId?>"><input type="hidden" name="log_date" value="<?=e($r['log_date'])?>"><input type="hidden" name="back" value="<?=e($backUrl)?>"><button class="btn danger-btn"><i class="fa-solid fa-trash"></i></button></form></td></tr>
<?php endforeach; if (!$list): ?><tr><td colspan="10" class="muted">Belum ada catatan pada periode ini.</td></tr><?php endif; ?></tbody></table></div></section>
<?php endif; ?>

<?php elseif ($tab === 'rekap'):
    $students = ibadah_class_students($pdo, $classId); ?>
<section class="panel"><form class="ib-filter"><input type="hidden" name="tab" value="rekap">
<label>Kelas<?=$classSelect($classId)?></label><label>Dari<input type="date" name="from" value="<?=e($from)?>"></label><label>Sampai<input type="date" name="to" value="<?=e($to)?>"></label>
<button class="btn primary">Tampilkan</button>
<a class="btn" target="_blank" href="ibadah-print.php?<?=e(http_build_query(['type' => 'rekap', 'class_id' => $classId, 'from' => $from, 'to' => $to]))?>"><i class="fa-solid fa-print"></i> Cetak rekap</a>
<a class="btn" target="_blank" href="ibadah-print.php?<?=e(http_build_query(['type' => 'semua', 'class_id' => $classId, 'from' => $from, 'to' => $to]))?>"><i class="fa-solid fa-print"></i> Cetak detail semua siswa</a></form>
<?php if ((strtotime($to) - strtotime($from)) / 86400 > 92): ?><div class="alert danger">Periode maksimal 3 bulan.</div><?php else: ?>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Siswa</th><th>Kelas</th><th>Shalat wajib</th><th>Tepat waktu</th><th>Rawatib</th><th>Dhuha</th><th>Tahajud</th><th>Puasa</th><th>Tilawah</th><th>Dzikir</th><th>Sedekah</th><th>Shalawat</th><th>Kajian</th><th>Hari tercatat</th><th>Kelengkapan</th><th></th></tr></thead><tbody>
<?php foreach ($students as $stu): $s = ibadah_stats(ibadah_days($pdo, (int)$stu['id'], $from, $to)); ?>
<tr><td><strong><?=e($stu['full_name'])?></strong></td><td><?=e($stu['class_name'] ?? '-')?></td><td><?=$s['shalat_done']?>/<?=$s['shalat_total']?></td><td><?=$s['ontime_pct']?>%</td><td><?=$s['rawatib']?></td><td><?=$s['dhuha']?></td><td><?=$s['tahajud']?></td><td><?=$s['puasa']?></td><td><?=$s['tilawah_pages']?></td><td><?=$s['dzikir_days']?></td><td><?=$s['sedekah']?></td><td><?=$s['shalawat']?></td><td><?=$s['kajian']?></td><td><?=$s['filled_days']?>/<?=$s['days']?></td><td><strong><?=$s['score_pct']?>%</strong></td>
<td><a class="btn" href="ibadah-guru.php?<?=e(http_build_query(['tab' => 'siswa', 'student_id' => $stu['id'], 'from' => $from, 'to' => $to]))?>">Detail</a></td></tr>
<?php endforeach; if (!$students): ?><tr><td colspan="16" class="muted">Tidak ada siswa aktif di kelas ini.</td></tr><?php endif; ?>
</tbody></table></div><?php endif; ?></section>

<?php elseif ($tab === 'siswa'):
    $studentId = (int)($_GET['student_id'] ?? 0);
    $all = ibadah_class_students($pdo, 0); ?>
<section class="panel"><form class="ib-filter"><input type="hidden" name="tab" value="siswa">
<label>Siswa<select name="student_id" required><option value="">Pilih siswa</option><?php foreach ($all as $stu): ?><option value="<?=(int)$stu['id']?>" <?=(int)$stu['id'] === $studentId ? 'selected' : ''?>><?=e($stu['full_name'] . ' — ' . ($stu['class_name'] ?? '-'))?></option><?php endforeach; ?></select></label>
<label>Dari<input type="date" name="from" value="<?=e($from)?>"></label><label>Sampai<input type="date" name="to" value="<?=e($to)?>"></label><button class="btn primary">Tampilkan</button>
<?php if ($studentId): ?><a class="btn" target="_blank" href="ibadah-print.php?<?=e(http_build_query(['type' => 'siswa', 'student_id' => $studentId, 'from' => $from, 'to' => $to]))?>"><i class="fa-solid fa-print"></i> Cetak</a><?php endif; ?></form>
<?php if ($studentId && (strtotime($to) - strtotime($from)) / 86400 <= 92): $days = ibadah_days($pdo, $studentId, $from, $to); $prog = hafalan_progress($pdo, $studentId); ?>
<?=ibadah_stats_kv(ibadah_stats($days))?>
<p class="muted"><strong>Hafalan:</strong> <?=$prog['last'] ? e(hafalan_label($prog['last'])) . ' · Juz ' . (int)$prog['last']['juz'] . ' · Halaman ' . (int)$prog['last']['page_to'] . ' · total ' . $prog['pages'] . ' halaman (≈ ' . e((string)$prog['juz_equiv']) . ' juz)' : 'belum ada setoran diterima'?></p>
<div class="table-wrap"><?=ibadah_daily_table($days)?></div>
<?php elseif ($studentId): ?><div class="alert danger">Periode maksimal 3 bulan.</div><?php endif; ?></section>

<?php else:
    $students = ibadah_class_students($pdo, $classId);
    $pending = $pdo->prepare("SELECT h.*, s.full_name, c.name AS class_name FROM hafalan_records h JOIN students s ON s.id=h.student_id LEFT JOIN classes c ON c.id=s.class_id WHERE h.status='menunggu'" . ($classId ? ' AND s.class_id=?' : '') . ' ORDER BY h.record_date, h.id LIMIT 200');
    $pending->execute($classId ? [$classId] : []); $pending = $pending->fetchAll();
    $hafalanBack = 'ibadah-guru.php?' . http_build_query(['tab' => 'hafalan', 'class_id' => $classId]);
    $edit = null;
    if (!empty($_GET['edit'])) {
        $st = $pdo->prepare('SELECT * FROM hafalan_records WHERE id=?'); $st->execute([(int)$_GET['edit']]); $edit = $st->fetch() ?: null;
        if (!$edit) echo '<div class="alert danger">Setoran yang akan diedit tidak ditemukan.</div>';
    }
    // Siswa pada setoran yang diedit tetap tersedia walau tidak berada di kelas yang sedang dipilih.
    $formStudents = $students;
    if ($edit && !in_array((int)$edit['student_id'], array_map(fn($s) => (int)$s['id'], $students), true)) {
        $st = $pdo->prepare('SELECT s.id, s.full_name, s.nisn, s.user_id, c.name AS class_name FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.id=?'); $st->execute([(int)$edit['student_id']]);
        if ($row = $st->fetch()) $formStudents[] = $row;
    }
    $v = fn(string $k, $default = '') => $edit[$k] ?? $default; ?>
<section class="panel"><form class="ib-filter"><input type="hidden" name="tab" value="hafalan"><label>Kelas<?=$classSelect($classId, true, true)?></label><button class="btn primary">Tampilkan</button>
<a class="btn" target="_blank" href="ibadah-print.php?type=hafalan&class_id=<?=$classId?>"><i class="fa-solid fa-print"></i> Cetak progres hafalan</a></form>
<div class="panel-heading"><div><h2><?=$edit ? 'Edit setoran' : 'Catat setoran'?></h2><p class="muted"><?=$edit ? 'Ubah data setoran lalu simpan.' : 'Setoran yang dicatat guru langsung berstatus diterima.'?> Halaman &amp; juz terisi otomatis dari surah dan ayat, dan bisa diubah.</p></div><?php if ($edit): ?><a class="btn" href="<?=e($hafalanBack)?>">Batal edit</a><?php endif; ?></div>
<form method="post" class="data-form" id="ibHafalanForm"><?=$csrf?><input type="hidden" name="action" value="<?=$edit ? 'hafalan_update' : 'hafalan_add'?>"><?php if ($edit): ?><input type="hidden" name="id" value="<?=(int)$edit['id']?>"><?php endif; ?><input type="hidden" name="back" value="<?=e($hafalanBack)?>">
<label>Siswa<select name="student_id" required><option value="">Pilih siswa</option><?php foreach ($formStudents as $stu): ?><option value="<?=(int)$stu['id']?>" <?=(int)$stu['id'] === (int)$v('student_id', 0) ? 'selected' : ''?>><?=e($stu['full_name'] . ' — ' . ($stu['class_name'] ?? '-'))?></option><?php endforeach; ?></select></label>
<label>Tanggal<input type="date" name="record_date" value="<?=e($v('record_date', date('Y-m-d')))?>" max="<?=e(date('Y-m-d'))?>"></label>
<label>Jenis<select name="jenis"><option value="ziyadah">Ziyadah (hafalan baru)</option><option value="murajaah" <?=$v('jenis') === 'murajaah' ? 'selected' : ''?>>Murajaah</option></select></label>
<label>Surah<select name="surah_no" required data-surah><option value="">Pilih surah</option><?php foreach (quran_surahs() as $no => [$n, $cnt]): ?><option value="<?=$no?>" <?=$no === (int)$v('surah_no', 0) ? 'selected' : ''?>><?=$no?>. <?=e($n)?> (<?=$cnt?> ayat)</option><?php endforeach; ?></select></label>
<label>Dari ayat<input type="number" name="ayat_from" min="1" value="<?=(int)$v('ayat_from', 1)?>" required data-ayat-from></label><label>Sampai ayat<input type="number" name="ayat_to" min="1" value="<?=$edit ? (int)$edit['ayat_to'] : ''?>" required data-ayat-to></label>
<label>Halaman<input type="number" name="page_to" min="1" max="604" value="<?=$edit ? (int)$edit['page_to'] : ''?>" data-page></label><label>Juz<input type="number" name="juz" min="1" max="30" value="<?=$edit ? (int)$edit['juz'] : ''?>" data-juz></label>
<label>Kelancaran<select name="kelancaran"><?php foreach (['lancar' => 'Lancar', 'cukup' => 'Cukup', 'mengulang' => 'Mengulang'] as $lk => $ll): ?><option value="<?=$lk?>" <?=$v('kelancaran') === $lk ? 'selected' : ''?>><?=$ll?></option><?php endforeach; ?></select></label>
<?php if ($edit): ?><label>Status<select name="status"><?php foreach (['diterima' => 'Diterima', 'menunggu' => 'Menunggu diperiksa', 'ditolak' => 'Ditolak'] as $sk => $sl): ?><option value="<?=$sk?>" <?=$edit['status'] === $sk ? 'selected' : ''?>><?=$sl?></option><?php endforeach; ?></select></label><?php endif; ?>
<label class="span-2">Catatan<input name="note" maxlength="255" value="<?=e($v('note'))?>"></label><div class="form-actions"><button class="btn primary"><?=$edit ? 'Simpan perubahan' : 'Simpan setoran'?></button></div></form></section>

<section class="panel"><div class="panel-heading"><div><h2>Menunggu diperiksa (<?=count($pending)?>)</h2><p class="muted">Setoran yang diajukan siswa dari aplikasi.</p></div></div>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Tanggal</th><th>Siswa</th><th>Setoran</th><th>Juz / Hal.</th><th>Catatan</th><th>Periksa</th></tr></thead><tbody>
<?php foreach ($pending as $h): ?><tr><td><?=e(date('d/m/Y', strtotime($h['record_date'])))?></td><td><strong><?=e($h['full_name'])?></strong><br><small class="muted"><?=e($h['class_name'] ?? '-')?></small></td><td><?=e(ucfirst($h['jenis']) . ': ' . hafalan_label($h))?></td><td><?=(int)$h['juz']?> / <?=(int)$h['page_from']?>–<?=(int)$h['page_to']?></td><td><?=e($h['note'] ?? '')?></td>
<td><form method="post" style="display:flex;gap:6px;flex-wrap:wrap"><?=$csrf?><input type="hidden" name="action" value="hafalan_verify"><input type="hidden" name="id" value="<?=(int)$h['id']?>"><input type="hidden" name="back" value="<?=$self?>"><select name="kelancaran"><option value="lancar">Lancar</option><option value="cukup">Cukup</option><option value="mengulang">Mengulang</option></select><button class="btn primary" name="decision" value="terima">Terima</button><button class="btn" name="decision" value="tolak">Tolak</button></form></td></tr>
<?php endforeach; if (!$pending): ?><tr><td colspan="6" class="muted">Tidak ada setoran yang menunggu.</td></tr><?php endif; ?></tbody></table></div></section>

<?php
    $hist = $pdo->prepare("SELECT h.*, s.full_name, c.name AS class_name FROM hafalan_records h JOIN students s ON s.id=h.student_id LEFT JOIN classes c ON c.id=s.class_id" . ($classId ? ' WHERE s.class_id=?' : '') . ' ORDER BY h.record_date DESC, h.id DESC LIMIT 300');
    $hist->execute($classId ? [$classId] : []); $hist = $hist->fetchAll(); ?>
<section class="panel"><div class="panel-heading"><div><h2>Riwayat setoran (<?=count($hist)?>)</h2><p class="muted">Edit atau hapus setoran hafalan siswa<?=$classId ? ' di kelas yang dipilih' : ''?>. Maksimal 300 data terbaru.</p></div></div>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Tanggal</th><th>Siswa</th><th>Setoran</th><th>Juz / Hal.</th><th>Kelancaran</th><th>Status</th><th>Catatan</th><th>Aksi</th></tr></thead><tbody>
<?php foreach ($hist as $h): ?><tr><td><?=e(date('d/m/Y', strtotime($h['record_date'])))?></td><td><strong><?=e($h['full_name'])?></strong><br><small class="muted"><?=e($h['class_name'] ?? '-')?></small></td><td><?=e(ucfirst($h['jenis']) . ': ' . hafalan_label($h))?></td><td><?=(int)$h['juz']?> / <?=(int)$h['page_from']?>–<?=(int)$h['page_to']?></td><td><?=e(ucfirst((string)($h['kelancaran'] ?? '-')))?></td><td><?=e(ucfirst($h['status']))?></td><td><?=e($h['note'] ?? '')?></td>
<td style="white-space:nowrap"><a class="btn" href="ibadah-guru.php?<?=e(http_build_query(['tab' => 'hafalan', 'class_id' => $classId, 'edit' => $h['id']]))?>#ibHafalanForm"><i class="fa-solid fa-pen"></i> Edit</a>
<form method="post" style="display:inline" onsubmit="return confirm('Hapus setoran hafalan ini?')"><?=$csrf?><input type="hidden" name="action" value="hafalan_delete"><input type="hidden" name="id" value="<?=(int)$h['id']?>"><input type="hidden" name="back" value="<?=e($hafalanBack)?>"><button class="btn danger-btn"><i class="fa-solid fa-trash"></i></button></form></td></tr>
<?php endforeach; if (!$hist): ?><tr><td colspan="8" class="muted">Belum ada setoran.</td></tr><?php endif; ?></tbody></table></div></section>

<section class="panel"><div class="panel-heading"><div><h2>Progres hafalan</h2><p class="muted">Posisi terakhir dari setoran ziyadah yang diterima.</p></div></div>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Siswa</th><th>Kelas</th><th>Hafalan terakhir (surah · ayat)</th><th>Juz</th><th>Halaman</th><th>Total halaman</th><th>≈ Juz</th><th>Surah tuntas</th><th>Riwayat</th></tr></thead><tbody>
<?php foreach ($students as $stu): $p = hafalan_progress($pdo, (int)$stu['id']); $l = $p['last']; ?>
<tr><td><strong><?=e($stu['full_name'])?></strong></td><td><?=e($stu['class_name'] ?? '-')?></td><td><?=$l ? e(quran_surah_name((int)$l['surah_no']) . ' · ayat ' . (int)$l['ayat_to']) : '<span class="muted">Belum ada</span>'?></td><td><?=$l ? (int)$l['juz'] : '-'?></td><td><?=$l ? (int)$l['page_to'] : '-'?></td><td><?=$p['pages']?></td><td><?=e((string)$p['juz_equiv'])?></td><td><?=$p['surah_complete']?></td>
<td><a class="btn" target="_blank" href="ibadah-print.php?type=hafalan_siswa&student_id=<?=(int)$stu['id']?>"><i class="fa-solid fa-print"></i></a></td></tr>
<?php endforeach; if (!$students): ?><tr><td colspan="9" class="muted">Tidak ada siswa.</td></tr><?php endif; ?></tbody></table></div></section>
<?php endif; ?>
<?php if ($tab === 'hafalan'): ?><div id="ib" hidden data-date="<?=e(date('Y-m-d'))?>"></div><script>window.IB_SURAH = <?=json_encode(array_map(fn($x) => [$x[1], $x[2]], quran_surahs()))?>;</script><script src="<?=e(asset_url('assets/js/ibadah.js'))?>"></script><?php endif; ?>
<?php require __DIR__ . '/views/footer.php'; ?>
