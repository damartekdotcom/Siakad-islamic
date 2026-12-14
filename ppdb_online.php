<?php
// PPDB online: formulir publik + unggah berkas (B01), seleksi & verifikasi (B02), pengumuman hasil di portal (B03),
// pendaftar diterima → data siswa + tagihan daftar ulang (B07).
require_once __DIR__ . '/includes/bootstrap.php';

$public = isset($_GET['daftar']) || isset($_GET['cek']);
$error = ''; $success = '';

/* ======================= Halaman publik ======================= */
if ($public) {
    header('X-Robots-Tag: noindex');
    $school = $pdo->query('SELECT school_name, school_logo, school_address, school_phone FROM school_settings WHERE id=1')->fetch() ?: [];
    $open = ap_setting('ppdb_open') === '1'; $done = null; $result = null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        try {
            if (($_POST['action'] ?? '') === 'register') {
                if (!$open) throw new RuntimeException('Pendaftaran sedang ditutup.');
                if (!empty($_POST['website'])) throw new RuntimeException('Gagal.'); // jebakan bot
                $last = (int)($_SESSION['ppdb_last'] ?? 0); if ($last > time() - 30) throw new RuntimeException('Tunggu sebentar sebelum mengirim lagi.');
                $f = fn($k, $n = 150) => mb_substr(trim((string)($_POST[$k] ?? '')), 0, $n);
                if ($f('full_name') === '' || $f('parent_name') === '' || $f('parent_phone', 30) === '') throw new RuntimeException('Nama calon siswa, nama orang tua, dan nomor HP wajib diisi.');
                $bd = $f('birth_date', 10); if ($bd !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $bd)) throw new RuntimeException('Tanggal lahir tidak valid.');
                $email = $f('email', 190); if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Email tidak valid.');
                $files = [];
                foreach (['akta' => 'Akta kelahiran', 'kk' => 'Kartu keluarga', 'rapor' => 'Rapor / ijazah terakhir', 'foto' => 'Pas foto'] as $k => $label) {
                    if (!empty($_FILES['doc_' . $k]) && $_FILES['doc_' . $k]['error'] !== UPLOAD_ERR_NO_FILE) $files[] = [$label, ap_store_upload($_FILES['doc_' . $k], 'ppdb', AP_IMG_PDF_MIMES, 3)];
                }
                $pdo->beginTransaction();
                $no = ap_next_number($pdo, 'admissions', 'registration_no', 'PPDB-' . date('Y') . '-');
                $code = strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
                $pdo->prepare("INSERT INTO admissions (registration_no, full_name, origin_school, parent_phone, status, email, gender, birth_place, birth_date, address, parent_name, target_class, academic_year, check_code) VALUES (?,?,?,?, 'draft', ?,?,?,?,?,?,?,?,?)")
                    ->execute([$no, $f('full_name'), $f('origin_school') ?: null, $f('parent_phone', 30), $email ?: null, in_array($_POST['gender'] ?? '', ['L','P'], true) ? $_POST['gender'] : null, $f('birth_place', 100) ?: null, $bd ?: null, $f('address', 1000) ?: null, $f('parent_name'), $f('target_class', 100) ?: null, ap_setting('ppdb_year') ?: null, $code]);
                $aid = (int)$pdo->lastInsertId();
                foreach ($files as [$label, [$path, $mime]]) $pdo->prepare('INSERT INTO admission_files (admission_id, label, file_path, mime) VALUES (?,?,?,?)')->execute([$aid, $label, $path, $mime]);
                $pdo->commit(); $_SESSION['ppdb_last'] = time();
                notify_admin($pdo, 'Pendaftar PPDB baru', $f('full_name') . ' (' . $no . ')', 'ppdb');
                $done = ['no' => $no, 'code' => $code];
            }
            if (($_POST['action'] ?? '') === 'check') {
                $st = $pdo->prepare('SELECT registration_no, full_name, status, announced, verify_note, target_class FROM admissions WHERE registration_no=? AND check_code=?');
                $st->execute([strtoupper(trim((string)$_POST['registration_no'])), strtoupper(trim((string)$_POST['check_code']))]);
                $result = $st->fetch() ?: false;
            }
        } catch (Throwable $ex) { if ($pdo->inTransaction()) $pdo->rollBack(); $error = $ex instanceof RuntimeException ? $ex->getMessage() : 'Pendaftaran gagal disimpan. Coba lagi.'; }
    } ?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><?=app_icon_tags(false)?><title>PPDB Online - <?=e($school['school_name'] ?? 'Sekolah')?></title><link rel="stylesheet" href="<?=e(asset_url('assets/css/app.css'))?>"><link rel="stylesheet" href="<?=e(asset_url('assets/css/akademik-plus.css'))?>">
<style>body{background:var(--bg,#f4f7fb);margin:0;padding:16px}.wrap{max-width:760px;margin:0 auto}.head{display:flex;gap:12px;align-items:center;margin:10px 0 18px}.head img{width:56px;height:56px;object-fit:contain}</style></head><body><div class="wrap">
<div class="head"><?php if (!empty($school['school_logo'])): ?><img src="<?=e($school['school_logo'])?>" alt=""><?php endif; ?><div><h1 style="margin:0">PPDB Online <?=e(ap_setting('ppdb_year'))?></h1><div class="muted"><?=e($school['school_name'] ?? '')?></div></div></div>
<nav class="ap-tabs"><a class="<?=isset($_GET['daftar']) ? 'on' : ''?>" href="ppdb_online.php?daftar=1">Formulir pendaftaran</a><a class="<?=isset($_GET['cek']) ? 'on' : ''?>" href="ppdb_online.php?cek=1">Cek status & pengumuman</a></nav>
<?=ap_alerts('', $error)?>
<?php if (isset($_GET['daftar'])): ?>
<?php if ($done): ?><section class="panel"><h2>Pendaftaran berhasil</h2><p>Simpan data berikut untuk mengecek status dan pengumuman:</p><div class="ap-kpis"><div class="ap-kpi"><span>Nomor pendaftaran</span><strong><?=e($done['no'])?></strong></div><div class="ap-kpi"><span>Kode cek</span><strong><?=e($done['code'])?></strong></div></div><p class="muted">Panitia akan memverifikasi berkas. Hasil seleksi diumumkan di halaman "Cek status".</p><button class="btn" onclick="window.print()">Cetak bukti</button></section>
<?php elseif (!$open): ?><section class="panel"><div class="empty-state"><strong>Pendaftaran belum dibuka / sudah ditutup</strong><p><?=nl2br(e(ap_setting('ppdb_info')))?></p></div></section>
<?php else: ?><?php if (ap_setting('ppdb_info') !== ''): ?><div class="notice-card"><div><p><?=nl2br(e(ap_setting('ppdb_info')))?></p></div></div><?php endif; ?>
<section class="panel form-panel"><form method="post" enctype="multipart/form-data" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="register"><input name="website" style="display:none" tabindex="-1" autocomplete="off">
<label>Nama lengkap calon siswa *<input name="full_name" required></label><label>Jenis kelamin<select name="gender"><option value="">Pilih</option><option value="L">Laki-laki</option><option value="P">Perempuan</option></select></label>
<label>Tempat lahir<input name="birth_place"></label><label>Tanggal lahir<input type="date" name="birth_date"></label><label>Asal sekolah<input name="origin_school"></label><label>Mendaftar ke kelas/jenjang<input name="target_class" placeholder="Kelas 1 / 7 / 10"></label>
<label>Nama orang tua/wali *<input name="parent_name" required></label><label>No. HP/WA orang tua *<input name="parent_phone" inputmode="tel" required></label><label class="span-2">Email<input type="email" name="email"></label><label class="span-2">Alamat<textarea name="address" rows="2"></textarea></label>
<div class="span-2"><strong>Berkas</strong> <span class="muted">(JPG/PNG/PDF, maks 3 MB per berkas)</span></div>
<label>Akta kelahiran<input type="file" name="doc_akta" accept="image/*,application/pdf"></label><label>Kartu keluarga<input type="file" name="doc_kk" accept="image/*,application/pdf"></label><label>Rapor / ijazah terakhir<input type="file" name="doc_rapor" accept="image/*,application/pdf"></label><label>Pas foto<input type="file" name="doc_foto" accept="image/*"></label>
<div class="form-actions"><button class="btn primary">Kirim pendaftaran</button></div></form></section><?php endif; ?>
<?php else: ?>
<section class="panel form-panel"><form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="check"><label>Nomor pendaftaran<input name="registration_no" required placeholder="PPDB-2026-0001"></label><label>Kode cek<input name="check_code" required></label><div class="form-actions"><button class="btn primary">Cek</button></div></form></section>
<?php if ($result === false): ?><div class="alert danger">Data tidak ditemukan. Periksa nomor pendaftaran dan kode cek.</div>
<?php elseif ($result): $st = $result['status']; $shown = $result['announced'] || in_array($st, ['draft','diverifikasi'], true); ?>
<section class="panel"><h2><?=e($result['full_name'])?></h2><p>No. <?=e($result['registration_no'])?></p>
<?php if (!$shown): ?><p><span class="ap-pill info">Sedang diproses</span> Hasil seleksi belum diumumkan.</p>
<?php elseif ($st === 'diterima'): ?><div class="alert success"><strong>Selamat! Anda DITERIMA<?=$result['target_class'] ? ' di ' . e($result['target_class']) : ''?>.</strong> Silakan lakukan daftar ulang sesuai informasi sekolah.</div>
<?php elseif ($st === 'ditolak'): ?><div class="alert danger">Mohon maaf, Anda belum diterima.</div>
<?php else: ?><p><span class="ap-pill warn"><?=$st === 'draft' ? 'Menunggu verifikasi berkas' : 'Berkas terverifikasi, menunggu pengumuman'?></span></p><?php endif; ?>
<?php if ($result['verify_note']): ?><p class="muted">Catatan panitia: <?=e($result['verify_note'])?></p><?php endif; ?></section><?php endif; ?>
<?php endif; ?>
<p class="muted" style="text-align:center;margin-top:24px"><?=e($school['school_address'] ?? '')?> · <?=e($school['school_phone'] ?? '')?></p></div></body></html>
<?php exit; }

/* ======================= Panel admin ======================= */
require_role(['super_admin','admin_tu','operator']);
require_feature_access('ppdb_online');
$me = (int)current_user()['id'];
$success = ap_flash();

if (!empty($_GET['file'])) {
    $st = $pdo->prepare('SELECT file_path FROM admission_files WHERE id=?'); $st->execute([(int)$_GET['file']]); ap_send_file((string)$st->fetchColumn());
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'settings') {
            ap_set($pdo, 'ppdb_open', empty($_POST['ppdb_open']) ? '0' : '1'); ap_set($pdo, 'ppdb_year', mb_substr(trim((string)$_POST['ppdb_year']), 0, 20));
            ap_set($pdo, 'ppdb_info', mb_substr(trim((string)$_POST['ppdb_info']), 0, 2000)); ap_set($pdo, 'ppdb_reregistration_fee', (string)max(0, (float)str_replace('.', '', (string)$_POST['fee'])));
            ap_go('ppdb_online.php?tab=pengaturan', 'Pengaturan PPDB disimpan.');
        }
        if ($action === 'decide') {
            $st = in_array($_POST['status'] ?? '', ['draft','diverifikasi','diterima','ditolak'], true) ? $_POST['status'] : 'draft';
            $pdo->prepare('UPDATE admissions SET status=?, verify_note=? WHERE id=?')->execute([$st, trim((string)$_POST['verify_note']) ?: null, (int)$_POST['id']]);
            audit_log($pdo, 'ppdb_status', 'id=' . (int)$_POST['id'] . ' ' . $st); ap_go('ppdb_online.php?id=' . (int)$_POST['id'], 'Status pendaftar diperbarui.');
        }
        if ($action === 'announce') {
            $on = ($_POST['on'] ?? '1') === '1' ? 1 : 0;
            $n = $pdo->prepare("UPDATE admissions SET announced=? WHERE status IN ('diterima','ditolak')" . (ap_setting('ppdb_year') !== '' ? ' AND (academic_year=? OR academic_year IS NULL)' : '')); $n->execute(ap_setting('ppdb_year') !== '' ? [$on, ap_setting('ppdb_year')] : [$on]);
            ap_go('ppdb_online.php', $on ? 'Hasil seleksi diumumkan (' . $n->rowCount() . ' pendaftar). Pendaftar dapat mengecek di halaman publik.' : 'Pengumuman ditarik.');
        }
        if ($action === 'enroll') {
            $st = $pdo->prepare("SELECT * FROM admissions WHERE id=? AND status='diterima'"); $st->execute([(int)$_POST['id']]); $a = $st->fetch();
            if (!$a) throw new RuntimeException('Hanya pendaftar berstatus diterima yang dapat dijadikan siswa.');
            if ($a['student_id']) throw new RuntimeException('Pendaftar ini sudah menjadi siswa.');
            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO students (full_name, email, gender, birth_place, birth_date, class_id, parent_name, parent_phone, address, status, entry_year) VALUES (?,?,?,?,?,?,?,?,?,'aktif',?)")
                ->execute([$a['full_name'], $a['email'], $a['gender'], $a['birth_place'], $a['birth_date'], ((int)$_POST['class_id']) ?: null, $a['parent_name'], $a['parent_phone'], $a['address'], (int)date('Y')]);
            $sid = (int)$pdo->lastInsertId(); $invId = null;
            $pdo->prepare('INSERT INTO student_history (student_id, event_type, to_class, event_date, notes, created_by) VALUES (?,?,?,?,?,?)')->execute([$sid, 'mutasi_masuk', null, date('Y-m-d'), 'PPDB ' . $a['registration_no'], $me]);
            if ($a['origin_school']) $pdo->prepare('INSERT INTO student_education (student_id, level, school_name) VALUES (?,?,?)')->execute([$sid, 'Asal sekolah', $a['origin_school']]);
            $fee = (float)ap_setting('ppdb_reregistration_fee');
            if ($fee > 0) {
                $ft = $pdo->query("SELECT id FROM fee_types WHERE name='Daftar Ulang' LIMIT 1")->fetchColumn();
                if (!$ft) { $pdo->prepare("INSERT INTO fee_types (name, amount, period, description) VALUES ('Daftar Ulang', ?, 'sekali', 'Dibuat otomatis dari PPDB')")->execute([$fee]); $ft = (int)$pdo->lastInsertId(); }
                $pdo->prepare("INSERT INTO invoices (student_id, fee_type_id, invoice_no, amount, due_date, period_label, status) VALUES (?,?,?,?,?,?,'belum_bayar')")->execute([$sid, $ft, ap_next_number($pdo, 'invoices', 'invoice_no', 'INV-' . date('ym') . '-'), $fee, date('Y-m-d', strtotime('+14 days')), 'PPDB ' . (ap_setting('ppdb_year') ?: date('Y'))]);
                $invId = (int)$pdo->lastInsertId();
            }
            $pdo->prepare('UPDATE admissions SET student_id=?, invoice_id=? WHERE id=?')->execute([$sid, $invId, $a['id']]);
            $pdo->commit(); audit_log($pdo, 'ppdb_enrolled', $a['registration_no'] . ' -> student ' . $sid);
            ap_go('ppdb_online.php?id=' . $a['id'], 'Pendaftar dijadikan siswa' . ($invId ? ' dan tagihan daftar ulang dibuat' : '') . '. Lengkapi NISN & akun login di Data Siswa.');
        }
    } catch (Throwable $ex) { if ($pdo->inTransaction()) $pdo->rollBack(); $error = $ex instanceof RuntimeException ? $ex->getMessage() : 'Gagal: ' . $ex->getMessage(); }
}

$tab = (string)($_GET['tab'] ?? 'pendaftar');
ap_page_start('PPDB Online', 'PENERIMAAN PESERTA DIDIK BARU', 'Formulir publik, verifikasi berkas, pengumuman, dan daftar ulang.');
echo ap_alerts($success, $error);
echo ap_tabs(['pendaftar' => 'Pendaftar', 'pengaturan' => 'Pengaturan & tautan'], $tab === 'pengaturan' ? 'pengaturan' : 'pendaftar', 'ppdb_online.php');
$statusPill = fn($s) => '<span class="ap-pill ' . (['draft' => 'warn', 'diverifikasi' => 'info', 'diterima' => 'ok', 'ditolak' => 'bad'][$s] ?? '') . '">' . e($s === 'draft' ? 'baru' : $s) . '</span>';

if ($tab === 'pengaturan'): ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Pengaturan PPDB</h2></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="settings">
<label><span><input type="checkbox" name="ppdb_open" value="1" <?=ap_setting('ppdb_open') === '1' ? 'checked' : ''?>> Pendaftaran dibuka</span></label><label>Tahun ajaran PPDB<input name="ppdb_year" value="<?=e(ap_setting('ppdb_year'))?>" placeholder="2027/2028"></label>
<label>Biaya daftar ulang (0 = tanpa tagihan)<input name="fee" value="<?=e((int)ap_setting('ppdb_reregistration_fee'))?>" inputmode="numeric"></label><span></span>
<label class="span-2">Informasi untuk pendaftar (jadwal, syarat, kontak)<textarea name="ppdb_info" rows="4"><?=e(ap_setting('ppdb_info'))?></textarea></label><div class="form-actions"><button class="btn primary">Simpan</button></div></form></section>
<section class="panel"><div class="panel-heading"><div><h2>Tautan publik</h2><p class="muted">Bagikan ke calon orang tua (website, WhatsApp, media sosial).</p></div></div>
<p>Formulir: <a class="text-link" target="_blank" href="ppdb_online.php?daftar=1"><?=e(ap_abs_url('ppdb_online.php?daftar=1'))?></a></p><p>Cek status & pengumuman: <a class="text-link" target="_blank" href="ppdb_online.php?cek=1"><?=e(ap_abs_url('ppdb_online.php?cek=1'))?></a></p></section>
<?php elseif (!empty($_GET['id'])):
    $st = $pdo->prepare('SELECT * FROM admissions WHERE id=?'); $st->execute([(int)$_GET['id']]); $a = $st->fetch();
    $files = $pdo->prepare('SELECT * FROM admission_files WHERE admission_id=?'); $files->execute([(int)$_GET['id']]); $files = $files->fetchAll(); ?>
<p><a class="text-link" href="ppdb_online.php">← Semua pendaftar</a></p>
<?php if ($a): ?><div class="ap-grid"><section class="panel"><div class="panel-heading"><div><h2><?=e($a['full_name'])?></h2><p class="muted"><?=e($a['registration_no'])?> · <?=e(date('d/m/Y H:i', strtotime($a['created_at'])))?></p></div><?=$statusPill($a['status'])?></div>
<table class="data-table ap-table-tight"><tbody><?php foreach (['Jenis kelamin' => $a['gender'], 'Tempat, tgl lahir' => trim(($a['birth_place'] ?? '') . ', ' . ap_date($a['birth_date']), ', '), 'Asal sekolah' => $a['origin_school'], 'Tujuan' => $a['target_class'], 'Orang tua' => $a['parent_name'], 'HP' => $a['parent_phone'], 'Email' => $a['email'], 'Alamat' => $a['address'], 'Tahun ajaran' => $a['academic_year']] as $k => $v): ?><tr><td><?=e($k)?></td><td><?=e($v)?></td></tr><?php endforeach; ?></tbody></table>
<?php if ($a['parent_phone']): ?><p><a class="btn tiny" target="_blank" href="<?=e(ap_wa_link($a['parent_phone'], "Assalamu'alaikum Bapak/Ibu " . $a['parent_name'] . ', terkait pendaftaran ' . $a['full_name'] . ' (' . $a['registration_no'] . ') ...'))?>"><i class="fa-brands fa-whatsapp"></i> Hubungi orang tua</a></p><?php endif; ?></section>
<section class="panel"><div class="panel-heading"><div><h2>Berkas</h2></div></div><?php if (!$files): ?><p class="muted">Tidak ada berkas.</p><?php endif; ?><?php foreach ($files as $f): ?><p><a class="btn tiny" target="_blank" href="ppdb_online.php?file=<?=(int)$f['id']?>"><?=e($f['label'])?></a></p><?php endforeach; ?>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="decide"><input type="hidden" name="id" value="<?=(int)$a['id']?>"><label>Status<select name="status"><?php foreach (['draft' => 'Baru', 'diverifikasi' => 'Berkas terverifikasi', 'diterima' => 'Diterima', 'ditolak' => 'Ditolak'] as $k => $l): ?><option value="<?=$k?>" <?=$a['status'] === $k ? 'selected' : ''?>><?=$l?></option><?php endforeach; ?></select></label><label>Catatan untuk pendaftar<input name="verify_note" value="<?=e($a['verify_note'])?>"></label><div class="form-actions"><button class="btn primary">Simpan</button></div></form>
<?php if ($a['status'] === 'diterima' && !$a['student_id']): ?><form method="post" class="data-form" style="margin-top:12px"><?=ap_csrf_field()?><input type="hidden" name="action" value="enroll"><input type="hidden" name="id" value="<?=(int)$a['id']?>"><label>Masukkan ke kelas<select name="class_id"><?=ap_options(ap_classes($pdo), '', 'id', 'label', 'Belum ditentukan')?></select></label><div class="form-actions"><button class="btn primary">Jadikan siswa + tagihan daftar ulang</button></div></form>
<?php elseif ($a['student_id']): ?><div class="alert success">Sudah menjadi siswa. <a class="text-link" href="kesiswaan.php?tab=profil&student_id=<?=(int)$a['student_id']?>">Buka profil</a><?php if ($a['invoice_id']): ?> · <a class="text-link" href="keuangan.php?tab=riwayat&invoice=<?=(int)$a['invoice_id']?>">Tagihan daftar ulang</a><?php endif; ?></div><?php endif; ?></section></div><?php endif; ?>
<?php else:
    $f = (string)($_GET['status'] ?? '');
    $st = $pdo->prepare('SELECT a.*, (SELECT COUNT(*) FROM admission_files x WHERE x.admission_id=a.id) AS files FROM admissions a' . ($f !== '' ? ' WHERE a.status=?' : '') . ' ORDER BY a.id DESC LIMIT 500'); $st->execute($f !== '' ? [$f] : []); $rows = $st->fetchAll();
    $cnt = array_column($pdo->query('SELECT status, COUNT(*) n FROM admissions GROUP BY status')->fetchAll(), 'n', 'status'); ?>
<div class="ap-kpis"><?php foreach (['draft' => 'Baru', 'diverifikasi' => 'Terverifikasi', 'diterima' => 'Diterima', 'ditolak' => 'Ditolak'] as $k => $l): ?><a class="ap-kpi" style="text-decoration:none;color:inherit" href="ppdb_online.php?status=<?=$k?>"><span><?=$l?></span><strong><?=(int)($cnt[$k] ?? 0)?></strong></a><?php endforeach; ?></div>
<section class="panel"><div class="panel-heading"><div><h2>Pendaftar<?=$f !== '' ? ' — ' . e($f) : ''?></h2><p class="muted">Pendaftaran <?=ap_setting('ppdb_open') === '1' ? '<strong>dibuka</strong>' : 'ditutup'?>. <a class="text-link" href="ppdb_online.php?tab=pengaturan">Pengaturan & tautan</a></p></div>
<div class="ap-actions"><form method="post"><?=ap_csrf_field()?><input type="hidden" name="action" value="announce"><input type="hidden" name="on" value="1"><button class="btn primary" onclick="return confirm('Umumkan hasil untuk semua pendaftar berstatus diterima/ditolak?')">Umumkan hasil</button></form><form method="post"><?=ap_csrf_field()?><input type="hidden" name="action" value="announce"><input type="hidden" name="on" value="0"><button class="btn">Tarik pengumuman</button></form></div></div>
<div class="table-wrap"><table class="data-table"><thead><tr><th>No.</th><th>Nama</th><th>Asal sekolah</th><th>Tujuan</th><th>HP ortu</th><th>Berkas</th><th>Status</th><th>Diumumkan</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><td><?=e($r['registration_no'])?></td><td><?=e($r['full_name'])?></td><td><?=e($r['origin_school'])?></td><td><?=e($r['target_class'])?></td><td><?=e($r['parent_phone'])?></td><td><?=(int)$r['files']?></td><td><?=$statusPill($r['status'])?></td><td><?=$r['announced'] ? '✔' : '-'?></td><td><a class="btn tiny primary" href="ppdb_online.php?id=<?=(int)$r['id']?>">Periksa</a></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$rows): ?><div class="empty-state"><strong>Belum ada pendaftar</strong></div><?php endif; ?></section>
<?php endif;
ap_page_end();
