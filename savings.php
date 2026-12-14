<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_role(['super_admin','bendahara','siswa','orang_tua']);
require_feature_access('savings');

// Tabungan siswa. Kredit (setor) menambah saldo, debet (tarik) mengurangi saldo.
// Nomor transaksi, tanggal, dan saldo setelah transaksi dibuat otomatis oleh sistem.
$canManage = has_role(['super_admin','bendahara']);
$typeLabels = ['setor' => 'Kredit (setor)', 'tarik' => 'Debet (tarik)'];
$error = ''; $success = (string)($_SESSION['savings_flash'] ?? ''); unset($_SESSION['savings_flash']);

function saving_balance(PDO $pdo, int $studentId): float {
    $st = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN transaction_type='setor' THEN amount ELSE -amount END),0) FROM savings WHERE student_id=?");
    $st->execute([$studentId]);
    return (float)$st->fetchColumn();
}
/** Nomor transaksi berurutan per hari: TB-YYYYMMDD-0001. */
function saving_next_no(PDO $pdo, string $date): string {
    $prefix = 'TB-' . str_replace('-', '', $date) . '-';
    $st = $pdo->prepare('SELECT MAX(CAST(SUBSTRING(trans_no, ?) AS UNSIGNED)) FROM savings WHERE trans_no LIKE ?');
    $st->execute([strlen($prefix) + 1, $prefix . '%']);
    return $prefix . str_pad((string)((int)$st->fetchColumn() + 1), 4, '0', STR_PAD_LEFT);
}
function saving_amount(string $raw): float {
    // Terima format "50.000", "50000", atau "50000,50".
    $raw = str_replace(['Rp', ' ', '.'], '', $raw);
    return round((float)str_replace(',', '.', $raw), 2);
}

/* ---------------- Aksi ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        if (!$canManage) throw new RuntimeException('Hanya bendahara yang dapat mencatat transaksi tabungan.');
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'save_transaction') {
            $studentId = (int)($_POST['student_id'] ?? 0);
            $type = ($_POST['transaction_type'] ?? '') === 'tarik' ? 'tarik' : 'setor';
            $amount = saving_amount((string)($_POST['amount'] ?? ''));
            $notes = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 255);
            if ($amount <= 0) throw new RuntimeException('Nominal harus lebih dari 0.');
            if ($amount > 100000000) throw new RuntimeException('Nominal per transaksi maksimal Rp 100.000.000.');
            $today = date('Y-m-d');
            $pdo->beginTransaction();
            // Kunci baris siswa agar dua transaksi bersamaan tidak membuat saldo salah.
            $st = $pdo->prepare('SELECT id, full_name FROM students WHERE id=? FOR UPDATE'); $st->execute([$studentId]); $student = $st->fetch();
            if (!$student) throw new RuntimeException('Pilih siswa terlebih dahulu.');
            $balance = saving_balance($pdo, $studentId);
            if ($type === 'tarik' && $amount > $balance) throw new RuntimeException('Saldo tidak cukup. Saldo ' . $student['full_name'] . ' saat ini ' . rupiah($balance) . '.');
            $after = $type === 'setor' ? $balance + $amount : $balance - $amount;
            for ($try = 0; $try < 5; $try++) {
                $no = saving_next_no($pdo, $today);
                try {
                    $pdo->prepare('INSERT INTO savings (trans_no, student_id, trans_date, student_name, transaction_type, amount, balance_after, notes, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,NOW())')
                        ->execute([$no, $studentId, $today, $student['full_name'], $type, $amount, $after, $notes ?: null, current_user()['id']]);
                    break;
                } catch (PDOException $ex) { if ($try === 4 || $ex->getCode() !== '23000') throw $ex; }
            }
            $pdo->commit();
            audit_log($pdo, 'saving_' . $type, $no . ' ' . $student['full_name'] . ' ' . $amount);
            notify_admin($pdo, 'Tabungan: ' . $typeLabels[$type], current_user()['name'] . ' mencatat ' . strtolower($typeLabels[$type]) . ' ' . rupiah($amount) . ' untuk ' . $student['full_name'] . ' (' . $no . '). Saldo: ' . rupiah($after) . '.', 'input');
            $_SESSION['savings_flash'] = 'Transaksi ' . $no . ' tersimpan. Saldo ' . $student['full_name'] . ' sekarang ' . rupiah($after) . '.';
            redirect('savings.php?student=' . $studentId . '&printed=' . rawurlencode($no));
        }
        if ($action === 'cancel_last') {
            // Hanya transaksi terakhir siswa yang bisa dibatalkan, supaya saldo berjalan tetap konsisten.
            if (!has_role(['super_admin'])) throw new RuntimeException('Pembatalan transaksi hanya dapat dilakukan Super Admin.');
            $id = (int)($_POST['id'] ?? 0);
            $pdo->beginTransaction();
            $st = $pdo->prepare('SELECT * FROM savings WHERE id=?'); $st->execute([$id]); $row = $st->fetch();
            if (!$row || !$row['student_id']) throw new RuntimeException('Transaksi tidak ditemukan.');
            $pdo->prepare('SELECT id FROM students WHERE id=? FOR UPDATE')->execute([$row['student_id']]);
            $st = $pdo->prepare('SELECT MAX(id) FROM savings WHERE student_id=?'); $st->execute([$row['student_id']]);
            if ((int)$st->fetchColumn() !== $id) throw new RuntimeException('Hanya transaksi terakhir siswa yang dapat dibatalkan.');
            if ($row['transaction_type'] === 'setor' && saving_balance($pdo, (int)$row['student_id']) - (float)$row['amount'] < 0) throw new RuntimeException('Pembatalan akan membuat saldo minus.');
            $pdo->prepare('DELETE FROM savings WHERE id=?')->execute([$id]);
            $pdo->commit();
            audit_log($pdo, 'saving_cancelled', $row['trans_no'] . ' ' . $row['student_name'] . ' ' . $row['amount']);
            $_SESSION['savings_flash'] = 'Transaksi ' . $row['trans_no'] . ' dibatalkan.';
            redirect('savings.php?student=' . (int)$row['student_id']);
        }
        throw new RuntimeException('Aksi tidak dikenal.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e instanceof RuntimeException ? $e->getMessage() : 'Transaksi gagal disimpan: ' . $e->getMessage();
    }
}

/* ---------------- Data ---------------- */
$ownStudent = null;
if (!$canManage) {
    $ownStudent = has_role(['siswa']) ? student_for_user($pdo, current_user()) : null;
    $studentId = (int)($ownStudent['id'] ?? 0);
} else {
    $studentId = (int)($_GET['student'] ?? 0);
}
$school = []; try { $school = $pdo->query('SELECT school_name,school_address FROM school_settings WHERE id=1')->fetch() ?: []; } catch (Throwable $e) {}

/* ---------------- Bukti transaksi (cetak) ---------------- */
if (isset($_GET['receipt'])) {
    $st = $pdo->prepare('SELECT sv.*, s.nisn, c.name AS class_name, u.name AS cashier FROM savings sv LEFT JOIN students s ON s.id=sv.student_id LEFT JOIN classes c ON c.id=s.class_id LEFT JOIN users u ON u.id=sv.created_by WHERE sv.trans_no=?');
    $st->execute([(string)$_GET['receipt']]); $r = $st->fetch();
    if (!$r || (!$canManage && (int)$r['student_id'] !== $studentId)) { http_response_code(404); exit('Transaksi tidak ditemukan.'); } ?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><?=app_icon_tags(false)?><meta name="viewport" content="width=device-width,initial-scale=1"><title>Bukti <?= e($r['trans_no']) ?></title>
<style>body{font:13px/1.5 Arial,sans-serif;background:#eef2f7;margin:0;padding:16px;color:#111}.slip{max-width:380px;margin:0 auto;background:#fff;padding:18px 20px;border-radius:10px;border-top:6px solid #15803d}h1{font-size:15px;margin:0;text-align:center}.ad{text-align:center;color:#555;font-size:11px;margin-bottom:10px}h2{font-size:13px;text-align:center;border-top:1px dashed #999;border-bottom:1px dashed #999;padding:6px 0;margin:8px 0}table{width:100%;border-collapse:collapse}td{padding:3px 0;vertical-align:top}td:last-child{text-align:right;font-weight:bold}.big{font-size:16px}.foot{margin-top:14px;text-align:center;color:#555;font-size:11px}.bar{text-align:center;margin:12px}.bar button{background:#15803d;color:#fff;border:0;padding:9px 16px;border-radius:6px;cursor:pointer}@media print{body{background:#fff;padding:0}.bar{display:none}.slip{border-radius:0}}</style></head><body>
<div class="bar"><button onclick="window.print()">Cetak bukti</button></div>
<div class="slip"><h1><?= e($school['school_name'] ?? 'Sekolah') ?></h1><div class="ad"><?= e($school['school_address'] ?? '') ?></div>
<h2>BUKTI <?= $r['transaction_type'] === 'setor' ? 'SETORAN (KREDIT)' : 'PENARIKAN (DEBET)' ?> TABUNGAN</h2>
<table><tr><td>No. transaksi</td><td><?= e($r['trans_no']) ?></td></tr><tr><td>Tanggal</td><td><?= e(date('d/m/Y H:i', strtotime($r['created_at']))) ?></td></tr>
<tr><td>Nama siswa</td><td><?= e($r['student_name']) ?></td></tr><tr><td>NISN / Kelas</td><td><?= e(($r['nisn'] ?: '-') . ' / ' . ($r['class_name'] ?: '-')) ?></td></tr>
<tr><td>Nominal</td><td class="big"><?= ($r['transaction_type'] === 'setor' ? '+ ' : '- ') . e(rupiah($r['amount'])) ?></td></tr>
<tr><td>Saldo akhir</td><td><?= e($r['balance_after'] !== null ? rupiah($r['balance_after']) : '-') ?></td></tr>
<?php if ($r['notes']): ?><tr><td>Keterangan</td><td><?= e($r['notes']) ?></td></tr><?php endif; ?>
<tr><td>Petugas</td><td><?= e($r['cashier'] ?: '-') ?></td></tr></table>
<div class="foot">Simpan bukti ini sebagai tanda transaksi yang sah.</div></div></body></html>
<?php exit; }

$students = [];
if ($canManage) {
    $students = $pdo->query("SELECT s.id, s.full_name, s.nisn, s.user_id, c.name AS class_name,
        COALESCE(SUM(CASE WHEN sv.transaction_type='setor' THEN sv.amount END),0) AS total_in,
        COALESCE(SUM(CASE WHEN sv.transaction_type='tarik' THEN sv.amount END),0) AS total_out,
        COUNT(sv.id) AS trx_count, MAX(sv.created_at) AS last_trx
        FROM students s LEFT JOIN classes c ON c.id=s.class_id LEFT JOIN savings sv ON sv.student_id=s.id
        WHERE s.status='aktif' OR sv.id IS NOT NULL GROUP BY s.id, s.full_name, s.nisn, s.user_id, c.name ORDER BY s.full_name")->fetchAll();
}
$selected = null; $ledger = [];
if ($studentId) {
    $st = $pdo->prepare('SELECT s.*, c.name AS class_name FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.id=?'); $st->execute([$studentId]); $selected = $st->fetch() ?: null;
    if ($selected) {
        $st = $pdo->prepare('SELECT sv.*, u.name AS cashier FROM savings sv LEFT JOIN users u ON u.id=sv.created_by WHERE sv.student_id=? ORDER BY sv.id DESC LIMIT 300');
        $st->execute([$studentId]); $ledger = $st->fetchAll();
        $st = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN transaction_type='setor' THEN amount END),0) total_in, COALESCE(SUM(CASE WHEN transaction_type='tarik' THEN amount END),0) total_out FROM savings WHERE student_id=?");
        $st->execute([$studentId]); $selected += $st->fetch();
        $selected['balance'] = (float)$selected['total_in'] - (float)$selected['total_out'];
    }
}
$recent = $canManage ? $pdo->query('SELECT sv.*, c.name AS class_name FROM savings sv LEFT JOIN students s ON s.id=sv.student_id LEFT JOIN classes c ON c.id=s.class_id ORDER BY sv.id DESC LIMIT 15')->fetchAll() : [];
$totals = $canManage ? $pdo->query("SELECT COALESCE(SUM(CASE WHEN transaction_type='setor' THEN amount ELSE -amount END),0) AS saldo, COALESCE(SUM(CASE WHEN transaction_type='setor' AND trans_date=CURDATE() THEN amount END),0) AS in_today, COALESCE(SUM(CASE WHEN transaction_type='tarik' AND trans_date=CURDATE() THEN amount END),0) AS out_today FROM savings")->fetch() : [];
$lastIds = [];
if ($canManage) foreach ($pdo->query('SELECT MAX(id) id FROM savings GROUP BY student_id') as $r) $lastIds[(int)$r['id']] = true;

$pageTitle = 'Tabungan Siswa';
require __DIR__ . '/views/header.php';
$isStudentView = has_role(['siswa']);
?>
<?php if (!$isStudentView): ?><section class="welcome-row"><div><p class="eyebrow">KEUANGAN SISWA</p><h1>Tabungan Siswa</h1><p class="muted">Kredit (setor) menambah saldo, debet (tarik) mengurangi saldo. Nomor transaksi, tanggal, dan saldo dihitung otomatis.</p></div></section><?php endif; ?>
<?php if ($success): ?><div class="alert success"><?= e($success) ?><?php if (!empty($_GET['printed'])): ?> <a class="text-link" target="_blank" href="savings.php?receipt=<?= e(rawurlencode((string)$_GET['printed'])) ?>"><strong>Cetak bukti</strong></a><?php endif; ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert danger"><?= e($error) ?></div><?php endif; ?>

<?php if ($canManage): ?>
<section class="stat-grid" style="margin-bottom:16px">
<div class="stat-card"><span class="stat-icon tint-green"><i class="fa-solid fa-piggy-bank"></i></span><div><span class="stat-label">Total saldo tabungan</span><strong><?= e(rupiah($totals['saldo'] ?? 0)) ?></strong></div></div>
<div class="stat-card"><span class="stat-icon tint-blue"><i class="fa-solid fa-arrow-down"></i></span><div><span class="stat-label">Kredit (setor) hari ini</span><strong><?= e(rupiah($totals['in_today'] ?? 0)) ?></strong></div></div>
<div class="stat-card"><span class="stat-icon tint-orange"><i class="fa-solid fa-arrow-up"></i></span><div><span class="stat-label">Debet (tarik) hari ini</span><strong><?= e(rupiah($totals['out_today'] ?? 0)) ?></strong></div></div>
</section>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Catat transaksi</h2><p class="muted">No. transaksi berikutnya: <strong><?= e(saving_next_no($pdo, date('Y-m-d'))) ?></strong> · Tanggal: <strong><?= e(date('d/m/Y')) ?></strong> (otomatis)</p></div></div>
<form method="post" class="data-form" id="trxForm"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_transaction">
<label class="span-2">Siswa<input list="studentList" id="studentPick" placeholder="Ketik nama / NISN siswa..." autocomplete="off" value="<?= $selected ? e($selected['full_name'] . ' · ' . ($selected['nisn'] ?: '-') . ' · ' . ($selected['class_name'] ?: '-')) : '' ?>" required>
<input type="hidden" name="student_id" id="studentId" value="<?= (int)($selected['id'] ?? 0) ?>"><small class="muted" id="studentBalance"><?= $selected ? 'Saldo saat ini: ' . e(rupiah($selected['balance'])) : 'Pilih siswa dari daftar.' ?></small></label>
<datalist id="studentList"><?php foreach ($students as $s): $bal = (float)$s['total_in'] - (float)$s['total_out']; ?><option data-id="<?= (int)$s['id'] ?>" data-balance="<?= e(rupiah($bal)) ?>" value="<?= e($s['full_name'] . ' · ' . ($s['nisn'] ?: '-') . ' · ' . ($s['class_name'] ?: '-')) ?>"></option><?php endforeach; ?></datalist>
<label>Jenis transaksi<select name="transaction_type"><option value="setor">Kredit (setor) — menambah saldo</option><option value="tarik">Debet (tarik) — mengurangi saldo</option></select></label>
<label>Nominal (Rp)<input name="amount" id="amountIn" inputmode="numeric" required placeholder="Contoh: 50.000"></label>
<label class="span-2">Keterangan (opsional)<input name="notes" maxlength="255" placeholder="Contoh: Setoran mingguan"></label>
<div class="form-actions"><button class="btn primary"><i class="fa-solid fa-floppy-disk"></i> Simpan transaksi</button></div></form></section>
<?php endif; ?>

<?php if ($selected): ?>
<section class="panel"><div class="panel-heading"><div class="name-cell"><?= avatar_html($selected['user_id'] ? (int)$selected['user_id'] : null, $selected['full_name'], 'avatar avatar-lg') ?><div><h2 style="margin:0"><?= $isStudentView ? 'Buku tabungan saya' : 'Buku tabungan · ' . e($selected['full_name']) ?></h2><p class="muted" style="margin:2px 0 0">NISN <?= e($selected['nisn'] ?: '-') ?> · <?= e($selected['class_name'] ?: 'Kelas belum diatur') ?></p></div></div>
<?php if ($canManage): ?><a class="btn" href="savings.php">Tutup</a><?php endif; ?></div>
<div class="saving-balance"><div><small>Saldo tabungan</small><strong><?= e(rupiah($selected['balance'])) ?></strong><small>Total kredit <?= e(rupiah($selected['total_in'])) ?> · total debet <?= e(rupiah($selected['total_out'])) ?></small></div><i class="fa-solid fa-piggy-bank"></i></div>
<?php if ($ledger): ?><div class="table-wrap"><table class="data-table"><thead><tr><th>No. transaksi</th><th>Tanggal</th><th>Keterangan</th><th>Kredit</th><th>Debet</th><th>Saldo</th><th>Aksi</th></tr></thead><tbody>
<?php foreach ($ledger as $r): $in = $r['transaction_type'] === 'setor'; ?><tr><td><strong><?= e($r['trans_no']) ?></strong></td><td><?= e(date('d/m/Y H:i', strtotime($r['created_at']))) ?></td><td><?= e($r['notes'] ?: '-') ?><?= $r['cashier'] ? '<br><small class="muted">Petugas: ' . e($r['cashier']) . '</small>' : '' ?></td>
<td class="amount-in"><?= $in ? e(rupiah($r['amount'])) : '' ?></td><td class="amount-out"><?= $in ? '' : e(rupiah($r['amount'])) ?></td><td><strong><?= $r['balance_after'] !== null ? e(rupiah($r['balance_after'])) : '—' ?></strong></td>
<td><a class="btn tiny" target="_blank" href="savings.php?receipt=<?= e(rawurlencode($r['trans_no'])) ?>"><i class="fa-solid fa-print"></i> Bukti</a>
<?php if (has_role(['super_admin']) && isset($lastIds[(int)$r['id']])): ?><form method="post" class="inline-form" onsubmit="return confirm('Batalkan transaksi <?= e($r['trans_no']) ?>? Saldo akan dikembalikan.')"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="cancel_last"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn tiny danger-btn">Batalkan</button></form><?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php else: ?><div class="empty-state"><div class="empty-icon"><i class="fa-solid fa-piggy-bank"></i></div><strong>Belum ada transaksi tabungan</strong></div><?php endif; ?></section>
<?php elseif (!$canManage): ?>
<section class="panel"><div class="empty-state"><div class="empty-icon"><i class="fa-solid fa-piggy-bank"></i></div><strong><?= has_role(['orang_tua']) ? 'Akun orang tua belum terhubung ke data siswa' : 'Akun belum terhubung ke data siswa' ?></strong><p>Hubungi bendahara atau admin sekolah untuk melihat tabungan.</p></div></section>
<?php endif; ?>

<?php if ($canManage): ?>
<section class="panel"><div class="panel-heading"><div><h2>Saldo per siswa</h2><p class="muted">Klik nama siswa untuk membuka buku tabungan.</p></div><div class="table-search"><i class="fa-solid fa-magnifying-glass"></i><input id="tableSearch" placeholder="Cari siswa..."></div></div>
<?php if ($students): ?><div class="table-wrap"><table class="data-table" id="dataTable"><thead><tr><th>Siswa</th><th>Kelas</th><th>Total kredit</th><th>Total debet</th><th>Saldo</th><th>Transaksi terakhir</th></tr></thead><tbody>
<?php foreach ($students as $s): ?><tr><td><a class="name-cell" href="savings.php?student=<?= (int)$s['id'] ?>"><?= avatar_html($s['user_id'] ? (int)$s['user_id'] : null, $s['full_name']) ?><span><strong><?= e($s['full_name']) ?></strong><br><small class="muted"><?= e($s['nisn'] ?: '-') ?></small></span></a></td><td><?= e($s['class_name'] ?: '-') ?></td><td class="amount-in"><?= e(rupiah($s['total_in'])) ?></td><td class="amount-out"><?= e(rupiah($s['total_out'])) ?></td><td><strong><?= e(rupiah((float)$s['total_in'] - (float)$s['total_out'])) ?></strong></td><td><?= $s['last_trx'] ? e(date('d/m/Y', strtotime($s['last_trx']))) : '<span class="muted">—</span>' ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php else: ?><div class="empty-state"><strong>Belum ada data siswa aktif</strong></div><?php endif; ?></section>
<section class="panel"><div class="panel-heading"><h2>Transaksi terbaru</h2></div>
<?php if ($recent): ?><div class="table-wrap"><table class="data-table"><thead><tr><th>No. transaksi</th><th>Tanggal</th><th>Siswa</th><th>Jenis</th><th>Nominal</th><th>Saldo</th></tr></thead><tbody>
<?php foreach ($recent as $r): ?><tr><td><a class="text-link" target="_blank" href="savings.php?receipt=<?= e(rawurlencode((string)$r['trans_no'])) ?>"><?= e($r['trans_no']) ?></a></td><td><?= e(date('d/m/Y H:i', strtotime($r['created_at']))) ?></td><td><?= e($r['student_name']) ?><br><small class="muted"><?= e($r['class_name'] ?: '') ?></small></td><td><span class="trx-pill <?= e($r['transaction_type']) ?>"><?= e($typeLabels[$r['transaction_type']] ?? $r['transaction_type']) ?></span></td><td class="<?= $r['transaction_type'] === 'setor' ? 'amount-in' : 'amount-out' ?>"><?= ($r['transaction_type'] === 'setor' ? '+' : '−') . ' ' . e(rupiah($r['amount'])) ?></td><td><?= $r['balance_after'] !== null ? e(rupiah($r['balance_after'])) : '—' ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php else: ?><div class="empty-state"><strong>Belum ada transaksi</strong></div><?php endif; ?></section>
<script>
(function(){var pick=document.getElementById('studentPick'),id=document.getElementById('studentId'),bal=document.getElementById('studentBalance');
function sync(){var o=[].find.call(document.querySelectorAll('#studentList option'),function(x){return x.value===pick.value;});id.value=o?o.dataset.id:'0';bal.textContent=o?'Saldo saat ini: '+o.dataset.balance:'Pilih siswa dari daftar.';}
pick.addEventListener('input',sync);pick.addEventListener('change',sync);
document.getElementById('trxForm').addEventListener('submit',function(e){sync();if(id.value==='0'){e.preventDefault();alert('Pilih siswa dari daftar yang muncul.');pick.focus();}});
var amt=document.getElementById('amountIn');amt.addEventListener('input',function(){var d=amt.value.replace(/\D/g,'');amt.value=d?Number(d).toLocaleString('id-ID'):'';});})();
</script>
<?php endif; ?>
<?php require __DIR__ . '/views/footer.php'; ?>
