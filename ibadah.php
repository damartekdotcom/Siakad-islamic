<?php
require_once __DIR__ . '/includes/bootstrap.php';
ibadah_ensure_schema($pdo);
$student = ibadah_student_or_fail($pdo);
$sid = (int)$student['id'];
$user = current_user();
$today = date('Y-m-d');
$minDate = date('Y-m-d', strtotime('-6 days'));
$date = (string)($_GET['d'] ?? $_POST['date'] ?? $today);
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > $today || $date < $minDate) $date = $today;

// ---------- Simpan otomatis (fetch dari assets/js/ibadah.js) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax'] ?? '') === '1') {
    if (!hash_equals((string)($_SESSION['csrf_token'] ?? ''), (string)($_POST['_csrf'] ?? ''))) json_out(['ok' => false, 'error' => 'Sesi berakhir. Muat ulang halaman.'], 419);
    try {
        $act = (string)($_POST['act'] ?? '');
        if ($act === 'amalan_add') {
            $name = mb_substr(trim((string)($_POST['value'] ?? '')), 0, 100);
            if ($name === '') throw new InvalidArgumentException('Nama amalan wajib diisi.');
            $cnt = $pdo->prepare('SELECT COUNT(*) FROM ibadah_custom_items WHERE student_id=? AND is_active=1'); $cnt->execute([$sid]);
            if ((int)$cnt->fetchColumn() >= 20) throw new InvalidArgumentException('Maksimal 20 amalan lain.');
            $pdo->prepare('INSERT INTO ibadah_custom_items (student_id,name) VALUES (?,?)')->execute([$sid, $name]);
            json_out(['ok' => true, 'item' => ['id' => (int)$pdo->lastInsertId(), 'name' => $name]]);
        }
        if ($act === 'amalan_remove') {
            $pdo->prepare('UPDATE ibadah_custom_items SET is_active=0 WHERE id=? AND student_id=?')->execute([(int)($_POST['value'] ?? 0), $sid]);
            json_out(['ok' => true]);
        }
        $day = ibadah_apply_change($pdo, $sid, $date, $_POST);
        json_out(['ok' => true, 'day' => $day, 'shalat_done' => ibadah_shalat_done($day), 'rawatib_done' => ibadah_rawatib_done($day)]);
    } catch (InvalidArgumentException $e) {
        json_out(['ok' => false, 'error' => $e->getMessage()], 422);
    } catch (Throwable $e) {
        json_out(['ok' => false, 'error' => 'Gagal menyimpan. Coba lagi.'], 500);
    }
}

// ---------- Form: setoran hafalan & kirim laporan ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $back = 'ibadah.php';
    try {
        if (($_POST['action'] ?? '') === 'hafalan_submit') {
            $h = hafalan_input($_POST);
            $pdo->prepare("INSERT INTO hafalan_records (student_id,record_date,jenis,surah_no,ayat_from,ayat_to,juz,page_from,page_to,note,status,created_by) VALUES (?,?,?,?,?,?,?,?,?,?,'menunggu',?)")
                ->execute([$sid, $h['record_date'], $h['jenis'], $h['surah_no'], $h['ayat_from'], $h['ayat_to'], $h['juz'], $h['page_from'], $h['page_to'], $h['note'], $user['id']]);
            $homeroom = ibadah_homeroom_user($pdo, $student);
            notify_admin($pdo, 'Setoran hafalan baru', ($student['full_name'] ?? 'Siswa') . ' mengajukan setoran ' . hafalan_label($h) . '.', 'hafalan', $homeroom);
            $_SESSION['ibadah_flash'] = ['success', 'Setoran hafalan terkirim dan menunggu diperiksa guru.'];
            $back = 'ibadah.php?v=hafalan';
        } elseif (($_POST['action'] ?? '') === 'report_submit') {
            $from = (string)($_POST['from'] ?? ''); $to = (string)($_POST['to'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $from > $to) throw new InvalidArgumentException('Periode tidak valid.');
            if ($to > $today) $to = $today;
            if ((strtotime($to) - strtotime($from)) / 86400 > 62) throw new InvalidArgumentException('Periode maksimal 2 bulan.');
            $teachers = ibadah_teacher_options($pdo);
            $teacherId = (int)($_POST['teacher_user_id'] ?? 0);
            if (!isset($teachers[$teacherId])) throw new InvalidArgumentException('Pilih guru penerima.');
            $stats = ibadah_stats(ibadah_days($pdo, $sid, $from, $to));
            $stats['hafalan'] = hafalan_progress($pdo, $sid);
            $pdo->prepare('INSERT INTO ibadah_reports (student_id,teacher_user_id,period_start,period_end,summary,student_note) VALUES (?,?,?,?,?,?)')
                ->execute([$sid, $teacherId, $from, $to, json_encode($stats, JSON_UNESCAPED_UNICODE), mb_substr(trim((string)($_POST['note'] ?? '')), 0, 1000) ?: null]);
            notify_admin($pdo, 'Laporan mutabaah masuk', ($student['full_name'] ?? 'Siswa') . ' mengirim mutabaah ' . ibadah_period_label($from, $to) . '.', 'ibadah', $teacherId);
            $_SESSION['ibadah_flash'] = ['success', 'Laporan mutabaah terkirim ke ' . $teachers[$teacherId] . '.'];
            $back = 'ibadah.php?v=kirim';
        }
    } catch (InvalidArgumentException $e) {
        $_SESSION['ibadah_flash'] = ['danger', $e->getMessage()];
        $back = 'ibadah.php?v=' . (($_POST['action'] ?? '') === 'hafalan_submit' ? 'hafalan' : 'kirim');
    }
    redirect($back);
}
$flash = $_SESSION['ibadah_flash'] ?? null; unset($_SESSION['ibadah_flash']);

$v = in_array($_GET['v'] ?? '', ['home', 'ibadah', 'statistik', 'hafalan', 'kirim'], true) ? $_GET['v'] : 'home';
$tabs = ['sunnah' => 'Sunnah', 'puasa' => 'Puasa', 'tilawah' => 'Tilawah', 'dzikir' => 'Dzikir', 'sedekah' => 'Sedekah', 'shalawat' => 'Shalawat', 'kajian' => 'Kajian', 'lain' => 'Amalan Lain'];
$tab = isset($tabs[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'sunnah';
$week = ibadah_days($pdo, $sid, $minDate, $today);
$day = $week[$date];
$school = [];
try { $school = $pdo->query('SELECT school_name,school_address,latitude,longitude FROM school_settings WHERE id=1')->fetch() ?: []; } catch (Throwable $e) {}
$firstName = explode(' ', trim($student['full_name'] ?? $user['name']))[0];
$url = fn(array $q) => 'ibadah.php?' . http_build_query(array_filter($q + ['v' => $v, 'tab' => $v === 'ibadah' ? $tab : null, 'd' => $date !== $today ? $date : null], fn($x) => $x !== null && $x !== ''));

$pageTitle = 'Ibadah';
$extraCss = ['assets/css/ibadah.css'];
require __DIR__ . '/views/student-header.php';

/** Strip 7 hari untuk memilih tanggal. */
$dayStrip = function () use ($week, $date, $url) {
    echo '<div class="ib-days">';
    foreach ($week as $d => $_) echo '<a class="' . ($d === $date ? 'on' : '') . '" href="' . e($url(['d' => $d])) . '"><small>' . e(id_day_short($d)) . '</small><b>' . (int)date('j', strtotime($d)) . '</b></a>';
    echo '</div>';
};
/** Baris aktivitas 7 hari terakhir untuk satu metrik. */
$activity = function (string $title, callable $metric, string $unit = 'x') use ($week) {
    $total = 0; $cells = '';
    foreach ($week as $d => $row) {
        $val = $metric($row); $total += is_bool($val) ? (int)$val : (int)$val;
        $txt = is_bool($val) ? ($val ? '✓' : '—') : ($val ? (string)$val : '—');
        $cells .= '<div><small>' . e(id_day_short($d)) . '</small><span class="' . ($val ? 'on' : '') . '" data-week="' . e($d) . '">' . e($txt) . '</span></div>';
    }
    echo '<section class="ib-card ib-week"><div class="ib-week-head"><b>Aktivitas ' . e($title) . ' 7 Hari Terakhir</b><span class="ib-pill">' . $total . ' ' . e($unit) . '</span></div><div class="ib-week-row">' . $cells . '</div></section>';
};
/** Kartu penghitung +/- */
$counter = function (string $field, string $title, string $sub, string $icon, string $tint, string $unit, int $step = 1) use ($day) {
    echo '<section class="ib-card ib-counter"><span class="ib-ic ' . e($tint) . '"><i class="' . e($icon) . '"></i></span><div class="ib-counter-text"><b>' . e($title) . '</b><small>' . e($sub) . '</small></div>'
        . '<div class="ib-stepper" data-field="' . e($field) . '" data-step="' . $step . '"><button type="button" data-delta="-' . $step . '" aria-label="Kurangi">−</button><div><strong data-value="' . e($field) . '">' . (int)$day[$field] . '</strong><small>' . e($unit) . '</small></div><button type="button" data-delta="' . $step . '" aria-label="Tambah">+</button></div></section>';
};
/** Kartu ketuk untuk tandai (puasa, dzikir pagi/petang). */
$toggleCard = function (string $field, string $title, string $sub, string $icon, string $tint) use ($day) {
    echo '<section class="ib-card ib-toggle' . ($day[$field] ? ' on' : '') . '" data-toggle="' . e($field) . '" role="button" tabindex="0"><span class="ib-ic ' . e($tint) . '"><i class="' . e($icon) . '"></i></span><div class="ib-counter-text"><b>' . e($title) . '</b><small>' . e($sub) . '</small></div><span class="ib-check"><i class="fa-solid fa-check"></i></span></section>';
};
?>
<div class="ib" id="ib" data-date="<?=e($date)?>" data-today="<?=e($today)?>" data-csrf="<?=e(csrf_token())?>" data-lat="<?=e($school['latitude'] ?? '')?>" data-lng="<?=e($school['longitude'] ?? '')?>">
<nav class="ib-nav" aria-label="Menu ibadah">
<?php foreach (['home' => ['Ringkasan', 'fa-house'], 'ibadah' => ['Ibadah', 'fa-calendar-check'], 'statistik' => ['Statistik', 'fa-chart-simple'], 'hafalan' => ['Hafalan', 'fa-book-quran'], 'kirim' => ['Kirim', 'fa-paper-plane']] as $k => [$label, $icon]): ?>
<a class="<?=$v === $k ? 'on' : ''?>" href="ibadah.php?v=<?=$k?>"><i class="fa-solid <?=$icon?>"></i><span><?=$label?></span></a>
<?php endforeach; ?>
</nav>
<?php if ($flash): ?><div class="alert <?=e($flash[0])?>"><?=e($flash[1])?></div><?php endif; ?>

<?php if ($v === 'home'): ?>
<header class="ib-head"><div><h1>Salam, <?=e($firstName)?></h1><p><?=e(id_date_long($today))?> · <span id="ibHijri"></span></p></div></header>
<section class="ib-prayer" id="ibPrayer"><div><span class="ib-live">Waktu Shalat Berikutnya</span><h2><span id="ibNextName">—</span> <em id="ibNextTime">--:--</em></h2><span class="ib-count" id="ibCountdown"><i class="fa-regular fa-clock"></i> menghitung…</span><p class="ib-loc"><i class="fa-solid fa-location-dot"></i> <?=e(($school['school_name'] ?? '') ?: 'Lokasi sekolah')?><?=empty($school['latitude']) ? ' (perkiraan Jakarta)' : ''?></p></div><button type="button" class="ib-refresh" onclick="location.reload()" aria-label="Muat ulang"><i class="fa-solid fa-rotate"></i></button></section>
<h3 class="ib-title"><?=$date === $today ? 'Ringkasan Ibadah Hari Ini' : 'Ringkasan ' . e(id_date_long($date))?></h3>
<div class="ib-tiles">
<?php
$tiles = [
    ['Shalat Wajib', ibadah_shalat_done($day) . '/5', 'hari ini', 'fa-solid fa-person-praying', 't-wajib', 'home', 'shalat_done'],
    ['Rawatib', ibadah_rawatib_done($day) . '/8', 'hari ini', 'fa-regular fa-star', 't-rawatib', 'home', 'rawatib_done'],
    ['Dhuha', (string)$day['dhuha'], 'rakaat', 'fa-solid fa-cloud-sun', 't-dhuha', 'sunnah', 'dhuha'],
    ['Tahajud', (string)$day['tahajud'], 'rakaat', 'fa-solid fa-moon', 't-tahajud', 'sunnah', 'tahajud'],
    ['Tilawah', (string)$day['tilawah_pages'], 'halaman', 'fa-solid fa-book-open', 't-tilawah', 'tilawah', 'tilawah_pages'],
    ['Dzikir', $day['dzikir_count'] . 'x', 'hari ini', 'fa-solid fa-circle-notch', 't-dzikir', 'dzikir', 'dzikir_count'],
    ['Sedekah', $day['sedekah'] . 'x', 'hari ini', 'fa-solid fa-gift', 't-sedekah', 'sedekah', 'sedekah'],
    ['Shalawat', $day['shalawat'] . 'x', 'hari ini', 'fa-regular fa-heart', 't-shalawat', 'shalawat', 'shalawat'],
];
foreach ($tiles as [$label, $val, $sub, $icon, $cls, $go, $key]): ?>
<a class="ib-tile <?=$cls?>" href="<?=$go === 'home' ? '#ibShalat' : e('ibadah.php?' . http_build_query(['v' => 'ibadah', 'tab' => $go] + ($date !== $today ? ['d' => $date] : [])))?>"><span><?=e($label)?></span><i class="<?=$icon?>"></i><strong data-tile="<?=e($key)?>"><?=e($val)?></strong><small><?=e($sub)?></small></a>
<?php endforeach; ?>
</div>
<div class="ib-row-title" id="ibShalat"><h3 class="ib-title">Shalat</h3><span class="ib-pill"><?=$date === $today ? 'Hari Ini' : e(id_day_short($date) . ', ' . date('d/m', strtotime($date)))?></span></div>
<?php $dayStrip(); ?>
<section class="ib-card ib-shalat">
<?php foreach (IBADAH_PRAYERS as $pk => $pl): $p = $day['shalat'][$pk] ?? []; ?>
<div class="ib-sh<?=!empty($p['done']) ? ' done' : ''?>" data-prayer="<?=$pk?>">
<div class="ib-sh-row"><button type="button" class="ib-expand" aria-label="Rincian <?=$pl?>"><i class="fa-solid fa-chevron-down"></i></button><div class="ib-sh-name"><b><?=$pl?></b><small data-time="<?=$pk?>">--:--</small></div><button type="button" class="ib-sh-check" data-field="done" aria-label="Tandai <?=$pl?>"><i class="fa-solid fa-check"></i></button></div>
<div class="ib-sh-more">
<div class="ib-chips"><?php foreach (IBADAH_METHODS as $mk => $ml): ?><button type="button" class="<?=($p['method'] ?? '') === $mk ? 'on' : ''?>" data-method="<?=$mk?>"><?=$ml?></button><?php endforeach; ?></div>
<div class="ib-chips"><button type="button" class="<?=!empty($p['ontime']) ? 'on' : ''?>" data-flag="ontime"><i class="fa-regular fa-clock"></i> Tepat waktu</button>
<?php foreach (IBADAH_RAWATIB[$pk] as $slot): ?><button type="button" class="<?=!empty($p[$slot]) ? 'on' : ''?>" data-flag="<?=$slot?>"><?=$slot === 'qabliyah' ? 'Qabliyah' : "Ba'diyah"?></button><?php endforeach; ?></div>
</div></div>
<?php endforeach; ?>
<p class="ib-tip"><i class="fa-regular fa-lightbulb"></i><span>Ketuk tombol <b>Checklist (✓)</b> untuk mencatat shalat wajib, atau ketuk baris shalat untuk mencatat cara shalat, tepat waktu, dan shalat Rawatib.</span></p>
</section>

<?php elseif ($v === 'ibadah'): ?>
<header class="ib-head"><div><h1>Ibadah</h1><p>Catat dan pantau konsistensi ibadah harianmu</p></div></header>
<div class="ib-tabs" id="ibTabs"><?php foreach ($tabs as $k => $label): ?><a class="<?=$tab === $k ? 'on' : ''?>" href="<?=e('ibadah.php?' . http_build_query(['v' => 'ibadah', 'tab' => $k] + ($date !== $today ? ['d' => $date] : [])))?>"><?=e($label)?></a><?php endforeach; ?></div>
<?php $dayStrip(); ?>
<?php if ($tab === 'sunnah'):
    $counter('dhuha', 'Dhuha', 'Waktu dhuha', 'fa-solid fa-cloud-sun', 'tint-sun', 'rakaat', 2);
    $counter('tahajud', 'Tahajud', 'Sepertiga malam terakhir', 'fa-solid fa-moon', 'tint-indigo', 'rakaat', 2);
    $counter('witir', 'Witir', 'Setelah Isya, sebelum Subuh', 'fa-solid fa-star', 'tint-sun', 'rakaat', 1);
    $activity('Sunnah', fn($r) => $r['dhuha'] + $r['tahajud'] + $r['witir'], 'rakaat');
elseif ($tab === 'puasa'):
    $toggleCard('puasa', 'Status Puasa Hari Ini', 'Klik untuk menandai hari ini berpuasa', 'fa-solid fa-moon', 'tint-green'); ?>
<section class="ib-card ib-field"><label>Jenis puasa<select data-text="puasa_jenis"><option value="">Pilih jenis puasa</option><?php foreach (['Senin-Kamis', 'Ayyamul Bidh', 'Puasa Daud', 'Arafah', "Tasu'a/'Asyura", 'Syawal', 'Ramadhan', 'Qadha', 'Lainnya'] as $j): ?><option <?=($day['puasa_jenis'] ?? '') === $j ? 'selected' : ''?>><?=e($j)?></option><?php endforeach; ?></select></label></section>
<?php $activity('Puasa', fn($r) => (bool)$r['puasa'], 'hari');
elseif ($tab === 'tilawah'):
    $counter('tilawah_pages', "Tilawah Al-Qur'an", 'Berapa halaman yang dibaca hari ini?', 'fa-solid fa-book-open', 'tint-green', 'halaman'); ?>
<section class="ib-card ib-field"><b>Surat / Posisi Terakhir</b><div class="ib-inline"><input data-text-input="tilawah_position" maxlength="120" value="<?=e($day['tilawah_position'] ?? '')?>" placeholder="Contoh: Al-Baqarah ayat 141 / Juz 2"><button type="button" class="ib-btn" data-save-text="tilawah_position">Simpan</button></div><small>Catat surat atau ayat agar mudah dilanjutkan besok.</small></section>
<?php $activity('Tilawah', fn($r) => $r['tilawah_pages'], 'Halaman');
elseif ($tab === 'dzikir' || $tab === 'shalawat'):
    $field = $tab === 'dzikir' ? 'dzikir_count' : 'shalawat';
    $quick = $tab === 'dzikir' ? [33, 99] : [10, 50, 100]; ?>
<section class="ib-card ib-tasbih"><div class="ib-week-head"><b><?=$tab === 'dzikir' ? 'Tasbih Counter' : 'Shalawat Counter'?></b><span class="ib-pill ib-streak">🔥 <?=ibadah_streak($pdo, $sid, $field)?> hari beruntun</span></div>
<button type="button" class="ib-orb" data-orb="<?=$field?>"><strong data-value="<?=$field?>"><?=(int)$day[$field]?></strong><small>ketuk buat +1</small></button>
<button type="button" class="ib-link" data-reset="<?=$field?>">Reset hitungan hari ini</button>
<hr><small class="ib-muted">Sudah baca di luar app? Tambah langsung jumlahnya:</small>
<div class="ib-quick" style="grid-template-columns:repeat(<?=count($quick)?>,1fr)"><?php foreach ($quick as $q): ?><button type="button" data-add="<?=$field?>" data-amount="<?=$q?>">+<?=$q?></button><?php endforeach; ?></div>
<div class="ib-inline"><input type="number" min="1" max="10000" inputmode="numeric" placeholder="Jumlah lain" data-custom="<?=$field?>"><button type="button" class="ib-btn dark" data-add-custom="<?=$field?>">Tambah</button></div></section>
<?php if ($tab === 'dzikir') {
        $toggleCard('dzikir_pagi', 'Dzikir Pagi', 'Klik untuk menandai dzikir pagi', 'fa-solid fa-sun', 'tint-sun');
        $toggleCard('dzikir_petang', 'Dzikir Petang', 'Klik untuk menandai dzikir petang', 'fa-solid fa-moon', 'tint-indigo');
    }
    $activity($tab === 'dzikir' ? 'Dzikir' : 'Shalawat', fn($r) => (int)$r[$field], 'x');
elseif ($tab === 'sedekah'):
    $counter('sedekah', 'Sedekah Harian', 'Berapa kali Anda berbagi kebaikan hari ini?', 'fa-solid fa-gift', 'tint-green', 'kali');
    $activity('Sedekah', fn($r) => $r['sedekah'], 'x');
elseif ($tab === 'kajian'):
    $counter('kajian_online', 'Online', 'Kajian online / streaming', 'fa-solid fa-display', 'tint-violet', 'kali');
    $counter('kajian_offline', 'Offline', 'Majelis taklim langsung', 'fa-solid fa-mosque', 'tint-green', 'kali');
    $activity('Kajian', fn($r) => $r['kajian_online'] + $r['kajian_offline'], 'x');
else:
    $items = ibadah_custom_items($pdo, $sid); ?>
<section class="ib-card ib-custom"><b>Amalan Lain</b><small class="ib-muted">Tambahkan kebiasaan baik pribadimu, lalu centang setiap hari.</small>
<div id="ibCustomList"><?php foreach ($items as $it): ?><div class="ib-custom-item<?=in_array((int)$it['id'], $day['amalan_lain'], true) ? ' on' : ''?>" data-item="<?=(int)$it['id']?>"><button type="button" class="ib-check-sm" data-amalan="<?=(int)$it['id']?>"><i class="fa-solid fa-check"></i></button><span><?=e($it['name'])?></span><button type="button" class="ib-x" data-remove="<?=(int)$it['id']?>" aria-label="Hapus">×</button></div><?php endforeach; ?>
<?php if (!$items): ?><p class="ib-muted" id="ibCustomEmpty">Belum ada amalan. Contoh: Membantu orang tua, Membaca Al-Kahfi, Infaq Jumat.</p><?php endif; ?></div>
<div class="ib-inline"><input id="ibCustomName" maxlength="100" placeholder="Nama amalan baru"><button type="button" class="ib-btn dark" id="ibCustomAdd">Tambah</button></div></section>
<?php $activity('Amalan Lain', fn($r) => count($r['amalan_lain']), 'x');
endif; ?>

<?php elseif ($v === 'statistik'):
    $periods = ['7' => '7 hari terakhir', '30' => '30 hari terakhir', 'bulan' => 'Bulan ini'];
    $period = isset($periods[$_GET['p'] ?? '']) ? $_GET['p'] : '30';
    $to = $today;
    $from = $period === 'bulan' ? date('Y-m-01') : date('Y-m-d', strtotime('-' . ((int)$period - 1) . ' days'));
    $len = (int)((strtotime($to) - strtotime($from)) / 86400) + 1;
    $days = ibadah_days($pdo, $sid, $from, $to);
    $s = ibadah_stats($days);
    $prev = ibadah_stats(ibadah_days($pdo, $sid, date('Y-m-d', strtotime($from . ' -' . $len . ' days')), date('Y-m-d', strtotime($from . ' -1 day'))));
    $diff = $s['ontime_pct'] - $prev['ontime_pct']; ?>
<header class="ib-head"><div><h1>Statistik</h1><p>Pantau perkembangan ibadahmu</p></div></header>
<div class="ib-tabs"><?php foreach ($periods as $k => $label): ?><a class="<?=$period === (string)$k ? 'on' : ''?>" href="ibadah.php?v=statistik&p=<?=$k?>"><?=e($label)?></a><?php endforeach; ?></div>
<section class="ib-card"><b>Sholat Wajib</b><div class="ib-big"><strong><?=$s['ontime_pct']?>%</strong><span><?=$diff === 0 ? 'sama dengan periode sebelumnya' : ($diff > 0 ? 'naik ' . $diff . '% dari periode sebelumnya' : 'turun ' . abs($diff) . '% dari periode sebelumnya')?></span></div><small class="ib-muted">tepat waktu, dari <?=$s['shalat_total']?> kesempatan sholat di periode ini · <?=$s['shalat_done']?> tercatat dikerjakan</small></section>
<section class="ib-card"><b>Rincian Per Waktu &amp; Metode</b><small class="ib-muted">Statistik kedisiplinan dan lokasi ibadah sholat wajib</small>
<div class="ib-list"><?php foreach (IBADAH_PRAYERS as $pk => $pl): ?><div><span><?=$pl?></span><span><?=$s['per_prayer'][$pk]['ontime']?>/<?=$len?> tepat waktu</span></div><?php endforeach; ?></div>
<div class="ib-trio"><?php foreach (IBADAH_METHODS as $mk => $ml): ?><div><strong><?=$s['method'][$mk]?></strong><small><?=$ml?></small></div><?php endforeach; ?></div></section>
<h3 class="ib-title">Ringkasan Amalan</h3>
<div class="ib-sum">
<?php foreach ([
    ['Puasa Sunnah', $s['puasa'], 'hari', 'fa-solid fa-moon'], ['Tilawah', $s['tilawah_pages'], 'halaman', 'fa-solid fa-book-open'],
    ['Dzikir', $s['dzikir_days'], 'hari', 'fa-solid fa-circle-notch'], ['Sedekah', $s['sedekah'], 'kali', 'fa-solid fa-gift'],
    ['Sunnah Rawatib', $s['rawatib'], 'dari ' . $s['rawatib_total'], 'fa-regular fa-star'], ['Dhuha', $s['dhuha'], 'rakaat', 'fa-solid fa-cloud-sun'],
    ['Tahajud', $s['tahajud'], 'rakaat', 'fa-solid fa-moon'], ['Witir', $s['witir'], 'rakaat', 'fa-solid fa-star'],
    ['Kajian', $s['kajian'], 'kali', 'fa-solid fa-layer-group'], ['Shalawat', $s['shalawat'], 'kali', 'fa-regular fa-heart'],
] as [$label, $val, $unit, $icon]): ?>
<div class="ib-card ib-sum-item"><span class="ib-ic tint-green"><i class="<?=$icon?>"></i></span><div><small><?=e($label)?></small><b><?=number_format((int)$val, 0, ',', '.')?> <em><?=e($unit)?></em></b></div></div>
<?php endforeach; ?>
</div>
<section class="ib-card"><b>Peta Konsistensi</b><small class="ib-muted"><?=$s['filled_days'] ? $s['filled_days'] . ' dari ' . $len . ' hari tercatat. Semakin gelap, semakin lengkap amalan hari itu.' : 'Belum ada catatan di periode ini. Yuk, mulai catat amalan pertamamu hari ini!'?></small>
<div class="ib-heat"><?php foreach ($days as $d => $row): $lv = ibadah_day_has_any($row) ? max(1, (int)ceil(ibadah_day_score($row) * 4)) : 0; ?><span class="l<?=$lv?>" title="<?=e(id_date_long($d))?>"><?=(int)date('j', strtotime($d))?></span><?php endforeach; ?></div></section>

<?php elseif ($v === 'hafalan'):
    $prog = hafalan_progress($pdo, $sid);
    $hist = $pdo->prepare('SELECT * FROM hafalan_records WHERE student_id=? ORDER BY record_date DESC, id DESC LIMIT 50');
    $hist->execute([$sid]);
    $hist = $hist->fetchAll(); $last = $prog['last']; ?>
<header class="ib-head"><div><h1>Hafalan Al-Qur'an</h1><p>Setoran hafalan yang diterima guru</p></div></header>
<section class="ib-prayer ib-hafalan-card"><div><span class="ib-live">Hafalan terakhir</span>
<?php if ($last): ?><h2><?=e(quran_surah_name((int)$last['surah_no']))?> <em>ayat <?=(int)$last['ayat_to']?></em></h2><p class="ib-loc">Juz <?=(int)$last['juz']?> · Halaman <?=(int)$last['page_to']?> · <?=e(date('d/m/Y', strtotime($last['record_date'])))?></p>
<?php else: ?><h2>Belum ada</h2><p class="ib-loc">Setoran yang diterima guru akan tampil di sini.</p><?php endif; ?></div></section>
<div class="ib-trio ib-card"><div><strong><?=$prog['pages']?></strong><small>halaman</small></div><div><strong><?=e(str_replace('.', ',', (string)$prog['juz_equiv']))?></strong><small>≈ juz</small></div><div><strong><?=$prog['surah_complete']?></strong><small>surah tuntas</small></div></div>
<section class="ib-card"><b>Ajukan setoran</b><small class="ib-muted">Guru akan memeriksa dan menerima setoranmu.</small>
<form method="post" class="ib-form" id="ibHafalanForm"><input type="hidden" name="_csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="hafalan_submit">
<label>Tanggal<input type="date" name="record_date" value="<?=e($today)?>" max="<?=e($today)?>" required></label>
<label>Jenis<select name="jenis"><option value="ziyadah">Ziyadah (hafalan baru)</option><option value="murajaah">Murajaah (mengulang)</option></select></label>
<label class="full">Surah<select name="surah_no" required data-surah><option value="">Pilih surah</option><?php foreach (quran_surahs() as $no => [$n, $cnt]): ?><option value="<?=$no?>"><?=$no?>. <?=e($n)?> (<?=$cnt?> ayat)</option><?php endforeach; ?></select></label>
<label>Dari ayat<input type="number" name="ayat_from" min="1" value="1" required data-ayat-from></label>
<label>Sampai ayat<input type="number" name="ayat_to" min="1" required data-ayat-to></label>
<label>Halaman<input type="number" name="page_to" min="1" max="604" data-page></label>
<label>Juz<input type="number" name="juz" min="1" max="30" data-juz></label>
<label class="full">Catatan<input name="note" maxlength="255" placeholder="Opsional"></label>
<button class="ib-btn dark full">Kirim setoran</button></form></section>
<h3 class="ib-title">Riwayat setoran</h3>
<?php if (!$hist): ?><div class="student-empty">Belum ada setoran hafalan.</div><?php endif; foreach ($hist as $h): ?>
<div class="ib-card ib-hist"><div><b><?=e(hafalan_label($h))?></b><small><?=e(ucfirst($h['jenis']))?> · Juz <?=(int)$h['juz']?> · Hal. <?=(int)$h['page_from']?><?=$h['page_to'] != $h['page_from'] ? '–' . (int)$h['page_to'] : ''?> · <?=e(date('d/m/Y', strtotime($h['record_date'])))?></small><?php if ($h['note']): ?><small><?=e($h['note'])?></small><?php endif; ?></div><span class="ib-status s-<?=e($h['status'])?>"><?=e(ucfirst($h['status']))?><?=$h['kelancaran'] ? ' · ' . e($h['kelancaran']) : ''?></span></div>
<?php endforeach; ?>

<?php else:
    $teachers = ibadah_teacher_options($pdo);
    $homeroom = ibadah_homeroom_user($pdo, $student);
    $from = date('Y-m-d', strtotime('-6 days'));
    $prev = ibadah_stats(ibadah_days($pdo, $sid, $from, $today));
    $sent = $pdo->prepare('SELECT r.*, u.name AS teacher_name FROM ibadah_reports r LEFT JOIN users u ON u.id=r.teacher_user_id WHERE r.student_id=? ORDER BY r.submitted_at DESC LIMIT 30');
    $sent->execute([$sid]); $sent = $sent->fetchAll(); ?>
<header class="ib-head"><div><h1>Kirim ke Guru</h1><p>Laporkan mutabaah yaumiyah untuk diperiksa guru</p></div></header>
<section class="ib-card"><b>Ringkasan 7 hari terakhir</b>
<div class="ib-trio"><div><strong><?=$prev['shalat_done']?>/<?=$prev['shalat_total']?></strong><small>shalat wajib</small></div><div><strong><?=$prev['tilawah_pages']?></strong><small>hal. tilawah</small></div><div><strong><?=$prev['score_pct']?>%</strong><small>kelengkapan</small></div></div></section>
<section class="ib-card"><b>Kirim laporan</b>
<?php if (!$teachers): ?><p class="ib-muted">Belum ada akun guru aktif. Hubungi admin sekolah.</p><?php else: ?>
<form method="post" class="ib-form"><input type="hidden" name="_csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="report_submit">
<label class="full">Periode<select id="ibPreset"><option value="7">7 hari terakhir</option><option value="bulan">Bulan ini</option><option value="lalu">Bulan lalu</option><option value="custom">Pilih tanggal</option></select></label>
<label>Dari<input type="date" name="from" id="ibFrom" value="<?=e($from)?>" max="<?=e($today)?>" required></label>
<label>Sampai<input type="date" name="to" id="ibTo" value="<?=e($today)?>" max="<?=e($today)?>" required></label>
<label class="full">Guru penerima<select name="teacher_user_id" required><?php foreach ($teachers as $tid => $tn): ?><option value="<?=$tid?>" <?=$tid === $homeroom ? 'selected' : ''?>><?=e($tn)?><?=$tid === $homeroom ? ' (wali kelas)' : ''?></option><?php endforeach; ?></select></label>
<label class="full">Catatan untuk guru<textarea name="note" rows="2" maxlength="1000" placeholder="Opsional"></textarea></label>
<button class="ib-btn dark full"><i class="fa-solid fa-paper-plane"></i> Kirim ke guru</button></form><?php endif; ?></section>
<h3 class="ib-title">Laporan terkirim</h3>
<?php if (!$sent): ?><div class="student-empty">Belum ada laporan yang dikirim.</div><?php endif; foreach ($sent as $r): ?>
<div class="ib-card ib-hist"><div><b><?=e(ibadah_period_label($r['period_start'], $r['period_end']))?></b><small>Ke <?=e($r['teacher_name'] ?? 'guru')?> · <?=e(date('d/m/Y H:i', strtotime($r['submitted_at'])))?></small><?php if ($r['teacher_note']): ?><small class="ib-note"><i class="fa-regular fa-comment"></i> <?=e($r['teacher_note'])?></small><?php endif; ?><a class="ib-link" href="ibadah-print.php?type=report&id=<?=(int)$r['id']?>" target="_blank">Lihat / cetak</a></div><span class="ib-status s-<?=e($r['status'])?>"><?=e(ucfirst($r['status']))?></span></div>
<?php endforeach; ?>
<?php endif; ?>
</div>
<script>window.IB_SURAH = <?=json_encode(array_map(fn($x) => [$x[1], $x[2]], quran_surahs()))?>;</script>
<script src="<?=e(asset_url('assets/js/ibadah.js'))?>"></script>
<?php require __DIR__ . '/views/footer.php'; ?>
