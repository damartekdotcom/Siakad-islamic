<?php
// Halaman publik verifikasi kartu pelajar / kartu pegawai (tujuan QR kartu, B15). Tidak perlu login.
require_once __DIR__ . '/includes/bootstrap.php';
header('X-Robots-Tag: noindex');
$t = strtolower((string)($_GET['t'] ?? ''));
$row = null; $kind = '';
if (preg_match('/^[a-f0-9]{24}$/', $t)) {
    $st = $pdo->prepare('SELECT s.full_name, s.nisn, s.status, c.name AS class_name FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.card_token=?'); $st->execute([$t]);
    if ($row = $st->fetch()) $kind = ap_term('siswa');
    else { $st = $pdo->prepare('SELECT full_name, nip, status, position FROM teachers WHERE card_token=?'); $st->execute([$t]); if ($row = $st->fetch()) $kind = 'Pegawai'; }
}
$school = $pdo->query('SELECT school_name, school_logo FROM school_settings WHERE id=1')->fetch() ?: [];
$active = $row && ($row['status'] ?? '') === 'aktif';
?><!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><?=app_icon_tags(false)?><title>Verifikasi Kartu - <?=e($school['school_name'] ?? 'Sekolah')?></title>
<style>body{font:15px system-ui,Arial,sans-serif;background:#f1f5f9;margin:0;padding:16px;color:#0f172a}.c{max-width:440px;margin:30px auto;background:#fff;border-radius:18px;padding:26px;box-shadow:0 10px 30px #0f172a14;text-align:center}.ok{color:#15803d}.bad{color:#b91c1c}img{width:64px;height:64px;object-fit:contain}table{width:100%;margin-top:14px;text-align:left;border-collapse:collapse}td{padding:6px 4px;border-bottom:1px solid #e2e8f0}</style></head><body><main class="c">
<?php if (!empty($school['school_logo'])): ?><img src="<?=e($school['school_logo'])?>" alt="Logo"><?php endif; ?><h2><?=e($school['school_name'] ?? '')?></h2>
<?php if (!$row): ?><h3 class="bad">Kartu tidak dikenal</h3><p>QR ini tidak terdaftar di sistem sekolah.</p>
<?php else: ?><h3 class="<?=$active ? 'ok' : 'bad'?>"><?=$active ? '✔ Kartu ' . e($kind) . ' sah dan aktif' : 'Kartu terdaftar, status: ' . e($row['status'])?></h3>
<table><tr><td>Nama</td><td><strong><?=e($row['full_name'])?></strong></td></tr>
<?php if (isset($row['class_name'])): ?><tr><td><?=e(ap_term('kelas'))?></td><td><?=e($row['class_name'] ?? '-')?></td></tr><tr><td>NISN</td><td><?=e($row['nisn'] ? substr($row['nisn'], 0, 3) . str_repeat('•', max(0, strlen($row['nisn']) - 5)) . substr($row['nisn'], -2) : '-')?></td></tr>
<?php else: ?><tr><td>Jabatan</td><td><?=e($row['position'] ?: '-')?></td></tr><?php endif; ?></table><?php endif; ?>
<p style="font-size:12px;color:#64748b;margin-top:18px">Diperiksa <?=e(date('d/m/Y H:i'))?></p></main></body></html>
