<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/letters.php';
require_role(array_merge(LETTER_MANAGERS, LETTER_READERS));
require_feature_access('letters');
letters_ensure_schema($pdo);

$canManage = letter_can_manage();
$me = (int)current_user()['id'];
$view = (string)($_GET['view'] ?? '');
$error = ''; $success = (string)($_SESSION['letter_flash'] ?? ''); unset($_SESSION['letter_flash']);
function letter_go(string $url, string $msg = ''): never { if ($msg !== '') $_SESSION['letter_flash'] = $msg; redirect($url); }

/* ---------------- Berkas scan (privat) ---------------- */
if ($view === 'file') {
    $l = letter_find($pdo, (int)($_GET['id'] ?? 0));
    $file = LETTER_STORAGE . '/' . basename((string)($l['file_path'] ?? ''));
    if (!letter_can_view($l) || empty($l['file_path']) || !is_file($file)) { http_response_code(404); exit('Berkas tidak ditemukan.'); }
    header('Content-Type: ' . ($l['file_mime'] ?: 'application/octet-stream'));
    header('Content-Length: ' . filesize($file));
    header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $l['number']) . '.' . pathinfo($file, PATHINFO_EXTENSION) . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($file);
    exit;
}

/* ---------------- Aksi ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'dispo_update') {
            // Penerima disposisi melaporkan tindak lanjut.
            $l = letter_find($pdo, (int)($_POST['letter_id'] ?? 0));
            if (!letter_can_view($l)) throw new RuntimeException('Surat tidak ditemukan.');
            $status = in_array($_POST['disposition_status'] ?? '', ['baru','dibaca','selesai'], true) ? $_POST['disposition_status'] : 'dibaca';
            $pdo->prepare('UPDATE letters SET disposition_status=?, disposition_note=? WHERE id=?')->execute([$status, mb_substr(trim((string)($_POST['disposition_note'] ?? '')), 0, 255) ?: null, $l['id']]);
            audit_log($pdo, 'letter_disposition_' . $status, $l['number']);
            if ($status === 'selesai' && (int)$l['disposition_to'] === $me) notify_admin($pdo, 'Disposisi selesai: ' . $l['subject'], current_user()['name'] . ' menyelesaikan disposisi surat ' . $l['number'] . '.', 'disposisi');
            letter_go('letters.php?view=form&id=' . $l['id'], 'Status disposisi diperbarui.');
        }
        if (!$canManage) throw new RuntimeException('Anda hanya dapat menindaklanjuti disposisi surat.');

        if ($action === 'letter_save') {
            $id = (int)($_POST['letter_id'] ?? 0); $dir = ($_POST['direction'] ?? '') === 'in' ? 'in' : 'out';
            $date = trim((string)($_POST['letter_date'] ?? '')) ?: date('Y-m-d'); $subject = trim((string)($_POST['subject'] ?? ''));
            if (!valid_date($date) || $subject === '') throw new RuntimeException('Tanggal dan perihal wajib diisi.');
            $old = $id ? letter_find($pdo, $id) : [];
            if ($id && !$old) throw new RuntimeException('Surat tidak ditemukan.');
            $dispoTo = (int)($_POST['disposition_to'] ?? 0);
            $data = ['letter_date' => $date, 'subject' => mb_substr($subject, 0, 220), 'party' => mb_substr(trim((string)($_POST['party'] ?? '')), 0, 200) ?: null,
                     'external_number' => mb_substr(trim((string)($_POST['external_number'] ?? '')), 0, 80) ?: null,
                     'attachment_note' => mb_substr(trim((string)($_POST['attachment_note'] ?? '')), 0, 120) ?: null,
                     'body' => (string)($_POST['body'] ?? '') ?: null, 'student_id' => (int)($_POST['student_id'] ?? 0) ?: null, 'teacher_id' => (int)($_POST['teacher_id'] ?? 0) ?: null,
                     'signatory_id' => (int)($_POST['signatory_id'] ?? 0) ?: null, 'disposition' => mb_substr(trim((string)($_POST['disposition'] ?? '')), 0, 255) ?: null,
                     'disposition_to' => $dispoTo ?: null];
            if (!$id) $data['template_id'] = (int)($_POST['template_id'] ?? 0) ?: null;   // template terkunci saat edit
            if ($old && (int)$old['disposition_to'] !== $dispoTo) $data['disposition_status'] = 'baru';
            $file = letter_upload('scan', ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'], 8 * 1048576, $dir . '_', true);
            if ($file) { $data['file_path'] = $file['path']; $data['file_mime'] = $file['mime']; }
            if ($id) {
                if ($file && $old['file_path']) letter_delete_file($old['file_path'], true);
                if ($data['body'] !== null) $data['body'] = letter_fill($pdo, $data['body'], $data + ['number' => $old['number']]);
                $set = implode(',', array_map(fn($k) => "$k=?", array_keys($data)));
                $pdo->prepare("UPDATE letters SET $set WHERE id=?")->execute([...array_values($data), $id]);
                audit_log($pdo, 'letter_updated', $old['number']);
                $number = $old['number'];
            } else {
                $code = $dir === 'in' ? 'SM' : (strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($_POST['code'] ?? ''))) ?: 'UM');
                $code = substr($code, 0, 12); $year = (int)substr($date, 0, 4);
                $fmt = letter_setting($pdo, $dir === 'in' ? 'letter_in_format' : 'letter_format');
                for ($try = 0; $try < 5; $try++) {   // nomor urut aman dari tabrakan (UNIQUE + ulang)
                    $q = $pdo->prepare('SELECT COALESCE(MAX(seq),0)+1 FROM letters WHERE direction=? AND year=? AND code=?'); $q->execute([$dir, $year, $code]);
                    $seq = (int)$q->fetchColumn();
                    $number = mb_substr(letter_format_number($fmt, $seq, $code, $date, letter_setting($pdo, 'school_code')), 0, 80);
                    $row = $data + ['direction' => $dir, 'year' => $year, 'code' => $code, 'seq' => $seq, 'number' => $number, 'verify_token' => new_token(), 'created_by' => $me];
                    if ($row['body'] !== null) $row['body'] = letter_fill($pdo, $row['body'], $row);
                    try {
                        $pdo->prepare('INSERT INTO letters (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
                        $id = (int)$pdo->lastInsertId();
                        break;
                    } catch (PDOException $ex) { if ($try === 4 || $ex->getCode() !== '23000') throw $ex; }
                }
                audit_log($pdo, 'letter_created', $number);
            }
            if ($dispoTo && (!$old || (int)$old['disposition_to'] !== $dispoTo))
                notify_admin($pdo, 'Disposisi surat: ' . $subject, 'Surat ' . $number . ' didisposisikan. Buka menu Arsip Surat → Disposisi untuk saya.' . ($data['disposition'] ? ' Instruksi: ' . $data['disposition'] : ''), 'disposisi', $dispoTo);
            letter_go('letters.php?view=form&id=' . $id, 'Surat disimpan dengan nomor ' . $number . '.');
        }
        if ($action === 'letter_delete') {
            $l = letter_find($pdo, (int)($_POST['letter_id'] ?? 0));
            if (!$l) throw new RuntimeException('Surat tidak ditemukan.');
            $pdo->prepare('DELETE FROM letters WHERE id=?')->execute([$l['id']]);
            letter_delete_file($l['file_path'], true);
            audit_log($pdo, 'letter_deleted', $l['number']);
            letter_go('letters.php?dir=' . $l['direction'], 'Surat ' . $l['number'] . ' dihapus dari arsip.');
        }
        if ($action === 'template_save') {
            $id = (int)($_POST['template_id'] ?? 0); $name = trim((string)($_POST['name'] ?? '')); $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($_POST['code'] ?? '')));
            if ($name === '' || $code === '') throw new RuntimeException('Nama dan kode template wajib diisi.');
            $v = [mb_substr($name, 0, 120), substr($code, 0, 12), mb_substr(trim((string)($_POST['subject'] ?? '')), 0, 200) ?: null, (string)($_POST['body'] ?? ''), isset($_POST['is_active']) ? 1 : 0];
            if ($id) $pdo->prepare('UPDATE letter_templates SET name=?,code=?,subject=?,body=?,is_active=? WHERE id=?')->execute([...$v, $id]);
            else $pdo->prepare('INSERT INTO letter_templates (name,code,subject,body,is_active) VALUES (?,?,?,?,?)')->execute($v);
            audit_log($pdo, 'letter_template_saved', $name);
            letter_go('letters.php?dir=tpl', 'Template disimpan.');
        }
        if ($action === 'template_delete') {
            $pdo->prepare('DELETE FROM letter_templates WHERE id=?')->execute([(int)($_POST['template_id'] ?? 0)]);
            letter_go('letters.php?dir=tpl', 'Template dihapus. Surat yang sudah dibuat tidak berubah.');
        }
        if ($action === 'kop_save') {
            $def = letter_defaults();
            letter_setting_save($pdo, [
                'kop_tagline' => mb_substr(trim((string)($_POST['kop_tagline'] ?? '')), 0, 150), 'kop_city' => mb_substr(trim((string)($_POST['kop_city'] ?? '')), 0, 60),
                'kop_color' => preg_match('/^#[0-9a-fA-F]{6}$/', (string)($_POST['kop_color'] ?? '')) ? $_POST['kop_color'] : $def['kop_color'],
                'school_code' => mb_substr(trim((string)($_POST['school_code'] ?? '')), 0, 20),
                'letter_format' => mb_substr(trim((string)($_POST['letter_format'] ?? '')) ?: $def['letter_format'], 0, 80),
                'letter_in_format' => mb_substr(trim((string)($_POST['letter_in_format'] ?? '')) ?: $def['letter_in_format'], 0, 80),
                'letter_sign_mode' => ($_POST['letter_sign_mode'] ?? '') === 'qr' ? 'qr' : 'signature',
                'default_signatory' => (string)(int)($_POST['default_signatory'] ?? 0)]);
            audit_log($pdo, 'letter_settings_saved', 'Kop & format nomor surat');
            letter_go('letters.php?dir=tpl', 'Pengaturan kop & nomor surat disimpan.');
        }
        if ($action === 'signer_save') {
            $id = (int)($_POST['signer_id'] ?? 0); $name = trim((string)($_POST['name'] ?? '')); $title = trim((string)($_POST['title'] ?? ''));
            if ($name === '' || $title === '') throw new RuntimeException('Nama dan jabatan penanda tangan wajib diisi.');
            $sig = letter_upload('signature', ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'], 2 * 1048576, 'ttd_', false);
            $v = [mb_substr($name, 0, 150), mb_substr($title, 0, 150), mb_substr(trim((string)($_POST['nip'] ?? '')), 0, 40) ?: null, isset($_POST['is_active']) ? 1 : 0];
            if ($id) {
                if ($sig) { $q = $pdo->prepare('SELECT signature_path FROM letter_signatories WHERE id=?'); $q->execute([$id]); letter_delete_file($q->fetchColumn() ?: null, false); }
                $pdo->prepare('UPDATE letter_signatories SET name=?,title=?,nip=?,is_active=?,signature_path=COALESCE(?,signature_path) WHERE id=?')->execute([...$v, $sig['path'] ?? null, $id]);
            } else $pdo->prepare('INSERT INTO letter_signatories (name,title,nip,is_active,signature_path) VALUES (?,?,?,?,?)')->execute([...$v, $sig['path'] ?? null]);
            audit_log($pdo, 'letter_signatory_saved', $name);
            letter_go('letters.php?dir=tpl', 'Penanda tangan disimpan.');
        }
        if ($action === 'signer_delete') {
            $id = (int)($_POST['signer_id'] ?? 0);
            $q = $pdo->prepare('SELECT signature_path FROM letter_signatories WHERE id=?'); $q->execute([$id]); $path = $q->fetchColumn();
            $q = $pdo->prepare('SELECT COUNT(*) FROM letters WHERE signatory_id=?'); $q->execute([$id]);
            if ((int)$q->fetchColumn() > 0) {
                $pdo->prepare('UPDATE letter_signatories SET is_active=0 WHERE id=?')->execute([$id]);
                letter_go('letters.php?dir=tpl', 'Penanda tangan sudah dipakai pada surat, jadi hanya dinonaktifkan agar cetak ulang tetap benar.');
            }
            $pdo->prepare('DELETE FROM letter_signatories WHERE id=?')->execute([$id]);
            letter_delete_file($path ?: null, false);
            letter_go('letters.php?dir=tpl', 'Penanda tangan dihapus.');
        }
        throw new RuntimeException('Aksi tidak dikenal.');
    } catch (Throwable $e) {
        $error = $e instanceof RuntimeException ? $e->getMessage() : 'Gagal memproses surat: ' . $e->getMessage();
    }
}

/* ---------------- Cetak surat / lembar disposisi ---------------- */
if ($view === 'print') {
    $l = letter_find($pdo, (int)($_GET['id'] ?? 0));
    if (!letter_can_view($l)) { http_response_code(404); exit('Surat tidak ditemukan.'); }
    if (empty($l['verify_token'])) { $l['verify_token'] = new_token(); $pdo->prepare('UPDATE letters SET verify_token=? WHERE id=?')->execute([$l['verify_token'], $l['id']]); }
    $in = $l['direction'] === 'in'; $color = kop_color($pdo); $school = letter_school($pdo);
    $verify = app_base_url() . '/letter-verify.php?t=' . $l['verify_token'];
    $city = letter_setting($pdo, 'kop_city');
    $verifyHtml = letter_sign_uses_qr($pdo, $l) ? '<div></div>' : '<div class="verify"><div data-qr="' . e($verify) . '" data-size="74"></div><div><b>SCAN KEASLIAN ' . ($in ? 'DISPOSISI' : 'SURAT') . '</b><br>' . e($l['number']) . '<br>Terdaftar di arsip ' . e($school['school_name'] ?? '') . '</div></div>'; ?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><?=app_icon_tags(false)?><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title><?= e($l['number']) ?> · <?= e($l['subject']) ?></title>
<style>*{box-sizing:border-box}body{margin:0;background:#e5e7eb;font:12pt/1.55 'Times New Roman',Georgia,serif;color:#111}
<?= kop_css($color) ?>
.bar{max-width:210mm;margin:10px auto;text-align:right;font-family:Arial}.bar button,.bar a{background:<?= e($color) ?>;color:#fff;border:0;padding:9px 16px;border-radius:5px;font-size:14px;cursor:pointer;text-decoration:none;display:inline-block}.bar a{background:#475569;margin-right:6px}.bar small{display:block;color:#475569;margin-top:4px}
.page{width:210mm;min-height:297mm;margin:0 auto 20px;background:#fff;padding:12mm 20mm 16mm;box-shadow:0 0 10px rgba(0,0,0,.15)}
.meta{display:flex;justify-content:space-between;gap:10mm;margin-bottom:14px}.meta table td{padding:0 6px 0 0;vertical-align:top}
.to{margin-bottom:14px}.body{white-space:pre-wrap;text-align:justify}
.sign-area{display:flex;justify-content:space-between;align-items:flex-end;gap:10mm;margin-top:22px;break-inside:avoid;page-break-inside:avoid}.sign{width:72mm;text-align:center;line-height:1.4;flex:none}.sg-row{height:27mm;display:flex;align-items:center;justify-content:center;margin:2mm 0 1mm}
.sign img.sig{max-height:27mm;max-width:58mm;display:block;object-fit:contain;mix-blend-mode:multiply}.sign .nm{font-weight:bold;text-decoration:underline}
.sg-qr [data-qr]{line-height:0;display:inline-block;padding:1mm;background:#fff}
.verify{display:flex;align-items:center;gap:3mm;font:7.5pt/1.35 Arial,sans-serif;color:#374151;max-width:85mm}.verify [data-qr]{line-height:0;padding:1mm;background:#fff;border:.3mm solid <?= e($color) ?>}.verify b{color:<?= e($color) ?>}
h2.ttl{text-align:center;font:bold 14pt Arial;margin:4px 0 14px;color:<?= e($color) ?>;letter-spacing:1px}
table.grid{width:100%;border-collapse:collapse;font-size:11.5pt}table.grid td{border:1px solid #6b7280;padding:6px 8px;vertical-align:top}table.grid td.k{width:34%;font-weight:bold;background:#f3f4f6}
@page{size:A4;margin:0}@media print{body{background:#fff}.bar{display:none}.page{margin:0;box-shadow:none}}</style></head><body>
<div class="bar"><a href="letters.php?view=form&id=<?= (int)$l['id'] ?>">← Kembali</a><button onclick="window.print()">Cetak / Simpan PDF (A4)</button><small>Kertas A4, margin None. Warna kop, tanda tangan &amp; QR ikut tercetak.</small></div>
<div class="page">
<?= kop_html($pdo) ?>
<?php if (!$in): ?>
<div class="meta"><table><tr><td>Nomor</td><td>: <?= e($l['number']) ?></td></tr><tr><td>Lampiran</td><td>: <?= e($l['attachment_note'] ?: '-') ?></td></tr><tr><td>Perihal</td><td>: <b><?= e($l['subject']) ?></b></td></tr></table>
<div class="text-nowrap"><?= $city !== '' ? e($city) . ', ' : '' ?><?= e(id_date((string)$l['letter_date'])) ?></div></div>
<?php if ($l['party'] && !str_contains((string)$l['body'], (string)$l['party'])): ?><div class="to">Kepada Yth.<br><b><?= e($l['party']) ?></b><br>di tempat</div><?php endif; ?>
<div class="body"><?= e((string)$l['body']) ?></div>
<div class="sign-area"><?= $verifyHtml ?><?= letter_sign_html($pdo, $l, 'Hormat kami,', $verify) ?></div>
<?php else: ?>
<h2 class="ttl">LEMBAR DISPOSISI SURAT MASUK</h2>
<table class="grid">
<tr><td class="k">Nomor agenda</td><td><?= e($l['number']) ?></td></tr>
<tr><td class="k">Tanggal diterima</td><td><?= e(id_date((string)$l['letter_date'])) ?></td></tr>
<tr><td class="k">Nomor surat pengirim</td><td><?= e($l['external_number'] ?: '-') ?></td></tr>
<tr><td class="k">Pengirim</td><td><?= e($l['party'] ?: '-') ?></td></tr>
<tr><td class="k">Perihal</td><td><b><?= e($l['subject']) ?></b></td></tr>
<tr><td class="k">Ringkasan isi</td><td style="white-space:pre-wrap"><?= e((string)($l['body'] ?: '-')) ?></td></tr>
<tr><td class="k">Diteruskan kepada</td><td><?= e($l['dispo_name'] ?: '-') ?></td></tr>
<tr><td class="k">Instruksi disposisi</td><td style="white-space:pre-wrap;height:30mm"><?= e((string)($l['disposition'] ?: '-')) ?></td></tr>
<tr><td class="k">Tindak lanjut</td><td style="white-space:pre-wrap;height:22mm"><?= e((string)($l['disposition_note'] ?: '')) ?></td></tr>
</table>
<div class="sign-area"><?= $verifyHtml ?><?= letter_sign_html($pdo, $l, 'Mengetahui,', $verify) ?></div>
<?php endif; ?>
</div><?= qr_scripts() ?></body></html>
<?php exit; }

/* ---------------- Halaman ---------------- */
$pageTitle = 'Arsip Surat';
$dispoLabels = ['baru' => 'Baru', 'dibaca' => 'Dibaca', 'selesai' => 'Selesai'];
$myDispoCount = 0;
try { $q = $pdo->prepare("SELECT COUNT(*) FROM letters WHERE disposition_to=? AND disposition_status<>'selesai'"); $q->execute([$me]); $myDispoCount = (int)$q->fetchColumn(); } catch (Throwable $e) {}
$dir = (string)($_GET['dir'] ?? ($canManage ? 'out' : 'mine'));
if (!in_array($dir, $canManage ? ['out','in','mine','tpl'] : ['mine'], true)) $dir = $canManage ? 'out' : 'mine';
require __DIR__ . '/views/header.php';
?>
<style>
.letter-tabs{display:flex;gap:8px;flex-wrap:wrap}.letter-tabs .btn{background:#fff;border:1px solid var(--line);color:var(--ink)}.letter-tabs .btn.primary{background:var(--primary);color:#fff;border-color:var(--primary)}
.letter-badge{display:inline-block;min-width:18px;padding:1px 6px;border-radius:9px;background:#ef4444;color:#fff;font-size:10px}
.letter-grid{display:grid;grid-template-columns:minmax(0,2fr) minmax(0,1fr);gap:18px;align-items:start}@media(max-width:980px){.letter-grid{grid-template-columns:1fr}}
.letter-body{font-family:'Times New Roman',serif;font-size:15px;line-height:1.5;min-height:340px}
.letter-number{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px}
.pill{display:inline-block;padding:3px 9px;border-radius:999px;font-size:11px;font-weight:700;background:#eef2f7;color:#475569}.pill.baru{background:#fff4e5;color:#b45309}.pill.dibaca{background:#e8f0ff;color:#1d4ed8}.pill.selesai{background:#e8f9ef;color:#157347}
.placeholder-list code{display:inline-block;margin:2px 3px 2px 0;padding:2px 6px;border-radius:6px;background:#f1f5f9;font-size:11px;cursor:pointer}
.sig-thumb{max-height:42px;max-width:120px;mix-blend-mode:multiply}
.kop-prev{background:#fff;padding:8px 12px;border:1px solid var(--line);border-radius:10px;font-family:'Times New Roman',serif}.kop-prev .kop h1{font-size:14pt}.kop-prev .kop img.logo{height:50px}
.data-table td.wrap{white-space:normal;min-width:220px}
</style>
<section class="welcome-row"><div><p class="eyebrow">TATA USAHA</p><h1>Arsip Surat</h1><p class="muted">Surat keluar bernomor otomatis dengan kop sekolah &amp; QR keaslian, surat masuk dengan lembar disposisi.</p></div>
<?php if ($canManage && in_array($dir, ['out','in'], true) && $view !== 'form'): ?><a class="btn primary" href="letters.php?view=form&dir=<?= $dir ?>"><i class="fa-solid fa-plus"></i> <?= $dir === 'out' ? 'Buat surat keluar' : 'Catat surat masuk' ?></a><?php endif; ?></section>
<?php if ($success): ?><div class="alert success"><?= e($success) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($view !== 'form'): ?>
<div class="letter-tabs" style="margin-bottom:16px">
<?php if ($canManage): ?><a class="btn <?= $dir === 'out' ? 'primary' : '' ?>" href="letters.php?dir=out"><i class="fa-solid fa-paper-plane"></i> Surat keluar</a><a class="btn <?= $dir === 'in' ? 'primary' : '' ?>" href="letters.php?dir=in"><i class="fa-solid fa-inbox"></i> Surat masuk</a><?php endif; ?>
<a class="btn <?= $dir === 'mine' ? 'primary' : '' ?>" href="letters.php?dir=mine"><i class="fa-solid fa-share-from-square"></i> Disposisi untuk saya <?php if ($myDispoCount): ?><span class="letter-badge"><?= $myDispoCount ?></span><?php endif; ?></a>
<?php if ($canManage): ?><a class="btn <?= $dir === 'tpl' ? 'primary' : '' ?>" href="letters.php?dir=tpl"><i class="fa-solid fa-stamp"></i> Kop, template &amp; penanda tangan</a><?php endif; ?>
</div>
<?php endif; ?>

<?php if ($view === 'form'):
/* ---------------- Form surat ---------------- */
$l = !empty($_GET['id']) ? letter_find($pdo, (int)$_GET['id']) : [];
if (!empty($_GET['id']) && !letter_can_view($l)): ?><div class="panel"><div class="empty-state"><strong>Surat tidak ditemukan</strong><p><a class="text-link" href="letters.php">Kembali ke arsip</a></p></div></div>
<?php else:
if ($l && (int)$l['disposition_to'] === $me && $l['disposition_status'] === 'baru') {   // dibuka penerima → otomatis "dibaca"
    $pdo->prepare("UPDATE letters SET disposition_status='dibaca' WHERE id=?")->execute([$l['id']]);
    $l['disposition_status'] = 'dibaca';
}
$fdir = $l ? $l['direction'] : (($_GET['dir'] ?? 'out') === 'in' ? 'in' : 'out');
$readonly = !$canManage;
$tpls = letter_templates($pdo); $signers = letter_signatories($pdo, false);
$preTpl = []; foreach ($tpls as $t) if (!$l && strcasecmp($t['code'], (string)($_GET['template'] ?? '')) === 0) $preTpl = $t;
$defSigner = (int)($l['signatory_id'] ?? letter_setting($pdo, 'default_signatory'));
if (!$l && !$defSigner) foreach ($signers as $sg) if ((int)$sg['is_active']) { $defSigner = (int)$sg['id']; break; }
$val = fn(string $k, string $d = '') => e($l[$k] ?? $d);
$tplJson = []; foreach ($tpls as $t) $tplJson[(int)$t['id']] = ['code' => $t['code'], 'subject' => $t['subject'], 'body' => $t['body']];
$students = $teachers = $users = [];
if ($canManage) {
    $students = $pdo->query("SELECT s.id,s.full_name,s.nisn,c.name AS class_name FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.status='aktif' OR s.id=" . (int)($l['student_id'] ?? 0) . " ORDER BY s.full_name")->fetchAll();
    $teachers = $pdo->query("SELECT id,full_name,subject FROM teachers WHERE status='aktif' OR id=" . (int)($l['teacher_id'] ?? 0) . " ORDER BY full_name")->fetchAll();
    $users = $pdo->query("SELECT id,name,role FROM users WHERE is_active=1 AND role NOT IN ('siswa','orang_tua','calon_siswa','vendor_kantin','kasir_kantin') ORDER BY name")->fetchAll();
}
$dis = $readonly ? 'disabled' : '';
ob_start(); ?>
<label class="span-2"><?= $fdir === 'out' ? 'Penanda tangan' : 'Penanda tangan disposisi' ?><select name="signatory_id" id="signerSel" <?= $dis ?>><option value="0">—</option><?php foreach ($signers as $sg): if (!(int)$sg['is_active'] && (int)$sg['id'] !== $defSigner) continue; ?><option value="<?= (int)$sg['id'] ?>" data-sig="<?= e($sg['signature_path'] ?? '') ?>" <?= $defSigner === (int)$sg['id'] ? 'selected' : '' ?>><?= e($sg['name'] . ' — ' . $sg['title']) ?></option><?php endforeach; ?></select>
<span style="display:block;margin-top:6px"><img id="signerImg" class="sig-thumb" alt="" style="display:none"></span><small class="muted">Kelola di tab <a class="text-link" href="letters.php?dir=tpl">Kop, template &amp; penanda tangan</a>.</small></label>
<?php $signerField = (string)ob_get_clean(); ?>
<p><a class="text-link" href="letters.php?dir=<?= $canManage ? $fdir : 'mine' ?>">← Kembali ke arsip surat <?= $canManage ? ($fdir === 'out' ? 'keluar' : 'masuk') : 'disposisi' ?></a></p>
<?php if ($l): ?><div class="alert success letter-number"><span>Nomor: <b><?= e($l['number']) ?></b> · <?= e(id_date((string)$l['letter_date'])) ?><?= $l['creator_name'] ? ' · dicatat oleh ' . e($l['creator_name']) : '' ?></span><span class="schedule-actions">
<a class="btn tiny primary" target="_blank" href="letters.php?view=print&id=<?= (int)$l['id'] ?>"><i class="fa-solid fa-print"></i> <?= $fdir === 'out' ? 'Cetak dengan kop' : 'Cetak lembar disposisi' ?></a>
<?php if ($l['verify_token']): ?><a class="btn tiny" target="_blank" href="letter-verify.php?t=<?= e($l['verify_token']) ?>"><i class="fa-solid fa-shield-halved"></i> Halaman verifikasi</a><?php endif; ?>
<?php if ($l['file_path']): ?><a class="btn tiny" target="_blank" href="letters.php?view=file&id=<?= (int)$l['id'] ?>"><i class="fa-solid fa-paperclip"></i> Berkas scan</a><?php endif; ?></span></div><?php endif; ?>

<div class="letter-grid">
<section class="panel form-panel">
<form method="post" enctype="multipart/form-data" class="data-form" id="letterForm"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="letter_save"><input type="hidden" name="letter_id" value="<?= (int)($l['id'] ?? 0) ?>"><input type="hidden" name="direction" value="<?= $fdir ?>">
<div class="span-2 panel-heading" style="margin-bottom:0"><h2><?= $l ? ($readonly ? 'Detail surat' : 'Ubah surat') : ($fdir === 'out' ? 'Buat surat keluar' : 'Catat surat masuk') ?></h2></div>
<?php if ($fdir === 'out'): ?>
<label>Template<select name="template_id" id="tplSel" <?= $l || $readonly ? 'disabled' : '' ?>><option value="0">— tanpa template —</option><?php foreach ($tpls as $t): ?><option value="<?= (int)$t['id'] ?>" <?= (int)($l['template_id'] ?? ($preTpl['id'] ?? 0)) === (int)$t['id'] ? 'selected' : '' ?>><?= e($t['name']) ?> (<?= e($t['code']) ?>)</option><?php endforeach; ?></select></label>
<label>Kode nomor<input name="code" id="codeIn" maxlength="12" value="<?= $val('code', $preTpl['code'] ?? 'UM') ?>" <?= $l ? 'readonly' : '' ?> <?= $dis ?>></label>
<label>Tanggal surat<input type="date" name="letter_date" value="<?= $val('letter_date', date('Y-m-d')) ?>" required <?= $dis ?>></label>
<label>Lampiran<input name="attachment_note" value="<?= $val('attachment_note', '-') ?>" <?= $dis ?>></label>
<?php else: ?>
<label>Tanggal diterima<input type="date" name="letter_date" value="<?= $val('letter_date', date('Y-m-d')) ?>" required <?= $dis ?>></label>
<label>Nomor surat dari pengirim<input name="external_number" value="<?= $val('external_number') ?>" <?= $dis ?>></label>
<?php endif; ?>
<label>Perihal<input name="subject" id="subjIn" value="<?= $val('subject', $preTpl['subject'] ?? '') ?>" required <?= $dis ?>></label>
<label><?= $fdir === 'out' ? 'Tujuan / kepada' : 'Pengirim' ?><input name="party" value="<?= $val('party') ?>" <?= $dis ?>></label>
<?php if ($fdir === 'out'): ?>
<label class="span-2">Isi surat <small class="muted">(ketik bebas; placeholder seperti {nama} diisi otomatis saat disimpan)</small><textarea class="letter-body" name="body" id="bodyIn" rows="16" <?= $dis ?>><?= e($l['body'] ?? ($preTpl['body'] ?? '')) ?></textarea></label>
<?php else: ?>
<label class="span-2">Ringkasan isi<textarea name="body" rows="5" <?= $dis ?>><?= e($l['body'] ?? '') ?></textarea></label>
<?php endif; ?>
<?php if (!$readonly): ?><label class="span-2">Scan surat (PDF/JPG/PNG, maks. 8 MB)<?= !empty($l['file_path']) ? ' — unggah ulang untuk mengganti' : '' ?><input type="file" name="scan" accept="application/pdf,image/jpeg,image/png,image/webp"></label><?php endif; ?>
</form>
</section>

<div>
<section class="panel form-panel"><div class="data-form">
<?php if ($fdir === 'out'): ?>
<?= str_replace('<select name="signatory_id"', '<select form="letterForm" name="signatory_id"', $signerField) ?>
<label class="span-2">Terkait siswa<select form="letterForm" name="student_id" id="stuSel" <?= $dis ?>><option value="0">—</option><?php foreach ($students as $s): ?><option value="<?= (int)$s['id'] ?>" <?= (int)($l['student_id'] ?? ($_GET['student'] ?? 0)) === (int)$s['id'] ? 'selected' : '' ?>><?= e($s['full_name'] . ($s['class_name'] ? ' · ' . $s['class_name'] : '') . ($s['nisn'] ? ' · ' . $s['nisn'] : '')) ?></option><?php endforeach; ?></select></label>
<label class="span-2">Terkait guru/staf<select form="letterForm" name="teacher_id" id="tchSel" <?= $dis ?>><option value="0">—</option><?php foreach ($teachers as $t): ?><option value="<?= (int)$t['id'] ?>" <?= (int)($l['teacher_id'] ?? ($_GET['teacher'] ?? 0)) === (int)$t['id'] ? 'selected' : '' ?>><?= e($t['full_name'] . ($t['subject'] ? ' · ' . $t['subject'] : '')) ?></option><?php endforeach; ?></select><small class="muted">Pilih salah satu: data siswa atau guru mengisi placeholder {nama}, {nisn}, {kelas}, {nip}, dst.</small></label>
<?php else: ?>
<?= str_replace('<select name="signatory_id"', '<select form="letterForm" name="signatory_id"', $signerField) ?>
<?php if ($canManage): ?><label class="span-2">Disposisi kepada<select form="letterForm" name="disposition_to"><option value="0">—</option><?php foreach ($users as $x): ?><option value="<?= (int)$x['id'] ?>" <?= (int)($l['disposition_to'] ?? 0) === (int)$x['id'] ? 'selected' : '' ?>><?= e($x['name'] . ' (' . ucwords(str_replace('_', ' ', $x['role'])) . ')') ?></option><?php endforeach; ?></select></label>
<label class="span-2">Instruksi disposisi<textarea form="letterForm" name="disposition" rows="3"><?= e($l['disposition'] ?? '') ?></textarea><small class="muted">Penerima disposisi mendapat notifikasi dan melihat surat ini di tab “Disposisi untuk saya”.</small></label>
<?php else: ?><div class="span-2"><strong>Instruksi disposisi</strong><p style="white-space:pre-wrap"><?= e($l['disposition'] ?: '-') ?></p></div><?php endif; ?>
<?php endif; ?>
<?php if (!$readonly): ?><div class="form-actions span-2"><button class="btn primary" form="letterForm" style="width:100%"><i class="fa-solid fa-floppy-disk"></i> <?= $l ? 'Simpan perubahan' : ($fdir === 'out' ? 'Simpan & beri nomor otomatis' : 'Catat surat masuk') ?></button></div><?php endif; ?>
</div>
<?php if ($l && $canManage): ?><form method="post" onsubmit="return confirm('Hapus surat ini dari arsip? Berkas scan juga dihapus.')" style="margin-top:10px"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="letter_delete"><input type="hidden" name="letter_id" value="<?= (int)$l['id'] ?>"><button class="btn tiny danger-btn">Hapus dari arsip</button></form><?php endif; ?>
</section>

<?php if ($l && $l['direction'] === 'in' && $l['disposition_to']): ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Tindak lanjut disposisi</h2><p class="muted">Untuk <?= e($l['dispo_name'] ?: '-') ?> · status <span class="pill <?= e($l['disposition_status']) ?>"><?= e($dispoLabels[$l['disposition_status']] ?? $l['disposition_status']) ?></span></p></div></div>
<?php if ((int)$l['disposition_to'] === $me || $canManage): ?>
<form method="post" class="data-form"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="dispo_update"><input type="hidden" name="letter_id" value="<?= (int)$l['id'] ?>">
<label class="span-2">Status<select name="disposition_status"><?php foreach ($dispoLabels as $k => $lab): ?><option value="<?= $k ?>" <?= $l['disposition_status'] === $k ? 'selected' : '' ?>><?= $lab ?></option><?php endforeach; ?></select></label>
<label class="span-2">Catatan tindak lanjut<textarea name="disposition_note" rows="3"><?= e($l['disposition_note'] ?? '') ?></textarea></label>
<div class="form-actions span-2"><button class="btn primary">Simpan tindak lanjut</button></div></form>
<?php endif; ?></section>
<?php endif; ?>

<?php if ($fdir === 'out' && !$readonly): ?><section class="panel"><h2>Placeholder</h2><p class="muted">Klik untuk menyisipkan ke isi surat.</p><div class="placeholder-list"><?php foreach (letter_placeholders() as $k => $lb): ?><code title="<?= e($lb) ?>" data-ph="<?= e($k) ?>"><?= e($k) ?></code><?php endforeach; ?></div></section><?php endif; ?>
</div>
</div>
<script>
(function(){var s=document.getElementById('signerSel'),img=document.getElementById('signerImg');if(s&&img){var u=function(){var o=s.options[s.selectedIndex],p=o?o.getAttribute('data-sig')||'':'';img.style.display=p?'inline':'none';if(p)img.src=p;};s.addEventListener('change',u);u();}
var b=document.getElementById('bodyIn');document.querySelectorAll('[data-ph]').forEach(function(c){c.addEventListener('click',function(){if(!b)return;var p=b.selectionStart||b.value.length;b.value=b.value.slice(0,p)+c.dataset.ph+b.value.slice(b.selectionEnd||p);b.focus();b.selectionStart=b.selectionEnd=p+c.dataset.ph.length;});});
var st=document.getElementById('stuSel'),tc=document.getElementById('tchSel');if(st&&tc){st.addEventListener('change',function(){if(st.value!=='0')tc.value='0';});tc.addEventListener('change',function(){if(tc.value!=='0')st.value='0';});}
<?php if ($fdir === 'out' && !$l && !$readonly): ?>var T=<?= json_encode($tplJson, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
document.getElementById('tplSel').addEventListener('change',function(){var t=T[this.value];if(!t)return;if(b.value.trim()!==''&&!confirm('Ganti isi surat dengan template?'))return;b.value=t.body||'';document.getElementById('codeIn').value=t.code;if(t.subject)document.getElementById('subjIn').value=t.subject;});
<?php endif; ?>})();
</script>
<?php endif; ?>

<?php elseif ($dir === 'tpl'):
/* ---------------- Kop, template & penanda tangan ---------------- */
$tpls = letter_templates($pdo, false); $signers = letter_signatories($pdo, false);
$edit = []; foreach ($tpls as $t) if ((int)$t['id'] === (int)($_GET['edit'] ?? 0)) $edit = $t;
$editS = []; foreach ($signers as $sg) if ((int)$sg['id'] === (int)($_GET['signer'] ?? 0)) $editS = $sg;
$s = fn(string $k) => e(letter_setting($pdo, $k)); ?>
<div class="letter-grid">
<div>
<section class="panel form-panel"><div class="panel-heading"><div><h2><?= $edit ? 'Ubah' : 'Tambah' ?> template surat</h2><p class="muted">Isi template disalin ke surat baru dan masih bisa diketik ulang.</p></div></div>
<form method="post" class="data-form"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="template_save"><input type="hidden" name="template_id" value="<?= (int)($edit['id'] ?? 0) ?>">
<label>Nama template<input name="name" value="<?= e($edit['name'] ?? '') ?>" required maxlength="120"></label>
<label>Kode nomor<input name="code" value="<?= e($edit['code'] ?? '') ?>" maxlength="12" required placeholder="Contoh: SKET"></label>
<label class="span-2">Perihal bawaan<input name="subject" value="<?= e($edit['subject'] ?? '') ?>" maxlength="200"></label>
<label class="span-2">Isi template<textarea class="letter-body" name="body" rows="12" id="bodyIn"><?= e($edit['body'] ?? '') ?></textarea></label>
<div class="span-2 placeholder-list"><?php foreach (letter_placeholders() as $k => $lb): ?><code title="<?= e($lb) ?>" data-ph="<?= e($k) ?>"><?= e($k) ?></code><?php endforeach; ?></div>
<label class="span-2"><span><input type="checkbox" name="is_active" value="1" style="width:auto" <?= !$edit || (int)$edit['is_active'] ? 'checked' : '' ?>> Aktif</span></label>
<div class="form-actions span-2"><button class="btn primary">Simpan template</button> <?php if ($edit): ?><a class="btn" href="letters.php?dir=tpl">Batal</a><?php endif; ?></div></form></section>
<section class="panel"><div class="panel-heading"><h2>Daftar template</h2></div><div class="table-wrap"><table class="data-table"><thead><tr><th>Nama</th><th>Kode</th><th>Status</th><th>Aksi</th></tr></thead><tbody>
<?php foreach ($tpls as $t): ?><tr><td><strong><?= e($t['name']) ?></strong></td><td><code><?= e($t['code']) ?></code></td><td><?= (int)$t['is_active'] ? 'Aktif' : 'Nonaktif' ?></td><td><a class="btn tiny" href="letters.php?dir=tpl&edit=<?= (int)$t['id'] ?>">Ubah</a> <a class="btn tiny primary" href="letters.php?view=form&dir=out&template=<?= e($t['code']) ?>">Pakai</a> <form method="post" class="inline-form" onsubmit="return confirm('Hapus template ini?')"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="template_delete"><input type="hidden" name="template_id" value="<?= (int)$t['id'] ?>"><button class="btn tiny danger-btn">Hapus</button></form></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$tpls): ?><div class="empty-state"><strong>Belum ada template</strong></div><?php endif; ?></section>
</div>
<div>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Kop surat &amp; format nomor</h2><p class="muted">Nama, alamat, kontak, dan logo diambil dari <a class="text-link" href="module.php?m=settings">Pengaturan Sekolah</a>.</p></div></div>
<form method="post" class="data-form"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="kop_save">
<label class="span-2">Slogan / akreditasi (opsional)<input name="kop_tagline" value="<?= $s('kop_tagline') ?>" placeholder="Contoh: Terakreditasi A"></label>
<label>Kota penerbitan<input name="kop_city" value="<?= $s('kop_city') ?>" placeholder="Contoh: Ngawi"></label>
<label>Warna kop<input type="color" name="kop_color" value="<?= e(kop_color($pdo)) ?>" style="height:42px;padding:4px"></label>
<label>Kode sekolah<input name="school_code" value="<?= $s('school_code') ?>" maxlength="20" placeholder="Contoh: SMK-GPM"></label>
<label>Penanda tangan bawaan<select name="default_signatory"><option value="0">—</option><?php foreach ($signers as $sg): ?><option value="<?= (int)$sg['id'] ?>" <?= (int)letter_setting($pdo, 'default_signatory') === (int)$sg['id'] ? 'selected' : '' ?>><?= e($sg['name']) ?></option><?php endforeach; ?></select></label>
<label class="span-2">Format nomor surat keluar<input name="letter_format" value="<?= $s('letter_format') ?>"><small class="muted">Variabel: {no} {kode} {kode_sekolah} {bulan} {bulan_romawi} {tahun}. Contoh: <?= e(letter_format_number(letter_setting($pdo, 'letter_format'), 7, 'SKET', date('Y-m-d'), letter_setting($pdo, 'school_code'))) ?></small></label>
<label class="span-2">Format nomor agenda surat masuk<input name="letter_in_format" value="<?= $s('letter_in_format') ?>"><small class="muted">Contoh: <?= e(letter_format_number(letter_setting($pdo, 'letter_in_format'), 7, 'SM', date('Y-m-d'), letter_setting($pdo, 'school_code'))) ?></small></label>
<label class="span-2">Tanda tangan pada surat<select name="letter_sign_mode"><option value="signature" <?= letter_setting($pdo, 'letter_sign_mode') !== 'qr' ? 'selected' : '' ?>>Gambar tanda tangan (+ QR keaslian di kiri)</option><option value="qr" <?= letter_setting($pdo, 'letter_sign_mode') === 'qr' ? 'selected' : '' ?>>QR tanda tangan elektronik saja</option></select><small class="muted">Bila penanda tangan belum punya gambar tanda tangan, otomatis memakai QR.</small></label>
<div class="form-actions span-2"><button class="btn primary">Simpan kop</button></div></form>
<p class="muted" style="margin:16px 0 6px">Pratinjau kop</p><style><?= kop_css(kop_color($pdo)) ?></style><div class="kop-prev"><?= kop_html($pdo) ?></div></section>

<section class="panel form-panel"><div class="panel-heading"><div><h2><?= $editS ? 'Ubah' : 'Tambah' ?> penanda tangan</h2><p class="muted">Gambar tanda tangan PNG transparan memberi hasil cetak terbaik.</p></div></div>
<form method="post" enctype="multipart/form-data" class="data-form"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="signer_save"><input type="hidden" name="signer_id" value="<?= (int)($editS['id'] ?? 0) ?>">
<label class="span-2">Nama lengkap &amp; gelar<input name="name" value="<?= e($editS['name'] ?? ($signers ? '' : (letter_school($pdo)['principal_name'] ?? ''))) ?>" required maxlength="150"></label>
<label>Jabatan<input name="title" value="<?= e($editS['title'] ?? ($signers ? '' : 'Kepala Sekolah')) ?>" required maxlength="150"></label>
<label>NIP (opsional)<input name="nip" value="<?= e($editS['nip'] ?? '') ?>" maxlength="40"></label>
<label class="span-2">Gambar tanda tangan (PNG/JPG, maks. 2 MB)<input type="file" name="signature" accept="image/png,image/jpeg,image/webp"></label>
<?php if (!empty($editS['signature_path'])): ?><div class="span-2"><img class="sig-thumb" src="<?= e($editS['signature_path']) ?>" alt="Tanda tangan saat ini"></div><?php endif; ?>
<label class="span-2"><span><input type="checkbox" name="is_active" value="1" style="width:auto" <?= !$editS || (int)$editS['is_active'] ? 'checked' : '' ?>> Aktif</span></label>
<div class="form-actions span-2"><button class="btn primary">Simpan penanda tangan</button> <?php if ($editS): ?><a class="btn" href="letters.php?dir=tpl">Batal</a><?php endif; ?></div></form>
<div class="table-wrap" style="margin-top:14px"><table class="data-table"><tbody><?php foreach ($signers as $sg): ?><tr><td><strong><?= e($sg['name']) ?></strong><br><span class="muted"><?= e($sg['title']) ?><?= $sg['nip'] ? ' · NIP ' . e($sg['nip']) : '' ?><?= (int)$sg['is_active'] ? '' : ' · nonaktif' ?></span></td><td><?php if ($sg['signature_path']): ?><img class="sig-thumb" src="<?= e($sg['signature_path']) ?>" alt=""><?php else: ?><span class="muted">QR</span><?php endif; ?></td><td><a class="btn tiny" href="letters.php?dir=tpl&signer=<?= (int)$sg['id'] ?>">Ubah</a> <form method="post" class="inline-form" onsubmit="return confirm('Hapus penanda tangan ini?')"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="signer_delete"><input type="hidden" name="signer_id" value="<?= (int)$sg['id'] ?>"><button class="btn tiny danger-btn">Hapus</button></form></td></tr><?php endforeach; ?></tbody></table></div>
<?php if (!$signers): ?><div class="empty-state"><strong>Belum ada penanda tangan</strong><p>Tambahkan kepala sekolah sebagai penanda tangan surat.</p></div><?php endif; ?></section>
</div></div>
<script>(function(){var b=document.getElementById('bodyIn');document.querySelectorAll('[data-ph]').forEach(function(c){c.addEventListener('click',function(){var p=b.selectionStart||b.value.length;b.value=b.value.slice(0,p)+c.dataset.ph+b.value.slice(b.selectionEnd||p);b.focus();});});})();</script>

<?php else:
/* ---------------- Daftar surat ---------------- */
$year = (int)($_GET['year'] ?? date('Y')); $q = trim((string)($_GET['q'] ?? ''));
if ($dir === 'mine') {
    $sql = 'SELECT * FROM letters WHERE disposition_to=?'; $args = [$me];
} else {
    $sql = 'SELECT l.*, u.name AS dispo_name FROM letters l LEFT JOIN users u ON u.id=l.disposition_to WHERE l.direction=? AND l.year=?'; $args = [$dir, $year];
}
if ($q !== '') { $sql .= ' AND (number LIKE ? OR subject LIKE ? OR party LIKE ? OR external_number LIKE ?)'; $like = "%$q%"; array_push($args, $like, $like, $like, $like); }
$st = $pdo->prepare($sql . ' ORDER BY letter_date DESC, id DESC LIMIT 500'); $st->execute($args); $rows = $st->fetchAll();
$years = $pdo->query('SELECT DISTINCT year FROM letters ORDER BY year DESC')->fetchAll(PDO::FETCH_COLUMN);
$years = array_unique(array_merge(array_map('intval', $years), [(int)date('Y'), $year])); rsort($years);
$stats = [];
if ($canManage) foreach ($pdo->query('SELECT direction, COUNT(*) n FROM letters WHERE year=' . $year . ' GROUP BY direction') as $r) $stats[$r['direction']] = (int)$r['n']; ?>
<?php if ($dir !== 'mine'): ?><section class="stat-grid" style="margin-bottom:16px">
<div class="stat-card"><span class="stat-icon tint-blue"><i class="fa-solid fa-paper-plane"></i></span><div><span class="stat-label">Surat keluar <?= $year ?></span><strong><?= $stats['out'] ?? 0 ?></strong></div></div>
<div class="stat-card"><span class="stat-icon tint-green"><i class="fa-solid fa-inbox"></i></span><div><span class="stat-label">Surat masuk <?= $year ?></span><strong><?= $stats['in'] ?? 0 ?></strong></div></div>
</section><?php endif; ?>
<section class="panel"><div class="panel-heading"><div><h2><?= ['out' => 'Arsip surat keluar', 'in' => 'Arsip surat masuk', 'mine' => 'Surat yang didisposisikan kepada saya'][$dir] ?></h2><p class="muted"><?= $dir === 'mine' ? 'Buka surat untuk membaca scan dan melaporkan tindak lanjut.' : 'Maksimal 500 surat terbaru per tahun ditampilkan.' ?></p></div>
<form class="schedule-actions" method="get"><input type="hidden" name="dir" value="<?= e($dir) ?>">
<?php if ($dir !== 'mine'): ?><select name="year" class="btn" onchange="this.form.submit()"><?php foreach ($years as $y): ?><option <?= $y === $year ? 'selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select><?php endif; ?>
<div class="table-search"><input name="q" value="<?= e($q) ?>" placeholder="Cari nomor, perihal, <?= $dir === 'out' ? 'tujuan' : 'pengirim' ?>..."></div><button class="btn primary">Cari</button></form></div>
<?php if ($rows): ?><div class="table-wrap"><table class="data-table"><thead><tr><th>Nomor</th><th>Tanggal</th><th>Perihal</th><th><?= $dir === 'out' ? 'Tujuan' : 'Pengirim' ?></th><?php if ($dir !== 'out'): ?><th>Disposisi</th><?php endif; ?><th>Aksi</th></tr></thead><tbody>
<?php foreach ($rows as $r): $rin = $r['direction'] === 'in'; ?><tr><td><strong><?= e($r['number']) ?></strong><?= $rin && $r['external_number'] ? '<br><small class="muted">No. pengirim: ' . e($r['external_number']) . '</small>' : '' ?></td><td><?= e(id_date((string)$r['letter_date'])) ?></td><td class="wrap"><?= e($r['subject']) ?></td><td class="wrap"><?= e($r['party'] ?: '—') ?></td>
<?php if ($dir !== 'out'): ?><td><?php if ($r['disposition_to']): ?><?= $dir === 'in' ? e($r['dispo_name'] ?? '') . '<br>' : '' ?><span class="pill <?= e($r['disposition_status']) ?>"><?= e($dispoLabels[$r['disposition_status']] ?? '') ?></span><?php else: ?><span class="muted">—</span><?php endif; ?></td><?php endif; ?>
<td><a class="btn tiny" href="letters.php?view=form&id=<?= (int)$r['id'] ?>">Buka</a> <a class="btn tiny primary" target="_blank" title="<?= $rin ? 'Cetak lembar disposisi' : 'Cetak dengan kop' ?>" href="letters.php?view=print&id=<?= (int)$r['id'] ?>"><i class="fa-solid fa-print"></i></a>
<?php if ($r['file_path']): ?> <a class="btn tiny" target="_blank" title="Berkas scan" href="letters.php?view=file&id=<?= (int)$r['id'] ?>"><i class="fa-solid fa-paperclip"></i></a><?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php else: ?><div class="empty-state"><div class="empty-icon"><i class="fa-regular fa-envelope-open"></i></div><strong><?= $dir === 'mine' ? 'Belum ada disposisi untuk Anda' : 'Belum ada surat ' . ($dir === 'out' ? 'keluar' : 'masuk') . ' pada tahun ' . $year ?></strong><?php if ($q !== ''): ?><p>Tidak ada hasil untuk “<?= e($q) ?>”.</p><?php endif; ?></div><?php endif; ?></section>
<?php endif; ?>
<?php require __DIR__ . '/views/footer.php'; ?>
