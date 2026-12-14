<?php
// Cadangan & pemulihan data sekolah (H05 otomatis harian, H06 manual/unduh/pulihkan). Hanya super admin.
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/backup.php';
require_role(['super_admin']);
require_feature_access('backup');

$error = ''; $success = ap_flash();
$safe = fn(string $n) => preg_match('/^[0-9]{8}-[0-9]{6}-[a-z0-9]*\.sql\.gz$/', $n) ? $n : '';

if (isset($_GET['download']) && ($n = $safe((string)$_GET['download']))) {
    $path = ap_backup_dir($pdo) . '/' . $n;
    if (!is_file($path)) { http_response_code(404); exit('Berkas tidak ditemukan.'); }
    audit_log($pdo, 'backup_download', $n);
    header('Content-Type: application/gzip'); header('Content-Disposition: attachment; filename="' . $n . '"'); header('Content-Length: ' . filesize($path));
    readfile($path); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'create') { $n = ap_backup_create($pdo, 'manual'); audit_log($pdo, 'backup_create', $n); ap_go('backup.php', 'Cadangan dibuat: ' . $n); }
        if ($action === 'settings') {
            ap_set($pdo, 'backup_auto', !empty($_POST['backup_auto']) ? '1' : '0');
            ap_set($pdo, 'backup_keep', (string)max(3, min(60, (int)$_POST['backup_keep'])));
            ap_go('backup.php', 'Pengaturan disimpan.');
        }
        if ($action === 'delete') {
            $n = $safe((string)$_POST['name']); if ($n === '') throw new RuntimeException('Nama berkas tidak valid.');
            @unlink(ap_backup_dir($pdo) . '/' . $n); audit_log($pdo, 'backup_delete', $n); ap_go('backup.php', 'Cadangan dihapus.');
        }
        if ($action === 'restore') {
            if (trim((string)($_POST['confirm'] ?? '')) !== 'PULIHKAN') throw new RuntimeException('Ketik PULIHKAN untuk konfirmasi.');
            if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
                if (!str_ends_with(strtolower((string)$_FILES['file']['name']), '.sql.gz')) throw new RuntimeException('Unggah berkas .sql.gz hasil cadangan aplikasi ini.');
                $path = $_FILES['file']['tmp_name'];
            } else {
                $n = $safe((string)($_POST['name'] ?? '')); $path = ap_backup_dir($pdo) . '/' . $n;
                if ($n === '' || !is_file($path)) throw new RuntimeException('Pilih cadangan yang akan dipulihkan.');
            }
            $guard = ap_backup_create($pdo, 'sebelumpulih');
            $count = ap_backup_restore($pdo, $path);
            audit_log($pdo, 'backup_restore', basename($path));
            ap_go('backup.php', "Data dipulihkan ({$count} perintah). Cadangan sebelum pemulihan tersimpan sebagai {$guard}.");
        }
    } catch (Throwable $ex) { $error = $ex instanceof RuntimeException ? $ex->getMessage() : 'Gagal: ' . $ex->getMessage(); }
}

$list = ap_backup_list($pdo);
ap_page_start('Cadangan Data', 'KEAMANAN DATA', 'Cadangan berisi seluruh data sekolah ini saja. Simpan salinannya di luar server secara berkala.');
echo ap_alerts($success, $error);
?>
<div class="ap-grid">
<section class="panel form-panel"><h3>Buat cadangan sekarang</h3><form method="post"><?=ap_csrf_field()?><input type="hidden" name="action" value="create"><p class="muted">Proses dapat memakan waktu beberapa detik sampai menit, tergantung jumlah data.</p><button class="btn primary"><i class="fa-solid fa-database"></i> Buat cadangan</button></form></section>
<section class="panel form-panel"><h3>Cadangan otomatis</h3><form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="settings">
<label class="span-2"><span><input type="checkbox" name="backup_auto" value="1" <?=ap_setting('backup_auto') === '1' ? 'checked' : ''?>> Buat cadangan otomatis sekali sehari (saat admin pertama membuka aplikasi)</span></label>
<label>Simpan cadangan otomatis terakhir<input type="number" name="backup_keep" min="3" max="60" value="<?=e(ap_setting('backup_keep'))?>"></label>
<div class="form-actions"><button class="btn">Simpan</button></div></form></section>
</div>
<section class="panel"><h3>Daftar cadangan</h3>
<?php if (!$list): ?><div class="empty-state"><strong>Belum ada cadangan</strong></div><?php else: ?>
<div class="table-wrap"><table><thead><tr><th>Berkas</th><th>Waktu</th><th>Ukuran</th><th></th></tr></thead><tbody>
<?php foreach ($list as $b): ?><tr><td><?=e($b['name'])?></td><td><?=date('d/m/Y H:i', $b['time'])?></td><td><?=number_format($b['size'] / 1024, 1, ',', '.')?> KB</td>
<td class="ap-actions"><a class="btn tiny" href="backup.php?download=<?=urlencode($b['name'])?>">Unduh</a>
<form method="post" style="display:inline" onsubmit="return confirm('Hapus cadangan ini?')"><?=ap_csrf_field()?><input type="hidden" name="action" value="delete"><input type="hidden" name="name" value="<?=e($b['name'])?>"><button class="btn tiny danger">Hapus</button></form></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?></section>
<section class="panel form-panel"><h3>Pulihkan data</h3>
<div class="alert danger">Pemulihan menimpa SELURUH data sekolah ini dengan isi cadangan. Aplikasi otomatis membuat cadangan pengaman lebih dulu.</div>
<form method="post" enctype="multipart/form-data" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="restore">
<label>Dari cadangan di server<select name="name"><option value="">— pilih —</option><?php foreach ($list as $b): ?><option><?=e($b['name'])?></option><?php endforeach; ?></select></label>
<label>atau unggah berkas .sql.gz<input type="file" name="file" accept=".gz"></label>
<label class="span-2">Ketik <b>PULIHKAN</b> untuk konfirmasi<input name="confirm" autocomplete="off" required></label>
<div class="form-actions"><button class="btn danger">Pulihkan</button></div></form></section>
<?php ap_page_end();
