<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_role(['super_admin']);
$error = ''; $success = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        $r = cleanup_orphan_uploads($pdo, true);
        @file_put_contents(__DIR__ . '/storage/.last_cleanup', (string)time());
        audit_log($pdo, 'uploads_cleanup_manual', $r['deleted'] . ' berkas dihapus (' . round($r['bytes'] / 1024) . ' KB)');
        $success = $r['deleted'] ? $r['deleted'] . ' berkas tidak terpakai dihapus (' . number_format($r['bytes'] / 1048576, 2, ',', '.') . ' MB).' : 'Tidak ada berkas yang perlu dihapus.';
    } catch (Throwable $e) { $error = 'Pembersihan gagal: ' . $e->getMessage(); }
}
$scan = cleanup_orphan_uploads($pdo, false);
$marker = __DIR__ . '/storage/.last_cleanup';
$lastRun = is_file($marker) ? filemtime($marker) : null;
$labels = ['assets/uploads/avatars' => 'Foto profil', 'assets/uploads/school' => 'Logo sekolah', 'assets/uploads/materials' => 'Gambar materi', 'assets/uploads/attendance' => 'Foto presensi', 'assets/uploads/letters' => 'Tanda tangan surat', 'assets/uploads/cbt' => 'Gambar soal CBT', 'storage/letters' => 'Scan surat (privat)'];
$totalOrphans = array_sum(array_map(fn($f) => count($f['orphans']), $scan['folders']));
$totalBytes = array_sum(array_map(fn($f) => array_sum(array_column($f['orphans'], 'size')), $scan['folders']));
$pageTitle = 'Pembersihan File';
require __DIR__ . '/views/header.php';
?>
<section class="welcome-row"><div><p class="eyebrow">PERAWATAN</p><h1>Pembersihan File</h1><p class="muted">Berkas unggahan yang tidak lagi dipakai data mana pun dihapus otomatis sekali sehari. Berkas yang baru diunggah kurang dari 1 jam tidak disentuh.</p></div></section>
<?php if ($success): ?><div class="alert success"><?= e($success) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert danger"><?= e($error) ?></div><?php endif; ?>
<section class="stat-grid" style="margin-bottom:16px">
<div class="stat-card"><span class="stat-icon tint-orange"><i class="fa-solid fa-file-circle-xmark"></i></span><div><span class="stat-label">Berkas tidak terpakai</span><strong><?= $totalOrphans ?></strong></div></div>
<div class="stat-card"><span class="stat-icon tint-blue"><i class="fa-solid fa-hard-drive"></i></span><div><span class="stat-label">Ruang yang bisa dihemat</span><strong><?= number_format($totalBytes / 1048576, 2, ',', '.') ?> MB</strong></div></div>
<div class="stat-card"><span class="stat-icon tint-green"><i class="fa-solid fa-clock-rotate-left"></i></span><div><span class="stat-label">Pembersihan terakhir</span><strong><?= $lastRun ? e(date('d/m/Y H:i', $lastRun)) : '—' ?></strong></div></div>
</section>
<section class="panel"><div class="panel-heading"><div><h2>Per folder</h2><p class="muted">Berkas dianggap tidak terpakai bila namanya tidak tercatat di database (mis. foto lama yang sudah diganti, materi yang dihapus).</p></div>
<form method="post" onsubmit="return confirm('Hapus <?= $totalOrphans ?> berkas tidak terpakai sekarang?')"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><button class="btn primary" <?= $totalOrphans ? '' : 'disabled' ?>><i class="fa-solid fa-broom"></i> Bersihkan sekarang</button></form></div>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Jenis berkas</th><th>Folder</th><th>Diperiksa</th><th>Tidak terpakai</th><th>Ukuran</th><th>Keterangan</th></tr></thead><tbody>
<?php foreach ($scan['folders'] as $dir => $f): ?><tr><td><strong><?= e($labels[$dir] ?? $dir) ?></strong></td><td><code><?= e($dir) ?></code></td><td><?= $f['scanned'] ?></td><td><?= count($f['orphans']) ?></td><td><?= number_format(array_sum(array_column($f['orphans'], 'size')) / 1024, 0, ',', '.') ?> KB</td><td class="muted"><?= e($f['skipped'] ?? ($f['orphans'] ? implode(', ', array_slice(array_column($f['orphans'], 'name'), 0, 3)) . (count($f['orphans']) > 3 ? ', …' : '') : 'Bersih')) ?></td></tr><?php endforeach; ?>
</tbody></table></div></section>
<?php require __DIR__ . '/views/footer.php'; ?>
