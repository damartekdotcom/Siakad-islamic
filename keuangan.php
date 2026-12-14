<?php
// Keuangan: jenis pembayaran (C01/I07), tagihan otomatis (C02), bayar tunai (C03), unggah & verifikasi bukti (C05),
// kwitansi digital + WhatsApp (C06), potongan/beasiswa (C07), tunggakan & pengingat (C08), kas harian (C09),
// piutang (C10), rekap pemasukan (C11), pengeluaran (C12). Siswa/orang tua melihat tagihan sendiri (E06).
require_once __DIR__ . '/includes/bootstrap.php';
require_role(['super_admin','admin_tu','bendahara','siswa','orang_tua']);
require_feature_access('keuangan');

$isFin = has_role(AP_FINANCE_ROLES);
$me = (int)current_user()['id'];
$myIds = ap_visible_student_ids($pdo);
$error = ''; $success = ap_flash();
$tab = (string)($_GET['tab'] ?? ($isFin ? 'tagihan' : 'saya'));
$view = (string)($_GET['view'] ?? '');

function kf_invoice(PDO $pdo, int $id): ?array {
    $st = $pdo->prepare('SELECT i.*, s.full_name, s.nisn, s.parent_phone, s.class_id, c.name AS class_name, f.name AS fee_name FROM invoices i LEFT JOIN students s ON s.id=i.student_id LEFT JOIN classes c ON c.id=s.class_id LEFT JOIN fee_types f ON f.id=i.fee_type_id WHERE i.id=?');
    $st->execute([$id]); return $st->fetch() ?: null;
}
function kf_discount_for(PDO $pdo, int $studentId, ?int $classId, int $feeTypeId, float $amount): array {
    $st = $pdo->prepare('SELECT * FROM fee_discounts WHERE is_active=1 AND (student_id IS NULL OR student_id=?) AND (class_id IS NULL OR class_id=?) AND (fee_type_id IS NULL OR fee_type_id=?)');
    $st->execute([$studentId, $classId ?? 0, $feeTypeId]); $total = 0.0; $names = [];
    foreach ($st->fetchAll() as $d) { if (!$d['student_id'] && !$d['class_id'] && !$d['fee_type_id']) continue; $total += $d['discount_kind'] === 'persen' ? $amount * (float)$d['discount_value'] / 100 : (float)$d['discount_value']; $names[] = $d['name']; }
    return [min($amount, round($total, 2)), implode(', ', $names)];
}
function kf_wa_receipt(array $inv, array $pay): string {
    return ap_wa_link($inv['parent_phone'] ?? '', "Assalamu'alaikum. Pembayaran {$inv['fee_name']} {$inv['period_label']} a.n. {$inv['full_name']} sebesar " . rupiah($pay['amount']) . " telah kami terima (kwitansi {$pay['receipt_no']}). Sisa tagihan: " . rupiah(ap_invoice_balance($inv)) . '. Terima kasih.');
}
function kf_wa_reminder(array $inv): string {
    return ap_wa_link($inv['parent_phone'] ?? '', "Assalamu'alaikum. Mengingatkan tagihan {$inv['fee_name']} {$inv['period_label']} a.n. {$inv['full_name']} sebesar " . rupiah(ap_invoice_balance($inv)) . ($inv['due_date'] ? ' dengan jatuh tempo ' . ap_date($inv['due_date']) : '') . '. Pembayaran dapat dilakukan di sekolah atau transfer lalu unggah bukti di aplikasi. Terima kasih.');
}

/* ---------------- Berkas bukti & kwitansi ---------------- */
if ($view === 'bukti' || $view === 'kwitansi') {
    $st = $pdo->prepare('SELECT * FROM payments WHERE id=?'); $st->execute([(int)($_GET['id'] ?? 0)]); $pay = $st->fetch();
    $inv = $pay ? kf_invoice($pdo, (int)$pay['invoice_id']) : null;
    if (!$pay || !$inv || (!$isFin && !in_array((int)$inv['student_id'], $myIds ?? [], true))) { http_response_code(404); exit('Data tidak ditemukan.'); }
    if ($view === 'bukti') ap_send_file((string)$pay['proof_path']);
    if ($pay['status'] !== 'verified') exit('Kwitansi tersedia setelah pembayaran diverifikasi.');
    $school = $pdo->query('SELECT * FROM school_settings WHERE id=1')->fetch() ?: [];
    $recv = $pdo->prepare('SELECT name FROM users WHERE id=?'); $recv->execute([(int)$pay['received_by']]); $recv = (string)$recv->fetchColumn(); ?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Kwitansi <?=e($pay['receipt_no'])?></title><link rel="stylesheet" href="<?=e(asset_url('assets/css/akademik-plus.css'))?>"><style>body{background:#eef1f5;margin:0}.ap-print{max-width:180mm;margin-top:10px}</style></head><body>
<div class="ap-noprint"><button onclick="window.print()" style="padding:10px 16px;border:0;border-radius:8px;background:#2563eb;color:#fff">Cetak / PDF</button><?php if ($isFin && $inv['parent_phone']): ?><a href="<?=e(kf_wa_receipt($inv, $pay))?>" target="_blank" style="padding:10px 16px;border-radius:8px;background:#16a34a;color:#fff;text-decoration:none">Kirim lewat WhatsApp</a><?php endif; ?><button onclick="history.back()" style="padding:10px 16px;border:1px solid #ccc;border-radius:8px;background:#fff">Kembali</button></div>
<div class="ap-print"><div class="kop"><?php if (!empty($school['school_logo'])): ?><img src="<?=e($school['school_logo'])?>" alt=""><?php endif; ?><div class="t"><h1><?=e($school['school_name'] ?? '')?></h1><div><?=e($school['school_address'] ?? '')?></div></div></div>
<h2>KWITANSI PEMBAYARAN</h2><p style="text-align:center">No. <?=e($pay['receipt_no'])?></p>
<table class="noborder" style="font-size:14px"><tr><td style="width:35%">Telah terima dari</td><td>: <strong><?=e($inv['full_name'])?></strong> (<?=e($inv['class_name'] ?? '-')?>)</td></tr>
<tr><td>Untuk pembayaran</td><td>: <?=e($inv['fee_name'])?> <?=e($inv['period_label'])?> (tagihan <?=e($inv['invoice_no'])?>)</td></tr>
<tr><td>Jumlah</td><td>: <strong style="font-size:18px"><?=e(rupiah($pay['amount']))?></strong></td></tr>
<tr><td>Cara bayar</td><td>: <?=e(ucfirst($pay['method']))?><?=$pay['reference_no'] ? ' · ref. ' . e($pay['reference_no']) : ''?></td></tr>
<tr><td>Tanggal</td><td>: <?=e(date('d/m/Y H:i', strtotime($pay['paid_at'])))?></td></tr>
<tr><td>Total tagihan / potongan / terbayar</td><td>: <?=e(rupiah($inv['amount']))?> / <?=e(rupiah($inv['discount']))?> / <?=e(rupiah($inv['paid_amount']))?></td></tr>
<tr><td>Sisa tagihan</td><td>: <?=e(rupiah(ap_invoice_balance($inv)))?> <?=$inv['status'] === 'lunas' ? '<strong>(LUNAS)</strong>' : ''?></td></tr></table>
<div class="sign"><div></div><div>Penerima,<div class="sp"></div><strong><?=e($recv ?: 'Bendahara')?></strong></div></div>
<p style="font-size:11px;margin-top:16px"><?=e(ap_setting('receipt_footer'))?></p></div></body></html>
<?php exit; }

/* ---------------- Ekspor ---------------- */
if ($isFin && ($_GET['export'] ?? '') !== '') {
    $ex = (string)$_GET['export']; $from = (string)($_GET['from'] ?? date('Y-m-01')); $to = (string)($_GET['to'] ?? date('Y-m-d'));
    if ($ex === 'kas') {
        $st = $pdo->prepare("SELECT p.paid_at, p.receipt_no, s.full_name, f.name, i.period_label, p.method, p.amount FROM payments p JOIN invoices i ON i.id=p.invoice_id LEFT JOIN students s ON s.id=i.student_id LEFT JOIN fee_types f ON f.id=i.fee_type_id WHERE p.status='verified' AND DATE(p.paid_at) BETWEEN ? AND ? ORDER BY p.paid_at");
        $st->execute([$from, $to]); ap_csv("kas-masuk-$from-$to", ['Waktu', 'Kwitansi', 'Siswa', 'Jenis', 'Periode', 'Cara', 'Jumlah'], $st->fetchAll());
    }
    if ($ex === 'piutang') {
        $rows = $pdo->query("SELECT c.name AS kelas, s.full_name, f.name, i.period_label, i.due_date, i.amount-i.discount-i.paid_amount AS sisa FROM invoices i JOIN students s ON s.id=i.student_id LEFT JOIN classes c ON c.id=s.class_id LEFT JOIN fee_types f ON f.id=i.fee_type_id WHERE i.status<>'lunas' ORDER BY c.name, s.full_name")->fetchAll();
        ap_csv('piutang-' . date('Y-m-d'), ['Kelas', 'Siswa', 'Jenis', 'Periode', 'Jatuh tempo', 'Sisa'], $rows);
    }
    if ($ex === 'pengeluaran') {
        $st = $pdo->prepare('SELECT expense_date, category, description, amount FROM expenses WHERE expense_date BETWEEN ? AND ? ORDER BY expense_date'); $st->execute([$from, $to]);
        ap_csv("pengeluaran-$from-$to", ['Tanggal', 'Kategori', 'Keterangan', 'Jumlah'], $st->fetchAll());
    }
}

/* ---------------- Aksi ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if (in_array($action, ['fee_save','fee_toggle','generate','pay_cash','verify','discount_save','discount_toggle','expense_save','expense_delete','remind_all','remind_one','invoice_cancel'], true) && !$isFin) throw new RuntimeException('Hanya bendahara/admin.');
        if ($action === 'fee_save') {
            $name = trim((string)$_POST['name']); if ($name === '') throw new RuntimeException('Nama jenis pembayaran wajib diisi.');
            $period = in_array($_POST['period'] ?? '', ['bulanan','semester','tahunan','sekali'], true) ? $_POST['period'] : 'sekali';
            $id = (int)($_POST['id'] ?? 0); $vals = [$name, max(0, (float)str_replace('.', '', (string)$_POST['amount'])), $period, trim((string)$_POST['description']) ?: null];
            if ($id) $pdo->prepare('UPDATE fee_types SET name=?, amount=?, period=?, description=? WHERE id=?')->execute(array_merge($vals, [$id]));
            else $pdo->prepare('INSERT INTO fee_types (name, amount, period, description) VALUES (?,?,?,?)')->execute($vals);
            ap_go('keuangan.php?tab=jenis', 'Jenis pembayaran disimpan.');
        }
        if ($action === 'fee_toggle') { $pdo->prepare('UPDATE fee_types SET is_active=1-is_active WHERE id=?')->execute([(int)$_POST['id']]); ap_go('keuangan.php?tab=jenis', 'Status diperbarui.'); }
        if ($action === 'generate') {
            $fee = $pdo->prepare('SELECT * FROM fee_types WHERE id=? AND is_active=1'); $fee->execute([(int)$_POST['fee_type_id']]); $fee = $fee->fetch();
            if (!$fee) throw new RuntimeException('Pilih jenis pembayaran yang aktif.');
            $labels = [];
            if ($fee['period'] === 'bulanan' && !empty($_POST['month_from']) && !empty($_POST['month_to'])) {
                $bulan = [1 => 'Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
                $m = new DateTime($_POST['month_from'] . '-01'); $end = new DateTime($_POST['month_to'] . '-01'); $dueDay = max(1, min(28, (int)($_POST['due_day'] ?? 10)));
                for ($i = 0; $m <= $end && $i < 24; $i++, $m->modify('+1 month')) $labels[] = [$bulan[(int)$m->format('n')] . ' ' . $m->format('Y'), $m->format('Y-m-') . str_pad((string)$dueDay, 2, '0', STR_PAD_LEFT)];
            } else {
                $lbl = trim((string)$_POST['period_label']); if ($lbl === '') throw new RuntimeException('Isi label periode, mis. "Semester Ganjil 2026/2027".');
                $labels[] = [$lbl, ($_POST['due_date'] ?? '') ?: null];
            }
            $amount = trim((string)($_POST['amount'] ?? '')) !== '' ? (float)str_replace('.', '', (string)$_POST['amount']) : (float)$fee['amount'];
            if ($amount <= 0) throw new RuntimeException('Nominal tagihan harus lebih dari 0.');
            $classId = (int)($_POST['class_id'] ?? 0);
            $students = $classId ? ap_students_in_class($pdo, $classId) : $pdo->query("SELECT id, nisn, full_name, user_id FROM students WHERE status='aktif'")->fetchAll();
            $cls = $pdo->prepare('SELECT class_id FROM students WHERE id=?');
            $exists = $pdo->prepare('SELECT COUNT(*) FROM invoices WHERE student_id=? AND fee_type_id=? AND period_label=?');
            $ins = $pdo->prepare('INSERT INTO invoices (student_id, fee_type_id, invoice_no, amount, discount, due_date, period_label, notes, status) VALUES (?,?,?,?,?,?,?,?,?)');
            $pdo->beginTransaction(); $made = 0; $skip = 0; $prefix = 'INV-' . date('ym') . '-';
            $seq = (int)substr(ap_next_number($pdo, 'invoices', 'invoice_no', $prefix), strlen($prefix));
            foreach ($labels as [$label, $due]) foreach ($students as $s) {
                $exists->execute([$s['id'], $fee['id'], $label]); if ($exists->fetchColumn()) { $skip++; continue; }
                $cls->execute([$s['id']]); [$disc, $dname] = kf_discount_for($pdo, (int)$s['id'], ($c = $cls->fetchColumn()) ? (int)$c : null, (int)$fee['id'], $amount);
                $ins->execute([$s['id'], $fee['id'], $prefix . str_pad((string)$seq++, 4, '0', STR_PAD_LEFT), $amount, $disc, $due, $label, $dname ? 'Potongan: ' . $dname : null, $disc >= $amount ? 'lunas' : 'belum_bayar']);
                $made++;
            }
            $pdo->commit(); audit_log($pdo, 'invoices_generated', $fee['name'] . ' n=' . $made);
            if (!empty($_POST['notify'])) foreach ($students as $s) ap_notify_student_and_parents($pdo, (int)$s['id'], 'Tagihan baru: ' . $fee['name'], implode(', ', array_column($labels, 0)), 'keuangan.php?tab=saya');
            ap_go('keuangan.php?tab=tagihan', "$made tagihan dibuat" . ($skip ? ", $skip dilewati karena sudah ada" : '') . '.');
        }
        if ($action === 'pay_cash') {
            $inv = kf_invoice($pdo, (int)$_POST['invoice_id']); if (!$inv) throw new RuntimeException('Tagihan tidak ditemukan.');
            $amt = (float)str_replace('.', '', (string)$_POST['amount']); $bal = ap_invoice_balance($inv);
            if ($amt <= 0) throw new RuntimeException('Nominal harus lebih dari 0.');
            if ($amt > $bal + 0.001) throw new RuntimeException('Nominal melebihi sisa tagihan (' . rupiah($bal) . ').');
            $method = in_array($_POST['method'] ?? '', ['tunai','transfer','tabungan','va','lainnya'], true) ? $_POST['method'] : 'tunai';
            $pdo->beginTransaction();
            $no = ap_next_number($pdo, 'payments', 'receipt_no', 'KW-' . date('ym') . '-');
            $pdo->prepare("INSERT INTO payments (invoice_id, amount, method, reference_no, paid_at, received_by, receipt_no, status, note) VALUES (?,?,?,?,NOW(),?,?,'verified',?)")
                ->execute([$inv['id'], $amt, $method, trim((string)$_POST['reference_no']) ?: null, $me, $no, trim((string)$_POST['note']) ?: null]);
            $pid = (int)$pdo->lastInsertId(); ap_refresh_invoice($pdo, (int)$inv['id']); $pdo->commit();
            audit_log($pdo, 'payment_recorded', $no . ' ' . $amt);
            ap_notify_student_and_parents($pdo, (int)$inv['student_id'], 'Pembayaran diterima ' . rupiah($amt), $inv['fee_name'] . ' ' . $inv['period_label'] . ' · kwitansi ' . $no, 'keuangan.php?view=kwitansi&id=' . $pid);
            ap_go('keuangan.php?view=kwitansi&id=' . $pid, 'Pembayaran tersimpan.');
        }
        if ($action === 'upload_proof') {
            $inv = kf_invoice($pdo, (int)$_POST['invoice_id']);
            if (!$inv || ($myIds !== null && !in_array((int)$inv['student_id'], $myIds, true))) throw new RuntimeException('Tagihan tidak ditemukan.');
            $amt = (float)str_replace('.', '', (string)$_POST['amount']); if ($amt <= 0) throw new RuntimeException('Isi nominal yang ditransfer.');
            if (empty($_FILES['proof']) || $_FILES['proof']['error'] === UPLOAD_ERR_NO_FILE) throw new RuntimeException('Unggah foto/PDF bukti transfer.');
            [$path] = ap_store_upload($_FILES['proof'], 'proofs', AP_IMG_PDF_MIMES, 5);
            $pdo->prepare("INSERT INTO payments (invoice_id, amount, method, reference_no, paid_at, proof_path, status, note, submitted_by) VALUES (?,?,'transfer',?,NOW(),?,'pending',?,?)")
                ->execute([$inv['id'], $amt, trim((string)$_POST['reference_no']) ?: null, $path, trim((string)$_POST['note']) ?: null, $me]);
            notify_admin($pdo, 'Bukti pembayaran baru', $inv['full_name'] . ' mengunggah bukti ' . rupiah($amt) . ' untuk ' . $inv['fee_name'] . ' ' . $inv['period_label'], 'pembayaran');
            ap_go('keuangan.php?tab=saya', 'Bukti terkirim. Bendahara akan memverifikasi, lalu kwitansi tersedia di halaman ini.');
        }
        if ($action === 'verify') {
            $st = $pdo->prepare("SELECT * FROM payments WHERE id=? AND status='pending'"); $st->execute([(int)$_POST['id']]); $pay = $st->fetch(); if (!$pay) throw new RuntimeException('Bukti tidak ditemukan atau sudah diproses.');
            $inv = kf_invoice($pdo, (int)$pay['invoice_id']); $ok = ($_POST['decision'] ?? '') === 'verified';
            $pdo->beginTransaction();
            if ($ok) {
                $amt = (float)str_replace('.', '', (string)($_POST['amount'] ?? $pay['amount']));
                $no = ap_next_number($pdo, 'payments', 'receipt_no', 'KW-' . date('ym') . '-');
                $pdo->prepare("UPDATE payments SET status='verified', amount=?, received_by=?, receipt_no=?, note=CONCAT(COALESCE(note,''), ?) WHERE id=?")->execute([$amt, $me, $no, ($_POST['note'] ?? '') !== '' ? ' | ' . $_POST['note'] : '', $pay['id']]);
            } else $pdo->prepare("UPDATE payments SET status='rejected', note=? WHERE id=?")->execute([trim((string)$_POST['note']) ?: 'Bukti ditolak', $pay['id']]);
            ap_refresh_invoice($pdo, (int)$pay['invoice_id']); $pdo->commit();
            ap_notify_student_and_parents($pdo, (int)$inv['student_id'], $ok ? 'Pembayaran terverifikasi' : 'Bukti pembayaran ditolak', $inv['fee_name'] . ' ' . $inv['period_label'] . (($_POST['note'] ?? '') !== '' ? ' · ' . $_POST['note'] : ''), $ok ? 'keuangan.php?view=kwitansi&id=' . $pay['id'] : 'keuangan.php?tab=saya');
            ap_go('keuangan.php?tab=verifikasi', $ok ? 'Pembayaran diverifikasi dan kwitansi dibuat.' : 'Bukti ditolak.');
        }
        if ($action === 'invoice_cancel') {
            $st = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE invoice_id=? AND status<>'rejected'"); $st->execute([(int)$_POST['id']]);
            if ($st->fetchColumn()) throw new RuntimeException('Tagihan yang sudah ada pembayarannya tidak dapat dihapus.');
            $pdo->prepare('DELETE FROM invoices WHERE id=?')->execute([(int)$_POST['id']]); ap_go('keuangan.php?tab=tagihan', 'Tagihan dihapus.');
        }
        if ($action === 'discount_save') {
            $name = trim((string)$_POST['name']); if ($name === '') throw new RuntimeException('Nama potongan wajib diisi.');
            $sid = (int)($_POST['student_id'] ?? 0); $cid = (int)($_POST['class_id'] ?? 0); $fid = (int)($_POST['fee_type_id'] ?? 0);
            if (!$sid && !$cid && !$fid) throw new RuntimeException('Tentukan minimal siswa, kelas, atau jenis pembayaran.');
            $kind = $_POST['discount_kind'] === 'nominal' ? 'nominal' : 'persen'; $val = max(0, (float)str_replace('.', '', (string)$_POST['discount_value']));
            if ($kind === 'persen' && $val > 100) throw new RuntimeException('Persen maksimal 100.');
            $pdo->prepare('INSERT INTO fee_discounts (name, student_id, class_id, fee_type_id, discount_kind, discount_value) VALUES (?,?,?,?,?,?)')->execute([$name, $sid ?: null, $cid ?: null, $fid ?: null, $kind, $val]);
            ap_go('keuangan.php?tab=potongan', 'Potongan disimpan. Berlaku untuk tagihan yang dibuat setelah ini.');
        }
        if ($action === 'discount_toggle') { $pdo->prepare('UPDATE fee_discounts SET is_active=1-is_active WHERE id=?')->execute([(int)$_POST['id']]); ap_go('keuangan.php?tab=potongan', 'Status potongan diperbarui.'); }
        if ($action === 'expense_save') {
            $amt = (float)str_replace('.', '', (string)$_POST['amount']); $cat = trim((string)$_POST['category']);
            if ($amt <= 0 || $cat === '') throw new RuntimeException('Isi kategori dan nominal.');
            $pdo->prepare('INSERT INTO expenses (expense_date, category, description, amount, created_by) VALUES (?,?,?,?,?)')->execute([($_POST['expense_date'] ?? '') ?: date('Y-m-d'), $cat, trim((string)$_POST['description']) ?: null, $amt, $me]);
            ap_go('keuangan.php?tab=pengeluaran', 'Pengeluaran dicatat.');
        }
        if ($action === 'expense_delete') { $pdo->prepare('DELETE FROM expenses WHERE id=?')->execute([(int)$_POST['id']]); ap_go('keuangan.php?tab=pengeluaran', 'Pengeluaran dihapus.'); }
        if ($action === 'remind_all') {
            $days = (int)($_POST['days'] ?? 0);
            $rows = $pdo->prepare("SELECT i.id FROM invoices i WHERE i.status<>'lunas' AND i.due_date IS NOT NULL AND i.due_date<=DATE_ADD(CURDATE(), INTERVAL ? DAY) AND (i.last_reminder_at IS NULL OR i.last_reminder_at<DATE_SUB(NOW(), INTERVAL 1 DAY))");
            $rows->execute([$days]); $n = 0;
            foreach ($rows->fetchAll(PDO::FETCH_COLUMN) as $iid) { $inv = kf_invoice($pdo, (int)$iid); if (!$inv) continue;
                $late = $inv['due_date'] < date('Y-m-d');
                ap_notify_student_and_parents($pdo, (int)$inv['student_id'], ($late ? 'Tagihan lewat jatuh tempo: ' : 'Pengingat tagihan: ') . $inv['fee_name'] . ' ' . $inv['period_label'], 'Sisa ' . rupiah(ap_invoice_balance($inv)) . ' · jatuh tempo ' . ap_date($inv['due_date']), 'keuangan.php?tab=saya');
                $pdo->prepare('UPDATE invoices SET last_reminder_at=NOW() WHERE id=?')->execute([$iid]); $n++; }
            ap_go('keuangan.php?tab=tunggakan', "Pengingat dikirim ke $n tagihan (notifikasi aplikasi). Gunakan tombol WA untuk kirim lewat WhatsApp.");
        }
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $ex instanceof RuntimeException ? $ex->getMessage() : 'Gagal memproses: ' . $ex->getMessage();
    }
}

$classes = ap_classes($pdo);
$fees = $pdo->query('SELECT * FROM fee_types ORDER BY is_active DESC, name')->fetchAll();
$tabs = $isFin ? ['tagihan' => 'Tagihan', 'buat' => 'Buat tagihan', 'verifikasi' => 'Verifikasi bukti', 'tunggakan' => 'Tunggakan', 'jenis' => 'Jenis pembayaran', 'potongan' => 'Potongan & beasiswa', 'pengeluaran' => 'Pengeluaran', 'laporan' => 'Laporan'] : ['saya' => 'Tagihan saya'];
if (!isset($tabs[$tab])) $tab = array_key_first($tabs);
$pending = $isFin ? (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE status='pending'")->fetchColumn() : 0;
if ($pending) $tabs['verifikasi'] .= " ($pending)";

ap_page_start('Keuangan', 'KEUANGAN & PEMBAYARAN', $isFin ? 'Tagihan, pembayaran, kwitansi, potongan, dan laporan kas.' : 'Tagihan, riwayat pembayaran, dan unggah bukti transfer.');
echo ap_alerts($success, $error);
echo ap_tabs($tabs, $tab, 'keuangan.php');

if ($tab === 'tagihan'):
    $f = ['class_id' => (int)($_GET['class_id'] ?? 0), 'status' => (string)($_GET['status'] ?? ''), 'q' => trim((string)($_GET['q'] ?? '')), 'fee' => (int)($_GET['fee'] ?? 0)];
    $where = ['1=1']; $args = [];
    if ($f['class_id']) { $where[] = 's.class_id=?'; $args[] = $f['class_id']; }
    if (in_array($f['status'], ['belum_bayar','sebagian','lunas'], true)) { $where[] = 'i.status=?'; $args[] = $f['status']; }
    if ($f['fee']) { $where[] = 'i.fee_type_id=?'; $args[] = $f['fee']; }
    if ($f['q'] !== '') { $where[] = '(s.full_name LIKE ? OR i.invoice_no LIKE ? OR i.period_label LIKE ?)'; array_push($args, "%{$f['q']}%", "%{$f['q']}%", "%{$f['q']}%"); }
    $st = $pdo->prepare('SELECT i.*, s.full_name, s.parent_phone, c.name AS class_name, ft.name AS fee_name FROM invoices i LEFT JOIN students s ON s.id=i.student_id LEFT JOIN classes c ON c.id=s.class_id LEFT JOIN fee_types ft ON ft.id=i.fee_type_id WHERE ' . implode(' AND ', $where) . ' ORDER BY i.id DESC LIMIT 300');
    $st->execute($args); $rows = $st->fetchAll(); ?>
<form class="ap-filter" method="get"><input type="hidden" name="tab" value="tagihan"><label>Cari<input name="q" value="<?=e($f['q'])?>" placeholder="Nama / no. tagihan / periode"></label><label><?=e(ap_term('kelas'))?><select name="class_id"><?=ap_options($classes, $f['class_id'], 'id', 'label', 'Semua')?></select></label>
<label>Jenis<select name="fee"><?=ap_options($fees, $f['fee'], 'id', 'name', 'Semua')?></select></label><label>Status<select name="status"><option value="">Semua</option><?php foreach (['belum_bayar' => 'Belum bayar', 'sebagian' => 'Sebagian', 'lunas' => 'Lunas'] as $k => $v): ?><option value="<?=$k?>" <?=$f['status'] === $k ? 'selected' : ''?>><?=$v?></option><?php endforeach; ?></select></label><button class="btn primary">Filter</button></form>
<section class="panel"><div class="table-wrap"><table class="data-table ap-table-tight"><thead><tr><th>No.</th><th>Siswa</th><th>Jenis / periode</th><th>Tagihan</th><th>Potongan</th><th>Terbayar</th><th>Sisa</th><th>Jatuh tempo</th><th>Status</th><th>Aksi</th></tr></thead><tbody>
<?php foreach ($rows as $r): $bal = ap_invoice_balance($r); ?><tr><td><?=e($r['invoice_no'])?></td><td><?=e($r['full_name'])?><br><small class="muted"><?=e($r['class_name'])?></small></td><td><?=e($r['fee_name'])?><br><small class="muted"><?=e($r['period_label'])?></small></td><td><?=e(rupiah($r['amount']))?></td><td><?=e(rupiah($r['discount']))?></td><td><?=e(rupiah($r['paid_amount']))?></td><td><strong><?=e(rupiah($bal))?></strong></td><td><?=e(ap_date($r['due_date']))?></td>
<td><span class="ap-pill <?=['lunas' => 'ok', 'sebagian' => 'warn', 'belum_bayar' => 'bad'][$r['status']]?>"><?=e(str_replace('_', ' ', $r['status']))?></span></td>
<td class="ap-actions"><?php if ($bal > 0): ?><details><summary class="btn tiny primary">Bayar</summary><form method="post" class="data-form" style="min-width:230px;margin-top:6px"><?=ap_csrf_field()?><input type="hidden" name="action" value="pay_cash"><input type="hidden" name="invoice_id" value="<?=(int)$r['id']?>"><label>Nominal<input name="amount" value="<?=e((int)$bal)?>"></label><label>Cara<select name="method"><option>tunai</option><option>transfer</option><option>tabungan</option><option>lainnya</option></select></label><label>No. referensi<input name="reference_no"></label><label>Catatan<input name="note"></label><button class="btn tiny primary">Simpan & cetak kwitansi</button></form></details>
<?php if ($r['parent_phone']): ?><a class="btn tiny" target="_blank" href="<?=e(kf_wa_reminder($r))?>"><i class="fa-brands fa-whatsapp"></i> Ingatkan</a><?php endif; ?><?php endif; ?>
<?php if ((float)$r['paid_amount'] <= 0): ?><form method="post" class="inline-form" onsubmit="return confirm('Hapus tagihan ini?')"><?=ap_csrf_field()?><input type="hidden" name="action" value="invoice_cancel"><input type="hidden" name="id" value="<?=(int)$r['id']?>"><button class="btn tiny danger-btn">Hapus</button></form><?php endif; ?>
<a class="btn tiny" href="keuangan.php?tab=riwayat&invoice=<?=(int)$r['id']?>">Riwayat</a></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$rows): ?><div class="empty-state"><strong>Belum ada tagihan</strong><p>Buat tagihan di tab "Buat tagihan".</p></div><?php endif; ?></section>

<?php elseif ($tab === 'riwayat' && $isFin): $inv = kf_invoice($pdo, (int)($_GET['invoice'] ?? 0));
    $pays = $pdo->prepare('SELECT p.*, u.name AS receiver FROM payments p LEFT JOIN users u ON u.id=p.received_by WHERE p.invoice_id=? ORDER BY p.id'); $pays->execute([(int)($inv['id'] ?? 0)]); ?>
<section class="panel"><div class="panel-heading"><div><h2>Riwayat <?=e($inv['invoice_no'] ?? '')?></h2><p class="muted"><?=e(($inv['full_name'] ?? '') . ' · ' . ($inv['fee_name'] ?? '') . ' ' . ($inv['period_label'] ?? ''))?></p></div></div>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Tanggal</th><th>Kwitansi</th><th>Nominal</th><th>Cara</th><th>Status</th><th>Petugas</th><th></th></tr></thead><tbody><?php foreach ($pays->fetchAll() as $p): ?><tr><td><?=e($p['paid_at'])?></td><td><?=e($p['receipt_no'])?></td><td><?=e(rupiah($p['amount']))?></td><td><?=e($p['method'])?></td><td><?=e($p['status'])?></td><td><?=e($p['receiver'])?></td><td><?php if ($p['status'] === 'verified'): ?><a class="btn tiny" href="keuangan.php?view=kwitansi&id=<?=(int)$p['id']?>">Kwitansi</a><?php endif; ?><?php if ($p['proof_path']): ?><a class="btn tiny" target="_blank" href="keuangan.php?view=bukti&id=<?=(int)$p['id']?>">Bukti</a><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div></section>

<?php elseif ($tab === 'buat'): ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Buat tagihan otomatis</h2><p class="muted">Dibuat untuk setiap siswa aktif (semua atau satu kelas). Tagihan yang sama (siswa + jenis + periode) tidak dibuat dua kali. Potongan/beasiswa aktif langsung diterapkan.</p></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="generate">
<label>Jenis pembayaran<select name="fee_type_id" id="feeSel" required><option value="">Pilih</option><?php foreach ($fees as $fe): if (!$fe['is_active']) continue; ?><option value="<?=(int)$fe['id']?>" data-period="<?=e($fe['period'])?>"><?=e($fe['name'])?> — <?=e(rupiah($fe['amount']))?> (<?=e($fe['period'])?>)</option><?php endforeach; ?></select></label>
<label><?=e(ap_term('kelas'))?><select name="class_id"><?=ap_options($classes, '', 'id', 'label', 'Semua siswa aktif')?></select></label>
<label>Nominal (kosong = sesuai jenis)<input name="amount" inputmode="numeric"></label><span></span>
<div class="span-2 monthly"><strong>Tagihan bulanan</strong> — dibuat per bulan dalam rentang:</div>
<label class="monthly">Dari bulan<input type="month" name="month_from" value="<?=date('Y-m')?>"></label><label class="monthly">Sampai bulan<input type="month" name="month_to" value="<?=date('Y-m')?>"></label><label class="monthly">Jatuh tempo tanggal<input type="number" name="due_day" value="10" min="1" max="28"></label>
<label class="single">Label periode<input name="period_label" placeholder="Semester Ganjil 2026/2027"></label><label class="single">Jatuh tempo<input type="date" name="due_date"></label>
<label class="span-2"><span><input type="checkbox" name="notify" value="1" checked> Kirim notifikasi ke siswa & orang tua</span></label>
<div class="form-actions"><button class="btn primary">Buat tagihan</button></div></form></section>
<script>(function(){var s=document.getElementById('feeSel');function u(){var m=(s.selectedOptions[0]||{}).dataset;var mon=m&&m.period==='bulanan';document.querySelectorAll('.monthly').forEach(e=>e.style.display=mon?'':'none');document.querySelectorAll('.single').forEach(e=>e.style.display=mon?'none':'');}s.addEventListener('change',u);u();})();</script>

<?php elseif ($tab === 'verifikasi'):
    $rows = $pdo->query("SELECT p.*, i.invoice_no, i.period_label, i.amount AS inv_amount, i.discount, i.paid_amount, s.full_name, c.name AS class_name, f.name AS fee_name, u.name AS sender FROM payments p JOIN invoices i ON i.id=p.invoice_id LEFT JOIN students s ON s.id=i.student_id LEFT JOIN classes c ON c.id=s.class_id LEFT JOIN fee_types f ON f.id=i.fee_type_id LEFT JOIN users u ON u.id=p.submitted_by WHERE p.status='pending' ORDER BY p.id")->fetchAll(); ?>
<section class="panel"><div class="panel-heading"><div><h2>Bukti transfer menunggu verifikasi</h2><p class="muted">Cocokkan dengan mutasi rekening sekolah sebelum menyetujui.</p></div></div><div class="table-wrap"><table class="data-table"><thead><tr><th>Dikirim</th><th>Siswa</th><th>Tagihan</th><th>Nominal</th><th>Bukti</th><th>Keputusan</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><td><?=e($r['paid_at'])?><br><small class="muted">oleh <?=e($r['sender'])?></small></td><td><?=e($r['full_name'])?><br><small class="muted"><?=e($r['class_name'])?></small></td><td><?=e($r['fee_name'] . ' ' . $r['period_label'])?><br><small class="muted">Sisa <?=e(rupiah(ap_invoice_balance(['amount' => $r['inv_amount'], 'discount' => $r['discount'], 'paid_amount' => $r['paid_amount']])))?></small></td><td><?=e(rupiah($r['amount']))?><?php if ($r['reference_no']): ?><br><small>ref <?=e($r['reference_no'])?></small><?php endif; ?></td>
<td><a class="btn tiny" target="_blank" href="keuangan.php?view=bukti&id=<?=(int)$r['id']?>">Lihat bukti</a><?php if ($r['note']): ?><br><small><?=e($r['note'])?></small><?php endif; ?></td>
<td><form method="post" class="inline-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="verify"><input type="hidden" name="id" value="<?=(int)$r['id']?>"><input name="amount" value="<?=e((int)$r['amount'])?>" style="width:100px" title="Nominal yang diterima"><input name="note" placeholder="Catatan" style="width:110px"><button class="btn tiny primary" name="decision" value="verified">Setujui</button><button class="btn tiny danger-btn" name="decision" value="rejected">Tolak</button></form></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$rows): ?><div class="empty-state"><strong>Tidak ada bukti yang menunggu</strong></div><?php endif; ?></section>

<?php elseif ($tab === 'tunggakan'):
    $rows = $pdo->query("SELECT i.*, s.full_name, s.parent_phone, c.name AS class_name, f.name AS fee_name, DATEDIFF(CURDATE(), i.due_date) AS late_days FROM invoices i JOIN students s ON s.id=i.student_id LEFT JOIN classes c ON c.id=s.class_id LEFT JOIN fee_types f ON f.id=i.fee_type_id WHERE i.status<>'lunas' AND i.due_date IS NOT NULL AND i.due_date<=DATE_ADD(CURDATE(), INTERVAL 7 DAY) ORDER BY i.due_date")->fetchAll(); ?>
<section class="panel"><div class="panel-heading"><div><h2>Tunggakan & jatuh tempo 7 hari ke depan</h2><p class="muted">Kirim pengingat massal lewat notifikasi aplikasi (maks. sekali sehari per tagihan), atau satu per satu lewat WhatsApp.</p></div>
<form method="post"><?=ap_csrf_field()?><input type="hidden" name="action" value="remind_all"><select name="days"><option value="0">Yang sudah jatuh tempo</option><option value="3">+ jatuh tempo 3 hari lagi</option><option value="7">+ jatuh tempo 7 hari lagi</option></select> <button class="btn primary">Kirim pengingat</button></form></div>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Siswa</th><th>Tagihan</th><th>Sisa</th><th>Jatuh tempo</th><th>Keterlambatan</th><th>Pengingat terakhir</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><td><?=e($r['full_name'])?><br><small class="muted"><?=e($r['class_name'])?></small></td><td><?=e($r['fee_name'] . ' ' . $r['period_label'])?></td><td><?=e(rupiah(ap_invoice_balance($r)))?></td><td><?=e(ap_date($r['due_date']))?></td><td><?=(int)$r['late_days'] > 0 ? '<span class="ap-pill bad">' . (int)$r['late_days'] . ' hari</span>' : '<span class="ap-pill warn">' . abs((int)$r['late_days']) . ' hari lagi</span>'?></td><td><?=e($r['last_reminder_at'] ?: '-')?></td>
<td><?php if ($r['parent_phone']): ?><a class="btn tiny" target="_blank" href="<?=e(kf_wa_reminder($r))?>"><i class="fa-brands fa-whatsapp"></i> WA</a><?php else: ?><small class="muted">HP ortu kosong</small><?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$rows): ?><div class="empty-state"><strong>Tidak ada tunggakan</strong></div><?php endif; ?></section>

<?php elseif ($tab === 'jenis'): ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Jenis pembayaran</h2><p class="muted">SPP (bulanan), uang gedung (sekali), praktikum (semester), daftar ulang (tahunan), dll.</p></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="fee_save"><input type="hidden" name="id" id="fee_id"><label>Nama<input name="name" id="fee_name" required></label><label>Nominal standar<input name="amount" id="fee_amount" inputmode="numeric" required></label>
<label>Periode<select name="period" id="fee_period"><option value="bulanan">Bulanan</option><option value="semester">Per semester</option><option value="tahunan">Tahunan</option><option value="sekali">Sekali bayar / cicilan bebas</option></select></label><label>Keterangan<input name="description" id="fee_desc"></label><div class="form-actions"><button class="btn primary">Simpan</button></div></form></section>
<section class="panel"><div class="table-wrap"><table class="data-table"><thead><tr><th>Nama</th><th>Nominal</th><th>Periode</th><th>Keterangan</th><th>Status</th><th></th></tr></thead><tbody>
<?php foreach ($fees as $fe): ?><tr><td><?=e($fe['name'])?></td><td><?=e(rupiah($fe['amount']))?></td><td><?=e($fe['period'])?></td><td><?=e($fe['description'])?></td><td><?=$fe['is_active'] ? '<span class="ap-pill ok">Aktif</span>' : '<span class="ap-pill">Nonaktif</span>'?></td>
<td class="ap-actions"><button type="button" class="btn tiny" onclick='for(const [k,v] of Object.entries(<?=json_encode(['fee_id' => $fe['id'], 'fee_name' => $fe['name'], 'fee_amount' => (int)$fe['amount'], 'fee_period' => $fe['period'] ?: 'sekali', 'fee_desc' => $fe['description']], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)?>))document.getElementById(k).value=v??"";window.scrollTo(0,0)'>Edit</button><form method="post" class="inline-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="fee_toggle"><input type="hidden" name="id" value="<?=(int)$fe['id']?>"><button class="btn tiny"><?=$fe['is_active'] ? 'Nonaktifkan' : 'Aktifkan'?></button></form></td></tr><?php endforeach; ?>
</tbody></table></div></section>

<?php elseif ($tab === 'potongan'):
    $rows = $pdo->query('SELECT d.*, s.full_name, c.name AS class_name, f.name AS fee_name FROM fee_discounts d LEFT JOIN students s ON s.id=d.student_id LEFT JOIN classes c ON c.id=d.class_id LEFT JOIN fee_types f ON f.id=d.fee_type_id ORDER BY d.is_active DESC, d.id DESC')->fetchAll();
    $students = $pdo->query("SELECT s.id, CONCAT(s.full_name, ' — ', COALESCE(c.name,'-')) AS name FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.status='aktif' ORDER BY s.full_name")->fetchAll(); ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Potongan, keringanan & beasiswa</h2><p class="muted">Berlaku per siswa, per kelas, dan/atau per jenis pembayaran. Diterapkan saat tagihan dibuat.</p></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="discount_save"><label>Nama program<input name="name" required placeholder="Beasiswa yatim / Diskon saudara kandung"></label>
<label><?=e(ap_term('siswa'))?> (opsional)<select name="student_id"><?=ap_options($students, '', 'id', 'name', 'Semua')?></select></label><label><?=e(ap_term('kelas'))?> (opsional)<select name="class_id"><?=ap_options($classes, '', 'id', 'label', 'Semua')?></select></label>
<label>Jenis pembayaran (opsional)<select name="fee_type_id"><?=ap_options($fees, '', 'id', 'name', 'Semua')?></select></label><label>Bentuk<select name="discount_kind"><option value="persen">Persen (%)</option><option value="nominal">Nominal (Rp)</option></select></label><label>Besar<input name="discount_value" required inputmode="decimal"></label>
<div class="form-actions"><button class="btn primary">Simpan</button></div></form></section>
<section class="panel"><div class="table-wrap"><table class="data-table"><thead><tr><th>Program</th><th>Siswa</th><th>Kelas</th><th>Jenis</th><th>Besar</th><th>Status</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $d): ?><tr><td><?=e($d['name'])?></td><td><?=e($d['full_name'] ?: 'Semua')?></td><td><?=e($d['class_name'] ?: 'Semua')?></td><td><?=e($d['fee_name'] ?: 'Semua')?></td><td><?=$d['discount_kind'] === 'persen' ? e((float)$d['discount_value']) . '%' : e(rupiah($d['discount_value']))?></td><td><?=$d['is_active'] ? '<span class="ap-pill ok">Aktif</span>' : '<span class="ap-pill">Nonaktif</span>'?></td>
<td><form method="post" class="inline-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="discount_toggle"><input type="hidden" name="id" value="<?=(int)$d['id']?>"><button class="btn tiny"><?=$d['is_active'] ? 'Nonaktifkan' : 'Aktifkan'?></button></form></td></tr><?php endforeach; ?>
</tbody></table></div></section>

<?php elseif ($tab === 'pengeluaran'):
    $from = (string)($_GET['from'] ?? date('Y-m-01')); $to = (string)($_GET['to'] ?? date('Y-m-d'));
    $st = $pdo->prepare('SELECT e.*, u.name AS by_name FROM expenses e LEFT JOIN users u ON u.id=e.created_by WHERE e.expense_date BETWEEN ? AND ? ORDER BY e.expense_date DESC, e.id DESC'); $st->execute([$from, $to]); $rows = $st->fetchAll(); ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Catat pengeluaran operasional</h2></div></div>
<form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="expense_save"><label>Tanggal<input type="date" name="expense_date" value="<?=date('Y-m-d')?>"></label><label>Kategori<input name="category" list="expCat" required></label><label>Keterangan<input name="description"></label><label>Nominal<input name="amount" inputmode="numeric" required></label><div class="form-actions"><button class="btn primary">Simpan</button></div></form>
<datalist id="expCat"><option>Gaji & honor</option><option>Listrik, air, internet</option><option>ATK</option><option>Pemeliharaan gedung</option><option>Kegiatan siswa</option><option>Konsumsi</option><option>Transportasi</option><option>Lainnya</option></datalist></section>
<form class="ap-filter" method="get"><input type="hidden" name="tab" value="pengeluaran"><label>Dari<input type="date" name="from" value="<?=e($from)?>"></label><label>Sampai<input type="date" name="to" value="<?=e($to)?>"></label><button class="btn primary">Tampilkan</button><a class="btn" href="keuangan.php?export=pengeluaran&from=<?=e($from)?>&to=<?=e($to)?>">Ekspor Excel</a></form>
<section class="panel"><div class="table-wrap"><table class="data-table"><thead><tr><th>Tanggal</th><th>Kategori</th><th>Keterangan</th><th>Nominal</th><th>Dicatat</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><td><?=e(ap_date($r['expense_date']))?></td><td><?=e($r['category'])?></td><td><?=e($r['description'])?></td><td><?=e(rupiah($r['amount']))?></td><td><?=e($r['by_name'])?></td><td><form method="post" class="inline-form" onsubmit="return confirm('Hapus?')"><?=ap_csrf_field()?><input type="hidden" name="action" value="expense_delete"><input type="hidden" name="id" value="<?=(int)$r['id']?>"><button class="btn tiny danger-btn">Hapus</button></form></td></tr><?php endforeach; ?>
<tr><td colspan="3"><strong>Total</strong></td><td><strong><?=e(rupiah(array_sum(array_column($rows, 'amount'))))?></strong></td><td colspan="2"></td></tr></tbody></table></div></section>

<?php elseif ($tab === 'laporan'):
    $from = (string)($_GET['from'] ?? date('Y-m-01')); $to = (string)($_GET['to'] ?? date('Y-m-d')); $group = in_array($_GET['group'] ?? '', ['day','month','year'], true) ? $_GET['group'] : 'day';
    $fmt = ['day' => '%Y-%m-%d', 'month' => '%Y-%m', 'year' => '%Y'][$group];
    $inc = $pdo->prepare("SELECT DATE_FORMAT(paid_at, '$fmt') k, SUM(amount) t, COUNT(*) n FROM payments WHERE status='verified' AND DATE(paid_at) BETWEEN ? AND ? GROUP BY k ORDER BY k"); $inc->execute([$from, $to]); $inc = $inc->fetchAll();
    $exp = $pdo->prepare("SELECT DATE_FORMAT(expense_date, '$fmt') k, SUM(amount) t FROM expenses WHERE expense_date BETWEEN ? AND ? GROUP BY k"); $exp->execute([$from, $to]); $expMap = array_column($exp->fetchAll(), 't', 'k');
    $byFee = $pdo->prepare("SELECT COALESCE(f.name,'-') k, SUM(p.amount) t FROM payments p JOIN invoices i ON i.id=p.invoice_id LEFT JOIN fee_types f ON f.id=i.fee_type_id WHERE p.status='verified' AND DATE(p.paid_at) BETWEEN ? AND ? GROUP BY k ORDER BY t DESC"); $byFee->execute([$from, $to]); $byFee = array_map('floatval', array_column($byFee->fetchAll(), 't', 'k'));
    $piutang = $pdo->query("SELECT COALESCE(c.name,'Tanpa kelas') k, SUM(i.amount-i.discount-i.paid_amount) t, COUNT(DISTINCT i.student_id) n FROM invoices i JOIN students s ON s.id=i.student_id LEFT JOIN classes c ON c.id=s.class_id WHERE i.status<>'lunas' GROUP BY k ORDER BY t DESC")->fetchAll();
    $totalIn = array_sum(array_column($inc, 't')); $totalOut = array_sum($expMap); ?>
<form class="ap-filter" method="get"><input type="hidden" name="tab" value="laporan"><label>Dari<input type="date" name="from" value="<?=e($from)?>"></label><label>Sampai<input type="date" name="to" value="<?=e($to)?>"></label><label>Kelompokkan<select name="group"><option value="day" <?=$group === 'day' ? 'selected' : ''?>>Harian (kas harian)</option><option value="month" <?=$group === 'month' ? 'selected' : ''?>>Bulanan</option><option value="year" <?=$group === 'year' ? 'selected' : ''?>>Tahunan</option></select></label><button class="btn primary">Tampilkan</button>
<a class="btn" href="keuangan.php?export=kas&from=<?=e($from)?>&to=<?=e($to)?>">Ekspor kas masuk</a><a class="btn" href="keuangan.php?export=piutang">Ekspor piutang</a><button type="button" class="btn" onclick="window.print()">Cetak / PDF</button></form>
<div class="ap-kpis"><div class="ap-kpi"><span>Pemasukan</span><strong><?=e(rupiah($totalIn))?></strong></div><div class="ap-kpi"><span>Pengeluaran</span><strong><?=e(rupiah($totalOut))?></strong></div><div class="ap-kpi"><span>Selisih (laba/rugi sederhana)</span><strong style="color:<?=$totalIn - $totalOut < 0 ? '#b91c1c' : '#15803d'?>"><?=e(rupiah($totalIn - $totalOut))?></strong></div><div class="ap-kpi"><span>Total piutang</span><strong><?=e(rupiah(array_sum(array_column($piutang, 't'))))?></strong></div></div>
<div class="ap-grid"><section class="panel"><div class="panel-heading"><div><h2>Kas masuk & keluar</h2></div></div><div class="table-wrap"><table class="data-table ap-table-tight"><thead><tr><th>Periode</th><th>Transaksi</th><th>Masuk</th><th>Keluar</th><th>Selisih</th></tr></thead><tbody>
<?php foreach ($inc as $r): $o = (float)($expMap[$r['k']] ?? 0); ?><tr><td><?=e($r['k'])?></td><td><?=(int)$r['n']?></td><td><?=e(rupiah($r['t']))?></td><td><?=e(rupiah($o))?></td><td><?=e(rupiah($r['t'] - $o))?></td></tr><?php endforeach; ?></tbody></table></div></section>
<section class="panel"><div class="panel-heading"><div><h2>Pemasukan per jenis</h2></div></div><?=ap_bar_chart(array_map(fn($v) => (int)$v, $byFee))?></section></div>
<section class="panel"><div class="panel-heading"><div><h2>Piutang per kelas</h2></div></div><div class="table-wrap"><table class="data-table"><thead><tr><th>Kelas</th><th>Siswa menunggak</th><th>Total piutang</th></tr></thead><tbody><?php foreach ($piutang as $p): ?><tr><td><?=e($p['k'])?></td><td><?=(int)$p['n']?></td><td><?=e(rupiah($p['t']))?></td></tr><?php endforeach; ?></tbody></table></div></section>

<?php elseif ($tab === 'saya'):
    $in = $myIds ? implode(',', array_map('intval', $myIds)) : '0';
    $rows = $pdo->query("SELECT i.*, s.full_name, f.name AS fee_name FROM invoices i JOIN students s ON s.id=i.student_id LEFT JOIN fee_types f ON f.id=i.fee_type_id WHERE i.student_id IN ($in) ORDER BY (i.status='lunas'), i.due_date, i.id")->fetchAll();
    $pays = $pdo->query("SELECT p.*, i.period_label, f.name AS fee_name, s.full_name FROM payments p JOIN invoices i ON i.id=p.invoice_id JOIN students s ON s.id=i.student_id LEFT JOIN fee_types f ON f.id=i.fee_type_id WHERE i.student_id IN ($in) ORDER BY p.id DESC LIMIT 100")->fetchAll();
    $totalDue = array_sum(array_map('ap_invoice_balance', $rows)); ?>
<div class="ap-kpis"><div class="ap-kpi"><span>Sisa tagihan</span><strong><?=e(rupiah($totalDue))?></strong></div><div class="ap-kpi"><span>Tagihan belum lunas</span><strong><?=count(array_filter($rows, fn($r) => $r['status'] !== 'lunas'))?></strong></div></div>
<section class="panel"><div class="panel-heading"><div><h2>Tagihan</h2><p class="muted">Sudah transfer? Unggah bukti pada tagihan yang dibayar. Bendahara akan memverifikasi.</p></div></div><div class="table-wrap"><table class="data-table"><thead><tr><th>Tagihan</th><?php if (count($myIds ?? []) > 1): ?><th>Anak</th><?php endif; ?><th>Total</th><th>Sisa</th><th>Jatuh tempo</th><th>Status</th><th>Bayar</th></tr></thead><tbody>
<?php foreach ($rows as $r): $bal = ap_invoice_balance($r); ?><tr><td><?=e($r['fee_name'])?><br><small class="muted"><?=e($r['period_label'])?> · <?=e($r['invoice_no'])?></small></td><?php if (count($myIds ?? []) > 1): ?><td><?=e($r['full_name'])?></td><?php endif; ?><td><?=e(rupiah($r['amount'] - $r['discount']))?><?php if ($r['discount'] > 0): ?><br><small class="muted">potongan <?=e(rupiah($r['discount']))?></small><?php endif; ?></td><td><strong><?=e(rupiah($bal))?></strong></td><td><?=e(ap_date($r['due_date']))?></td>
<td><span class="ap-pill <?=['lunas' => 'ok', 'sebagian' => 'warn', 'belum_bayar' => 'bad'][$r['status']]?>"><?=e(str_replace('_', ' ', $r['status']))?></span></td>
<td><?php if ($bal > 0): ?><details><summary class="btn tiny primary">Unggah bukti</summary><form method="post" enctype="multipart/form-data" class="data-form" style="min-width:220px;margin-top:6px"><?=ap_csrf_field()?><input type="hidden" name="action" value="upload_proof"><input type="hidden" name="invoice_id" value="<?=(int)$r['id']?>"><label>Nominal transfer<input name="amount" value="<?=e((int)$bal)?>" required></label><label>Bukti (foto/PDF, maks 5 MB)<input type="file" name="proof" accept="image/*,application/pdf" required></label><label>No. referensi / bank<input name="reference_no"></label><label>Catatan<input name="note"></label><button class="btn tiny primary">Kirim</button></form></details><?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$rows): ?><div class="empty-state"><strong>Tidak ada tagihan</strong></div><?php endif; ?></section>
<section class="panel"><div class="panel-heading"><div><h2>Riwayat pembayaran</h2></div></div><div class="table-wrap"><table class="data-table"><thead><tr><th>Tanggal</th><th>Untuk</th><th>Nominal</th><th>Status</th><th></th></tr></thead><tbody>
<?php foreach ($pays as $p): ?><tr><td><?=e(date('d/m/Y', strtotime($p['paid_at'])))?></td><td><?=e($p['fee_name'] . ' ' . $p['period_label'])?></td><td><?=e(rupiah($p['amount']))?></td><td><span class="ap-pill <?=['verified' => 'ok', 'pending' => 'warn', 'rejected' => 'bad'][$p['status']]?>"><?=e(['verified' => 'Diterima', 'pending' => 'Menunggu verifikasi', 'rejected' => 'Ditolak'][$p['status']])?></span><?php if ($p['status'] === 'rejected' && $p['note']): ?><br><small><?=e($p['note'])?></small><?php endif; ?></td>
<td><?php if ($p['status'] === 'verified'): ?><a class="btn tiny" href="keuangan.php?view=kwitansi&id=<?=(int)$p['id']?>">Kwitansi</a><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php endif;
ap_page_end();
